<?php

namespace App\Core\Billing;

use App\Core\Audit\AuditAction;
use App\Core\Audit\AuditLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * ADR-962.97 — the single way collected money is given back (Lot 5c-2).
 *
 *  - Payment        : the original collection (never rewritten) ;
 *  - PaymentRefund  : the restitution, its destination (bank | wallet) and its life cycle ;
 *  - CreditNote     : the accounting document, issued when the restitution is ESTABLISHED (bank : provider succeeded ;
 *                     wallet : at once, applied) — never for a refund that is only requested or pending ;
 *  - WalletLedger / LedgerService : the movements, posted once per credit note.
 *
 * Refundable amount = collected − (requested + pending + succeeded) restitutions of THIS payment, computed under a lock
 * on the payment row. The provider is never called before the operation is persisted ; its idempotency key is the
 * operation's own (`refund-{id}`), so a retry is the same refund and two refunds are two refunds. No SQL lock is held
 * during the network call. An uncertain call (exception) keeps the operation `requested`, its amount reserved, and
 * visible ; `billing:refunds-resume` retries it with the same key while the provider guarantees idempotency (< 23 h).
 */
final class PaymentRefundService
{
    public const RESUMABLE_HOURS = 23;

    public function __construct(private readonly AuditLogger $audit) {}

    /** @return array{collected:int, refunded:int, reserved:int, refundable:int} */
    public static function allocation(Payment $payment): array
    {
        $rows = PaymentRefund::where('payment_id', $payment->id)->whereIn('status', PaymentRefund::ACTIVE)
            ->selectRaw("status, SUM(amount) as total")->groupBy('status')->pluck('total', 'status');
        $refunded = (int) ($rows['succeeded'] ?? 0);
        $reserved = (int) ($rows['requested'] ?? 0) + (int) ($rows['pending'] ?? 0);
        $collected = in_array($payment->status, ['succeeded', 'refunded'], true) ? (int) $payment->amount : 0;

        return ['collected' => $collected, 'refunded' => $refunded, 'reserved' => $reserved,
            'refundable' => max(0, $collected - $refunded - $reserved)];
    }

    /**
     * Restitutions recorded on an invoice that are NOT payment refunds : manual credit notes and credit notes of refunds
     * made before ADR-962.97 (no payment_refunds row). Counted against the invoice so an older path cannot bypass the cap.
     */
    public static function otherRestitutions(Invoice $invoice): int
    {
        $linked = PaymentRefund::where('invoice_id', $invoice->id)->whereNotNull('credit_note_id')->pluck('credit_note_id');

        return (int) CreditNote::where('invoice_id', $invoice->id)->whereIn('status', ['issued', 'applied'])
            ->whereNotIn('id', $linked)->sum('amount');
    }

    /** What the invoice can still give back in total (refunds + credit notes), whatever the path. */
    public static function invoiceHeadroom(Invoice $invoice): int
    {
        $collected = (int) Payment::where('invoice_id', $invoice->id)->whereIn('status', ['succeeded', 'refunded'])->sum('amount')
            + (int) $invoice->wallet_credit_applied;
        $cap = max((int) $invoice->amount, $collected);
        $active = (int) PaymentRefund::where('invoice_id', $invoice->id)->whereIn('status', PaymentRefund::ACTIVE)->sum('amount');

        return max(0, $cap - $active - self::otherRestitutions($invoice));
    }

    public function request(Payment $payment, int $amount, string $destination, string $reasonInternal, ?string $reasonPublic,
        string $idempotencyKey, ?int $actorId = null, array $extra = []): PaymentRefund
    {
        if ($replay = $this->replay($payment, $amount, $destination, $idempotencyKey)) {
            return $replay;
        }
        if (! in_array($destination, ['bank', 'wallet'], true)) {
            throw new RuntimeException('Unknown refund destination.');
        }
        if ($amount <= 0) {
            throw new RuntimeException('Refund amount must be positive.');
        }

        try {
            $refund = $this->reserve($payment, $amount, $destination, $reasonInternal, $reasonPublic, $idempotencyKey, $actorId, $extra);
        } catch (\Illuminate\Database\UniqueConstraintViolationException) {
            // the same operation submitted twice at once (double click) : the other submission holds it
            return $this->replay($payment, $amount, $destination, $idempotencyKey) ?? throw new RuntimeException('Refund operation conflict.');
        }
        if ($refund->wasRecentlyCreated === false) {
            return $refund; // replay seen under the lock
        }
        $this->audit->logPlatform(AuditAction::BILLING_REFUND, $refund->invoice_id ? 'invoice' : 'payment', (string) ($refund->invoice_id ?? $payment->id), [
            'severity' => 'critical',
            'metadata' => ['refund_id' => $refund->id, 'payment_id' => $payment->id, 'amount' => $amount, 'destination' => $destination, 'origin' => $refund->origin,
                'invoice_id' => $refund->invoice_id, 'reason' => $reasonInternal, 'idempotency_key' => $idempotencyKey],
        ]);

        if ($destination === 'bank') {
            $this->submit($refund);
        }

        return $refund->fresh();
    }

    private function replay(Payment $payment, int $amount, string $destination, string $idempotencyKey): ?PaymentRefund
    {
        $replay = PaymentRefund::query()->where('idempotency_key', $idempotencyKey)->first();
        if ($replay && ((int) $replay->payment_id !== (int) $payment->id || (int) $replay->amount !== $amount || $replay->destination !== $destination)) {
            throw new RuntimeException('This operation key was already used for another refund.');
        }

        return $replay;
    }

    /** Checks the allocation and the invoice cap under the payment then invoice locks, and records the refund. */
    private function reserve(Payment $payment, int $amount, string $destination, string $reasonInternal, ?string $reasonPublic,
        string $idempotencyKey, ?int $actorId, array $extra = []): PaymentRefund
    {
        return DB::transaction(function () use ($payment, $amount, $destination, $reasonInternal, $reasonPublic, $idempotencyKey, $actorId, $extra) {
            // Lock order everywhere : payment, then invoice. NO plain read before both locks are held : under MySQL
            // REPEATABLE READ the first non-locking read fixes the snapshot, and the caps below would then miss what a
            // concurrent transaction committed while we waited (proven by the MySQL concurrency recipe, ADR-962.97).
            $payment = Payment::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();
            $invoice = $payment->invoice_id ? Invoice::query()->whereKey($payment->invoice_id)->lockForUpdate()->first() : null;
            if ($replay = $this->replay($payment, $amount, $destination, $idempotencyKey)) {
                return $replay;
            }

            if (! in_array($payment->status, ['succeeded', 'refunded'], true)) {
                throw new RuntimeException('Only collected payments can be refunded.');
            }
            if ($payment->company?->financial_freeze) {
                throw new RuntimeException('Company is financially frozen — refunds are blocked.');
            }
            if ($destination === 'bank' && ($payment->provider === 'internal' || ! $payment->provider_payment_id
                || ! PaymentGatewayManager::adapterFor($payment->provider))) {
                throw new RuntimeException('This payment was not collected by a provider : give it back to the wallet.');
            }
            $allocation = self::allocation($payment);
            if ($amount > $allocation['refundable']) {
                throw new RuntimeException("Refund amount exceeds the refundable amount ({$allocation['refundable']}).");
            }
            if ($invoice && $amount > self::invoiceHeadroom($invoice)) {
                throw new RuntimeException('Refund amount exceeds what this invoice can still give back (credit notes included).');
            }

            $refund = PaymentRefund::create([
                'company_id' => $payment->company_id, 'payment_id' => $payment->id, 'invoice_id' => $payment->invoice_id,
                'amount' => $amount, 'currency' => strtoupper($payment->currency ?? 'EUR'), 'destination' => $destination,
                'status' => 'requested', 'origin' => $invoice && in_array($invoice->status, ['void', 'voided'], true) ? 'payment_after_void' : 'platform',
                'provider' => $destination === 'bank' ? $payment->provider : null, 'idempotency_key' => $idempotencyKey,
                'reason_internal' => mb_substr($reasonInternal, 0, 500), 'reason_public' => $reasonPublic ? mb_substr($reasonPublic, 0, 255) : null,
                'requested_by' => $actorId,
            ] + $extra);

            if ($destination === 'wallet') {
                // No provider : the restitution and the wallet credit are one atomic operation
                $this->establish($refund);
            }

            return $refund;
        });
    }

    /** Calls the provider with the operation's key. No lock is held ; an exception leaves the refund requested (uncertain). */
    public function submit(PaymentRefund $refund): PaymentRefund
    {
        if ($refund->status !== 'requested' || $refund->destination !== 'bank') {
            return $refund;
        }
        $payment = Payment::query()->findOrFail($refund->payment_id);
        $adapter = PaymentGatewayManager::adapterFor($payment->provider);

        try {
            $result = $adapter->refund($payment->provider_payment_id, (int) $refund->amount, [
                'company_id' => (string) $refund->company_id,
                'invoice_id' => (string) $refund->invoice_id,
                'idempotency_key' => 'refund-'.$refund->id,
                'leezr_refund_id' => (string) $refund->id,
            ]);
        } catch (\App\Core\Billing\Exceptions\RefundRejected $e) {
            $refund->update(['last_error' => mb_substr($e->getMessage(), 0, 500)]);

            return $this->transition($refund, 'failed', $e->code_ ?? 'rejected');
        } catch (\Throwable $e) {
            $refund->update(['last_error' => mb_substr($e->getMessage(), 0, 500)]);
            Log::channel('billing')->warning('refund submission uncertain — kept requested', ['refund_id' => $refund->id, 'error' => $e->getMessage()]);

            return $refund->fresh();
        }

        if (! empty($result['provider_refund_id']) && ! $refund->provider_refund_id) {
            $refund->update(['provider_refund_id' => $result['provider_refund_id'], 'last_error' => null]);
        }

        return $this->transition($refund, self::mapStatus($result['status'] ?? null), $result['failure_reason'] ?? null, true);
    }

    /**
     * Moves a refund to a new state. A terminal state never silently regresses. When the PROVIDER contradicts a terminal
     * local state (ADR-962.97 addendum) :
     *  - local failed / canceled, provider succeeded → the money DID leave : the restitution is established (document,
     *    ledger, allocation) — a real bank movement is never left out of the books — and the contradiction is kept ;
     *  - local succeeded, provider failed / canceled → the money came back to the platform's balance : the documents
     *    already issued are not reversed automatically ; the contradiction is kept for an operator.
     * Either way the refund carries `contradiction` until an operator closes it with a note (resolveContradiction) ; it
     * shows in the Platform reconciliation meanwhile. Nothing is ever retried automatically.
     */
    public function transition(PaymentRefund $refund, string $to, ?string $failureCode = null, bool $fromProvider = false): PaymentRefund
    {
        return DB::transaction(function () use ($refund, $to, $failureCode, $fromProvider) {
            $refund = PaymentRefund::query()->whereKey($refund->id)->lockForUpdate()->firstOrFail();
            if ($fromProvider && $to !== 'requested') {
                $refund->provider_status = $to;
            }

            if ($refund->status === $to || ($to === 'requested') || ($refund->isTerminal() && $to === 'pending')) {
                $refund->save();

                return $refund;
            }
            if ($refund->isTerminal()) {
                $kind = $to === 'succeeded' ? 'provider_succeeded_after_'.$refund->status : 'provider_'.$to.'_after_succeeded';
                $this->audit->logPlatform(AuditAction::BILLING_REFUND_CONTRADICTION, 'payment_refund', (string) $refund->id, [
                    'severity' => 'critical', 'actorType' => 'system',
                    'metadata' => ['recorded' => $refund->status, 'provider_says' => $to, 'contradiction' => $kind, 'provider_refund_id' => $refund->provider_refund_id],
                ]);
                $refund->fill(['contradiction' => $kind, 'contradiction_at' => now(), 'contradiction_resolved_at' => null,
                    'contradiction_resolved_by' => null, 'contradiction_note' => null])->save();
                if ($to === 'succeeded') {
                    $this->establish($refund);
                } elseif ($refund->status === 'succeeded') {
                    // The money came back : the restitution no longer exists financially. Its amount is refundable again ;
                    // its credit note stays (a document is never rewritten) and the gap stays OPEN in the reconciliation
                    // (refund_reversed) until a new restitution reuses that credit note (regularize) — no note closes it.
                    $refund->fill(['status' => 'reversed', 'failure_code' => $failureCode ? mb_substr($failureCode, 0, 60) : null])->save();
                    if ($refund->destination === 'bank') {
                        LedgerService::recordRefundMovement($refund, 'refund_reversed'); // the money came back : cash in
                    }
                    self::syncPaymentStatus($refund->payment_id);
                }

                return $refund->fresh();
            }

            if ($to === 'pending') {
                $refund->fill(['status' => 'pending'])->save();
            } elseif ($to === 'succeeded') {
                $this->establish($refund);
            } else { // failed | canceled : nothing was given back, the reservation is released
                $refund->fill(['status' => $to, 'failure_code' => $failureCode ? mb_substr($failureCode, 0, 60) : null, 'processed_at' => now()])->save();
            }

            return $refund->fresh();
        });
    }

    /**
     * Gives back again money the provider returned (reversed restitution) : a new BANK restitution of the same amount on
     * the same payment that REUSES the reversed one's credit note and ledger posting (no second document). Once it
     * succeeds the refund_reversed gap closes by itself. Wallet regularization is not supported (the posted document is a
     * bank one) : the gap stays open and visible.
     */
    public function regularize(PaymentRefund $reversed, string $idempotencyKey, ?int $actorId): PaymentRefund
    {
        if ($reversed->status !== 'reversed' || ! $reversed->credit_note_id) {
            throw new RuntimeException('Only a reversed restitution can be regularized.');
        }
        if (PaymentRefund::query()->where('regularizes_refund_id', $reversed->id)->whereIn('status', PaymentRefund::ACTIVE)->exists()) {
            throw new RuntimeException('A regularization of this restitution is already in progress or done.');
        }

        return $this->request(Payment::query()->findOrFail($reversed->payment_id), (int) $reversed->amount, 'bank',
            'Regularization of reversed refund #'.$reversed->id, $reversed->reason_public, $idempotencyKey, $actorId,
            ['regularizes_refund_id' => $reversed->id, 'credit_note_id' => $reversed->credit_note_id]);
    }

    /** An operator closes a contradiction after checking the provider ; the contradiction itself stays in history. */
    public function resolveContradiction(PaymentRefund $refund, string $note, ?int $actorId): PaymentRefund
    {
        return DB::transaction(function () use ($refund, $note, $actorId) {
            $refund = PaymentRefund::query()->whereKey($refund->id)->lockForUpdate()->firstOrFail();
            if (! $refund->contradiction || $refund->contradiction_resolved_at) {
                throw new RuntimeException('This refund has no open contradiction.');
            }
            if ($refund->status === 'reversed' && ! PaymentRefund::query()->where('regularizes_refund_id', $refund->id)->where('status', 'succeeded')->exists()) {
                // an administrative closure never hides a financial gap that still exists
                throw new RuntimeException('The money came back : regularize the restitution first (a note does not settle it).');
            }
            $refund->update(['contradiction_resolved_at' => now(), 'contradiction_resolved_by' => $actorId, 'contradiction_note' => mb_substr($note, 0, 500)]);
            $this->audit->logPlatform(AuditAction::BILLING_REFUND_CONTRADICTION, 'payment_refund', (string) $refund->id, [
                'severity' => 'warning',
                'metadata' => ['resolved' => true, 'contradiction' => $refund->contradiction, 'note' => mb_substr($note, 0, 500)],
            ]);

            return $refund;
        });
    }

    /**
     * The restitution is established : the credit note (document) is issued — and applied for the wallet —, posted to the
     * ledger once, and the payment's derived status updated. Runs inside the caller's transaction.
     */
    private function establish(PaymentRefund $refund): void
    {
        $company = \App\Core\Models\Company::findOrFail($refund->company_id);
        $creditNote = $refund->credit_note_id ? CreditNote::query()->find($refund->credit_note_id) : null;

        if (! $creditNote) {
            $creditNote = CreditNoteIssuer::issue(CreditNoteIssuer::createDraft(
                company: $company,
                amount: (int) $refund->amount,
                reason: $refund->reason_public ?: __('billing.refund_default_reason', [], substr($company->market?->locale ?? 'fr-FR', 0, 2)), // the document's language is the company market's (as invoices), not the request's
                invoiceId: $refund->invoice_id,
                metadata: ['type' => $refund->destination === 'wallet' ? 'refund_wallet' : 'refund', 'refund_id' => $refund->id,
                    'provider_refund_id' => $refund->provider_refund_id,
                    'provider_payment_id' => $refund->destination === 'bank' ? Payment::query()->whereKey($refund->payment_id)->value('provider_payment_id') : null],
            ));
        }
        if ($refund->destination === 'wallet' && $creditNote->status === 'issued') {
            $creditNote = CreditNoteIssuer::apply($creditNote, 'platform_admin', $refund->requested_by);
        }
        $refund->update(['status' => 'succeeded', 'credit_note_id' => $creditNote->id, 'processed_at' => now(), 'last_error' => null]);

        if ($refund->destination === 'bank') {
            try {
                $refund->regularizes_refund_id
                    ? LedgerService::recordRefundMovement($refund, 'refund_reissued') // same document, a NEW cash movement
                    : LedgerService::recordRefundIssued($creditNote); // idempotent per credit note
            } catch (\Throwable $e) {
                Log::channel('billing')->warning('refund ledger posting failed', ['refund_id' => $refund->id, 'error' => $e->getMessage()]);
            }
        }
        self::syncPaymentStatus($refund->payment_id);
    }

    /** « refunded » only when the succeeded restitutions cover the whole collection ; otherwise the payment stays succeeded. */
    public static function syncPaymentStatus(int $paymentId): void
    {
        $payment = Payment::query()->find($paymentId);
        if (! $payment || ! in_array($payment->status, ['succeeded', 'refunded'], true)) {
            return;
        }
        $refunded = (int) PaymentRefund::where('payment_id', $paymentId)->where('status', 'succeeded')->sum('amount');
        $target = $refunded >= (int) $payment->amount ? 'refunded' : 'succeeded';
        if ($payment->status !== $target) {
            $payment->update(['status' => $target]);
        }
    }

    /**
     * A refund object seen at the provider (webhook) : matched to the operation that asked for it (provider id, then the
     * Leezr id carried in its metadata), or — made directly at the provider — recorded as a fact. A real bank movement
     * is never ignored, even beyond the local allocation (then a critical anomaly).
     */
    public function syncFromProvider(string $provider, array $object, Payment $payment): PaymentRefund
    {
        $providerRefundId = (string) $object['id'];
        $status = self::mapStatus($object['status'] ?? null);

        $refund = PaymentRefund::query()->where('provider', $provider)->where('provider_refund_id', $providerRefundId)->first()
            ?? (isset($object['metadata']['leezr_refund_id'])
                ? PaymentRefund::query()->where('payment_id', $payment->id)->whereKey((int) $object['metadata']['leezr_refund_id'])->first()
                : null);

        if ($refund && ! $refund->provider_refund_id) {
            $refund->update(['provider_refund_id' => $providerRefundId]);
        }

        if (! $refund) {
            try {
                $refund = $this->recordProviderRefund($provider, $object, $payment, $providerRefundId);
            } catch (\Illuminate\Database\UniqueConstraintViolationException) {
                // the same provider refund delivered twice at once : the other delivery recorded it
                $refund = PaymentRefund::query()->where('provider', $provider)->where('provider_refund_id', $providerRefundId)->firstOrFail();
            }
        }

        return $this->transition($refund, $status, $object['failure_reason'] ?? null, true);
    }

    private function recordProviderRefund(string $provider, array $object, Payment $payment, string $providerRefundId): PaymentRefund
    {
        return DB::transaction(function () use ($provider, $object, $payment, $providerRefundId) {
            $payment = Payment::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();
            $refundable = self::allocation($payment)['refundable'];
            // A refund made before ADR-962.97 already has its credit note : link it, never issue a second one
            $legacy = CreditNote::query()->where('invoice_id', $payment->invoice_id)
                ->whereJsonContains('metadata->provider_refund_id', $providerRefundId)->first();

            $row = PaymentRefund::create([
                'company_id' => $payment->company_id, 'payment_id' => $payment->id, 'invoice_id' => $payment->invoice_id,
                'credit_note_id' => $legacy?->id, 'amount' => (int) $object['amount'], 'currency' => strtoupper($object['currency'] ?? $payment->currency ?? 'EUR'),
                'destination' => 'bank', 'status' => 'requested', 'origin' => 'provider', 'provider' => $provider,
                'provider_refund_id' => $providerRefundId, 'idempotency_key' => "{$provider}:{$providerRefundId}",
                'reason_internal' => 'Refund made at the provider',
            ]);

            if ((int) $object['amount'] > $refundable) {
                $this->audit->logPlatform(AuditAction::BILLING_REFUND_CONTRADICTION, 'payment_refund', (string) $row->id, [
                    'severity' => 'critical', 'actorType' => 'system',
                    'metadata' => ['reason' => 'provider_refund_beyond_allocation', 'amount' => (int) $object['amount'], 'refundable' => $refundable],
                ]);
            }

            return $row;
        });
    }

    /** Retries uncertain submissions with their own key while the provider still guarantees idempotency. */
    public function resumeUncertain(): int
    {
        $count = 0;
        PaymentRefund::query()->where('status', 'requested')->where('destination', 'bank')->whereNull('provider_refund_id')
            ->where('created_at', '>=', now()->subHours(self::RESUMABLE_HOURS))->where('updated_at', '<=', now()->subMinutes(5))
            ->orderBy('id')->limit(50)->get()
            ->each(function (PaymentRefund $r) use (&$count) {
                $this->submit($r);
                $count++;
            });

        return $count;
    }

    public static function mapStatus(?string $providerStatus): string
    {
        return match ($providerStatus) {
            'succeeded' => 'succeeded',
            'failed' => 'failed',
            'canceled' => 'canceled',
            'pending', 'requires_action' => 'pending',
            default => 'pending', // a provider answer we do not know is not a success
        };
    }
}
