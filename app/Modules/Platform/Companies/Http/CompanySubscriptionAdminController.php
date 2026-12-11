<?php

namespace App\Modules\Platform\Companies\Http;

use App\Core\Audit\AuditAction;
use App\Core\Audit\AuditLogger;
use App\Core\Billing\Adapters\StripePaymentAdapter;
use App\Core\Billing\CompanyPaymentCustomer;
use App\Core\Billing\CompanyPaymentProfile;
use App\Core\Billing\Subscription;
use App\Core\Models\Company;
use App\Modules\Core\Billing\Http\CompanyPaymentSetupController;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * ADR-272: Platform admin — payment methods + subscription lifecycle.
 */
class CompanySubscriptionAdminController
{
    public function paymentMethods(int $id): JsonResponse
    {
        $company = Company::findOrFail($id);

        $profiles = CompanyPaymentProfile::where('company_id', $company->id)
            ->orderByDesc('is_default')
            ->get();

        $cards = $profiles->map(fn ($p) => $p->toCardArray());

        return response()->json(['cards' => $cards]);
    }

    public function setDefaultPaymentMethod(int $id, int $pmId): JsonResponse
    {
        $company = Company::findOrFail($id);

        $profile = CompanyPaymentProfile::where('id', $pmId)
            ->where('company_id', $company->id)
            ->first();

        if (! $profile) {
            return response()->json(['message' => 'Payment method not found.'], 404);
        }

        CompanyPaymentProfile::where('company_id', $company->id)
            ->where('id', '!=', $profile->id)
            ->update(['is_default' => false]);

        $profile->update(['is_default' => true]);

        try {
            $customer = CompanyPaymentCustomer::where('company_id', $company->id)
                ->where('provider_key', 'stripe')
                ->first();

            if ($customer && $profile->provider_payment_method_id) {
                $adapter = app(StripePaymentAdapter::class);
                $adapter->setDefaultPaymentMethod(
                    $customer->provider_customer_id,
                    $profile->provider_payment_method_id,
                );
            }
        } catch (\Throwable $e) {
            Log::warning('[billing:admin] Stripe set default PM failed', ['profile_id' => $profile->id, 'error' => $e->getMessage()]);
        }

        // Billing audit C3 — a Platform intervention on a company's payment method is audited (platform + company logs)
        app(AuditLogger::class)->logPlatform('billing.payment_method_default_changed', 'payment_profile', (string) $profile->id, [
            'metadata' => ['company_id' => $company->id],
        ]);
        app(AuditLogger::class)->logCompany($company->id, 'billing.payment_method_default_changed', 'payment_profile', (string) $profile->id, [
            'metadata' => ['by' => 'platform'],
        ]);

        return response()->json(['message' => 'Default payment method updated.']);
    }

    public function deletePaymentMethod(int $id, int $pmId): JsonResponse
    {
        $company = Company::findOrFail($id);

        // Billing audit C3 (2026-12-11) — same use case as the Company side : the last method required by the company's
        // financial situation is kept, the default is promoted atomically ; the intervention is audited on both logs.
        $result = \App\Modules\Core\Billing\UseCases\DeletePaymentMethodUseCase::execute($company, $pmId, 'platform');
        if ($result['success']) {
            app(AuditLogger::class)->logPlatform('billing.payment_method_removed', 'payment_profile', (string) $pmId, [
                'metadata' => ['company_id' => $company->id],
            ]);
        }

        return response()->json(['message' => $result['success'] ? 'Payment method removed.' : $result['message']], $result['code']);
    }

    public function cancelPreview(int $id): JsonResponse
    {
        $company = Company::findOrFail($id);

        $subscription = Subscription::where('company_id', $company->id)
            ->whereIn('status', ['active', 'trialing'])
            ->latest()
            ->first();

        if (! $subscription) {
            return response()->json(['message' => 'No active subscription.'], 422);
        }

        $activeAddons = \App\Core\Billing\CompanyAddonSubscription::where('company_id', $company->id)
            ->active()
            ->get()
            ->map(fn ($a) => $a->module_key)
            ->toArray();

        $walletBalance = \App\Core\Billing\WalletLedger::balance($company);

        // ADR-631h: same source as the real cancellation (SubscriptionCanceller) — preview can't diverge.
        $timing = \App\Core\Billing\PlatformBillingPolicy::instance()->downgrade_timing === 'immediate'
            ? 'immediate'
            : 'end_of_period';

        return response()->json([
            'timing' => $timing,
            'period_end' => $subscription->current_period_end?->format('d/m/Y'),
            'plan_key' => $subscription->plan_key,
            'active_addons' => $activeAddons,
            'wallet_balance' => $walletBalance,
        ]);
    }

    public function cancelSubscription(int $id): JsonResponse
    {
        $company = Company::findOrFail($id);

        $subscription = Subscription::where('company_id', $company->id)
            ->whereIn('status', ['active', 'trialing'])
            ->latest()
            ->first();

        if (! $subscription) {
            return response()->json(['message' => 'No active subscription.'], 422);
        }

        $subscription->update(['cancel_at_period_end' => true]);

        app(AuditLogger::class)->logPlatform(AuditAction::CANCEL_REQUESTED, 'company', (string) $company->id, [
            'diffBefore' => ['cancel_at_period_end' => false], 'diffAfter' => ['cancel_at_period_end' => true],
        ]);

        return response()->json(['message' => 'Cancellation scheduled at end of period.', 'subscription' => $subscription->fresh()]);
    }

    public function undoCancelSubscription(int $id): JsonResponse
    {
        $company = Company::findOrFail($id);

        // ADR-845 (M8) — same rule as the Company side (SubscriptionCanceller::undoScheduled)
        $subscription = \App\Core\Billing\SubscriptionCanceller::undoScheduled($company);

        if (! $subscription) {
            return response()->json(['message' => 'No pending cancellation.'], 422);
        }

        app(AuditLogger::class)->logPlatform(AuditAction::CANCEL_REQUESTED, 'company', (string) $company->id, [
            'diffBefore' => ['cancel_at_period_end' => true], 'diffAfter' => ['cancel_at_period_end' => false], 'metadata' => ['action' => 'undo_cancel'],
        ]);

        return response()->json(['message' => 'Cancellation undone.', 'subscription' => $subscription->fresh()]);
    }

    public function extendTrial(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'days' => ['required', 'integer', 'min:1', 'max:90'],
        ]);

        $company = Company::findOrFail($id);

        $subscription = Subscription::where('company_id', $company->id)
            ->where('status', 'trialing')
            ->latest()
            ->first();

        if (! $subscription) {
            return response()->json(['message' => 'No active trial subscription.'], 422);
        }

        $oldTrialEnd = $subscription->trial_ends_at;
        $newTrialEnd = ($oldTrialEnd ? $oldTrialEnd->copy() : now())->addDays($validated['days']);
        $subscription->update(['trial_ends_at' => $newTrialEnd]);

        app(AuditLogger::class)->logPlatform(
            AuditAction::PLAN_CHANGE_EXECUTED,
            'company',
            (string) $company->id,
            [
                'diffBefore' => ['trial_ends_at' => $oldTrialEnd?->toIso8601String()],
                'diffAfter' => ['trial_ends_at' => $newTrialEnd->toIso8601String()],
                'metadata' => ['action' => 'extend_trial', 'days' => $validated['days']],
            ],
        );

        return response()->json([
            'message' => "Trial extended by {$validated['days']} day(s).",
            'subscription' => $subscription->fresh(),
        ]);
    }

    public function createSetupIntent(int $id): JsonResponse
    {
        $company = Company::findOrFail($id);

        try {
            $adapter = app(StripePaymentAdapter::class);
            $result = $adapter->createSetupIntent($company, 'card');
        } catch (\Throwable $e) {
            Log::warning('[billing:admin] SetupIntent failed', ['company_id' => $id, 'error' => $e->getMessage()]);

            return response()->json(['message' => $e->getMessage()], 422);
        }

        $module = \App\Core\Billing\PlatformPaymentModule::where('provider_key', 'stripe')->first();

        return response()->json([
            'client_secret' => $result['client_secret'],
            'publishable_key' => $module?->getStripePublishableKey() ?? config('billing.stripe.key'),
        ]);
    }

    public function confirmPaymentMethod(Request $request, int $id): JsonResponse
    {
        $company = Company::findOrFail($id);
        $request->attributes->set('company', $company);

        $response = app(CompanyPaymentSetupController::class)->confirmSetupIntent($request);
        // Billing audit C3 (2026-12-11) — a method added by Platform for a company is audited (platform + company logs)
        if ($response->isSuccessful()) {
            app(AuditLogger::class)->logPlatform('billing.payment_method_added', 'company', (string) $company->id, ['metadata' => ['by' => 'platform']]);
            app(AuditLogger::class)->logCompany($company->id, 'billing.payment_method_added', 'company', (string) $company->id, ['metadata' => ['by' => 'platform']]);
        }

        return $response;
    }
}
