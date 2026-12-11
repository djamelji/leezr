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
            return self::byCatalog($subscription, $result, 'no_billing_history', $invoices);
        }

        $interval = $subscription->interval === 'yearly' ? 'yearly' : 'monthly';
        $full = $invoices->filter(fn (Invoice $i) => self::isFullPeriod($i->period_start, $i->period_end, $interval));
        if ($full->isEmpty()) {
            return self::byCatalog($subscription, $result, 'no_full_period_invoice', $invoices);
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

    /** From this date every public price change of a plan is audited with its old and new price (ADR-588). */
    public const PRICE_AUDIT_SINCE = '2026-10-21 00:00:00';

    /**
     * Billing audit lot 3 (2026-12-11) — the second evidence, for a subscription without full-period billing history :
     * the snapshot equals the price the catalogue PUBLISHED on the day of subscription. That price is rebuilt from the
     * audited history of public price changes, and only where that history is complete (subscription after ADR-588, or
     * plan never modified since the subscription), in the wallet currency of every invoice issued. A contradicting invoice history is never overridden (history_mismatch
     * does not reach here). Otherwise : not proven, with the history reason.
     */
    private static function byCatalog(Subscription $subscription, \Closure $result, string $historyReason, \Illuminate\Support\Collection $invoices): array
    {
        // Plan prices carry no currency : they are read in the company wallet's currency. An invoice of this subscription
        // in another currency means the published amount is not the one contracted : never proof.
        $company = \App\Core\Models\Company::find($subscription->company_id);
        $currency = $company ? (CompanyWallet::where('company_id', $company->id)->value('currency') ?? $company->market?->currency ?? config('billing.default_currency', 'EUR')) : null; // read only
        if (! $currency || $invoices->contains(fn (Invoice $i) => $i->currency && strtoupper($i->currency) !== strtoupper($currency))) {
            return $result(false, $historyReason);
        }
        $published = self::catalogPriceAtSubscription($subscription);
        if ($published === null) {
            return $result(false, $historyReason);
        }
        if ($published !== (int) $subscription->plan_price_cents) {
            return $result(false, 'catalog_mismatch');
        }

        return ['source' => 'catalog_at_subscription'] + $result(true, 'proven_by_catalog_at_subscription');
    }

    /** The plan's published price (cents, for the subscription's interval) on its creation day ; null when not provable. */
    public static function catalogPriceAtSubscription(Subscription $subscription): ?int
    {
        $plan = \App\Core\Plans\Plan::where('key', $subscription->plan_key)->first();
        $at = $subscription->created_at;
        if (! $plan || ! $at) {
            return null;
        }
        $field = $subscription->interval === 'yearly' ? 'price_yearly' : 'price_monthly';
        $tracked = $at->gte(\Carbon\Carbon::parse(self::PRICE_AUDIT_SINCE));
        $untouched = $plan->updated_at && $plan->updated_at->lte($at);
        if (! $tracked && ! $untouched) {
            return null; // a change may have happened before changes were audited : not provable
        }
        $change = \App\Core\Audit\PlatformAuditLog::where('action', 'plan.public_price_changed')
            ->where('target_type', 'plan')->where('target_id', (string) $plan->id)
            ->where('created_at', '>', $at)->orderBy('created_at')->orderBy('id')->first();
        if ($change) {
            $before = $change->diff_before[$field] ?? null;

            return $before === null ? null : (int) $before;
        }

        return $plan->{$field} === null ? null : (int) $plan->{$field};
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
        $to = $evidence['source'] ?? 'reconstructed'; // the provenance says WHICH evidence (never rewritten as 'subscribed')
        $meta = $subscription->metadata ?? [];
        unset($meta['pricing_review_required'], $meta['pricing_review_reason'], $meta['pricing_review_at']);
        $subscription->forceFill(['plan_price_source' => $to, 'metadata' => $meta ?: null])->save();

        app(AuditLogger::class)->logPlatform('subscription.contracted_price_reconstructed', 'subscription', (string) $subscription->id, [
            'severity' => 'info',
            'actorType' => 'system',
            'metadata' => [
                'company_id' => $subscription->company_id,
                'cents' => $evidence['cents'],
                'from_source' => $before,
                'to_source' => $to,
                'evidence' => $evidence['reason'],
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
