<?php

namespace App\Modules\Platform\Billing\UseCases;

use App\Core\Billing\Contracts\BillingProvider;
use App\Core\Billing\Subscription;
use App\Core\Realtime\PublishesRealtimeEvents;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ApproveSubscriptionUseCase
{
    use PublishesRealtimeEvents;

    public function __construct(
        private readonly BillingProvider $billing,
    ) {}

    /**
     * Approve a pending subscription: expire any existing active subscription,
     * change plan via billing provider, activate the new subscription.
     */
    public function execute(int $subscriptionId): Subscription
    {
        $pending = Subscription::where('status', 'pending')->find($subscriptionId);
        $run = fn () => DB::transaction(function () use ($subscriptionId) {
            $subscription = Subscription::where('status', 'pending')->find($subscriptionId);

            if (! $subscription) {
                throw ValidationException::withMessages([
                    'subscription' => ['Subscription not found or not in pending status.'],
                ]);
            }

            // ADR-962.49 (F1) — an approved subscription must carry its contracted price (snapshot taken at request time
            // by the creating hook). Legacy requests without one cannot be approved blindly : explain, never invent it.
            if ($subscription->plan_price_cents === null) {
                throw ValidationException::withMessages([
                    'subscription' => [__('platformBilling.approval.missingContractedPrice')],
                ]);
            }

            $company = $subscription->company;

            // Enforce one active subscription: expire any existing active
            Subscription::where('company_id', $company->id)
                ->where('status', 'active')
                ->update(['status' => 'expired', 'current_period_end' => now(), 'is_current' => null]);

            // Clear any other is_current
            Subscription::supersedeCurrent($company->id, $subscription->id); // ADR-962.89

            $this->billing->changePlan($company, $subscription->plan_key);

            $periodEnd = $subscription->interval === 'yearly'
                ? now()->addYear()
                : now()->addMonth();

            $subscription->update([
                'status' => 'active',
                'is_current' => 1,
                'current_period_start' => now(),
                'current_period_end' => $periodEnd,
            ]);

            // Billing Lot 6a-bis — an approval is NOT a payment : the paid period is priced, decided (deferral or wallet)
            // and invoiced like any new spend ; refused → nothing approved (the whole transaction rolls back)
            try {
                \App\Core\Billing\FirstPeriodSettlement::settle($company->fresh(), $subscription->fresh());
            } catch (\App\Core\Billing\FirstPeriodRefused $refused) {
                throw ValidationException::withMessages(['subscription' => [__('billing.first_period_refused.'.$refused->decision['reason'])]]);
            }

            // ADR-125: publish after mutation
            $this->publishDomainEvent('plan.changed', $company->id, ['action' => 'subscription_approved', 'plan_key' => $subscription->plan_key]);

            return $subscription->fresh()->load('company:id,name,slug');
        });

        // one spend at a time for this company (Billing Lot 6a)
        return $pending ? \App\Core\Billing\DeferredPaymentPolicy::spendLock($pending->company, $run) : $run();
    }
}
