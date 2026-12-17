<?php

namespace App\Core\Modules\Pricing;

use App\Core\Billing\CompanyEntitlements;
use App\Core\Models\Company;
use App\Core\Modules\DependencyGraph;
use App\Core\Modules\EntitlementResolver;
use App\Core\Modules\ModuleGate;
use App\Core\Billing\WalletLedger;
use App\Core\Modules\ModuleRegistry;
use App\Core\Modules\PlatformModule;
use InvalidArgumentException;

/**
 * Deterministic module pricing quote calculator.
 *
 * Pipeline:
 *   1. Validate selected keys exist, are company-scope, and globally enabled
 *   2. Check entitlement for each selected module
 *   3. Expand selection via requiresClosure()
 *   4. Only selected modules are billable (addon-priced)
 *   5. Required modules are included (not billed)
 *   6. Compute amounts using flat/plan_flat pricing only
 *   7. Sort lines alphabetically by key for determinism
 *
 * Deterministic: same input → same output.
 */
class ModuleQuoteCalculator
{
    /**
     * Generate a quote for the given company and module selection.
     *
     * @param Company $company The company requesting the quote
     * @param string[] $selectedModuleKeys Module keys explicitly selected by the user
     * @return Quote
     *
     * @throws InvalidArgumentException If a module key is invalid or not available
     */
    public static function quoteForCompany(Company $company, array $selectedModuleKeys): Quote
    {
        $currency = WalletLedger::ensureWallet($company)->currency;

        if (empty($selectedModuleKeys)) {
            return new Quote(
                total: 0,
                currency: $currency,
                lines: [],
                included: [],
            );
        }

        // Deduplicate and sort for determinism
        $selectedModuleKeys = array_unique($selectedModuleKeys);
        sort($selectedModuleKeys);

        $definitions = ModuleRegistry::definitions();
        $companyPlanKey = CompanyEntitlements::planKey($company);

        // 1. Validate all selected keys
        foreach ($selectedModuleKeys as $key) {
            $manifest = $definitions[$key] ?? null;

            if (!$manifest || $manifest->scope !== 'company') {
                throw new InvalidArgumentException(
                    "Module '{$key}' does not exist or is not a company-scope module."
                );
            }

            if (!ModuleGate::isEnabledGlobally($key)) {
                throw new InvalidArgumentException(
                    "Module '{$key}' is not available globally."
                );
            }

            // 2. Check entitlement
            $entitlement = EntitlementResolver::check($company, $key);

            if (!$entitlement['entitled']) {
                throw new InvalidArgumentException(
                    "Module '{$key}' is not available for this company: {$entitlement['reason']}."
                );
            }
        }

        // 3. Expand via requiresClosure
        $allRequiredKeys = [];

        foreach ($selectedModuleKeys as $key) {
            $closure = DependencyGraph::requiresClosure($key);

            foreach ($closure as $reqKey) {
                if (!in_array($reqKey, $selectedModuleKeys, true)) {
                    $allRequiredKeys[$reqKey] = true;
                }
            }
        }

        $requiredKeys = array_keys($allRequiredKeys);
        sort($requiredKeys);

        // 4. Build billable lines (selected modules with addon pricing only)
        $lines = [];
        $total = 0;

        foreach ($selectedModuleKeys as $key) {
            $pm = PlatformModule::where('key', $key)->first();

            if (!$pm || $pm->addon_pricing === null) {
                // No addon pricing → included in plan, no charge
                continue;
            }

            $amount = static::price($pm, $companyPlanKey, $company)->monthlyOrFail($key); // BILL-SEAT-01 (P2) : undetermined → 422
            $manifest = $definitions[$key];

            $lines[] = new QuoteLine(
                key: $key,
                title: $pm->display_name_override ?? $manifest->name,
                amount: $amount,
                pricingModel: $pm->addon_pricing['pricing_model'] ?? 'flat',
            );

            $total += $amount;
        }

        // 5. Build included list (required modules not in selection)
        $included = [];

        foreach ($requiredKeys as $reqKey) {
            $manifest = $definitions[$reqKey] ?? null;

            if (!$manifest) {
                continue;
            }

            $pm = PlatformModule::where('key', $reqKey)->first();

            $included[] = new QuoteIncluded(
                key: $reqKey,
                title: $pm?->display_name_override ?? $manifest->name,
            );
        }

        return new Quote(
            total: $total,
            currency: $currency,
            lines: $lines,
            included: $included,
        );
    }

    /**
     * Compute the MONTHLY amount in cents for a module that has no company to price on (flat, plan_flat).
     *
     * BILL-SEAT-01 (P1) — a price that cannot be determined here (per_seat needs a company to count, usage, tiered,
     * unknown model) is REFUSED with UndeterminedPriceException : it is never read as 0 (« free »). Financial paths
     * use price(), which knows the company.
     */
    public static function computeAmount(PlatformModule $pm, string $companyPlanKey): int
    {
        return static::price($pm, $companyPlanKey)->monthlyOrFail($pm->key);
    }

    /**
     * BILL-SEAT-01 — THE price of a module : positive, legitimate zero, or undetermined (never 0 for undetermined).
     *
     *  - flat, plan_flat : unchanged amounts (same rounding as before) ;
     *  - per_seat : max(0, metric count on $at − included[plan]) × unit price[plan], seeded parameters only, the metric
     *    counted for $company through BusinessMetricRegistry (undetermined without a company, a registered metric, or the
     *    plan's parameters) ;
     *  - any other model : undetermined.
     */
    public static function price(PlatformModule $pm, string $companyPlanKey, ?Company $company = null, ?\Carbon\CarbonImmutable $at = null): ModulePrice
    {
        $addon = $pm->addon_pricing ?? [];
        $params = $addon['pricing_params'] ?? [];
        $model = $addon['pricing_model'] ?? 'flat';

        return match ($model) {
            'flat' => ModulePrice::fixed('flat', (int) round(($params['price_monthly'] ?? 0) * 100)),
            'plan_flat' => ModulePrice::fixed('plan_flat', (int) round(($params[$companyPlanKey] ?? 0) * 100)),
            'per_seat' => static::perSeat($addon['pricing_metric'] ?? null, $params['included'][$companyPlanKey] ?? null,
                $params['overage_unit_price'][$companyPlanKey] ?? null, $company, $at),
            default => ModulePrice::undetermined((string) $model, 'unsupported_model'),
        };
    }

    /**
     * BILL-SEAT-01 — can this module's price be determined for this company, WITHOUT counting (catalogue, commercial
     * authority, activation refusal) : flat/plan_flat always ; per_seat with the plan's parameters, an existing company and
     * a registered metric ; any other model never. A counter that fails at billing time is still caught there.
     */
    public static function determinable(PlatformModule $pm, string $companyPlanKey, ?Company $company, bool $newCompany = false): bool
    {
        $addon = $pm->addon_pricing ?? [];
        $params = $addon['pricing_params'] ?? [];

        return match ($addon['pricing_model'] ?? 'flat') {
            'flat', 'plan_flat' => true,
            'per_seat' => ($company !== null || $newCompany) && is_numeric($params['included'][$companyPlanKey] ?? null)
                && is_numeric($params['overage_unit_price'][$companyPlanKey] ?? null)
                && \App\Core\Billing\Metrics\BusinessMetricRegistry::for($addon['pricing_metric'] ?? null) !== null,
            default => false,
        };
    }

    /**
     * BILL-SEAT-01 — the price for a company that does NOT exist yet (signup, Platform creation) : a per-seat population is
     * 0 by construction (no employee file can exist before the company) — a determined, legitimate zero, never a free
     * grant : the activation records the per-seat contract (AddonBillingListener) and the daily recount bills from there.
     * A metric nobody counts or missing parameters stay undetermined.
     */
    public static function priceForNewCompany(PlatformModule $pm, string $companyPlanKey): ModulePrice
    {
        $addon = $pm->addon_pricing ?? [];
        if (($addon['pricing_model'] ?? 'flat') !== 'per_seat') {
            return static::price($pm, $companyPlanKey);
        }
        if (! static::determinable($pm, $companyPlanKey, null, newCompany: true)) {
            return static::price($pm, $companyPlanKey); // undetermined, with its reason
        }
        $params = $addon['pricing_params'];

        return ModulePrice::perSeat((string) $addon['pricing_metric'], 0, (int) $params['included'][$companyPlanKey],
            (int) round(((float) $params['overage_unit_price'][$companyPlanKey]) * 100), \Carbon\CarbonImmutable::today()->toDateString());
    }

    /**
     * A per-seat price from its terms (catalogue parameters, or a contract's snapshot : $unitCents already in cents when
     * $unitIsCents), counted now or on $at.
     */
    public static function perSeat(?string $metric, mixed $included, mixed $unit, ?Company $company, ?\Carbon\CarbonImmutable $at = null, bool $unitIsCents = false): ModulePrice
    {
        if ($included === null || $unit === null || ! is_numeric($included) || ! is_numeric($unit)) {
            return ModulePrice::undetermined('per_seat', 'params_missing_for_plan', $metric);
        }
        if ($company === null) {
            return ModulePrice::undetermined('per_seat', 'no_company', $metric);
        }
        if (\App\Core\Billing\Metrics\BusinessMetricRegistry::for($metric) === null) {
            return ModulePrice::undetermined('per_seat', 'metric_unregistered', $metric);
        }
        $at = ($at ?? \Carbon\CarbonImmutable::now())->startOfDay();
        $count = \App\Core\Billing\Metrics\BusinessMetricRegistry::count($company, $metric, $at);
        if ($count === null) {
            return ModulePrice::undetermined('per_seat', 'metric_failed', $metric);
        }

        return ModulePrice::perSeat((string) $metric, $count->quantity, (int) $included,
            $unitIsCents ? (int) $unit : (int) round(((float) $unit) * 100), $at->toDateString());
    }
}
