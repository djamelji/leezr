<?php

namespace App\Core\Billing;

/**
 * BILL-SEAT-01 (Q13, ADR-964.1 C) — the ONE rule of what a coupon discounts : the positive lines in its scope.
 *
 *   addon_mode = include : the subscription (every non add-on line) + the add-ons listed in applicable_addon_keys ;
 *   addon_mode = exclude : every positive line except the add-ons listed ;
 *   addon_mode = null    : every positive line — the behaviour since ADR-320, KEPT (conflict C-1 : the Platform label
 *                          says « subscription only », applying it would cut the discount of coupons already attached to
 *                          existing subscriptions ; arbitration requested, IMPLEMENTATION-PLAN §3).
 *
 * Read by every place that prices a coupon (InvoiceIssuer::applyCoupon, RenewalQuote, PricingEngine,
 * FirstPeriodSettlement) : the discount is computed once, on one base, never twice.
 */
final class CouponScope
{
    /** @param iterable<\App\Core\Billing\DTOs\PriceLine|InvoiceLine|array> $lines */
    public static function eligibleSubtotal(BillingCoupon $coupon, iterable $lines): int
    {
        $keys = (array) ($coupon->applicable_addon_keys ?? []);
        $total = 0;
        foreach ($lines as $line) {
            $type = is_array($line) ? ($line['type'] ?? null) : $line->type;
            $amount = (int) (is_array($line) ? ($line['amount'] ?? 0) : $line->amount);
            $module = is_array($line) ? ($line['module_key'] ?? $line['moduleKey'] ?? null) : ($line instanceof InvoiceLine ? $line->module_key : $line->moduleKey);
            if ($amount <= 0 || ! self::inScope($coupon->addon_mode, $keys, $type, $module)) {
                continue;
            }
            $total += $amount;
        }

        return $total;
    }

    private static function inScope(?string $mode, array $keys, ?string $type, ?string $module): bool
    {
        if ($type !== 'addon' || $mode === null) {
            return true;
        }

        return match ($mode) {
            'include' => in_array($module, $keys, true),
            'exclude' => ! in_array($module, $keys, true),
            default => true,
        };
    }
}
