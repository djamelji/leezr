<?php

namespace App\Console\Commands;

use App\Core\Models\Company;
use App\Modules\Workforce\Absences\AbsenceFileService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Finalisation 2 (ADR-908) — supporting documents of absences : reminder before the deadline, LATE at the deadline
 * (never an unjustified absence : that is a decision), HR told. ISOLATED command (never the global scheduler on a
 * recipe / local base) ; idempotent ; it catches up after an outage (every past deadline is processed once).
 */
class WorkforceAbsenceJustificationsCommand extends Command
{
    protected $signature = 'workforce:absence-justifications {--company= : one company id} {--apply : really write (default : simulation)}
        {--confirm-database= : with --apply outside a marked clone, the exact live database name}';

    protected $description = 'Supporting documents of absences : reminders and late deadlines (simulation by default, never the global scheduler)';

    public function handle(AbsenceFileService $files): int
    {
        if (! \App\Core\System\SchemaGate::ready('absences')) {
            $this->warn('Absence files not migrated yet : nothing to do.');

            return self::SUCCESS;
        }
        if ($this->option('apply')) { // the same guard as the presence detection : a marked clone, or the live base named explicitly
            $verdict = app(\App\Console\Recipe\RecipeDatabaseGuard::class)->authorizeMaintenance($this->getName(), $this->option('confirm-database'));
            if (! $verdict['allowed']) {
                $this->error('Refused : '.implode(' ; ', $verdict['reasons']));

                return self::FAILURE;
            }
        }
        $now = CarbonImmutable::now();
        $rows = [];
        foreach (Company::query()->when($this->option('company'), fn ($q, $id) => $q->where('id', $id))->get() as $company) {
            if (! $this->option('apply')) {
                $n = \App\Core\Workforce\LeaveRequest::withoutGlobalScopes()->where('company_id', $company->id)->where('justification_status', 'expected')
                    ->whereNotNull('justification_due_at')->where('justification_due_at', '<=', $now)->count();
                $rows[] = [$company->id, 'simulation', $n, '—'];

                continue;
            }
            $r = $files->sweep($company, $now);
            $rows[] = [$company->id, 'apply', $r['late'], $r['reminded']];
        }
        $this->table(['company', 'mode', 'late', 'reminded'], $rows);

        return self::SUCCESS;
    }
}
