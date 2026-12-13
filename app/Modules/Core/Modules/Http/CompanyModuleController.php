<?php

namespace App\Modules\Core\Modules\Http;

use App\Company\Fields\ReadModels\CompanyUserProfileReadModel;
use App\Core\Audit\AuditAction;
use App\Core\Audit\AuditLogger;
use App\Core\Billing\CompanyAddonSubscription;
use App\Core\Billing\CompanyEntitlements;
use App\Core\Fields\FieldDefinitionCatalog;
use App\Core\Modules\CompanyModule;
use App\Core\Modules\ModuleActivationEngine;
use App\Core\Modules\ModuleCatalogReadModel;
use App\Core\Modules\ModuleGate;
use App\Core\Modules\ModuleRegistry;
use App\Core\Realtime\PublishesRealtimeEvents;
use App\Core\Security\SecurityDetector;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class CompanyModuleController
{
    use PublishesRealtimeEvents;

    /**
     * List all modules with activation status and capabilities for the current company.
     */
    public function index(Request $request): JsonResponse
    {
        $company = $request->attributes->get('company');

        // ADR-340: Include active addon subscriptions for deactivation dialog UX
        $addonSubs = CompanyAddonSubscription::where('company_id', $company->id)
            ->active()
            ->get()
            ->keyBy('module_key');

        $policy = \App\Core\Billing\PlatformBillingPolicy::instance();
        // ADR-784 : every member reads the catalogue (the UI gates features on it), but contracted
        // amounts and paid subscriptions are billing data — only for modules.manage / billing.manage.
        $user = $request->user();
        $billingView = $user->hasCompanyPermission($company, 'modules.manage') || $user->hasCompanyPermission($company, 'billing.manage');
        $modules = ModuleCatalogReadModel::forCompany($company);
        if (! $billingView) {
            $modules = array_map(fn (array $m) => array_merge($m, ['contracted_amount_cents' => null, 'subscribed_interval' => null]), $modules);
            $addonSubs = collect();
        }

        return response()->json([
            'modules' => $modules,
            'company_plan_key' => CompanyEntitlements::planKey($company),
            'addon_deactivation_timing' => $policy->addon_deactivation_timing ?? 'end_of_period',
            'addon_subscriptions' => $addonSubs->map(fn ($s) => [
                'module_key' => $s->module_key,
                'amount_cents' => $s->amount_cents,
                'currency' => $s->currency,
                'interval' => $s->interval,
                'activated_at' => $s->activated_at?->toISOString(),
                'deactivated_at' => $s->deactivated_at?->toISOString(),
                'period_end' => $s->interval === 'yearly'
                    ? $s->activated_at?->addYear()->toDateString()
                    : $s->activated_at?->addMonth()->toDateString(),
            ])->values(),
        ]);
    }

    /**
     * Enable a module for the current company.
     */
    public function enable(Request $request, string $key): JsonResponse
    {
        $company = $request->attributes->get('company');

        // P3-a — a module still active until its scheduled deactivation is kept : the scheduling is cancelled (its add-on
        // is renewed again), nothing is billed anew
        if (\App\Core\Modules\ModuleLifecycle::pending($company, $key)?->action === \App\Core\Modules\ModuleLifecycleIntent::DEACTIVATE) {
            return $this->cancelLifecycle($request, $key);
        }

        // ADR-952 : paid activations of one company run one at a time — the gate and the wallet debit at invoicing can
        // never be raced by a second purchase (or a double click)
        try {
            return \App\Core\Billing\DeferredPaymentPolicy::spendLock($company, fn () => $this->enableLocked($request, $company, $key));
        } catch (\Illuminate\Contracts\Cache\LockTimeoutException) {
            return response()->json(['message' => __('billing.spend_in_progress'), 'reason' => 'spend_in_progress'], 409); // Lot 6a
        }
    }

    private function enableLocked(Request $request, $company, string $key): JsonResponse
    {
        // ADR-951 / ADR-952 (owner decisions) : a PAID activation needs a complete billing identity AND a way to pay
        // (deferred payment authorised by Platform, prepaid wallet, or a live payment method). Free activations untouched.
        // Billing Lot 6a : the amount checked is what the activation WILL invoice (module + paid requires not active yet,
        // prorata, interval, tax mode — AddonBillingListener's own computation), re-decided here under the spend lock.
        $company = \App\Core\Models\Company::whereKey($company->id)->firstOrFail();
        $ttc = \App\Core\Billing\DeferredPaymentPolicy::moduleActivationExposure($company, $key);
        // ADR-964.5 (R16) — a PAID activation spends (wallet, invoice, deferred charge) : a billing act, like /settle —
        // modules.manage alone does not let a member commit the company's money
        if ($ttc > 0 && ! $request->user()?->hasCompanyPermission($company, 'billing.manage')) {
            return response()->json(['message' => __('modules.billing_permission_required'), 'code' => 'billing_permission_required'], 403);
        }
        if ($ttc > 0
            && ($refusal = \App\Core\Billing\PaidActivationGate::refusal($company, $ttc)) !== null) {
            return response()->json(['message' => __('modules.'.$refusal['code']), ...$refusal], 422);
        }
        $result = $ttc > 0 ? $this->viaWalletSettlement($request, $company, $key, $ttc) : null;
        $result ??= ModuleActivationEngine::enable($company, $key);

        if ($result['success']) {
            Log::info('module.enabled', [
                'module_key' => $key,
                'company_id' => $company->id,
                'user_id' => $request->user()->id,
                'activated' => $result['data']['activated'] ?? [],
            ]);

            // ADR-125: publish after mutation
            $this->publishDomainEvent('modules.changed', $company->id, ['action' => 'module_enabled', 'module_key' => $key]);

            // ADR-130: audit log
            app(AuditLogger::class)->logCompany($company->id, AuditAction::MODULE_ENABLED, 'module', $key);

            // ADR-129: detect abnormal module toggling
            SecurityDetector::check('abnormal.module_toggling', "module:{$key}:company:{$company->id}", $company->id, null, ['company_user_id' => $request->user()->id]); // ADR-969.14 — actor_id is a Platform operator
        }

        return response()->json($result['data'], $result['status']);
    }

    /**
     * Billing Lot 6b — a paid activation the WALLET settles (not deferred) goes through a spend intent : the wallet is
     * consumed BEFORE the activation, refused if it no longer covers the charge. Deferred activations are unchanged.
     */
    private function viaWalletSettlement(Request $request, $company, string $key, int $ttc): ?array
    {
        $decision = \App\Core\Billing\DeferredPaymentPolicy::evaluate($company, $ttc);
        if ($decision['settlement'] !== 'wallet' || ! ($quote = \App\Core\Billing\SpendIntents\ModuleSpendQuote::for($company, $key))) {
            return null;
        }
        try {
            $intent = \App\Core\Billing\SpendIntents\SpendIntentFulfiller::settleByWallet($company, $quote, $request->user()?->id);
        } catch (\App\Core\Billing\SpendIntents\SpendIntentRefused $e) {
            return ['success' => false, 'status' => 422, 'data' => ['message' => __('billing.spend_intent.'.$e->reason), 'reason' => $e->reason]];
        }

        return $intent->status === 'fulfilled'
            ? ['success' => true, 'status' => 200, 'data' => ['message' => 'Module enabled.', 'activated' => $intent->result['activated'] ?? [$key], 'modules' => \App\Core\Modules\ModuleCatalogReadModel::forCompany($company), 'spend_intent_id' => $intent->id]]
            : ['success' => false, 'status' => 409, 'data' => ['message' => __('billing.spend_intent.'.($intent->failure_reason ?? 'activation_pending')), 'reason' => $intent->failure_reason, 'spend_intent_id' => $intent->id]];
    }

    /**
     * Disable a module for the current company.
     */
    public function disable(Request $request, string $key): JsonResponse
    {
        $company = $request->attributes->get('company');
        $request->validate(['effective_at' => ['nullable', 'date']]);
        // P3-a — now, at the end of the paid period, or at a chosen date (D-P3-2) : ModuleLifecycle decides ; the engine
        // stays the only one to deactivate. ADR-821 : cascade explicite
        $result = \App\Core\Modules\ModuleLifecycle::deactivate($company, $key, $request->boolean('cascade'),
            $request->filled('effective_at') ? \Carbon\CarbonImmutable::parse($request->input('effective_at')) : null, $request->user()->id);

        if ($result['success'] && isset($result['data']['scheduled'])) {
            $this->publishDomainEvent('modules.changed', $company->id, ['action' => 'module_lifecycle_scheduled', 'module_key' => $key]);
            app(AuditLogger::class)->logCompany($company->id, AuditAction::MODULE_LIFECYCLE_SCHEDULED, 'module', $key,
                ['metadata' => $result['data']['scheduled']]);

            return response()->json($result['data'], $result['status']);
        }

        if ($result['success']) {
            Log::info('module.disabled', [
                'module_key' => $key,
                'company_id' => $company->id,
                'user_id' => $request->user()->id,
                'deactivated' => $result['data']['deactivated'] ?? [],
            ]);

            // ADR-125: publish after mutation
            $this->publishDomainEvent('modules.changed', $company->id, ['action' => 'module_disabled', 'module_key' => $key]);

            // ADR-130: audit log
            app(AuditLogger::class)->logCompany($company->id, AuditAction::MODULE_DISABLED, 'module', $key);

            // ADR-129: detect abnormal module toggling
            SecurityDetector::check('abnormal.module_toggling', "module:{$key}:company:{$company->id}", $company->id, null, ['company_user_id' => $request->user()->id]); // ADR-969.14 — actor_id is a Platform operator
        }

        return response()->json($result['data'], $result['status']);
    }

    /** P3-a — cancels the scheduled activation or deactivation of this module */
    public function cancelLifecycle(Request $request, string $key): JsonResponse
    {
        $company = $request->attributes->get('company');
        $result = \App\Core\Modules\ModuleLifecycle::cancel($company, $key);
        if ($result['success']) {
            $this->publishDomainEvent('modules.changed', $company->id, ['action' => 'module_lifecycle_cancelled', 'module_key' => $key]);
            app(AuditLogger::class)->logCompany($company->id, AuditAction::MODULE_LIFECYCLE_CANCELLED, 'module', $key,
                ['metadata' => $result['data']['cancelled']]);
        }

        return response()->json($result['data'], $result['status']);
    }

    /** P3-a (D-P3-3) — schedules an activation at a chosen date ; a paid one is a billing act, as an activation now */
    public function scheduleActivation(Request $request, string $key): JsonResponse
    {
        $company = $request->attributes->get('company');
        $request->validate(['effective_at' => ['required', 'date']]);
        if (\App\Core\Billing\DeferredPaymentPolicy::moduleActivationExposure($company, $key) > 0
            && ! $request->user()?->hasCompanyPermission($company, 'billing.manage')) {
            return response()->json(['message' => __('modules.billing_permission_required'), 'code' => 'billing_permission_required'], 403);
        }
        $result = \App\Core\Modules\ModuleLifecycle::scheduleActivation($company, $key,
            \Carbon\CarbonImmutable::parse($request->input('effective_at')), $request->user()->id);
        if ($result['success']) {
            $this->publishDomainEvent('modules.changed', $company->id, ['action' => 'module_lifecycle_scheduled', 'module_key' => $key]);
            app(AuditLogger::class)->logCompany($company->id, AuditAction::MODULE_LIFECYCLE_SCHEDULED, 'module', $key,
                ['metadata' => $result['data']['scheduled']]);
        }

        return response()->json($result['data'], $result['status']);
    }

    /**
     * Get module settings (config_json).
     */
    public function getSettings(Request $request, string $key): JsonResponse
    {
        $company = $request->attributes->get('company');

        $manifest = ModuleRegistry::definitions()[$key] ?? null;
        if (! $manifest || $manifest->scope !== 'company') {
            return response()->json(['message' => 'Module not found.'], 404);
        }

        if (! ModuleGate::isActive($company, $key)) {
            return response()->json(['message' => 'Module is not active.'], 422);
        }

        $companyModule = CompanyModule::where('company_id', $company->id)
            ->where('module_key', $key)
            ->first();

        return response()->json([
            'module_key' => $key,
            'settings' => $companyModule?->config_json ?? (object) [],
            'mandatory_fields' => static::mandatoryFieldsForModule($key),
            'incomplete_profiles_count' => CompanyUserProfileReadModel::incompleteCount($company),
        ]);
    }

    /**
     * ADR-168b: Return fields that are mandatory for a given module.
     */
    private static function mandatoryFieldsForModule(string $moduleKey): array
    {
        $result = [];

        foreach (FieldDefinitionCatalog::all() as $field) {
            $requiredByModules = $field['validation_rules']['required_by_modules'] ?? [];
            if (in_array($moduleKey, $requiredByModules)) {
                $result[] = [
                    'code' => $field['code'],
                    'label' => $field['label'],
                ];
            }
        }

        return $result;
    }
}
