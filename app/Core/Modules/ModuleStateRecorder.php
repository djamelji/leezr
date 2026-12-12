<?php

namespace App\Core\Modules;

use App\Core\Models\Company;
use Illuminate\Support\Facades\DB;

/**
 * ADR-965.2 — the CENTRAL record of a company module's effective transitions (inactive → active and back), whatever the
 * cause : direct activation, dependency, plan or jobdomain change, add-on activation / expiry / suspension, company
 * suspension. ModuleGate stays the only source of the effective state (no second state machine) ; this class only DATES
 * its changes in module_automation_states, through ModuleAutomationGuard::observe.
 *
 * Called after commit on every event that can change the right of use (AppServiceProvider), and by a reconciliation every
 * five minutes (modules:record-states) for the changes driven by time alone (a scheduled deactivation that falls due) or by
 * the platform (a module disabled globally). Automations keep observing too : reconciliation, never the only clock.
 */
final class ModuleStateRecorder
{
    public static function recordCompany(Company|int $company): int
    {
        $model = $company instanceof Company ? $company : Company::query()->find($company);
        if ($model === null) {
            return 0;
        }
        $n = 0;
        foreach (array_keys(ModuleRegistry::forScope('company')) as $key) {
            ModuleAutomationGuard::observe((int) $model->id, $key, ModuleGate::isActive($model, $key));
            $n++;
        }

        return $n;
    }

    /**
     * After the current transaction commits (or now, outside one). No static de-duplication : a rolled-back transaction
     * drops its callback, and a long-lived worker must never keep a company marked « already queued ». Recording is
     * idempotent (a second call writes nothing).
     */
    public static function recordAfterCommit(int $companyId): void
    {
        DB::afterCommit(function () use ($companyId) {
            try {
                self::recordCompany($companyId);
            } catch (\Throwable $e) {
                report($e); // the reconciliation dates it within five minutes
            }
        });
    }

    public static function recordAll(): int
    {
        $n = 0;
        Company::query()->orderBy('id')->chunkById(100, function ($companies) use (&$n) {
            foreach ($companies as $company) {
                self::recordCompany($company);
                $n++;
            }
        });

        return $n;
    }
}
