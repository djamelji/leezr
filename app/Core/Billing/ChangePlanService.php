<?php

namespace App\Core\Billing;

use App\Core\Models\Company;

/**
 * Orchestrates the checkout flow for plan changes.
 * Keeps controllers thin — all checkout logic lives here.
 */
class ChangePlanService
{
    public function __construct(
        private readonly PaymentGatewayManager $gatewayManager,
    ) {}

    public function requestUpgrade(Company $company, string $planKey, string $interval = 'monthly'): CheckoutResult
    {
        // ADR-962.89 : the checkout is the INITIAL subscription. A company that already holds a running one changes plan
        // through the plan-change flow (proration, scheduling, intents) — before, a direct API call created a second
        // subscription and could restart a trial. The approval workflow (admin_approval_required) keeps its own path.
        $current = Subscription::where('company_id', $company->id)->where('is_current', 1)
            ->whereIn('status', ['trialing', 'active', 'past_due'])->first();
        if ($current && ! ($current->plan_key === $planKey && $current->interval === $interval)
            && ! PlatformBillingPolicy::instance()->admin_approval_required) {
            throw \Illuminate\Validation\ValidationException::withMessages(['plan_key' => [__('billing.checkout_use_plan_change')]]);
        }

        return $this->gatewayManager->driver()->createCheckout($company, $planKey, $interval);
    }
}
