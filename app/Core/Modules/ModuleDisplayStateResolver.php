<?php

namespace App\Core\Modules;

use App\Core\Billing\CompanyEntitlements;
use App\Core\Jobdomains\Jobdomain;
use App\Core\Models\Company;
use App\Core\Plans\PlanRegistry;

/**
 * ADR-163/206: Resolves the commercial display state for a module.
 *
 * Resolution pipeline (strict ordering — first match wins):
 *   1. Hidden manifest       → SYSTEM
 *   2. Globally disabled      → SYSTEM
 *   3. Core module            → INCLUDED (ADR-962.29 : before the plan lock — a core module is entitled for every plan)
 *   4. Plan requirement       → LOCKED_PLAN
 *   5. Included by the jobdomain → INCLUDED — only when the ENTITLEMENT says so (source jobdomain / jobdomain_dependency) :
 *      a paid option listed in the defaults is not given away (ADR-821), the display never says « Inclus » for it
 *   6. Active + entitled      → ACTIVE
 *   7. Entitled               → AVAILABLE
 *   8. addon_pricing ≠ null   → LOCKED_ADDON
 *   9. Fallback               → CONTACT_SALES
 */
class ModuleDisplayStateResolver
{
    /**
     * Resolve the display state for a single module.
     */
    public static function resolve(
        ModuleManifest $manifest,
        PlatformModule $pm,
        array $entitlement,
        bool $isActive,
        Jobdomain $jobdomain,
        string $companyPlan,
    ): ModuleDisplayState {
        $minPlan = $pm->min_plan_override ?? $manifest->minPlan;

        // 1. Hidden modules are never exposed
        if ($manifest->hidden) {
            return ModuleDisplayState::SYSTEM;
        }

        // 2. Globally disabled modules are system-level hidden
        if (! $pm->is_enabled_globally) {
            return ModuleDisplayState::SYSTEM;
        }

        // 3. Core modules are always included (EntitlementResolver gate 1 : before any plan check)
        if ($manifest->type === 'core') {
            return ModuleDisplayState::INCLUDED;
        }

        // 4. Plan lock takes priority over activation
        if ($minPlan !== null && ! PlanRegistry::meetsRequirement($companyPlan, $minPlan)) {
            return ModuleDisplayState::LOCKED_PLAN;
        }

        // 5. ADR-962.29 (c) — included by the jobdomain ONLY when the entitlement grants it from that source (EntitlementResolver
        // is the reference ; ADR-821 : a priced default is an option, never « Inclus » unless the company already holds it)
        if (in_array($entitlement['source'] ?? null, ['jobdomain', 'jobdomain_dependency'], true)) {
            return ModuleDisplayState::INCLUDED;
        }

        // 6. Explicitly activated and entitled
        if ($isActive && $entitlement['entitled']) {
            return ModuleDisplayState::ACTIVE;
        }

        // 7. Entitled but not yet activated
        if ($entitlement['entitled']) {
            return ModuleDisplayState::AVAILABLE;
        }

        // 8. ADR-206: Module has addon pricing → purchasable as addon
        if ($pm->addon_pricing !== null) {
            return ModuleDisplayState::LOCKED_ADDON;
        }

        // 9. Fallback — module exists but no clear path to activation
        return ModuleDisplayState::CONTACT_SALES;
    }

    /**
     * Resolve display states for all modules in a company catalog.
     *
     * @return array<string, ModuleDisplayState> Keyed by module key
     */
    public static function resolveAll(
        Company $company,
        array $entitlements,
        array $activationMap,
    ): array {
        $jobdomain = $company->jobdomain;
        $companyPlan = CompanyEntitlements::planKey($company);
        $definitions = ModuleRegistry::definitions();
        $result = [];

        $platformModules = PlatformModule::whereIn('key', array_keys(ModuleRegistry::forScope('company')))
            ->get()
            ->keyBy('key');

        foreach (ModuleRegistry::forScope('company') as $key => $manifest) {
            $pm = $platformModules->get($key);
            if (! $pm) {
                continue;
            }

            $entitlement = $entitlements[$key] ?? ['entitled' => false, 'source' => null, 'reason' => 'unknown_module'];
            $isActive = $activationMap[$key] ?? false;

            $result[$key] = static::resolve($manifest, $pm, $entitlement, $isActive, $jobdomain, $companyPlan);
        }

        return $result;
    }
}
