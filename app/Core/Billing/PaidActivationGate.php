<?php

namespace App\Core\Billing;

use App\Core\Models\Company;

/**
 * ADR-952 — may this company buy a PAID option now ? Since Billing Lot 6a the decision is DeferredPaymentPolicy's
 * (general mode, override, absolute blocks, outstanding limit) ; this adapter keeps the refusal contract the
 * activation endpoint and the quote already speak :
 *  - `billing_identity_required` (+ missing fields), `company_suspended`, `financial_freeze` — no spend at all ;
 *  - `deferred_payment_not_allowed` (+ the policy `reason`) — not deferred and the prepaid wallet does not cover it.
 * Free activations never come here. Ongoing subscriptions and options are never re-checked (no retroactive block).
 */
class PaidActivationGate
{
    /** @return array{code: string, missing?: list<string>, reason?: string}|null — null : allowed */
    public static function refusal(Company $company, int $amountTtcCents): ?array
    {
        $decision = DeferredPaymentPolicy::evaluate($company, $amountTtcCents);
        if ($decision['allowed']) {
            return null;
        }
        if ($decision['reason'] === 'billing_identity_required') {
            return ['code' => 'billing_identity_required', 'missing' => BillingIdentity::missingFor($company)];
        }
        if (in_array($decision['reason'], DeferredPaymentPolicy::HARD_BLOCKS, true)) {
            return ['code' => $decision['reason']];
        }

        return ['code' => 'deferred_payment_not_allowed', 'reason' => $decision['reason']];
    }
}
