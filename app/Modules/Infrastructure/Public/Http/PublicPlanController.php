<?php

namespace App\Modules\Infrastructure\Public\Http;

use App\Core\Billing\PaymentPolicy;
use App\Core\Billing\PlatformBillingPolicy;
use App\Core\Billing\PricingEngine;
use App\Core\Jobdomains\Jobdomain;
use App\Core\Modules\ModuleRegistry;
use App\Core\Modules\SignupOffer;
use App\Core\Plans\PlanRegistry;
use App\Modules\Core\Billing\Services\CouponService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/**
 * ADR-100: Public (no auth) endpoints for plan catalog and pricing preview.
 */
class PublicPlanController extends Controller
{
    /**
     * GET /api/public/plans
     * Returns all plan definitions + active jobdomains.
     */
    public function index(): JsonResponse
    {
        $jobdomains = Jobdomain::offeredForSignup() // Logistics Only : catalogue commercial
            ->orderBy('label')
            ->get(['key', 'label', 'description']);

        $policy = PlatformBillingPolicy::instance();

        return response()->json([
            'plans' => PlanRegistry::publicCatalog(),
            'jobdomains' => $jobdomains,
            'billing_policy' => [
                'trial_charge_timing' => $policy->trial_charge_timing,
                'trial_requires_payment_method' => (bool) $policy->trial_requires_payment_method, // MF-3A (R-050) : what the site may promise
            ],
        ]);
    }

    /**
     * GET /api/public/plans/preview?jobdomain={key}&plan={key}
     * Returns modules available for a (jobdomain, plan) combination.
     * Mirrors EntitlementResolver gates without needing a Company instance.
     */
    public function preview(Request $request): JsonResponse
    {
        $request->validate([
            'jobdomain' => ['required', 'string'],
            'plan' => ['required', 'string'],
        ]);

        $planKey = $request->query('plan');
        $jobdomainKey = $request->query('jobdomain');

        $planDef = PlanRegistry::definitions()[$planKey] ?? null;

        if (!$planDef) {
            return response()->json(['message' => 'Unknown plan.'], 422);
        }

        $jobdomain = Jobdomain::where('key', $jobdomainKey)
            ->where('is_active', true)
            ->first();

        if (!$jobdomain) {
            return response()->json(['message' => 'Unknown jobdomain.'], 422);
        }

        $defaultModules = $jobdomain->default_modules ?? [];
        $modules = [];

        foreach (ModuleRegistry::forScope('company') as $key => $manifest) {
            // Retour propriétaire — a public preview presents what a prospect buys, never the Leezr base (core modules
            // are still started with every company : provisioning does not read this list)
            if (! \App\Core\Modules\ModuleCommercialPolicy::presentable($key, $jobdomainKey)) {
                continue;
            }

            // Gate 2: Plan check
            if ($manifest->minPlan !== null) {
                if (!PlanRegistry::meetsRequirement($planKey, $manifest->minPlan)) {
                    continue;
                }
            }

            // Gate 3: Jobdomain compatibility
            if ($manifest->compatibleJobdomains !== null) {
                if (!in_array($jobdomainKey, $manifest->compatibleJobdomains, true)) {
                    continue;
                }
            }

            // Gate 4: Available via jobdomain default_modules — included only when the company is really started
            // with it on this plan, the SAME authority as the creation (VersionedCompanyInitializer::classifyModules) : a module
            // the trade recommends that this plan does not include stays an option, offered and consented
            if (in_array($key, $defaultModules, true) && \App\Core\Modules\ModuleDependencyResolver::commercialStatus($key, $planKey) === 'included') {
                $modules[] = ['key' => $key, 'name' => $manifest->name, 'source' => 'jobdomain'];
            }
        }

        return response()->json([
            'plan' => ['key' => $planKey, ...$planDef],
            'jobdomain' => ['key' => $jobdomain->key, 'label' => $jobdomain->label],
            'modules' => $modules,
        ]);
    }

    /**
     * POST /api/public/estimate-registration
     * ADR-324: Returns a full PriceBreakdown for the registration tunnel.
     */
    public function estimateRegistration(Request $request): JsonResponse
    {
        $data = $request->validate([
            'plan_key' => ['required', 'string'],
            'interval' => ['required', 'string', 'in:monthly,yearly'],
            'market_key' => ['required', 'string'],
            'coupon_code' => ['nullable', 'string'],
            'addon_keys' => ['nullable', 'array'],
            'addon_keys.*' => ['string'],
            // MF-3A — the options are judged for a JobDomain (the commercial authority needs it)
            'jobdomain_key' => ['required_with:addon_keys', 'nullable', 'string'],
        ]);

        // ADR-851 : the price shown before confirmation uses the SAME rule as the registration itself
        // (CouponService::validate — active, period, limits, plan, billing cycle ; code case-insensitive)
        $coupon = null;
        if (! empty($data['coupon_code'])) {
            $check = app(\App\Modules\Core\Billing\Services\CouponService::class)->validate($data['coupon_code'], new \App\Core\Models\Company(), $data['plan_key'], $data['interval']);
            $coupon = $check['valid'] ? $check['coupon'] : null;
        }

        $marketLocale = \App\Core\Markets\Market::where('key', $data['market_key'])->value('locale') ?? 'fr-FR';

        // MF-3A (R-004, R-047) — the SAME authority and computation as the registration : a refused option is said
        // (never totalled), the paid requirements are billed lines, and the terms carry the fingerprint the registration
        // checks before creating anything
        $addonKeys = $data['addon_keys'] ?? [];
        $jobdomainKey = (string) ($data['jobdomain_key'] ?? '');
        if ($addonKeys !== [] && ($refusal = SignupOffer::refusal($jobdomainKey, $data['plan_key'], $addonKeys, $data['market_key'])) !== null) {
            return response()->json(['message' => SignupOffer::refusalMessage($refusal), 'refusal' => $refusal,
                'errors' => ['addon_keys' => [SignupOffer::refusalMessage($refusal)]]], 422);
        }
        $quote = SignupOffer::quote($jobdomainKey, $data['plan_key'], $data['interval'], $data['market_key'], $addonKeys, $coupon, $marketLocale);
        $breakdown = $quote['breakdown'];

        // ADR-325: Include allowed payment methods for this context
        $allowedMethods = PaymentPolicy::allowedMethodsForRegistration(
            planKey: $data['plan_key'],
            interval: $data['interval'],
            marketKey: $data['market_key'],
        );

        return response()->json(array_merge($breakdown->toArray(), [
            'quote_hash' => $quote['hash'],
            'seat_terms' => $quote['seat_terms'], // BILL-SEAT-01 (P13) : per-seat terms accepted with the estimate
            'allowed_payment_methods' => $allowedMethods,
        ]));
    }
}
