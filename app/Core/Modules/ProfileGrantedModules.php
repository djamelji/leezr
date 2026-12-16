<?php

namespace App\Core\Modules;

use App\Core\Models\Company;

/**
 * ADR-962.29 (a) + COM-FIX-01 (« non commercialisable ≠ non utilisable ») — the modules an activity profile grants that a
 * company may put in use WITHOUT any sale : included in its plan, or a delivered `preview` module without a price, and every
 * requirement already held actively by the company or included in its plan (ModuleDependencyResolver::companyUsageStatus).
 * Never a paid option, never a requirement bought or given away by cascade, never a module — nor a requirement — the
 * company switched off. Used by `modules:activate-included` (existing companies) and at creation, right after the modules
 * chosen at creation are switched on (Platform creation, public signup).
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
            if (ModuleActivationEngine::enable($company, $key)['success'] ?? false) {
                $done[] = $key;
            }
        }

        return $done;
    }
}
