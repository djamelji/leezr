<?php

namespace App\Core\Billing;

use App\Core\Audit\AuditLogger;

/**
 * Billing Lot 6a — an IMMEDIATE plan change is observed, not yet enforced (until the immediate settlement of 6b) : the
 * deferred-payment decision it would get is audited (`billing.deferred_payment_observed`, enforced false) when it
 * would be refused. Never blocks the change.
 */
final class PlanChangeDeferredObservation
{
    public static function record(\App\Core\Models\Company $company, Subscription $subscription, string $toPlanKey, string $toInterval, AuditLogger $audit): void
    {
        try {
            $breakdown = \App\Core\Billing\PricingEngine::forPlanChange($company, $subscription, $toPlanKey, $toInterval, $company->market?->locale ?? 'fr-FR');
            $amount = (int) ($breakdown->immediate?->total ?? 0);
            if ($amount <= 0) {
                return;
            }
            $decision = \App\Core\Billing\DeferredPaymentPolicy::evaluate(\App\Core\Models\Company::whereKey($company->id)->firstOrFail(), $amount);
            if (! $decision['allowed']) {
                $audit->logCompany($company->id, 'billing.deferred_payment_observed', 'subscription', (string) $subscription->id, [
                    'severity' => 'warning',
                    'metadata' => ['operation' => 'plan_change', 'to_plan' => $toPlanKey, 'amount_ttc' => $amount,
                        'reason' => $decision['reason'], 'enforced' => false, 'projected_cents' => $decision['projected_cents']],
                ]);
            }
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::channel('billing')->warning('[deferred-payment] plan change observation failed', ['company_id' => $company->id, 'error' => $e->getMessage()]);
        }
    }
}
