<?php

namespace App\Core\Modules;

use App\Core\Models\Company;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Cadrage F, P0 — the ONE guard of a business automation (scheduled task, queued job, listener) that PRODUCES new
 * business data or actions for a module : it runs only for a company whose module is active (ModuleGate, the activation
 * reasons being the source of truth — never the company_modules cache).
 *
 * Not guarded on purpose (they finish what was already engaged, protect, or keep the law) : applying a signed amendment or
 * a planned departure on its date, consuming an approved leave, expiring a signature request, delivering an already
 * committed notification, an antivirus scan, a retention purge. The inventory lives in ModuleAutomationInventoryTest.
 *
 * Checked at EXECUTION time (never cached). Nothing is deleted. Each check also records what it observed (pause, true
 * resumption) in module_automation_states, so a reactivation restarts delays instead of replaying the backlog (ADR-965.1).
 */
final class ModuleAutomationGuard
{
    /**
     * Never memoized : a long-lived queue worker or listener must see a module deactivated a second ago.
     */
    public static function allows(Company|int $company, string $moduleKey): bool
    {
        $model = $company instanceof Company ? $company : Company::query()->find($company);
        if ($model === null) {
            return false;
        }
        $active = ModuleGate::isActive($model, $moduleKey);
        self::observe((int) $model->id, $moduleKey, $active);

        return $active;
    }

    /**
     * ADR-965.1 — the last TRUE resumption (inactive → active) an automation observed, or null. An automation counts its
     * operational delays from it and never replays, nor notifies, what fell due while the module was off.
     */
    public static function resumedAt(Company|int $company, string $moduleKey): ?CarbonImmutable
    {
        $at = DB::table('module_automation_states')->where('company_id', $company instanceof Company ? $company->id : $company)
            ->where('module_key', $moduleKey)->whereNull('paused_since')->value('resumed_at');

        return $at ? CarbonImmutable::parse($at) : null;
    }

    /** Records a pause once (first inactive sighting) and its end once (first active sighting after it) — atomic, idempotent. */
    public static function observe(int $companyId, string $moduleKey, bool $active): void
    {
        $now = now();
        if (! $active) {
            // a module NEVER activated for the company (no company_modules row, ADR-808) has no backlog to protect
            if (! DB::table('company_modules')->where('company_id', $companyId)->where('module_key', $moduleKey)->exists()) {
                return;
            }
            DB::table('module_automation_states')->insertOrIgnore(['company_id' => $companyId, 'module_key' => $moduleKey, 'paused_since' => $now, 'created_at' => $now, 'updated_at' => $now]);
            DB::table('module_automation_states')->where('company_id', $companyId)->where('module_key', $moduleKey)->whereNull('paused_since')
                ->update(['paused_since' => $now, 'updated_at' => $now]);

            return;
        }
        // a module never seen paused has no row : nothing to write on the hot path
        DB::table('module_automation_states')->where('company_id', $companyId)->where('module_key', $moduleKey)->whereNotNull('paused_since')
            ->update(['paused_since' => null, 'resumed_at' => $now, 'updated_at' => $now]);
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
