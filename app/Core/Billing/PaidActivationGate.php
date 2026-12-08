<?php

namespace App\Core\Billing;

use App\Core\Models\Company;

/**
 * ADR-952 — may this company buy a PAID option now ? (owner decisions of 2026-12-08)
 *  1. its billing identity is complete (ADR-951 — the invoice must carry it) ;
 *  2. AND it can actually pay : deferred payment authorised by Platform, OR a prepaid wallet covering the amount
 *     (only when Platform applies the wallet automatically at invoicing). A card is NOT a way to pay yet : the
 *     invoice is charged after activation and a refused charge would leave an unpaid option active — it counts once
 *     a confirmed-before-activation charge exists (Stripe live, ADR-737). Paid activations of one company are
 *     serialised by the caller, so two purchases can never spend the same wallet balance.
 * Free activations never come here. Ongoing subscriptions and options are never re-checked (no retroactive block).
 */
class PaidActivationGate
{
    /** @return array{code: string, missing?: list<string>}|null — null : allowed */
    public static function refusal(Company $company, int $amountTtcCents): ?array
    {
        if (($missing = BillingIdentity::missingFor($company)) !== []) {
            return ['code' => 'billing_identity_required', 'missing' => $missing];
        }
        $walletPays = PlatformBillingPolicy::instance()->auto_apply_wallet_credit && WalletLedger::balance($company) >= $amountTtcCents;
        if ($company->deferred_payment_allowed || $walletPays) {
            return null;
        }

        return ['code' => 'deferred_payment_not_allowed'];
    }
}
