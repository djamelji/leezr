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

        // Billing Lot 6b step 2 — with the Stripe engine, a PAID plan without a running subscription of this plan is a new
        // spend decided like on every engine (FirstPeriodSettlement, 6a-bis) : deferred or wallet → active and invoiced ;
        // otherwise `pending_payment` with its reason, then paid now by card from Billing (spend intent subscription_period).
        // Before : a SetupIntent the Company billing page could not complete (dead end). The registration keeps its own
        // checkout until its convergence (Lot 6b step 4). A trialing/active subscription of this plan keeps collecting a
        // payment method through the engine.
        $driver = $this->gatewayManager->driver();
        $plan = \App\Core\Plans\Plan::where('key', $planKey)->first();
        if ($driver instanceof Adapters\StripePaymentAdapter && $plan && FirstPeriodSettlement::isPaid($plan, $interval)
            && ! Subscription::where('company_id', $company->id)->where('plan_key', $planKey)->whereIn('status', ['trialing', 'active'])->exists()) {
            return FirstPeriodSettlement::checkout($company, $plan, $interval, 'stripe');
        }

        return $driver->createCheckout($company, $planKey, $interval);
    }
}
