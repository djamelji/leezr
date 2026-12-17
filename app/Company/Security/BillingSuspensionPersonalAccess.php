<?php

namespace App\Company\Security;

use App\Core\Billing\CompanyAddonSubscription;
use App\Core\Models\Company;
use App\Core\Modules\EntitlementResolver;
use App\Modules\Workforce\Departures\DepartureAccess;
use Illuminate\Http\Request;

/**
 * BILL-SEAT-01 (Q11) — the personal access to one's own communicable documents survives a COMMERCIAL suspension for
 * non-payment : the dunning suspends the company (status suspended, reason billing) and deactivates its add-ons
 * (deactivation_reason suspension), which would otherwise close everything, payslips included.
 *
 * Opened : only the PERSONAL read-only surface already defined for departed employees (DepartureAccess::personalRequest :
 * GET, the person's own documents, payslips, signed acts, profile, notifications and shell) — never a write, never
 * someone else's data (each route keeps its own permission and perimeter checks after this), never a suspension decided by
 * Platform (reason other than billing), never a module the company does not have (only one cut by the suspension).
 */
final class BillingSuspensionPersonalAccess
{
    public static function companyOpen(Company $company, Request $request): bool
    {
        return $company->isSuspended() && $company->suspension_reason === 'billing' && DepartureAccess::personalRequest($request);
    }

    /** the module gate refused this module : was it cut by the billing suspension only, for a personal read ? */
    public static function moduleOpen(Company $company, Request $request, string $moduleKey): bool
    {
        if (! DepartureAccess::personalRequest($request)) {
            return false;
        }
        if (($company->isSuspended() && $company->suspension_reason !== 'billing')
            || EntitlementResolver::check($company, $moduleKey)['reason'] !== 'addon_inactive') {
            return false;
        }

        return CompanyAddonSubscription::withoutGlobalScopes()->where('company_id', $company->id)->where('module_key', $moduleKey)
            ->where('deactivation_reason', 'suspension')->exists();
    }
}
