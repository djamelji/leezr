<?php

namespace App\Core\Billing;

use App\Core\Audit\AuditAction;
use App\Core\Audit\AuditLogger;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * ADR-136 D2c: Advanced platform admin invoice mutations.
 *
 * Five operations: refund, retry-payment, dunning-transition,
 * manual credit-note, write-off.
 * All require finalized invoices, idempotency keys, and audit logging.
 */
class AdminAdvancedMutationService
{
    public function __construct(
        private readonly AuditLogger $audit,
    ) {}

    /**
     * ADR-962.97 — refund collected money of an invoice, through the single refund life cycle (PaymentRefundService) :
     * the payment refunded is the one named (or the only refundable one of the invoice — never an arbitrary first), the
     * amount is checked under a lock against that payment and the whole invoice, the provider is called after the
     * operation is persisted, and the credit note is issued only once the restitution is established.
     *
     * @return array{replayed: bool, refund: PaymentRefund, credit_note: ?CreditNote}
     */
    public function refund(Invoice $invoice, int $amount, string $reason, string $idempotencyKey, ?int $paymentId = null,
        string $destination = 'bank', ?string $publicReason = null): array
    {
        $this->assertFinalized($invoice);

        if ($replay = PaymentRefund::query()->where('idempotency_key', $idempotencyKey)->first()) {
            return ['replayed' => true, 'refund' => $replay, 'credit_note' => $replay->creditNote];
        }
        if (! in_array($invoice->status, ['paid', 'void', 'voided'], true)) {
            throw new RuntimeException('Only paid invoices — or payments received after a void — can be refunded.');
        }

        $candidates = Payment::query()->where('invoice_id', $invoice->id)->whereIn('status', ['succeeded', 'refunded'])->get()
            ->filter(fn (Payment $p) => PaymentRefundService::allocation($p)['refundable'] > 0
                && ($destination === 'wallet' || ($p->provider !== 'internal' && $p->provider_payment_id)));
        $payment = $paymentId ? $candidates->firstWhere('id', $paymentId) : ($candidates->count() === 1 ? $candidates->first() : null);

        if (! $payment) {
            throw new RuntimeException($candidates->isEmpty()
                ? ($destination === 'bank' ? 'No payment of this invoice can be refunded to the bank : give it back to the wallet.' : 'Nothing left to refund on this invoice.')
                : 'Several payments can be refunded : choose the payment.');
        }

        $refund = app(PaymentRefundService::class)->request($payment, $amount, $destination, $reason, $publicReason, $idempotencyKey, auth('platform')->id());

        return ['replayed' => false, 'refund' => $refund, 'credit_note' => $refund->creditNote];
    }

    /**
     * Force a dunning retry on an overdue invoice.
     *
     * Delegates to DunningEngine::retrySingleInvoice() which handles
     * wallet payment, retry scheduling, and exhaustion logic.
     *
     * @return array{result: string, invoice: Invoice}
     */
    public function retryPayment(Invoice $invoice, string $idempotencyKey): array
    {
        $this->assertFinalized($invoice);

        if ($invoice->status !== 'overdue') {
            throw new RuntimeException('Only overdue invoices can be retried.');
        }

        $result = DunningEngine::retrySingleInvoice($invoice);

        $invoice->refresh();

        $this->audit->logPlatform(
            AuditAction::DUNNING_FORCE_RETRY,
            'invoice',
            (string) $invoice->id,
            [
                'severity' => 'warning',
                'metadata' => [
                    'idempotency_key' => $idempotencyKey,
                    'invoice_number' => $invoice->number,
                    'result' => $result,
                ],
            ],
        );

        return ['result' => $result, 'invoice' => $invoice];
    }

    /**
     * Force a dunning state transition.
     *
     * Allowed transitions:
     *   - open → overdue (schedules retry, transitions subscription to past_due)
     *   - overdue → uncollectible (applies failure action)
     *
     * @return array{replayed: bool, invoice: Invoice}
     */
    public function forceDunningTransition(Invoice $invoice, string $targetStatus, string $idempotencyKey): array
    {
        $this->assertFinalized($invoice);

        // Idempotency: already in target status
        if ($invoice->status === $targetStatus) {
            return ['replayed' => true, 'invoice' => $invoice];
        }

        $allowed = [
            'open' => 'overdue',
            'overdue' => 'uncollectible',
        ];

        if (!isset($allowed[$invoice->status]) || $allowed[$invoice->status] !== $targetStatus) {
            throw new RuntimeException(
                "Invalid dunning transition: {$invoice->status} → {$targetStatus}."
            );
        }

        return DB::transaction(function () use ($invoice, $targetStatus, $idempotencyKey) {
            $before = ['status' => $invoice->status];

            if ($targetStatus === 'overdue') {
                $policy = PlatformBillingPolicy::instance();
                $retryIntervals = $policy->retry_intervals_days ?? [1, 3, 7];
                $nextRetryDays = $retryIntervals[0] ?? 1;

                $invoice->update([
                    'status' => 'overdue',
                    'next_retry_at' => now()->addDays($nextRetryDays),
                ]);

                // Transition subscription to past_due
                if ($invoice->subscription_id) {
                    Subscription::where('id', $invoice->subscription_id)
                        ->whereIn('status', ['active', 'trialing'])
                        ->first()?->update(['status' => 'past_due']); // ADR-969.2 — through the model (journal, invariant guard)
                }
            } else {
                // overdue → uncollectible
                $invoice->update([
                    'status' => 'uncollectible',
                    'next_retry_at' => null,
                ]);

                // Ledger: record write-off (ADR-142 D3f)
                try {
                    LedgerService::recordWriteOff($invoice);
                } catch (\Throwable $e) {
                    Log::warning('[ledger] forced dunning writeoff recording failed', [
                        'invoice_id' => $invoice->id,
                        'error' => $e->getMessage(),
                    ]);
                }

                $policy = PlatformBillingPolicy::instance();
                DunningEngine::applyFailureAction($invoice->company, $policy);
            }

            $invoice->refresh();

            $this->audit->logPlatform(
                AuditAction::INVOICE_DUNNING_FORCED,
                'invoice',
                (string) $invoice->id,
                [
                    'severity' => 'critical',
                    'diffBefore' => $before,
                    'diffAfter' => ['status' => $targetStatus],
                    'metadata' => [
                        'idempotency_key' => $idempotencyKey,
                        'invoice_number' => $invoice->number,
                        'target_status' => $targetStatus,
                    ],
                ],
            );

            return ['replayed' => false, 'invoice' => $invoice];
        });
    }

    /**
     * Issue a manual credit note for an invoice.
     *
     * Optionally applies the credit to the company wallet.
     *
     * @return array{replayed: bool, credit_note: CreditNote}
     */
    public function issueCreditNote(Invoice $invoice, int $amount, string $reason, bool $applyToWallet, string $idempotencyKey): array
    {
        $this->assertFinalized($invoice);
        $this->assertNotVoided($invoice);

        // Idempotency: check for existing CN with this key
        $existing = CreditNote::where('invoice_id', $invoice->id)
            ->whereJsonContains('metadata->idempotency_key', $idempotencyKey)
            ->first();

        if ($existing) {
            return ['replayed' => true, 'credit_note' => $existing];
        }

        if ($amount <= 0) {
            throw new RuntimeException('Credit note amount must be positive.');
        }

        return DB::transaction(function () use ($invoice, $amount, $reason, $applyToWallet, $idempotencyKey) {
            // ADR-962.97 — a credit note gives value back too : with the refunds it never exceeds what the invoice can give
            Invoice::query()->whereKey($invoice->id)->lockForUpdate()->first();
            if ($amount > PaymentRefundService::invoiceHeadroom($invoice)) {
                throw new RuntimeException('Credit note amount exceeds what this invoice can still give back (refunds included).');
            }

            $creditNote = CreditNoteIssuer::createDraft(
                company: $invoice->company,
                amount: $amount,
                reason: $reason,
                invoiceId: $invoice->id,
                metadata: ['idempotency_key' => $idempotencyKey, 'type' => 'manual'],
            );

            $creditNote = CreditNoteIssuer::issue($creditNote);

            if ($applyToWallet) {
                $creditNote = CreditNoteIssuer::apply($creditNote, 'platform_admin');
            }

            $this->audit->logPlatform(
                AuditAction::CREDIT_NOTE_MANUAL,
                'invoice',
                (string) $invoice->id,
                [
                    'severity' => 'warning',
                    'metadata' => [
                        'idempotency_key' => $idempotencyKey,
                        'invoice_number' => $invoice->number,
                        'credit_note_id' => $creditNote->id,
                        'credit_note_number' => $creditNote->number,
                        'amount' => $amount,
                        'reason' => $reason,
                        'applied_to_wallet' => $applyToWallet,
                    ],
                ],
            );

            return ['replayed' => false, 'credit_note' => $creditNote];
        });
    }

    /**
     * Write off an overdue invoice as uncollectible.
     *
     * Pure accounting operation — does NOT apply failure action.
     * This is the key difference from forceDunningTransition(overdue→uncollectible).
     *
     * @return array{replayed: bool, invoice: Invoice}
     */
    public function writeOff(Invoice $invoice, string $idempotencyKey): array
    {
        $this->assertFinalized($invoice);

        // Idempotency: already uncollectible
        if ($invoice->status === 'uncollectible') {
            return ['replayed' => true, 'invoice' => $invoice];
        }

        if ($invoice->status !== 'overdue') {
            throw new RuntimeException('Only overdue invoices can be written off.');
        }

        // ADR-143 D3g: Writeoff threshold guard
        $threshold = (int) config('billing.writeoff_threshold', 0);
        if ($threshold > 0 && $invoice->amount_due > $threshold) {
            throw new RuntimeException(
                "Write-off amount ({$invoice->amount_due}) exceeds threshold ({$threshold})."
            );
        }

        // ADR-143 D3g: Financial freeze guard
        $company = $invoice->company;
        if ($company && $company->financial_freeze) {
            throw new RuntimeException('Company is financially frozen — write-offs are blocked.');
        }

        return DB::transaction(function () use ($invoice, $idempotencyKey) {
            // ADR-971.13 — the invoice row is locked (same order as a dispute write-off) and re-read under the lock : a
            // concurrent write-off cannot slip between the checks and the ledger entry ; a loss already recognised on a
            // dispute of this invoice is counted, so one economic loss is never booked twice.
            $invoice = Invoice::withoutCompanyScope()->whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            if ($invoice->status === 'uncollectible') {
                return ['replayed' => true, 'invoice' => $invoice];
            }
            if ($invoice->status !== 'overdue') {
                throw new RuntimeException('Only overdue invoices can be written off.');
            }
            $disputeIds = \App\Core\Billing\Disputes\BillingDispute::withoutCompanyScope()->where('invoice_id', $invoice->id)->pluck('id');
            $disputeLoss = $disputeIds->isEmpty() ? 0 : (int) round((float) \App\Core\Billing\LedgerEntry::where('reference_type', 'dispute')
                ->whereIn('reference_id', $disputeIds)->where('currency', strtoupper((string) $invoice->currency))->where('account_code', 'BAD_DEBT')
                ->selectRaw('COALESCE(SUM(debit), 0) - COALESCE(SUM(credit), 0) as net')->value('net'));
            if ($disputeLoss > 0 && (int) $invoice->amount_due + $disputeLoss > (int) $invoice->amount) {
                throw new RuntimeException(__('platformBilling.dispute_double_loss'));
            }
            $before = ['status' => $invoice->status];

            $invoice->update([
                'status' => 'uncollectible',
                'next_retry_at' => null,
            ]);

            $invoice->refresh();

            // Ledger: record write-off (ADR-142 D3f)
            try {
                LedgerService::recordWriteOff($invoice);
            } catch (\Throwable $e) {
                Log::warning('[ledger] writeoff recording failed', [
                    'invoice_id' => $invoice->id,
                    'error' => $e->getMessage(),
                ]);
            }

            $this->audit->logPlatform(
                AuditAction::INVOICE_WRITTEN_OFF,
                'invoice',
                (string) $invoice->id,
                [
                    'severity' => 'critical',
                    'diffBefore' => $before,
                    'diffAfter' => ['status' => 'uncollectible'],
                    'metadata' => [
                        'idempotency_key' => $idempotencyKey,
                        'invoice_number' => $invoice->number,
                    ],
                ],
            );

            return ['replayed' => false, 'invoice' => $invoice];
        });
    }

    // ── Guards ──────────────────────────────────────────────

    private function assertFinalized(Invoice $invoice): void
    {
        if (! $invoice->isFinalized()) {
            throw new RuntimeException('Invoice must be finalized.');
        }
    }

    private function assertNotVoided(Invoice $invoice): void
    {
        if ($invoice->voided_at !== null) {
            throw new RuntimeException('Invoice is already voided.');
        }
    }

}
