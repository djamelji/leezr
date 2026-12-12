<?php

namespace App\Console\Commands;

use App\Core\Models\Company;
use App\Modules\Workforce\Absences\AbsenceFileService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * ADR-910 R3 (GA-12) — the SCHEDULED execution of the supporting-documents deadlines (reminder at 3/4, LATE at the
 * deadline, HR told) : same engine as the isolated `workforce:absence-justifications` (AbsenceFileService::sweep),
 * idempotent, catching up after an outage. Run by the platform scheduler only where the scheduler runs (DEV / PROD) ;
 * monitored like every task (ScheduledTaskRegistry + SchedulerInstrumentation : last run, late, failure). Never
 * started by hand on a local base : the isolated command (simulation by default, guarded) is there for that.
 */
class WorkforceSweepAbsenceJustificationsCommand extends Command
{
    protected $signature = 'workforce:sweep-absence-justifications';

    protected $description = 'Scheduled : supporting-document reminders and late deadlines of absences (idempotent)';

    public function handle(AbsenceFileService $files): int
    {
        if (! \App\Core\System\SchemaGate::ready('absences')) {
            $this->warn('Absence files not migrated yet : nothing to do.');

            return self::SUCCESS;
        }
        $now = CarbonImmutable::now();
        [$late, $reminded] = [0, 0];
        foreach (Company::query()->get() as $company) {
            if (! \App\Core\Modules\ModuleAutomationGuard::allows($company, 'workforce')) { // Cadrage F P0 : no late mark nor reminder for an inactive module
                continue;
            }
            $r = $files->sweep($company, $now, \App\Core\Modules\ModuleAutomationGuard::resumedAt($company, 'workforce'));
            $late += $r['late'];
            $reminded += $r['reminded'];
        }
        $this->info("late={$late} reminded={$reminded}");

        return self::SUCCESS;
    }
}
