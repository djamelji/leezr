<?php

namespace App\Core\Modules;

use App\Core\Models\Company;

/**
 * Cadrage F, P0 — the ONE guard of a business automation (scheduled task, queued job, listener) that PRODUCES new
 * business data or actions for a module : it runs only for a company whose module is active (ModuleGate, the activation
 * reasons being the source of truth — never the company_modules cache).
 *
 * Not guarded on purpose (they finish what was already engaged, protect, or keep the law) : applying a signed amendment or
 * a planned departure on its date, consuming an approved leave, expiring a signature request, delivering an already
 * committed notification, an antivirus scan, a retention purge. The inventory lives in ModuleAutomationInventoryTest.
 *
 * Checked at EXECUTION time (never cached). Nothing is deleted.
 */
final class ModuleAutomationGuard
{
    /**
     * Never memoized : a long-lived queue worker or listener must see a module deactivated a second ago.
     */
    public static function allows(Company|int $company, string $moduleKey): bool
    {
        $model = $company instanceof Company ? $company : Company::query()->find($company);

        return $model !== null && ModuleGate::isActive($model, $moduleKey);
    }

    /**
     * @param  iterable<int|string>  $companyIds
     * @return list<int> the companies of the list whose module is active
     */
    public static function filterCompanyIds(string $moduleKey, iterable $companyIds): array
    {
        $out = [];
        foreach ($companyIds as $id) {
            if (self::allows((int) $id, $moduleKey)) {
                $out[] = (int) $id;
            }
        }

        return $out;
    }
}
