<?php

namespace App\Core\Modules;

use App\Core\Models\Company;
use App\Core\Plans\PlanRegistry;

/**
 * ADR-821 — THE module dependency resolution, read from the module manifests (`requires`) only. Used by the
 * JobDomain (start modules), the commercial composition (plans) and the company activation / deactivation.
 * No second list of dependencies exists anywhere : this class only reads ModuleRegistry.
 *
 *  - resolve()      : transitive closure (DFS), no duplicates, cycles and unknown modules reported, each added
 *                     module with the modules that need it (for a human explanation) ;
 *  - dependents()   : modules (among a set) that need a module, transitively ;
 *  - planCoverage() : commercial coherence — a module included in a plan level needs its dependencies included
 *                     at the same level (a premium dependency never becomes free by accident) ;
 *  - forCompany()   : what an activation will do for a company (already active, to activate, blocked + reason).
 */
final class ModuleDependencyResolver
{
    /**
     * @param  list<string>  $keys  selected modules
     * @return array{selected: list<string>, added: array<string, list<string>>, all: list<string>, unknown: list<string>, cycles: list<list<string>>}
     */
    public static function resolve(array $keys): array
    {
        $defs = ModuleRegistry::definitions();
        $selected = array_values(array_unique($keys));
        $added = [];
        $unknown = [];
        $cycles = [];
        foreach ($selected as $root) {
            self::walk($root, [], $defs, $selected, $added, $unknown, $cycles);
        }

        return ['selected' => $selected, 'added' => array_map(fn ($by) => array_values(array_unique($by)), $added),
            'all' => array_values(array_unique(array_merge($selected, array_keys($added)))),
            'unknown' => array_values(array_unique($unknown)), 'cycles' => $cycles];
    }

    private static function walk(string $key, array $path, array $defs, array $selected, array &$added, array &$unknown, array &$cycles): void
    {
        if (in_array($key, $path, true)) {
            $cycles[] = array_merge(array_slice($path, array_search($key, $path, true)), [$key]);

            return;
        }
        $manifest = $defs[$key] ?? null;
        if (! $manifest) {
            $unknown[] = $key;

            return;
        }
        foreach ($manifest->requires as $req) {
            if (! in_array($req, $selected, true)) {
                $added[$req][] = $key;
            }
            self::walk($req, array_merge($path, [$key]), $defs, $selected, $added, $unknown, $cycles);
        }
    }

    /** Transitive requirements of one module (the module itself excluded). */
    public static function requiresOf(string $key): array
    {
        return array_values(array_diff(self::resolve([$key])['all'], [$key]));
    }

    /** @param list<string> $among  @return list<string> modules of $among needing $key, transitively */
    public static function dependents(string $key, array $among): array
    {
        return array_values(array_filter($among, fn ($m) => $m !== $key && in_array($key, self::requiresOf($m), true)));
    }

    // ── Commercial coherence (plans) ─────────────────────────────────────────────────────────────

    /**
     * included | with_dependency | option | not_included for one module at one plan level (no module list on
     * plans : read from the module).
     *
     * ADR-822 — a module can only be « included » when every dependency is included at the same level. A module
     * without price whose dependency is a paid option is « with_dependency » : available at no extra cost ONCE the
     * dependency is bought, never presented as included and never granted without it (e.g. Referral → HR).
     *
     * @param  array<string, array>  $all  pending overrides of the other modules (dependencies)
     */
    /** ADR-962.42 — commercial status of a module the manifest declares not on sale (preview / internal / demo / deprecated) */
    public const NOT_ON_SALE = 'not_on_sale';

    /** A plan offers the module in some form (included, with a dependency, or as an option). */
    public static function offered(string $status): bool
    {
        return ! in_array($status, ['not_included', self::NOT_ON_SALE], true);
    }

    public static function commercialStatus(string $key, string $planKey, ?array $override = null, array $all = []): string
    {
        $base = self::baseCommercialStatus($key, $planKey, $override);
        if ($base !== 'included') {
            return $base;
        }
        foreach (self::requiresOf($key) as $dep) {
            if (self::baseCommercialStatus($dep, $planKey, $all[$dep] ?? null) !== 'included') {
                return 'with_dependency';
            }
        }

        return 'included';
    }

    /** COM-FIX-01 — the only commercial statuses whose module a profile grant may put in use without a sale. */
    public const USABLE_OFF_SALE_STATUSES = ['preview'];

    /**
     * COM-FIX-01 (« non commercialisable ≠ non utilisable ») — PLAN-level view of the right of use granted by an activity
     * profile (catalogues, creation preview) : a delivered `preview` module WITHOUT a price whose plan is reached is covered
     * at no charge like an included one (its right comes from the grant, never from a sale). A priced module off sale, an
     * undelivered one, or any other unsellable status (beta, internal, demo, deprecated, unqualified) stays « not on sale ».
     * Every other module : commercialStatus(). Callers still require the entitlement (the grant). Activation paths use
     * companyUsageStatus(), which reads what the company actually holds.
     */
    public static function usageStatus(string $key, string $planKey): string
    {
        $base = self::baseUsageStatus($key, $planKey);
        if ($base !== 'included') {
            return $base;
        }
        foreach (self::requiresOf($key) as $dep) {
            if (self::baseUsageStatus($dep, $planKey) !== 'included') {
                return 'with_dependency';
            }
        }

        return 'included';
    }

    /**
     * COM-FIX-01 (R2/R1) — COMPANY-level right of use, for the automatic activation paths (creation, modules:activate-included).
     * 'included' when the module itself is covered at no charge (baseUsageStatus) AND every transitive requirement is either
     * already held ACTIVELY by the company (whatever the source : purchase, trial, plan inclusion) or included in its plan at
     * no charge. A requirement the company switched off → 'requirement_switched_off' (never switched back on) ; a requirement
     * neither held nor included (e.g. a priced Workforce not bought) → 'with_dependency' : nothing is given away nor bought
     * by cascade. A requirement with a scheduled deactivation → 'requirement_ending'. $alsoHeld : modules about to be switched on in the same pass (e.g. Incidents before Discipline).
     */
    public static function companyUsageStatus(Company $company, string $key, array $alsoHeld = []): string
    {
        $plan = $company->plan_key ?? 'starter';
        $base = self::baseUsageStatus($key, $plan);
        if ($base !== 'included') {
            return $base;
        }
        foreach (ModuleActivationEngine::collectTransitiveRequires($key) as $dep) {
            if (CompanyModule::where('company_id', $company->id)->where('module_key', $dep)->where('is_enabled_for_company', false)->exists()) {
                return 'requirement_switched_off';
            }
            // round 6 (F2) : a requirement whose deactivation is scheduled is no longer « held » (a dependent switched on now
            // would make the scheduled deactivation fail with dependents_changed, the requirement staying active)
            $pending = ModuleLifecycle::pending($company, $dep);
            if ($pending && $pending->action === ModuleLifecycleIntent::DEACTIVATE) {
                return 'requirement_ending';
            }
            if (! in_array($dep, $alsoHeld, true) && ! ModuleGate::isActive($company, $dep) && self::baseCommercialStatus($dep, $plan) !== 'included') {
                return 'with_dependency';
            }
        }

        return 'included';
    }

    /** The module alone (requirements ignored) : commercial status, or 'included' for a usable off-sale module. */
    private static function baseUsageStatus(string $key, string $planKey): string
    {
        $status = self::baseCommercialStatus($key, $planKey);
        if ($status !== self::NOT_ON_SALE) {
            return $status;
        }
        $m = ModuleRegistry::definitions()[$key] ?? null;
        $pm = PlatformModule::where('key', $key)->first();
        $minPlan = $pm?->min_plan_override ?? $m?->minPlan;
        if (! $m || ! in_array(ModuleCommercialPolicy::statusFor($key), self::USABLE_OFF_SALE_STATUSES, true)
            || $pm?->addon_pricing !== null || ! ModuleCommercialPolicy::declaresRealCapability($key)
            || ($minPlan !== null && ! PlanRegistry::meetsRequirement($planKey, $minPlan))) {
            return self::NOT_ON_SALE;
        }

        return 'included';
    }

    private static function baseCommercialStatus(string $key, string $planKey, ?array $override = null): string
    {
        $m = ModuleRegistry::definitions()[$key] ?? null;
        if (! $m) {
            return 'not_included';
        }
        if ($m->type === 'core') {
            return 'included';
        }
        // ADR-962.42 (H5.2c-1) — the declared status prevails : a module « in preparation » (or out of commerce) is in
        // no plan, neither included nor optional, whatever its price or switches (ModuleCommercialPolicy decides sales).
        if (! in_array(ModuleCommercialPolicy::statusFor($key), ModuleCommercialPolicy::SELLABLE_STATUSES, true)) {
            return self::NOT_ON_SALE;
        }
        $pm = PlatformModule::where('key', $key)->first();
        $minPlan = array_key_exists('min_plan', $override ?? []) ? $override['min_plan'] : ($pm?->min_plan_override ?? $m->minPlan);
        $addon = array_key_exists('addon_pricing', $override ?? []) ? $override['addon_pricing'] : $pm?->addon_pricing;
        $reaches = $minPlan === null || PlanRegistry::meetsRequirement($planKey, $minPlan);
        if (! $reaches) {
            return 'not_included';
        }

        return $addon !== null ? 'option' : 'included';
    }

    /**
     * Every plan level where a module is INCLUDED must include its dependencies too. An optional (paid) module
     * needs dependencies that are included or optional themselves. Returns the violations (empty = coherent).
     *
     * @param  array<string, array{min_plan?: ?string, addon_pricing?: mixed}>  $overrides  pending edits (validated before saving)
     * @return list<array{plan: string, module: string, status: string, dependency: string, dependency_status: string}>
     */
    public static function planCoverage(array $overrides = [], ?array $modules = null): array
    {
        $violations = [];
        $keys = $modules ?? array_keys(array_filter(ModuleRegistry::definitions(), fn ($m) => $m->scope === 'company'));
        foreach (PlanRegistry::keys() as $plan) {
            foreach ($keys as $key) {
                $status = self::commercialStatus($key, $plan, $overrides[$key] ?? null, $overrides);
                if (! self::offered($status)) {
                    continue;
                }
                foreach (self::requiresOf($key) as $dep) {
                    $depStatus = self::commercialStatus($dep, $plan, $overrides[$dep] ?? null, $overrides);
                    // ADR-822 : « with_dependency » (sans prix, dépendance payante) reste signalé — corriger demande une
                    // décision tarifaire (prix propre ou dépendance incluse) ; une modification qui en crée un est refusée.
                    $covered = in_array($status, ['included', 'with_dependency'], true) ? $depStatus === 'included' : self::offered($depStatus);
                    if (! $covered) {
                        $violations[] = ['plan' => $plan, 'module' => $key, 'status' => $status, 'dependency' => $dep, 'dependency_status' => $depStatus];
                    }
                }
            }
        }

        return $violations;
    }

    // ── Company activation ───────────────────────────────────────────────────────────────────────

    /**
     * What activating $key will do for a company : modules already active, modules to activate (with the
     * modules that need them), and blocking reasons (never an activation without a valid commercial right).
     */
    public static function forCompany(Company $company, string $key): array
    {
        $r = self::resolve([$key]);
        $active = fn (string $k) => ModuleGate::isActive($company, $k);
        $already = [];
        $toActivate = [];
        $blocked = [];
        foreach ($r['all'] as $k) {
            if ($active($k)) {
                $already[] = $k;

                continue;
            }
            $toActivate[] = $k;
            if (! ModuleGate::isEnabledGlobally($k)) {
                $blocked[] = ['module' => $k, 'reason' => 'unavailable'];

                continue;
            }
            // COM-FIX-01 (R2) — the same commercial authority as the activation : a module (or requirement) off sale that the
            // company holds no right to is announced as such, before the confirmation
            if (ModuleCommercialPolicy::activationRefusal($company, $k) !== null) {
                $blocked[] = ['module' => $k, 'reason' => 'not_commercialisable'];

                continue;
            }
            $e = EntitlementResolver::check($company, $k);
            if (! $e['entitled']) {
                $blocked[] = ['module' => $k, 'reason' => $e['reason'] ?? 'not_available'];
            }
        }
        foreach ($r['unknown'] as $k) {
            $blocked[] = ['module' => $k, 'reason' => 'unknown_module'];
        }
        if ($r['cycles'] !== []) {
            $blocked[] = ['module' => $key, 'reason' => 'dependency_cycle'];
        }

        // Options payantes : les activer revient à les acheter (la facturation crée l'abonnement) — annoncé avant.
        $plan = \App\Core\Billing\CompanyEntitlements::planKey($company);
        $purchase = array_values(array_filter($toActivate, fn ($k) => self::commercialStatus($k, $plan) === 'option'));

        return ['module' => $key, 'already_active' => $already, 'to_activate' => $toActivate, 'purchase' => $purchase,
            'added' => array_intersect_key($r['added'], array_flip($toActivate)), 'blocked' => $blocked, 'can_activate' => $blocked === []];
    }

    /** Active modules of a company that would lose a dependency if $key were switched off. */
    public static function activeDependents(Company $company, string $key): array
    {
        $active = CompanyModule::where('company_id', $company->id)->where('is_enabled_for_company', true)->pluck('module_key')->all();

        return self::dependents($key, $active);
    }
}
