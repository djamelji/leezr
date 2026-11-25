<?php
// C2 — COHERENCE on a MARKED clone, after the browser recipe : contract → planning (zone) → time (timesheet) → payroll
// preparation, for the hire whose regime changes by amendment on 2026-12-01 (35 h full time → 28 h part time) and
// whose establishment changes on 2027-01-01 (Paris → Réunion). Real use cases, one payroll period straddling the change.
use App\Core\Workforce\Employee;
use App\Core\Workforce\PayrollLine;
use App\Core\Workforce\ShiftTime;
use App\Core\Workforce\TimesheetPeriod;
use App\Modules\Workforce\Contract\Amendments\DatedContract;
use App\Modules\Workforce\Contract\RegulatoryContext;

$co = 1;
$hire = (int) (getenv('C2_HIRE') ?: 1218);
$owner = 1;
\App\Core\Tenancy\CompanyContext::runFor($co, function () use ($co, $hire, $owner) {
    $e = Employee::withoutGlobalScopes()->where('company_id', $co)->findOrFail($hire);
    $out = [];
    foreach (['2026-11-20', '2026-12-05', '2027-01-10'] as $d) {
        $c = DatedContract::at($e, $d);
        $ctx = app(RegulatoryContext::class)->at($e, $d);
        $out['contract@'.$d] = ['hours' => (float) $c->weekly_hours, 'basis' => $c->time_basis, 'establishment' => $ctx['establishment']['name'], 'zone' => $ctx['establishment']['timezone']];
    }
    $out['planning zone now (live contract)'] = ShiftTime::employeeZone($co, $hire);

    // time : one timesheet straddling the change, generated, submitted, approved, locked
    $ts = TimesheetPeriod::withoutGlobalScopes()->where('employee_id', $hire)->where('period_start', '2026-11-16')->first()
        ?? app(\App\Modules\Workforce\UseCases\GenerateTimesheetUseCase::class)->execute($co, $hire, '2026-11-16', '2026-12-15');
    if ($ts->status === 'draft') {
        $ts = app(\App\Modules\Workforce\UseCases\SubmitTimesheetUseCase::class)->execute($ts, $owner);
    }
    if ($ts->status === 'submitted') {
        $ts = app(\App\Modules\Workforce\UseCases\ApproveTimesheetUseCase::class)->execute($ts, $owner, 'C2 recette');
    }
    if ($ts->status === 'approved') {
        $ts = app(\App\Modules\Workforce\UseCases\LockTimesheetUseCase::class)->execute($ts, $owner);
    }
    $out['timesheet'] = [$ts->period_start->toDateString(), $ts->period_end->toDateString(), $ts->status];

    // fixture (clone) : the recipe contract was created without pay ; a monthly salary from its start
    $contractId = DatedContract::at($e, '2026-12-05')->id;
    \App\Core\Workforce\CompensationPlan::withoutGlobalScopes()->firstOrCreate(['company_id' => $co, 'contract_id' => $contractId],
        ['compensation_type' => 'monthly', 'base_salary_cents' => 220000, 'currency' => 'EUR', 'pay_frequency' => 'monthly', 'overtime_rate_bps' => 2500, 'effective_from' => '2026-11-01']);

    // payroll preparation on the same period
    $run = \App\Core\Workforce\PayrollRun::withoutGlobalScopes()->where('company_id', $co)->where('period_start', '2026-11-16')->first()
        ?? app(\App\Modules\Workforce\UseCases\CreatePayrollRunUseCase::class)->execute($co, '2026-11-16', '2026-12-15', $owner);
    $run = $run->status === 'draft'
        ? app(\App\Modules\Workforce\UseCases\ComputePayrollUseCase::class)->execute($run, $owner)
        : app(\App\Modules\Workforce\UseCases\RecomputePayrollUseCase::class)->execute($run, $owner);
    $line = PayrollLine::withoutGlobalScopes()->where('payroll_run_id', $run->id)->where('employee_id', $hire)->first();
    $out['payroll line'] = $line ? ['weekly_hours' => $line->compensation_snapshot['weekly_hours'] ?? null, 'work_model' => $line->compensation_snapshot['work_model_key'] ?? null,
        'anomalies' => collect($line->anomalies ?? [])->map(fn ($a) => [$a['type'], $a['severity'], $a['changes'] ?? null])->all()] : 'no line (see run anomalies)';
    if (! $line) {
        $out['run anomalies for the hire'] = collect($run->anomalies ?? [])->where('employee_id', $hire)->pluck('message')->all();
    }
    echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), "\n";
});
