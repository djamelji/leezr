<?php

namespace App\Core\Billing;

use App\Core\Audit\AuditLogger;
use Carbon\CarbonInterface;

/**
 * ADR-962.49 (F1) — is the contracted price of a subscription PROVEN by its own billing history ?
 *
 * ADR-593 stands : the catalog is never proof. The proof is what was actually billed to THIS subscription : its
 * finalized (not void) invoices covering a FULL period of the subscription's interval (prorated periods excluded),
 * each carrying exactly one `plan` line, all of the SAME amount, equal to the snapshot. Anything else (no snapshot,
 * no history, only prorated periods, several plan lines, differing amounts, an amount other than the snapshot) is not
 * proven and keeps the subscription in tariff review with that exact reason. Pure read ; promote() writes and audits.
 */
final class ContractedPriceEvidence
{
    /** @return array{proven: bool, reason: string, cents: ?int, invoice_ids: list<int>} */
    public static function evaluate(Subscription $subscription): array
    {
        $snapshot = $subscription->plan_price_cents;
        $result = fn (bool $proven, string $reason, array $ids = []) => ['proven' => $proven, 'reason' => $reason, 'cents' => $snapshot === null ? null : (int) $snapshot, 'invoice_ids' => $ids];

        if ($snapshot === null) {
            return $result(false, 'missing_snapshot');
        }

        $invoices = Invoice::withoutGlobalScopes()
            ->where('subscription_id', $subscription->id)
            ->whereNotNull('finalized_at')
            ->where('status', '!=', 'void')
            ->with('lines')
            ->orderBy('finalized_at')->orderBy('id')
            ->get();

        if ($invoices->isEmpty()) {
            return $result(false, 'no_billing_history');
        }

        $interval = $subscription->interval === 'yearly' ? 'yearly' : 'monthly';
        $full = $invoices->filter(fn (Invoice $i) => self::isFullPeriod($i->period_start, $i->period_end, $interval));
        if ($full->isEmpty()) {
            return $result(false, 'no_full_period_invoice');
        }

        $amounts = [];
        foreach ($full as $invoice) {
            $planLines = $invoice->lines->where('type', 'plan');
            if ($planLines->count() !== 1) {
                return $result(false, 'history_mismatch', [$invoice->id]);
            }
            $amounts[$invoice->id] = (int) $planLines->first()->unit_amount;
        }

        if (count(array_unique($amounts)) !== 1 || reset($amounts) !== (int) $snapshot) {
            return $result(false, 'history_mismatch', array_keys($amounts));
        }

        return $result(true, 'proven_by_history', array_keys($amounts));
    }

    /**
     * Promote a proven but not yet reliable snapshot to `reconstructed`, lift the review hold, audit the evidence.
     * Returns true when promoted. Never changes the amount.
     */
    public static function promote(Subscription $subscription, string $trigger): bool
    {
        if ($subscription->hasReliableContractedPrice()) {
            return false;
        }
        $evidence = self::evaluate($subscription);
        if (! $evidence['proven']) {
            return false;
        }

        $before = $subscription->plan_price_source;
        $meta = $subscription->metadata ?? [];
        unset($meta['pricing_review_required'], $meta['pricing_review_reason'], $meta['pricing_review_at']);
        $subscription->forceFill(['plan_price_source' => 'reconstructed', 'metadata' => $meta ?: null])->save();

        app(AuditLogger::class)->logPlatform('subscription.contracted_price_reconstructed', 'subscription', (string) $subscription->id, [
            'severity' => 'info',
            'actorType' => 'system',
            'metadata' => [
                'company_id' => $subscription->company_id,
                'cents' => $evidence['cents'],
                'from_source' => $before,
                'to_source' => 'reconstructed',
                'evidence_invoice_ids' => $evidence['invoice_ids'],
                'trigger' => $trigger,
            ],
        ]);

        return true;
    }

    /** A full billing period of the interval (calendar month or year, ± 1 day of tolerance for time-of-day shifts). */
    private static function isFullPeriod(?CarbonInterface $start, ?CarbonInterface $end, string $interval): bool
    {
        if (! $start || ! $end || $end->lte($start)) {
            return false;
        }
        $expected = $interval === 'yearly' ? $start->copy()->addYearNoOverflow() : $start->copy()->addMonthNoOverflow();

        return abs($expected->startOfDay()->diffInDays($end->copy()->startOfDay())) <= 1;
    }
}
