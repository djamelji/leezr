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
 *    in service without subscription, higher plan needed, not for this activity, option ended, not available) — no front end computes « included » again ;
 *  - `has_activation_decision` : a company_modules row exists (otherwise the module was never decided) ;
 *  - `alerts` : informative only — they never activate, bill or cancel anything.
 * The company's own payload is untouched.
 */
final class CompanyModuleExplanation
{
    public const ALERTS = ['paid_not_in_service', 'included_but_billed', 'never_decided', 'requested_not_effective', 'not_sellable'];

    public static function forCompany(Company $company): array
    {
        $modules = ModuleCatalogReadModel::forCompany($company);
        $decided = CompanyModule::withoutGlobalScopes()->where('company_id', $company->id)->pluck('module_key')->flip();
        $paid = PlatformModule::whereNotNull('addon_pricing')->pluck('key')->flip();

        return array_map(function (array $m) use ($decided, $paid) {
            $hasDecision = $decided->has($m['key']);
            $m['basis'] = self::basis($m, $paid->has($m['key']));
            $m['has_activation_decision'] = $hasDecision;
            $m['alerts'] = self::alerts($m, $hasDecision);

            return $m;
        }, $modules);
    }

    private static function basis(array $m, bool $paidModule): string
    {
        return match (true) {
            $m['entitlement_source'] === 'core' => 'native',
            // ADR-821 : a paid option of the activity keeps its right only because it is already in service
            $m['entitlement_source'] === 'jobdomain' && $paidModule => 'historical',
            $m['entitlement_source'] === 'jobdomain' => 'activity',
            $m['entitlement_source'] === 'jobdomain_dependency' => 'dependency',
            $m['entitlement_source'] === 'addon' && $m['is_subscribed'] => 'subscribed',
            // ADR-734 : no commercial record at all keeps the right (admin grant, legacy, free exception)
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
            $byActivity && ! $hasDecision && ! $m['is_active'] ? 'never_decided' : null,
            ($m['activation_state'] ?? null) === 'requested_not_effective' ? 'requested_not_effective' : null,
            $m['commercial_status'] !== 'available' && $m['type'] !== 'core' ? 'not_sellable' : null,
        ]));
    }
}
