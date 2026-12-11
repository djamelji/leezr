<?php

namespace App\Core\Billing\SpendIntents;

use App\Core\Billing\BillingCoupon;
use App\Core\Billing\PlanChangeExecutor;
use App\Core\Billing\PlanChangeTimingResolver;
use App\Core\Billing\PlatformBillingPolicy;
use App\Core\Billing\Subscription;
use App\Core\Billing\TaxResolver;
use App\Core\Billing\WalletLedger;
use App\Core\Models\Company;
use App\Modules\Core\Billing\Services\CouponService;
use App\Modules\Core\Billing\Services\TaxContextResolver;

/**
 * Billing Lot 6b step 3 — the canonical quote of an IMMEDIATE paid plan change : the proration PlanChangeExecutor applies
 * (prorationFor) and the invoice it issues (credit of the old offer + charge of the new one + the subscription's coupon,
 * addProrationLines), taxed and totalled like InvoiceIssuer::finalize. Null when the change is not immediate or costs
 * nothing now (downgrade → wallet credit, end-of-period → the renewal bills it, trial kept → no proration).
 */
final class PlanChangeSpendQuote
{
    /** @return array<string, mixed>|null */
    /** @param bool $forceImmediate ADR-964.1 (D) : a held scheduled upgrade is paid and applied NOW, on the effective period */
    public static function for(Company $company, string $toPlanKey, string $toInterval, bool $forceImmediate = false): ?array
    {
        // the subscription PlanChangeExecutor changes (same selection)
        $sub = Subscription::where('company_id', $company->id)->whereIn('status', ['active', 'trialing'])->latest()->first();
        if (! $sub || ($sub->plan_key === $toPlanKey && ($sub->interval ?? 'monthly') === $toInterval)) {
            return null;
        }
        $policy = PlatformBillingPolicy::instance();
        if (! $forceImmediate && PlanChangeTimingResolver::resolve($sub, $toPlanKey, $toInterval, $policy)['timing'] !== 'immediate') {
            return null;
        }
        if ($sub->status === 'trialing' && $policy->trial_plan_change_behavior === 'continue_trial') {
            return null; // ADR-287 : no proration while the trial continues
        }
        $proration = PlanChangeExecutor::prorationFor($sub, $toPlanKey, $toInterval);
        if (! $proration || $proration['net'] <= 0) {
            return null;
        }

        // the lines addProrationLines writes : coupon on the positive lines, as InvoiceIssuer::applyCoupon computes it
        $lines = array_values(array_filter([
            $proration['credit'] > 0 ? ['type' => 'proration', 'amount' => -$proration['credit']] : null,
            $proration['charge'] > 0 ? ['type' => 'proration', 'amount' => $proration['charge']] : null,
        ]));
        if ($sub->coupon_id && ($coupon = BillingCoupon::find($sub->coupon_id)) && $coupon->isUsable()) {
            $discount = app(CouponService::class)->calculateDiscount($coupon, max(0, $proration['charge']));
            if ($discount > 0) {
                $lines[] = ['type' => 'discount', 'amount' => -$discount];
            }
        }
        $subtotal = array_sum(array_column($lines, 'amount'));
        if ($subtotal <= 0) {
            return null;
        }
        $rate = TaxContextResolver::resolve($company)->taxRateBps;
        $tax = TaxResolver::compute($subtotal, $rate);
        $mode = $policy->tax_mode ?? 'exclusive';
        $total = $mode === 'inclusive' ? $subtotal : $subtotal + $tax;
        $currency = WalletLedger::ensureWallet($company)->currency;

        $quote = [
            'kind' => 'plan_change', 'subscription_id' => $sub->id,
            'from_plan_key' => $sub->plan_key, 'from_interval' => $sub->interval ?? 'monthly', 'to_plan_key' => $toPlanKey, 'to_interval' => $toInterval,
            'period_start' => $sub->current_period_start?->toIso8601String(), 'period_end' => $sub->current_period_end?->toIso8601String(),
            'proration' => $proration, 'lines' => $lines, 'subtotal' => $subtotal, 'tax_rate_bps' => $rate, 'tax_amount' => $tax,
            'total' => $total, 'tax_mode' => $mode, 'currency' => $currency,
        ];
        $quote['hash'] = hash('sha256', json_encode([
            'kind' => 'plan_change', 'company' => $company->id, 'subscription' => $sub->id,
            'from' => [$quote['from_plan_key'], $quote['from_interval']], 'to' => [$toPlanKey, $toInterval],
            'period' => [$quote['period_start'], $quote['period_end']],
            'proration' => [$proration['credit'], $proration['charge'], $proration['net'], $proration['days_remaining'] ?? null],
            'lines' => array_column($lines, 'amount'), 'rate' => $rate, 'mode' => $mode, 'total' => $total, 'currency' => $currency,
        ]));

        return SpendSplit::apply($company, $quote, 'plan_change', 'subscription_id', $sub->id); // ADR-964.2
    }
}
