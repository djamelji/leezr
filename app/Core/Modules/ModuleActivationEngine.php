<?php

namespace App\Core\Modules;

use App\Core\Events\ModuleDisabled;
use App\Core\Events\ModuleEnabled;
use App\Core\Fields\FieldActivation;
use App\Core\Fields\FieldDefinition;
use App\Core\Models\Company;
use Illuminate\Support\Facades\DB;

/**
 * Intelligent module activation/deactivation engine.
 *
 * Replaces CompanyModuleService as the single entry point for module state changes.
 * Manages activation_reasons (source of truth) and syncs company_modules (derived cache).
 *
 * Key behaviors:
 *   - enable(): cascade-activates required modules, each with reason='required'
 *   - disable(): removes only the 'direct' reason, then cleans up orphans
 *   - Orphan = module with 0 remaining activation_reasons → deactivated
 *   - company_modules.is_enabled_for_company is synced from activation_reasons
 */
class ModuleActivationEngine
{
    /**
     * P3 — the checks an activation must pass, without activating : global availability, commercial status (ADR-732),
     * Market readiness, entitlement of the module and of every requirement, a consistent dependency graph. Reused when an
     * activation is scheduled, and again by enable() when it falls due. Null = allowed.
     *
     * @return array{success: false, status: int, data: array}|null
     */
    public static function enableRefusal(Company $company, string $key): ?array
    {
        if (! ModuleGate::isEnabledGlobally($key)) {
            return [
                'success' => false,
                'status' => 422,
                'data' => ['message' => __('modules.activation.not_available', ['module' => self::label($key)]), 'reason' => 'not_available_globally'],
            ];
        }

        // ADR-732 (P0-A) — AUTORITÉ COMMERCIALE : un module dont le STATUT déclaré n'autorise pas la vente (preview/internal/
        // demo/deprecated, ou non déclaré : 'unqualified', COM-FIX-01) ne peut PAS être activé/acheté, même si le frontend est
        // contourné : jamais s'il porte un prix ; sans prix, seulement par une société qui en détient déjà le droit (historique,
        // octroi Platform). Ne bloque PAS un module 'available' non self-service (contact_sales), ni les activations en place.
        // R2 : the same check on every requirement the activation would bring along (not already active)
        if (($sale = ModuleCommercialPolicy::saleRefusal($company, $key)) !== null) {
            return [
                'success' => false,
                'status' => 422,
                'data' => $sale['module'] === $key
                    ? ['message' => __('modules.activation.not_commercialisable', ['module' => self::label($key)]), 'reason' => 'not_commercialisable']
                    : ['message' => __('modules.activation.dependency_not_commercialisable', ['module' => self::label($key), 'required' => self::label($sale['module'])]),
                        'reason' => 'dependency_not_commercialisable', 'missing' => [$sale['module']]],
            ];
        }

        // BILL-SEAT-01 (P4/P9) — a module (or a paid requirement not active yet) whose price cannot be determined is never
        // activated : an undetermined price is not free. Modules already active are untouched (acquired rights).
        foreach ([$key, ...static::collectTransitiveRequires($key)] as $k) {
            $kpm = PlatformModule::where('key', $k)->first(); // R2.4 merge (COM-FIX-01 × BILL-SEAT-01) : $pm no longer exists after saleRefusal
            if ($kpm && $kpm->addon_pricing !== null && ! ModuleGate::isActive($company, $k)
                && ! ModuleCommercialPolicy::priceDetermined($company, $kpm)) {
                return ['success' => false, 'status' => 422, 'data' => [
                    'message' => __('modules.activation.pricing_undetermined', ['module' => self::label($k)]), 'reason' => 'pricing_undetermined']];
            }
        }

        // RC (doc 40) — Workforce is not activated for a company whose Market has no validated Workforce referentials
        // (GB today). New activations only : a module already active for the company is never withdrawn.
        if (\App\Core\Workforce\WorkforceMarketReadiness::isWorkforceModule($key)
            && ! \App\Core\Workforce\WorkforceMarketReadiness::ready($company->market_key)
            // G.1 (ADR-909) — « already active » means an EFFECTIVE activation (an activation reason exists), never the cache
            // row alone : a stale or forged `is_enabled_for_company` row no longer opens Workforce on a Market not ready
            && ! CompanyModuleActivationReason::where('company_id', $company->id)->where('module_key', $key)->exists()) {
            return [
                'success' => false,
                'status' => 422,
                'data' => [
                    'message' => __('modules.workforce_market_not_ready', ['market' => $company->market_key]),
                    'reason' => 'market_not_ready',
                ],
            ];
        }

        $entitlement = EntitlementResolver::check($company, $key);

        if (! $entitlement['entitled']) {
            // ADR-970.3 — localised, naming the feature
            $messages = [
                'plan_required' => 'modules.activation.plan_required',
                'incompatible_jobdomain' => 'modules.activation.incompatible_jobdomain',
                'not_available' => 'modules.activation.not_in_plan',
                'unknown_module' => 'modules.activation.unknown_module',
            ];

            return [
                'success' => false,
                'status' => 422,
                'data' => [
                    'message' => __($messages[$entitlement['reason']] ?? 'modules.activation.not_in_plan', ['module' => self::label($key)]),
                    'reason' => $entitlement['reason'],
                ],
            ];
        }

        // Collect all transitive requires (ADR-821 : résolution unique, cycles refusés)
        $resolution = ModuleDependencyResolver::resolve([$key]);
        if ($resolution['cycles'] !== [] || $resolution['unknown'] !== []) {
            return ['success' => false, 'status' => 422, 'data' => ['message' => __('modules.dependency_inconsistent'),
                'reason' => $resolution['cycles'] !== [] ? 'dependency_cycle' : 'unknown_module', 'missing' => $resolution['unknown']]];
        }
        $allRequires = static::collectTransitiveRequires($key);

        // Check all requires are globally enabled + entitled
        foreach ($allRequires as $reqKey) {
            if (! ModuleGate::isEnabledGlobally($reqKey)) {
                return [
                    'success' => false,
                    'status' => 422,
                    'data' => [
                        'message' => __('modules.activation.dependency_unavailable', ['module' => self::label($key), 'required' => self::label($reqKey)]),
                        'reason' => 'dependency_unavailable',
                        'missing' => [$reqKey],
                    ],
                ];
            }

            $reqEntitlement = EntitlementResolver::check($company, $reqKey);

            if (! $reqEntitlement['entitled']) {
                return [
                    'success' => false,
                    'status' => 422,
                    'data' => [
                        'message' => __('modules.activation.dependency_unavailable', ['module' => self::label($key), 'required' => self::label($reqKey)]),
                        'reason' => 'dependency_unavailable',
                        'missing' => [$reqKey],
                    ],
                ];
            }
        }

        return null;
    }

    /**
     * Enable a module for a company (direct activation).
     *
     * Pipeline:
     *   1. Check global enablement
     *   2. Check entitlement
     *   3. Collect transitive requires (DFS)
     *   4. Check all requires are globally enabled + entitled
     *   5. Transaction: add 'direct' reason + cascade-add 'required' reasons + sync cache
     *
     * @return array{success: bool, status: int, data: array}
     */
    public static function enable(Company $company, string $key): array
    {
        if ($refusal = static::enableRefusal($company, $key)) {
            return $refusal;
        }
        $allRequires = static::collectTransitiveRequires($key);

        $activated = [];
        // ADR-808 : modules NEVER active before for this company (no company_modules row yet) — dependencies included.
        $firstTime = array_values(array_diff(array_merge([$key], $allRequires),
            CompanyModule::where('company_id', $company->id)->whereIn('module_key', array_merge([$key], $allRequires))->pluck('module_key')->all()));

        DB::transaction(function () use ($company, $key, $allRequires, &$activated) {
            // 1. Add 'direct' reason for the requested module
            static::addReason($company, $key, CompanyModuleActivationReason::REASON_DIRECT);

            if (! static::wasAlreadyActive($company, $key)) {
                $activated[] = $key;
            }

            // 2. Cascade-activate required modules
            $manifest = ModuleRegistry::definitions()[$key] ?? null;

            if ($manifest) {
                foreach ($manifest->requires as $reqKey) {
                    static::addReason(
                        $company,
                        $reqKey,
                        CompanyModuleActivationReason::REASON_REQUIRED,
                        $key,
                    );

                    if (! static::wasAlreadyActive($company, $reqKey)) {
                        $activated[] = $reqKey;
                    }
                }
            }

            // 3. Also cascade for transitive requires (requires of requires)
            foreach ($allRequires as $reqKey) {
                $reqManifest = ModuleRegistry::definitions()[$reqKey] ?? null;

                if ($reqManifest) {
                    foreach ($reqManifest->requires as $deepReqKey) {
                        static::addReason(
                            $company,
                            $deepReqKey,
                            CompanyModuleActivationReason::REASON_REQUIRED,
                            $reqKey,
                        );
                    }
                }
            }

            // 4. Sync cache for all affected modules
            $affected = array_unique(array_merge([$key], $allRequires));

            foreach ($affected as $moduleKey) {
                static::syncCache($company, $moduleKey);
            }
        });

        // Dispatch events outside transaction
        foreach (array_unique($activated) as $moduleKey) {
            ModuleEnabled::dispatch($company, $moduleKey, in_array($moduleKey, $firstTime, true));
        }

        // ADR-168b: auto-activate fields required by newly activated modules
        static::autoActivateRequiredFields($company, array_unique($activated));

        return [
            'success' => true,
            'status' => 200,
            'data' => [
                'message' => __('modules.activation.enabled'),
                'activated' => array_unique($activated),
                'modules' => ModuleCatalogReadModel::forCompany($company),
            ],
        ];
    }

    /**
     * P3 — the checks a deactivation must pass, without deactivating : unknown module, core module, active dependents
     * without explicit cascade (ADR-821), a core dependent. Reused when a deactivation is scheduled, and again when it
     * falls due. Null = allowed.
     *
     * @return array{success: false, status: int, data: array}|null
     */
    public static function disableRefusal(Company $company, string $key, bool $cascade = false): ?array
    {
        $manifest = ModuleRegistry::definitions()[$key] ?? null;

        if (! $manifest) {
            return [
                'success' => false,
                'status' => 404,
                'data' => ['message' => __('modules.activation.unknown_module'), 'reason' => 'unknown_module'],
            ];
        }

        if ($manifest->type === 'core') {
            return [
                'success' => false,
                'status' => 422,
                'data' => ['message' => __('modules.activation.core_cannot_be_disabled'), 'reason' => 'core_module'],
            ];
        }

        // ADR-821 : jamais un module actif privé d'une dépendance. Sans confirmation explicite de la cascade, refus
        // expliqué (liste des modules qui en dépendent) ; avec cascade, les dépendants sont désactivés d'abord.
        $dependents = ModuleDependencyResolver::activeDependents($company, $key);
        if ($dependents !== [] && ! $cascade) {
            return ['success' => false, 'status' => 409, 'data' => ['message' => __('modules.activation.has_dependents'),
                'reason' => 'has_dependents', 'dependents' => $dependents]];
        }
        if ($dependents !== []) {
            foreach ($dependents as $dep) {
                if ((ModuleRegistry::definitions()[$dep]->type ?? null) === 'core') {
                    return ['success' => false, 'status' => 422, 'data' => ['message' => __('modules.activation.core_dependent'), 'reason' => 'core_dependent', 'dependents' => [$dep]]];
                }
            }
        }

        return null;
    }

    /**
     * Disable a module for a company (remove direct activation).
     *
     * Pipeline:
     *   1. Check module exists and is not core
     *   2. Remove 'direct' reason only
     *   3. Clean up orphans: modules that lost all reasons
     *   4. Cascade-remove 'required' reasons where source is a deactivated module
     *   5. Sync cache for all affected modules
     *
     * @return array{success: bool, status: int, data: array}
     */
    public static function disable(Company $company, string $key, bool $cascade = false): array
    {
        if ($refusal = static::disableRefusal($company, $key, $cascade)) {
            return $refusal;
        }
        $dependents = ModuleDependencyResolver::activeDependents($company, $key);

        $deactivated = [];

        DB::transaction(function () use ($company, $key, $dependents, &$deactivated) {
            foreach ($dependents as $dep) {
                static::removeReason($company, $dep, CompanyModuleActivationReason::REASON_DIRECT);
            }
            // 1. Remove 'direct' reason for this module
            static::removeReason($company, $key, CompanyModuleActivationReason::REASON_DIRECT);

            // 2. Clean up orphans (iterative until stable)
            $deactivated = static::cleanupOrphans($company);

            // 3. Sync cache for all affected modules
            static::syncCache($company, $key);

            foreach ($deactivated as $moduleKey) {
                static::syncCache($company, $moduleKey);
            }
            // ADR-821 : les dépendants désactivés en cascade (raison directe retirée) ont aussi leur cache resynchronisé
            foreach ($dependents as $dep) {
                static::syncCache($company, $dep);
                if (! static::hasAnyReason($company, $dep) && ! in_array($dep, $deactivated, true)) {
                    $deactivated[] = $dep;
                }
            }
        });

        // The requested module may or may not have been deactivated
        // (it could still have other reasons like 'plan' or 'required')
        $wasDeactivated = in_array($key, $deactivated, true)
            || ! static::hasAnyReason($company, $key);

        if ($wasDeactivated && ! in_array($key, $deactivated, true)) {
            $deactivated[] = $key;
        }

        // Dispatch events outside transaction
        foreach ($deactivated as $moduleKey) {
            ModuleDisabled::dispatch($company, $moduleKey);
        }

        return [
            'success' => true,
            'status' => 200,
            'data' => [
                'message' => __('modules.activation.disabled'),
                'deactivated' => $deactivated,
                'modules' => ModuleCatalogReadModel::forCompany($company),
            ],
        ];
    }

    /**
     * Collect all transitive requires for a module (DFS, no duplicates).
     *
     * @return string[] Module keys required transitively
     */
    public static function collectTransitiveRequires(string $moduleKey): array
    {
        return ModuleDependencyResolver::requiresOf($moduleKey); // ADR-821 : une seule résolution
    }

    /**
     * Check if a module has any activation reason.
     */
    public static function hasAnyReason(Company $company, string $moduleKey): bool
    {
        return CompanyModuleActivationReason::where('company_id', $company->id)
            ->where('module_key', $moduleKey)
            ->exists();
    }

    /**
     * Get all activation reasons for a module.
     *
     * @return array<array{reason: string, source_module_key: ?string}>
     */
    public static function reasonsFor(Company $company, string $moduleKey): array
    {
        return CompanyModuleActivationReason::where('company_id', $company->id)
            ->where('module_key', $moduleKey)
            ->get(['reason', 'source_module_key'])
            ->map(fn ($r) => ['reason' => $r->reason, 'source_module_key' => $r->source_module_key])
            ->all();
    }

    // ─── Internal ────────────────────────────────────────────

    private static function addReason(
        Company $company,
        string $moduleKey,
        string $reason,
        ?string $sourceModuleKey = null,
    ): void {
        CompanyModuleActivationReason::firstOrCreate([
            'company_id' => $company->id,
            'module_key' => $moduleKey,
            'reason' => $reason,
            'source_module_key' => $sourceModuleKey,
        ]);
    }

    private static function removeReason(
        Company $company,
        string $moduleKey,
        string $reason,
        ?string $sourceModuleKey = null,
    ): void {
        $query = CompanyModuleActivationReason::where('company_id', $company->id)
            ->where('module_key', $moduleKey)
            ->where('reason', $reason);

        if ($sourceModuleKey !== null) {
            $query->where('source_module_key', $sourceModuleKey);
        } else {
            $query->whereNull('source_module_key');
        }

        $query->delete();
    }

    /**
     * Clean up orphan modules: modules with 0 activation reasons.
     * Iterative: removing a module may orphan modules that depended on it via 'required'.
     *
     * @return string[] Module keys that were deactivated
     */
    private static function cleanupOrphans(Company $company): array
    {
        $deactivated = [];
        $maxIterations = 50; // Safety valve

        for ($i = 0; $i < $maxIterations; $i++) {
            // Find modules that no longer have any activation reason
            $activeModuleKeys = CompanyModuleActivationReason::where('company_id', $company->id)
                ->select('module_key')
                ->distinct()
                ->pluck('module_key')
                ->all();

            // Find 'required' reasons where the source module is no longer active
            $orphanedRequireds = CompanyModuleActivationReason::where('company_id', $company->id)
                ->where('reason', CompanyModuleActivationReason::REASON_REQUIRED)
                ->whereNotNull('source_module_key')
                ->whereNotIn('source_module_key', $activeModuleKeys)
                ->get();

            if ($orphanedRequireds->isEmpty()) {
                break; // No more orphans, stable state reached
            }

            // Remove orphaned 'required' reasons
            foreach ($orphanedRequireds as $orphan) {
                $orphan->delete();
            }

            // Now find modules with 0 reasons left
            $allModulesWithReasons = CompanyModuleActivationReason::where('company_id', $company->id)
                ->select('module_key')
                ->distinct()
                ->pluck('module_key')
                ->all();

            // Modules that had 'required' reasons removed but may now be orphaned
            $affectedKeys = $orphanedRequireds->pluck('module_key')->unique()->all();

            foreach ($affectedKeys as $affectedKey) {
                if (! in_array($affectedKey, $allModulesWithReasons, true)) {
                    $deactivated[] = $affectedKey;
                }
            }
        }

        return $deactivated;
    }

    /**
     * Sync the company_modules cache row from activation_reasons.
     */
    private static function syncCache(Company $company, string $moduleKey): void
    {
        $hasReasons = static::hasAnyReason($company, $moduleKey);

        CompanyModule::updateOrCreate(
            ['company_id' => $company->id, 'module_key' => $moduleKey],
            ['is_enabled_for_company' => $hasReasons],
        );
    }

    /**
     * Check if a module was already active before this transaction.
     * Uses the cache (company_modules) since reasons haven't been synced yet.
     */
    private static function wasAlreadyActive(Company $company, string $moduleKey): bool
    {
        $cm = CompanyModule::where('company_id', $company->id)
            ->where('module_key', $moduleKey)
            ->first();

        return $cm !== null && $cm->is_enabled_for_company;
    }

    /**
     * DFS traversal of requires graph.
     */

    /**
     * ADR-168b: Auto-activate field definitions that are required_by_modules
     * for any of the newly activated modules.
     *
     * Creates FieldActivation rows (enabled=true) for fields that don't already
     * have an activation for this company.
     */
    private static function autoActivateRequiredFields(Company $company, array $activatedModuleKeys): void
    {
        if (empty($activatedModuleKeys)) {
            return;
        }

        // Load all system definitions for company_user scope
        $definitions = FieldDefinition::whereNull('company_id')
            ->where('scope', FieldDefinition::SCOPE_COMPANY_USER)
            ->get();

        foreach ($definitions as $definition) {
            $requiredByModules = $definition->validation_rules['required_by_modules'] ?? [];

            if (empty($requiredByModules)) {
                continue;
            }

            // Check if any activated module matches
            if (empty(array_intersect($activatedModuleKeys, $requiredByModules))) {
                continue;
            }

            // Create activation if not already present
            FieldActivation::firstOrCreate(
                [
                    'company_id' => $company->id,
                    'field_definition_id' => $definition->id,
                ],
                [
                    'enabled' => true,
                    'required_override' => false,
                    'order' => $definition->default_order,
                ],
            );
        }
    }

    /** ADR-970.3 — the feature's displayed name (Platform override, then manifest), never the technical key in a message. */
    public static function label(string $key): string
    {
        $pm = PlatformModule::where('key', $key)->first(['display_name_override', 'name']);

        return (string) ($pm?->display_name_override ?: (ModuleRegistry::definitions()[$key]->name ?? null) ?: $pm?->name ?: $key);
    }
}
