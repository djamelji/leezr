<?php

namespace App\Modules\Platform\Companies\ReadModels;

use App\Core\Models\Company;
use App\Core\Modules\CompanyModule;
use App\Core\Modules\ModuleCatalogReadModel;
use App\Core\Modules\PlatformModule;

/**
 * ADR-962.40 (H5.2a) — why a company sees each module, for Platform only.
 *
 * It reads the SAME server resolution the company receives (ModuleCatalogReadModel) and adds, read-only :
 *  - `basis` : why the right exists (native, activity, historical right, dependency, subscribed option, option on offer,
 *    in service without subscription, free grant, price model not billed yet, higher plan needed, not for this activity, option ended, not available) — no front end computes « included » again ;
 *  - `has_activation_decision` : a company_modules row exists (otherwise the module was never decided) ;
 *  - `alerts` : informative only — they never activate, bill or cancel anything.
 * The company's own payload is untouched.
 */
final class CompanyModuleExplanation
{
    public const ALERTS = ['paid_not_in_service', 'included_but_billed', 'unverified_right', 'never_decided', 'requested_not_effective', 'not_sellable'];

    public static function forCompany(Company $company): array
    {
        $modules = ModuleCatalogReadModel::forCompany($company);
        $decided = CompanyModule::withoutGlobalScopes()->where('company_id', $company->id)->pluck('module_key')->flip();
        $paid = PlatformModule::whereNotNull('addon_pricing')->get()->keyBy('key');
        $plan = \App\Core\Billing\CompanyEntitlements::planKey($company);

        return array_map(function (array $m) use ($decided, $paid, $plan) {
            $hasDecision = $decided->has($m['key']);
            // ADR-962.42 / ADR-989 — a per-employee module in service with no seat contract (historical row, no subscription) or a
            // usage price is not charged ; a seat contract makes it is_subscribed (basis subscribed) ; a flat price of zero is a free grant
            $model = $paid->has($m['key']) ? ($paid[$m['key']]->addon_pricing['pricing_model'] ?? 'flat') : null;
            $billable = in_array($model, ['flat', 'plan_flat'], true);
            $free = $billable && \App\Core\Modules\Pricing\ModuleQuoteCalculator::computeAmount($paid[$m['key']], $plan) <= 0;
            $m['basis'] = self::basis($m, $paid->has($m['key']), $free, $model !== null && ! $billable);
            $m['has_activation_decision'] = $hasDecision;
            $m['alerts'] = self::alerts($m, $hasDecision);

            return $m;
        }, $modules);
    }

    private static function basis(array $m, bool $paidModule, bool $free, bool $unbilledModel): string
    {
        return match (true) {
            $m['entitlement_source'] === 'core' => 'native',
            // ADR-962.42 — a module not on sale that the company does not use is offered by nothing, whatever its price
            $m['commercial_status'] !== 'available' && ! $m['is_active'] => 'not_on_sale',
            // ADR-821 : a paid option of the activity keeps its right only because it is already in service
            $m['entitlement_source'] === 'jobdomain' && $paidModule => 'historical',
            $m['entitlement_source'] === 'jobdomain' => 'activity',
            $m['entitlement_source'] === 'jobdomain_dependency' => 'dependency',
            $m['entitlement_source'] === 'addon' && $m['is_subscribed'] => 'subscribed',
            // ADR-734 : no commercial record at all keeps the right — a zero price is a grant, otherwise it is unverified
            $m['entitlement_source'] === 'addon' && $m['is_active'] && $unbilledModel => 'unbilled_model',
            $m['entitlement_source'] === 'addon' && $m['is_active'] && $free => 'granted_free',
            $m['entitlement_source'] === 'addon' && $m['is_active'] => 'granted',
            $m['entitlement_source'] === 'addon' => 'option',
            $m['entitlement_reason'] === 'plan_required' => 'plan_required',
            $m['entitlement_reason'] === 'incompatible_jobdomain' => 'incompatible',
            $m['entitlement_reason'] === 'addon_inactive' => 'option_ended',
            default => 'not_available',
        };
    }

    private static function alerts(array $m, bool $hasDecision): array
    {
        $byActivity = in_array($m['basis'], ['activity', 'historical', 'dependency'], true);

        return array_values(array_filter([
            $m['is_subscribed'] && ! $m['is_active'] ? 'paid_not_in_service' : null,
            $m['is_subscribed'] && $m['display_state'] === 'included' ? 'included_but_billed' : null,
            // ADR-962.42 — a paid module in service whose right rests on nothing commercial (activation kept by ADR-821 /
            // ADR-734 alone) : to be decided by an administrator, never billed nor switched off from here
            ! $m['is_subscribed'] && in_array($m['basis'], ['historical', 'granted'], true) ? 'unverified_right' : null,
            $byActivity && ! $hasDecision && ! $m['is_active'] ? 'never_decided' : null,
            ($m['activation_state'] ?? null) === 'requested_not_effective' ? 'requested_not_effective' : null,
            $m['commercial_status'] !== 'available' && $m['type'] !== 'core' ? 'not_sellable' : null,
        ]));
    }
}
