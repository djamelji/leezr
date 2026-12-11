<?php

namespace App\Core\Billing\SpendIntents;

use App\Core\Billing\FirstPeriodSettlement;
use App\Core\Billing\PlatformBillingPolicy;
use App\Core\Billing\Subscription;
use App\Core\Models\Company;
use Carbon\CarbonImmutable;

/**
 * Billing Lot 6b step 2 — the canonical quote of the FIRST PERIOD of the company's current `pending_payment`
 * subscription, settled immediately : FirstPeriodSettlement::breakdown (the computation the internal engine and the
 * renewal use — contracted price, active add-ons not already invoiced, coupon, tax) for the period [now, now + interval].
 * The period is FROZEN at acceptance (payload) ; the hash carries its DATES, not the time, so consulting then accepting
 * the same day does not answer quote_changed.
 */
final class SubscriptionSpendQuote
{
    /** @return array<string, mixed>|null null : no pending paid subscription to settle */
    public static function for(Company $company, ?CarbonImmutable $at = null): ?array
    {
        $subscription = Subscription::where('company_id', $company->id)->where('is_current', 1)->where('status', 'pending_payment')->first();
        if (! $subscription) {
            return null;
        }

        $start = $at ?? CarbonImmutable::now();
        $end = $subscription->interval === 'yearly' ? $start->addYear() : $start->addMonth();
        $priced = clone $subscription; // never saved : the period is the one proposed
        $priced->current_period_start = $start;
        $priced->current_period_end = $end;

        $breakdown = FirstPeriodSettlement::breakdown($company, $priced);
        if ($breakdown->total <= 0) {
            return null;
        }

        $lines = array_map(fn (array $l) => [
            'type' => $l['type'], 'description' => $l['description'], 'unit_amount' => $l['unitAmount'], 'quantity' => $l['quantity'],
            'amount' => $l['amount'], 'module_key' => $l['moduleKey'] ?? null, 'metadata' => $l['metadata'] ?? null,
        ], $breakdown->toInvoiceLines());

        $quote = [
            'kind' => 'subscription_period', 'subscription_id' => $subscription->id, 'plan_key' => $subscription->plan_key,
            'interval' => $subscription->interval, 'period_start' => $start->toIso8601String(), 'period_end' => $end->toIso8601String(),
            'lines' => $lines, 'subtotal' => $breakdown->subtotal, 'tax_rate_bps' => $breakdown->taxRateBps, 'tax_amount' => $breakdown->taxAmount,
            'total' => $breakdown->total, 'tax_mode' => PlatformBillingPolicy::instance()->tax_mode ?? 'exclusive', 'currency' => $breakdown->currency,
        ];
        $quote['hash'] = hash('sha256', json_encode([
            'kind' => 'subscription_period', 'company' => $company->id, 'subscription' => $subscription->id,
            'plan' => $subscription->plan_key, 'interval' => $subscription->interval,
            'period' => [$start->toDateString(), $end->toDateString()],
            'lines' => array_map(fn ($l) => [$l['type'], $l['module_key'], $l['amount']], $lines),
            'rate' => $breakdown->taxRateBps, 'mode' => $quote['tax_mode'], 'total' => $breakdown->total, 'currency' => $breakdown->currency,
        ]));

        return SpendSplit::apply($company, $quote, 'subscription_period', 'subscription_id', $subscription->id); // ADR-964.2
    }
}
