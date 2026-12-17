<?php

namespace App\Core\Modules;

use App\Core\Models\Company;

/**
 * ADR-962.29 (a) + COM-FIX-01 (« non commercialisable ≠ non utilisable ») — the modules an activity profile grants that a
 * company may put in use WITHOUT any sale : included in its plan, or a delivered `preview` module without a price, and every
 * requirement already held actively by the company or included in its plan (ModuleDependencyResolver::companyUsageStatus).
 * Never a paid option, never a requirement bought or given away by cascade, never a module — nor a requirement — the
 * company switched off. Used by `modules:activate-included` (existing companies), at creation right after the modules
 * chosen at creation are switched on (Platform creation, public signup), and — COM-FIX-01 round 5 — synchronously each time
 * a company acquires a requirement (ModuleEnabled, whatever the path : UI purchase, trial, Platform) : the `preview` modules
 * its profile grants over it switch on at once (Incidents, then Discipline).
 */
final class ProfileGrantedModules
{
    /**
     * In activation order : a module whose requirement is itself a candidate comes after it (Incidents, then Discipline).
     *
     * @return list<string>
     */
    public static function candidates(Company $company): array
    {
        $pending = [];
        foreach (ModuleRegistry::forScope('company') as $key => $manifest) {
            if ($manifest->type === 'core' || ! ModuleGate::isEnabledGlobally($key) || ModuleGate::isActive($company, $key)) {
                continue;
            }
            if (EntitlementResolver::check($company, $key)['source'] !== 'jobdomain') {
                continue;
            }
            if (CompanyModule::where('company_id', $company->id)->where('module_key', $key)->exists()) {
                continue; // the company already decided (e.g. switched it off) : never overridden
            }
            $pending[] = $key;
        }
        $out = [];
        do {
            $added = false;
            foreach (array_diff($pending, $out) as $key) {
                // R1/R2 : never a requirement switched off, never one neither held, nor included, nor switched on before it
                if (ModuleDependencyResolver::companyUsageStatus($company, $key, $out) === 'included') {
                    $out[] = $key;
                    $added = true;
                }
            }
        } while ($added);

        return $out;
    }

    /** Bounds the cascade Incidents → Discipline (each activation re-fires ModuleEnabled) ; never an endless recursion. */
    private static int $depth = 0;

    /**
     * ModuleEnabled listener (synchronous) : the profile-granted `preview` modules that require the module just switched on
     * and that the company may now use (same guards as candidates()) are switched on. Idempotent : an active module, or one
     * with a `company_modules` row (the admin switched it off), is never a candidate. Activating them re-fires ModuleEnabled
     * (Incidents → Discipline) ; the cascade ends when no candidate is left, the depth bound only guards a faulty graph.
     *
     * @return list<string> the modules switched on
     */
    public static function onModuleEnabled(\App\Core\Events\ModuleEnabled $event): array
    {
        // COM-FIX-01 round 6 (F1) — never blocks : a failure here (a dependent's own listener, a refusal) is logged and
        // swallowed, so the acquisition of the requirement (and its billing, registered before this listener) always completes
        try {
            $dependents = collect(ModuleRegistry::forScope('company'))->keys()->filter(fn ($k) => in_array(ModuleCommercialPolicy::statusFor($k), ModuleDependencyResolver::USABLE_OFF_SALE_STATUSES, true)
                && in_array($event->moduleKey, ModuleActivationEngine::collectTransitiveRequires($k), true));
            if (self::$depth >= 8 || $dependents->isEmpty()) {
                return []; // nothing usable off sale depends on it (the common case : no catalogue scan)
            }
            self::$depth++;
            try {
                $done = [];
                foreach (self::candidates($event->company) as $key) {
                    if (! $dependents->contains($key) || ModuleGate::isActive($event->company, $key)) {
                        continue;
                    }
                    if (self::tryEnable($event->company, $key)) {
                        $done[] = $key;
                    }
                }

                return $done;
            } finally {
                self::$depth--;
            }
        } catch (\Throwable $e) {
            self::warn($event->company, $event->moduleKey, $e);

            return [];
        }
    }

    /** One activation that never throws (a refusal or a failing listener is logged) : true when switched on. */
    private static function tryEnable(Company $company, string $key): bool
    {
        try {
            return (bool) (ModuleActivationEngine::enable($company, $key)['success'] ?? false);
        } catch (\Throwable $e) {
            self::warn($company, $key, $e);

            return false;
        }
    }

    private static function warn(Company $company, string $key, \Throwable $e): void
    {
        \Illuminate\Support\Facades\Log::warning('profile-granted module not switched on', ['company_id' => $company->id,
            'module_key' => $key, 'error' => $e->getMessage()]);
    }

    /**
     * At creation, once the chosen modules are active : switches on the granted modules their requirements now cover
     * (e.g. Incidents over the Workforce chosen at creation). Same guards as the UI (ModuleActivationEngine::enable) ;
     * a refusal never blocks the creation.
     *
     * @return list<string> the modules switched on
     */
    public static function activateAtCreation(Company $company): array
    {
        $done = [];
        foreach (self::candidates($company) as $key) {
            if (self::tryEnable($company, $key)) {
                $done[] = $key;
            }
        }

        return $done;
    }
}
