<?php

namespace App\Core\Billing\Disputes;

use App\Core\Billing\LedgerService;
use App\Core\Billing\Payment;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * ADR-971 — applies the dispute SNAPSHOT that every charge.dispute.* event carries to the canonical record. Stripe neither
 * orders nor deduplicates events, so :
 *  - funds movements are keyed by their balance transaction id (each posted once, whatever the event that brings it) ;
 *  - a non-terminal status never overwrites a terminal one ; a terminal → terminal change (late win) is applied only from
 *    a snapshot that knows at least as many movements as the record (an older event replayed cannot undo it) ;
 *  - the loss reclassification is recomputed from the canonical state (LedgerService::syncDisputeLoss).
 * No subscription, invoice, payment, dunning or access state is ever changed here.
 */
final class DisputeSynchronizer
{
    /** @return array{dispute: ?BillingDispute, applied: bool, reason: ?string} */
    public static function apply(array $object, string $eventType, ?string $eventId, ?int $eventCreated = null, bool $authoritative = false): array
    {
        $disputeId = $object['id'] ?? null;
        if (! is_string($disputeId) || $disputeId === '') {
            return ['dispute' => null, 'applied' => false, 'reason' => 'missing_dispute_id'];
        }
        $payment = self::payment($object);
        if (! $payment || ! $payment->company_id) {
            Log::channel('billing')->warning('Stripe dispute without a known payment — not recorded', ['dispute_id' => $disputeId, 'type' => $eventType]);

            return ['dispute' => null, 'applied' => false, 'reason' => 'payment_unknown'];
        }

        $movements = self::movements($object);

        [$dispute, $applied, $newMovements] = DB::transaction(function () use ($object, $eventType, $eventId, $eventCreated, $authoritative, $payment, $disputeId, $movements) {
            $d = BillingDispute::withoutCompanyScope()->where('provider_dispute_id', $disputeId)->lockForUpdate()->first()
                ?? new BillingDispute(['provider_dispute_id' => $disputeId, 'provider_key' => 'stripe', 'company_id' => $payment->company_id]);
            $status = (string) ($object['status'] ?? 'needs_response');
            $at = $eventCreated !== null ? \Carbon\Carbon::createFromTimestamp($eventCreated) : null;
            [$apply, $conflict] = $authoritative ? [true, false] : self::decide($d, $status, $at, array_column($movements, 'id'));

            $d->fill([
                'payment_id' => $payment->id,
                'invoice_id' => $payment->invoice_id,
                'provider_charge_id' => is_string($object['charge'] ?? null) ? $object['charge'] : ($object['charge']['id'] ?? $d->provider_charge_id),
                'provider_payment_intent_id' => is_string($object['payment_intent'] ?? null) ? $object['payment_intent'] : ($object['payment_intent']['id'] ?? $d->provider_payment_intent_id),
                'currency' => strtoupper((string) ($object['currency'] ?? $d->currency ?? config('billing.default_currency', 'EUR'))),
                'opened_at' => $d->opened_at ?? (isset($object['created']) ? \Carbon\Carbon::createFromTimestamp((int) $object['created']) : now()),
            ]);
            if ($apply || ! $d->exists) { // descriptive fields come from the snapshot that wins, never from an older one
                $d->fill([
                    'amount' => (int) ($object['amount'] ?? $d->amount ?? 0),
                    'reason' => $object['reason'] ?? $d->reason,
                    'evidence_due_by' => isset($object['evidence_details']['due_by']) ? \Carbon\Carbon::createFromTimestamp((int) $object['evidence_details']['due_by']) : $d->evidence_due_by,
                ]);
            }
            if ($apply && $d->status !== $status) {
                $terminal = in_array($status, BillingDispute::TERMINAL_STATUSES, true);
                $d->status = $status;
                $d->outcome = $terminal ? $status : null;
                $d->closed_at = $terminal ? ($d->closed_at ?? now()) : null;
            }
            if ($apply && $at !== null && ($d->last_event_at === null || $at->greaterThan($d->last_event_at))) {
                $d->last_event_at = $at;
            }
            if ($authoritative) {
                $d->needs_provider_check = false;
            } elseif ($conflict) {
                $d->needs_provider_check = true; // contradictory outcomes that the events cannot order : reconcile with Stripe
            }
            $d->save();

            $created = [];
            foreach ($movements as $m) {
                $row = BillingDisputeMovement::withoutCompanyScope()->firstOrCreate(['provider_balance_transaction_id' => $m['id']],
                    ['company_id' => $d->company_id, 'dispute_id' => $d->id, 'kind' => $m['kind'], 'amount' => $m['amount'], 'fee' => $m['fee'],
                        'currency' => $m['currency'] ?? $d->currency, 'exchange_rate' => $m['exchange_rate'], 'occurred_at' => $m['occurred_at']]);
                if ($row->wasRecentlyCreated) {
                    $created[] = $row;
                }
            }
            BillingDisputeEvent::firstOrCreate(['dispute_id' => $d->id, 'provider_event_id' => $eventId],
                ['event_type' => $eventType, 'status' => $status, 'applied' => $apply, 'received_at' => now()]);

            return [$d, $apply, $created];
        });

        // Ledger (ADR-971 §3) — like a payment's posting, a ledger failure (closed period, frozen company) never loses the
        // canonical record : it is logged, and the reconciliation reports the gap.
        try {
            DB::transaction(function () use ($dispute) {
                $locked = BillingDispute::withoutCompanyScope()->whereKey($dispute->id)->lockForUpdate()->first(); // serialises concurrent events
                foreach ($locked->movements()->withoutGlobalScopes()->orderBy('id')->get() as $m) {
                    LedgerService::recordDisputeMovement($m); // idempotent per movement
                }
                LedgerService::syncDisputeLoss($locked);
            });
        } catch (\Throwable $e) {
            Log::channel('billing')->error('Dispute ledger posting failed (non-fatal)', ['dispute_id' => $dispute->id, 'error' => $e->getMessage()]);
        }

        return ['dispute' => $dispute->fresh(), 'applied' => $applied, 'reason' => $newMovements === [] ? null : 'funds_moved'];
    }

    /**
     * ADR-971.9 — may this snapshot change the status ? Evidence first, then Stripe's event time ; never a guess :
     *  - a new dispute, or a non-terminal record moving forward in time : yes ;
     *  - a non-terminal snapshot over a terminal record : never (an older event) ;
     *  - a terminal snapshot over a different terminal outcome : its movements strictly include the known ones → newer ;
     *    strictly included in them → older ; otherwise the later event wins ; same instant (or no time) and the same
     *    movements → undecidable : not applied, flagged for a reconciliation with the provider's object.
     *
     * @param  string[]  $snapshotMovementIds
     * @return array{0: bool, 1: bool} [apply, conflict]
     */
    private static function decide(BillingDispute $d, string $status, ?\Carbon\Carbon $at, array $snapshotMovementIds): array
    {
        if (! $d->exists) {
            return [true, false];
        }
        $newer = $at !== null && ($d->last_event_at === null || $at->greaterThan($d->last_event_at));
        $older = $at !== null && $d->last_event_at !== null && $at->lessThan($d->last_event_at);
        $terminal = in_array($status, BillingDispute::TERMINAL_STATUSES, true);
        if (! $d->isTerminal()) {
            return [! $older, false];
        }
        if (! $terminal || $status === $d->status) {
            return [false, false];
        }
        $known = $d->movements()->withoutGlobalScopes()->pluck('provider_balance_transaction_id')->all();
        $snap = array_values(array_unique($snapshotMovementIds));
        $includesKnown = array_diff($known, $snap) === [];
        $includedInKnown = array_diff($snap, $known) === [];
        if ($includesKnown && ! $includedInKnown) {
            return [true, false];   // the snapshot knows every movement and more : newer
        }
        if ($includedInKnown && ! $includesKnown) {
            return [false, false];  // it misses a known movement : older
        }
        if ($newer) {
            return [true, false];
        }
        if ($older) {
            return [false, false];
        }

        return [false, true];
    }

    private static function payment(array $object): ?Payment
    {
        $pi = is_string($object['payment_intent'] ?? null) ? $object['payment_intent'] : ($object['payment_intent']['id'] ?? null);
        $charge = is_string($object['charge'] ?? null) ? $object['charge'] : ($object['charge']['id'] ?? null);
        foreach (array_filter([$pi, $charge]) as $ref) {
            if ($p = Payment::withoutCompanyScope()->where('provider_payment_id', $ref)->first()) {
                return $p;
            }
        }

        return null;
    }

    /**
     * The balance transactions of the snapshot (expanded objects) : negative amount = funds withdrawn, positive = reinstated.
     * `fee` is Stripe's own : > 0 a fee taken, < 0 a fee given back. An id without its object (not expanded) carries no
     * amount : it is ignored here and arrives with a later snapshot.
     *
     * @return array<int, array{id: string, kind: string, amount: int, fee: int, currency: ?string, exchange_rate: ?string, occurred_at: ?\Carbon\Carbon}>
     */
    private static function movements(array $object): array
    {
        $out = [];
        foreach ($object['balance_transactions'] ?? [] as $bt) {
            if (! is_array($bt) || ! isset($bt['id'], $bt['amount'])) {
                continue;
            }
            $amount = (int) $bt['amount'];
            $out[] = ['id' => (string) $bt['id'], 'kind' => $amount < 0 ? 'withdrawal' : 'reinstatement', 'amount' => abs($amount), 'fee' => (int) ($bt['fee'] ?? 0),
                'currency' => isset($bt['currency']) ? strtoupper((string) $bt['currency']) : null,
                'exchange_rate' => isset($bt['exchange_rate']) && is_numeric($bt['exchange_rate']) ? (string) $bt['exchange_rate'] : null,
                'occurred_at' => isset($bt['created']) ? \Carbon\Carbon::createFromTimestamp((int) $bt['created']) : null];
        }

        return $out;
    }
}
