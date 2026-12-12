<?php

namespace App\Core\Billing\Disputes;

use App\Core\Audit\AuditAction;
use App\Core\Audit\AuditLogger;
use App\Core\Billing\LedgerEntry;
use App\Core\Billing\LedgerService;
use Illuminate\Support\Facades\DB;

/**
 * ADR-971 §3 — the write-off of a LOST dispute's claim is a HUMAN decision (Platform, billing management right, reason
 * required), never deduced from the « lost » status : Dr BAD_DEBT / Cr DISPUTE_RECOVERABLE for the claim still open.
 * Idempotent ; refused while the dispute is not lost or has no claim left.
 */
final class DisputeClaimWriteOff
{
    public function __construct(private readonly AuditLogger $audit) {}

    /** @return array{written_off_cents: int, replayed: bool} */
    public function execute(BillingDispute $dispute, int $platformUserId, string $reason): array
    {
        return DB::transaction(function () use ($dispute, $platformUserId, $reason) {
            // ADR-971.13 — lock order : the INVOICE first (shared with the invoice write-off), then the dispute. The cap is
            // read and the loss written under these locks, in one transaction : two simultaneous decisions on the same
            // invoice are serialised and the second one sees the first.
            if ($dispute->invoice_id) {
                \App\Core\Billing\Invoice::withoutCompanyScope()->whereKey($dispute->invoice_id)->lockForUpdate()->first();
            }
            $d = BillingDispute::withoutCompanyScope()->whereKey($dispute->id)->lockForUpdate()->firstOrFail();
            if ($d->claim_written_off_at !== null) {
                return ['written_off_cents' => 0, 'replayed' => true];
            }
            if ($d->outcome !== 'lost') {
                throw new \DomainException(__('platformBilling.dispute_not_lost'));
            }
            // per settlement currency : the claim lives in the currency the funds were withdrawn in
            $claims = LedgerEntry::where('reference_type', 'dispute')->where('reference_id', $d->id)->where('account_code', 'DISPUTE_RECOVERABLE')
                ->selectRaw('currency, COALESCE(SUM(debit), 0) - COALESCE(SUM(credit), 0) as net')->groupBy('currency')->pluck('net', 'currency')
                ->map(fn ($n) => (int) round((float) $n))->filter(fn ($n) => $n > 0);
            if ($claims->isEmpty()) {
                throw new \DomainException(__('platformBilling.dispute_no_claim'));
            }
            foreach ($claims as $cur => $cents) {
                self::assertNoDoubleLoss($d, (string) $cur, $cents);
            }
            foreach ($claims as $cur => $cents) {
                LedgerService::recordDisputeClaimWriteOff($d, (string) $cur, $cents, $platformUserId, $reason);
            }
            $claim = (int) $claims->sum();
            $d->forceFill(['claim_written_off_at' => now(), 'claim_written_off_by' => $platformUserId, 'claim_write_off_reason' => $reason])->save();
            $this->audit->logPlatform(AuditAction::DISPUTE_CLAIM_WRITTEN_OFF, 'billing_dispute', (string) $d->id, [
                'severity' => 'warning',
                'metadata' => ['company_id' => $d->company_id, 'provider_dispute_id' => $d->provider_dispute_id, 'amount' => $claim, 'currency' => $d->currency, 'reason' => $reason],
            ]);

            return ['written_off_cents' => $claim, 'replayed' => false];
        });
    }

    /**
     * ADR-971.11 — one economic loss is never booked twice. In the invoice's currency, the losses already recognised on
     * the invoice (its own write-off of the unpaid remainder, other dispute write-offs) plus the credit notes granted on
     * it plus this claim may not exceed the amount invoiced. Another settlement currency cannot be compared without an
     * exchange rate, which is never invented : the write-off is then refused for a human review.
     */
    private static function assertNoDoubleLoss(BillingDispute $d, string $currency, int $claim): void
    {
        $invoice = $d->invoice_id ? \App\Core\Billing\Invoice::withoutCompanyScope()->find($d->invoice_id) : null;
        if ($invoice === null) {
            return;
        }
        if (strtoupper((string) $invoice->currency) !== strtoupper($currency)) {
            throw new \DomainException(__('platformBilling.dispute_currency_review'));
        }
        $invoiceLoss = (int) round((float) LedgerEntry::where('reference_type', 'invoice')->where('reference_id', $invoice->id)
            ->where('entry_type', 'writeoff')->where('account_code', 'BAD_DEBT')->sum('debit'));
        $otherDisputes = BillingDispute::withoutCompanyScope()->where('invoice_id', $invoice->id)->whereKeyNot($d->id)->pluck('id');
        $disputeLoss = $otherDisputes->isEmpty() ? 0 : (int) round((float) LedgerEntry::where('reference_type', 'dispute')->whereIn('reference_id', $otherDisputes)
            ->where('currency', strtoupper($currency))->where('account_code', 'BAD_DEBT')->selectRaw('COALESCE(SUM(debit), 0) - COALESCE(SUM(credit), 0) as net')->value('net'));
        $credits = (int) \App\Core\Billing\CreditNote::withoutCompanyScope()->where('invoice_id', $invoice->id)->whereIn('status', ['issued', 'applied'])->sum('amount');
        if ($invoiceLoss + $disputeLoss + $credits + $claim > (int) $invoice->amount) {
            throw new \DomainException(__('platformBilling.dispute_double_loss'));
        }
    }
}
