<?php

namespace App\Core\Billing\SpendIntents;

use App\Core\Billing\DeferredPaymentPolicy;
use App\Core\Models\Company;

/**
 * Billing Lot 6b step 3 — the deferred-payment decision of an IMMEDIATE paid plan change is ENFORCED (it was only observed
 * in 6a, `enforced:false`). Call under the company's spend lock, before PlanChangeExecutor :
 *  - deferral authorised or the wallet covers it → nothing here, the historical change runs (proration invoice) ;
 *  - absolute block (identity, suspension, freeze, overdue) → refused (422) ;
 *  - otherwise → 402 payment_required with the canonical quote : NOTHING is changed, the current offer and its rights
 *    stay until the payment is confirmed (POST /billing/plan-change/settle → spend intent plan_change).
 */
final class PlanChangeSpendGate
{
    public static function check(Company $company, string $toPlanKey, string $toInterval): void
    {
        $quote = PlanChangeSpendQuote::for($company, $toPlanKey, $toInterval);
        if ($quote === null) {
            return; // nothing to pay now (downgrade, end of period, trial kept, no proration)
        }
        $decision = DeferredPaymentPolicy::evaluate(Company::whereKey($company->id)->firstOrFail(), $quote['total']);
        if ($decision['allowed']) {
            return;
        }
        if (in_array($decision['reason'], DeferredPaymentPolicy::HARD_BLOCKS, true)) {
            throw new SpendIntentRefused($decision['reason'], 422, ['message_key' => 'billing.first_period_refused.'.$decision['reason']]);
        }

        throw new SpendIntentRefused('payment_required', 402, [
            'quote' => collect($quote)->except('hash')->all(), 'quote_hash' => $quote['hash'],
            'immediate_available' => SpendIntentService::immediateSettlementAvailable(),
            'decision' => ['reason' => $decision['reason'], 'message' => __('billing.first_period_refused.'.$decision['reason'])],
        ]);
    }
}
