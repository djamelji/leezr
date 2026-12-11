<?php

namespace App\Core\Billing;

use App\Core\Models\Company;

/**
 * Billing audit C3 (2026-12-11) — does the company's real financial situation require a payment method on file ?
 * Yes while an invoice is still to be settled, or while a PAID current subscription renews automatically. A free plan, or
 * a company with nothing current and nothing owed, may remove its last method (before : always refused on the Company
 * side, never checked on the Platform side).
 */
final class PaymentMethodObligation
{
    public static function requiresOne(Company $company): bool
    {
        if (Invoice::where('company_id', $company->id)->whereIn('status', ['open', 'overdue'])->where('amount_due', '>', 0)->exists()) {
            return true;
        }

        $subscription = Subscription::where('company_id', $company->id)->where('is_current', 1)->first();
        if (! $subscription || ! in_array($subscription->status, ['active', 'trialing', 'past_due', 'suspended'], true)) {
            return false;
        }

        return (int) ($subscription->contractedPlanPriceCents() ?? 0) > 0;
    }
}
