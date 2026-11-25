<?php
// C2.1 — COHERENCE (marked clone, after the browser recipe) : the convention and the population each engine uses for
// the driver and the operations manager (planning / working-time rules, timesheet, payroll preparation and calculation).
use App\Core\Models\Company;
use App\Core\Workforce\Conventions\ApplicableConvention;
use App\Core\Workforce\Conventions\ConventionPopulation;
use App\Core\Workforce\Employee;
use App\Core\Workforce\PayrollLine;
use App\Core\Workforce\Services\PayrollRuleResolver;
use App\Core\Workforce\Services\WorkforceRuleResolver;
use App\Core\Workforce\TimesheetPeriod;
use App\Modules\Workforce\Contract\Amendments\DatedContract;

$co = 1;
$owner = 1;
$ids = ['livreur' => 1218, 'exploitation' => 1220, 'depot' => 14];
\App\Core\Tenancy\CompanyContext::runFor($co, function () use ($co, $owner, $ids) {
    $company = Company::query()->find($co);
    $out = [];
    foreach ($ids as $label => $id) {
        $e = Employee::withoutGlobalScopes()->where('company_id', $co)->findOrFail($id);
        $c = DatedContract::at($e, '2026-11-20');
        $app = ApplicableConvention::resolve($company, $c);
        // planning / working time : the engine the shift validator and the timesheet use
        $wt = app(WorkforceRuleResolver::class)->resolveWorkTimeRules($company, \Illuminate\Support\Carbon::parse('2026-11-20'), $c);
        $daily = collect($wt['daily_hours_max']['chain'] ?? [])->firstWhere('layer', 'convention');
        $out[$label] = ['convention' => [$app['id'], $app['origin']], 'population' => ConventionPopulation::profile($c),
            'daily_hours_max (planning)' => ['value' => $wt['daily_hours_max']['value'] ?? null, 'source' => $wt['daily_hours_max']['source'] ?? null,
                'convention layer' => $daily ? ['value' => $daily['value'], 'discarded' => $daily['discarded'] ?? null, 'verdict' => $daily['population']['verdict'] ?? null] : 'not concerned']];
    }

    // payroll preparation : November, driver + operations manager (fixture pay, locked timesheets)
    foreach (['livreur', 'exploitation'] as $label) {
        $e = Employee::withoutGlobalScopes()->findOrFail($ids[$label]);
        $contractId = DatedContract::at($e, '2026-11-20')->id;
        \App\Core\Workforce\CompensationPlan::withoutGlobalScopes()->firstOrCreate(['company_id' => $co, 'contract_id' => $contractId],
            ['compensation_type' => 'monthly', 'base_salary_cents' => 250000, 'currency' => 'EUR', 'pay_frequency' => 'monthly', 'overtime_rate_bps' => 2500, 'effective_from' => '2026-11-01']);
        $ts = TimesheetPeriod::withoutGlobalScopes()->where('employee_id', $e->id)->where('period_start', '2026-11-01')->first()
            ?? app(\App\Modules\Workforce\UseCases\GenerateTimesheetUseCase::class)->execute($co, $e->id, '2026-11-01', '2026-11-30');
        foreach ([['draft', \App\Modules\Workforce\UseCases\SubmitTimesheetUseCase::class, [$owner]], ['submitted', \App\Modules\Workforce\UseCases\ApproveTimesheetUseCase::class, [$owner, 'C2.1']], ['approved', \App\Modules\Workforce\UseCases\LockTimesheetUseCase::class, [$owner]]] as [$st, $uc, $args]) {
            if ($ts->status === $st) {
                $ts = app($uc)->execute($ts, ...$args);
            }
        }
    }
    $run = \App\Core\Workforce\PayrollRun::withoutGlobalScopes()->where('company_id', $co)->where('period_start', '2026-11-01')->where('period_end', '2026-11-30')->first()
        ?? app(\App\Modules\Workforce\UseCases\CreatePayrollRunUseCase::class)->execute($co, '2026-11-01', '2026-11-30', $owner);
    $run = $run->status === 'draft' ? app(\App\Modules\Workforce\UseCases\ComputePayrollUseCase::class)->execute($run, $owner)
        : app(\App\Modules\Workforce\UseCases\RecomputePayrollUseCase::class)->execute($run, $owner);
    foreach (['livreur', 'exploitation'] as $label) {
        $line = PayrollLine::withoutGlobalScopes()->where('payroll_run_id', $run->id)->where('employee_id', $ids[$label])->first();
        $snap = $line?->compensation_snapshot ?? [];
        $cc = app(PayrollRuleResolver::class)->snapshotWithCC('FR', \Illuminate\Support\Carbon::parse('2026-11-30'), $snap['convention']['id'] ?? null, $co, $snap['population_profile'] ?? null);
        $out['payroll '.$label] = ['frozen convention' => [$snap['convention']['id'] ?? null, $snap['convention']['origin'] ?? null], 'frozen population' => $snap['population_profile'] ?? null,
            'convention rules applied' => collect($cc['convention_collective']['rules_applied'] ?? [])->pluck('rule_key')->all(),
            'convention rules discarded' => collect($cc['convention_collective']['rules_discarded'] ?? [])->map(fn ($d) => [$d['rule_key'], $d['reason']])->all()];
    }
    echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), "\n";
});
