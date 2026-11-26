<?php

namespace App\Modules\Workforce\Payroll;

use App\Core\Audit\AuditLogger;
use App\Core\Models\User;
use App\Core\Workforce\Employee;
use App\Core\Workforce\PayrollRun;
use App\Core\Workforce\TimesheetPeriod;
use App\Modules\Workforce\UseCases\GenerateTimesheetUseCase;
use App\Modules\Workforce\UseCases\LockTimesheetUseCase;

/**
 * ADR-910 R0 — completing a payroll period without 220 manual operations, and never by a note :
 *  - a NAMED exclusion (person, reason from a closed list, written note, author, date — audited), only for a person
 *    without a prepared line, only while the period is neither validated nor exported ;
 *  - generation of the draft timesheets of the days nobody covers (one sheet per uncovered range of the period) —
 *    approval stays the manager's decision ;
 *  - locking, for payroll, of the APPROVED sheets that cover the period (one action instead of one per person).
 */
final class PayrollPreparationService
{
    public function exclude(PayrollRun $run, User $actor, int $employeeId, string $reason, string $note): PayrollRun
    {
        $this->assertOpen($run);
        if (! in_array($reason, PayrollPopulation::EXCLUSION_REASONS, true) || mb_strlen(trim($note)) < 5) {
            throw new \DomainException(__('payroll_population.exclusion_unknown'));
        }
        $person = collect(PayrollPopulation::summary($run)['people'])->firstWhere('employee_id', $employeeId);
        if (! $person) {
            throw new \DomainException(__('payroll_population.exclusion_unknown'));
        }
        if (in_array($person['state'], ['calculated', 'blocked'], true)) {
            throw new \DomainException(__('payroll_population.exclusion_only_missing'));
        }
        $meta = $run->metadata ?? [];
        $meta['exclusions'][$employeeId] = ['reason' => $reason, 'note' => trim($note), 'by' => $actor->id, 'at' => now()->toIso8601String()];
        $run->metadata = $meta;
        $run->save();
        $this->audit($run, $actor, 'payroll_run.employee_excluded', ['employee_id' => $employeeId, 'reason' => $reason, 'note' => trim($note)]);

        return $run;
    }

    public function unexclude(PayrollRun $run, User $actor, int $employeeId): PayrollRun
    {
        $this->assertOpen($run);
        $meta = $run->metadata ?? [];
        unset($meta['exclusions'][$employeeId]);
        $run->metadata = $meta;
        $run->save();
        $this->audit($run, $actor, 'payroll_run.employee_exclusion_removed', ['employee_id' => $employeeId]);

        return $run;
    }

    /** Draft timesheets for the uncovered days of the missing people ; returns the number generated. */
    public function generateMissing(PayrollRun $run, User $actor): int
    {
        $this->assertOpen($run);
        $n = 0;
        foreach (PayrollPopulation::expected($run) as $e) {
            if (! $e->isSalaried() && \App\Core\System\SchemaGate::ready('acts')) {
                continue;
            }
            $src = PayrollTimeSource::for($e, $run->period_start->toDateString(), $run->period_end->toDateString());
            foreach ($src['free'] as $r) {
                try {
                    app(GenerateTimesheetUseCase::class)->execute((int) $run->company_id, (int) $e->id, $r['from'], $r['to']);
                    $n++;
                } catch (\DomainException $x) {
                    // an overlapping sheet in another state exists : it is listed as « pending » in the population
                    logger()->info('[payroll.prepare] sheet not generated', ['employee_id' => $e->id, 'range' => $r, 'reason' => $x->getMessage()]);
                }
            }
        }
        $this->audit($run, $actor, 'payroll_run.timesheets_generated', ['count' => $n]);

        return $n;
    }

    /** Lock, for payroll, the APPROVED sheets overlapping the period ; returns the number locked. */
    public function lockApproved(PayrollRun $run, User $actor): int
    {
        $this->assertOpen($run);
        $ids = PayrollPopulation::expected($run)->pluck('id');
        $n = 0;
        TimesheetPeriod::withoutGlobalScopes()->where('company_id', $run->company_id)->whereIn('employee_id', $ids)
            ->where('status', TimesheetPeriod::STATUS_APPROVED)
            ->whereDate('period_start', '<=', $run->period_end->toDateString())->whereDate('period_end', '>=', $run->period_start->toDateString())
            ->get()->each(function (TimesheetPeriod $p) use ($actor, &$n) {
                app(LockTimesheetUseCase::class)->execute($p, (int) $actor->id);
                $n++;
            });
        $this->audit($run, $actor, 'payroll_run.timesheets_locked', ['count' => $n]);

        return $n;
    }

    private function assertOpen(PayrollRun $run): void
    {
        if (! in_array($run->status, [PayrollRun::STATUS_DRAFT, PayrollRun::STATUS_COMPUTED], true)) {
            throw new \DomainException(__('payroll_population.exclusion_status'));
        }
    }

    private function audit(PayrollRun $run, User $actor, string $action, array $meta): void
    {
        app(AuditLogger::class)->logCompany(companyId: (int) $run->company_id, action: $action, targetType: 'payroll_run', targetId: (string) $run->id,
            options: ['actorId' => $actor->id, 'metadata' => ['category' => 'workforce.payroll'] + $meta]);
    }
}
