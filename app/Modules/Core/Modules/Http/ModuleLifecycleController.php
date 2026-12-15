<?php

namespace App\Modules\Core\Modules\Http;

use App\Core\Audit\AuditAction;
use App\Core\Audit\AuditLogger;
use App\Core\Realtime\PublishesRealtimeEvents;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * P3-a — the module lifecycle on the Company side : a scheduled activation (D-P3-3), the cancellation of a scheduled
 * activation / deactivation. The decisions belong to ModuleLifecycle ; the engine stays the only one to (de)activate.
 */
class ModuleLifecycleController
{
    use PublishesRealtimeEvents;

    /** P3-a — cancels the scheduled activation or deactivation of this module */
    public function cancel(Request $request, string $key): JsonResponse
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
        // MF-3A — the scheduled terms (recurring prices, effective date) are consented like an immediate activation ; a
        // price that changes before the date fails the intent (P3 « price_changed »), never billed silently
        $at = \Carbon\CarbonImmutable::parse($request->input('effective_at'));
        if ($at->gt(now()) && ! \App\Core\Modules\ModuleGate::isActive($company, $key) && ! \App\Core\Modules\ModuleActivationEngine::enableRefusal($company, $key)
            && ($consent = \App\Core\Billing\SpendIntents\ModuleSpendQuote::consentRefusal($company, $key, $request->input('quote_hash'), $at))) {
            return response()->json($consent, 409);
        }
        $result = \App\Core\Modules\ModuleLifecycle::scheduleActivation($company, $key, $at, $request->user()->id);
        if ($result['success']) {
            $this->publishDomainEvent('modules.changed', $company->id, ['action' => 'module_lifecycle_scheduled', 'module_key' => $key]);
            app(AuditLogger::class)->logCompany($company->id, AuditAction::MODULE_LIFECYCLE_SCHEDULED, 'module', $key,
                ['metadata' => $result['data']['scheduled']]);
        }

        return response()->json($result['data'], $result['status']);
    }
}
