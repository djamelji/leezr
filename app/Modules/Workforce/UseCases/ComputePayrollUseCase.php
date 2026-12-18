<?php

namespace App\Modules\Workforce\UseCases;

use App\Core\Audit\AuditLogger;
use App\Core\Modules\ModuleGate;
use App\Core\Policies\CompanyPolicyResolver;
use App\Core\Workforce\CompensationPlan;
use App\Core\Workforce\Employee;
use App\Core\Workforce\LeaveType;
use App\Core\Workforce\PayrollLine;
use App\Core\Workforce\PayrollRun;
use App\Core\Workforce\TimesheetPeriod;
use Illuminate\Support\Facades\DB;

class ComputePayrollUseCase
{
    public function execute(PayrollRun $run, int $actorId): PayrollRun
    {
        // Guard: status must be draft
        if ($run->status !== PayrollRun::STATUS_DRAFT) {
            throw new \DomainException(__('workforce_errors.cannot_compute_payrollrun_status_is_expected_draft', ['p1' => $run->status]));
        }

        // Guard: module enabled
        if (! ModuleGate::isEnabledGlobally('workforce_payroll')) {
            throw new \DomainException(__('workforce_errors.module_workforce_payroll_is_not_enabled_for'));
        }

        DB::transaction(function () use ($run, $actorId) {
            // Lock the PayrollRun row
            $run = PayrollRun::withoutGlobalScopes()->where('company_id', $run->company_id)->lockForUpdate()->findOrFail($run->id);
            if ($run->status !== PayrollRun::STATUS_DRAFT) {
                throw new \DomainException(__('workforce_errors.cannot_compute_payrollrun_status_is_expected_draft', ['p1' => $run->status]));
            }

            // Delete existing lines (for recompute scenario via draft)
            $run->lines()->delete();

            // ADR-910 R0 (GA-01) — the EXPECTED population : employment overlapping the period (leavers of the month included)
            $employees = \App\Modules\Workforce\Payroll\PayrollPopulation::expected($run);

            $runAnomalies = [];
            $payFrequencies = [];
            $guard = app(\App\Modules\Workforce\Services\WorkModelPayrollGuard::class);
            $ruleResolver = app(\App\Core\Workforce\Services\WorkforceRuleResolver::class);
            $coreCompany = \App\Core\Models\Company::withoutGlobalScopes()->find($run->company_id);

            foreach ($employees as $employee) {
                // Lot 1 — an independent / contractor invoices services : never a salary line (their approved acts are
                // exported as services to settle) ; said, never silent
                if (\App\Core\System\SchemaGate::ready('acts') && ! $employee->isSalaried()) {
                    // ADR-910 R6 (GA-19) — a status incoherent with the contract is never guessed : neither a salary line
                    // nor an independent's exclusion, the person stays missing until the status is confirmed
                    $runAnomalies[] = $employee->workerStatus() === 'to_confirm'
                        ? ['type' => 'worker_status_to_confirm', 'severity' => 'error', 'employee_id' => $employee->id, 'employee_name' => $employee->full_name,
                            'worker_status' => $employee->worker_status, 'message' => __('acts.status_to_confirm')]
                        : ['type' => 'not_salaried', 'severity' => 'info', 'employee_id' => $employee->id, 'employee_name' => $employee->full_name,
                            'worker_status' => $employee->worker_status, 'message' => __('acts.payroll_not_salaried')];
                    continue;
                }
                // ADR-910 R0 (GA-02) — EVERY locked timesheet covering the period (weekly, monthly, across two months),
                // day by day ; an uncovered or not yet locked day is reported with its exact ranges, never guessed
                $source = \App\Modules\Workforce\Payroll\PayrollTimeSource::for($employee, $run->period_start->toDateString(), $run->period_end->toDateString());
                if ($source['status'] === 'not_employed') {
                    continue;
                }
                $timesheet = $source['aggregate'];

                if (! $timesheet) {
                    // ADR-826 : the reason depends on the work model (a days-based package is not « no work »)
                    $missing = $guard->missingTimesheetAnomaly($employee->currentContract);
                    $ranges = collect($source['uncovered'])->map(fn ($r) => $r['from'] === $r['to'] ? $r['from'] : $r['from'].' → '.$r['to'])->implode(', ');
                    $runAnomalies[] = array_merge($missing, [
                        'severity' => 'error',
                        'employee_id' => $employee->id,
                        'employee_name' => $employee->full_name,
                        'message' => __('payroll_population.timesheet_missing', ['ranges' => $ranges]).' '.__('payroll_population.timesheet_missing_action'),
                        'uncovered' => $source['uncovered'],
                        'pending' => $source['pending'],
                    ]);
                    continue;
                }

                // Find active CompensationPlan via contract — C2 : the contract as it stands at the end of the period
                $contract = \App\Modules\Workforce\Contract\Amendments\DatedContract::at($employee, $run->period_end);
                $compensation = null;

                if ($contract) {
                    $compensation = CompensationPlan::withoutGlobalScopes()
                        ->where('contract_id', $contract->id)
                        ->where('company_id', $run->company_id)
                        ->activeAt($run->period_end)
                        ->first();
                }

                if (! $compensation) {
                    $runAnomalies[] = [
                        'type' => PayrollRun::ANOMALY_MISSING_COMPENSATION,
                        'severity' => 'error',
                        'employee_id' => $employee->id,
                        'employee_name' => $employee->full_name,
                        'message' => __('payroll_population.no_compensation'),
                    ];
                    continue;
                }

                // Separate paid/unpaid leave from timesheet lines
                $timesheetLines = $timesheet->lines;

                // ADR-826 : never prepare a line the engine would compute wrongly for this work model
                $reference = $coreCompany ? ($ruleResolver->resolveWorkTimeRules($coreCompany, \Illuminate\Support\Carbon::parse($run->period_end), $contract)['weekly_hours_reference']['value'] ?? null) : null;
                $exclusion = $guard->assess($contract, $compensation->compensation_type ?? 'monthly', (int) $timesheet->total_overtime_minutes,
                    $timesheetLines, is_numeric($reference) ? (float) $reference : null);
                // ADR-925 — complementary hours ARE counted by the C4 engine (validated scale, else « to decide ») : a part-time
                // line is prepared once the company counts with it ; the legacy computation keeps refusing it
                if ($exclusion && $exclusion['type'] === PayrollRun::ANOMALY_PART_TIME_HOURS_BEYOND_CONTRACT
                    && \App\Modules\Workforce\Counting\CountingSwitch::modeAt((int) $run->company_id, \Carbon\Carbon::parse($run->period_start)->toDateString()) === 'c4') {
                    $exclusion = null;
                }
                if ($exclusion) {
                    $runAnomalies[] = array_merge(['severity' => 'error', 'employee_id' => $employee->id, 'employee_name' => $employee->full_name], $exclusion);
                    continue;
                }
                // C2.3.1 — a contract DECLARING a days package whose eligibility the Market does not establish : its counting
                // is unknown (neither days nor hours by default) → the line is refused, never computed on a guess
                $periodEnd = \Carbon\Carbon::parse($run->period_end)->toDateString();
                if (($timesheet->counting ?? null) === 'unknown'
                    || (\App\Modules\Workforce\Time\Policies\TimePolicyResolver::at($employee, $periodEnd)['counting'] ?? 'hours') === 'unknown') {
                    $runAnomalies[] = ['severity' => 'error', 'employee_id' => $employee->id, 'employee_name' => $employee->full_name,
                        'type' => 'counting_unknown', 'message' => __('time_policy.payroll_counting_unknown'), 'work_model' => $contract?->work_model_key];
                    continue;
                }

                // Track pay frequencies
                $payFrequencies[] = $compensation->pay_frequency;
                $paidLeaveHundredths = 0;
                $unpaidLeaveHundredths = 0;
                $totalLeaveMinutes = 0;

                $isPaidType = function (?string $code) use ($run): bool {
                    return $code ? (bool) (LeaveType::withoutGlobalScopes()->where('company_id', $run->company_id)->where('code', $code)->first()?->is_paid ?? false) : false;
                };
                foreach ($timesheetLines as $tsLine) {
                    // final recipe F07 — an absence AT HOURS on a worked day (« Tuesday afternoon ») is not a leave day : it was
                    // dropped from payroll ; it now counts as the share of the day's planned time it removes, paid or not by its type
                    if (! $tsLine->is_leave_day) {
                        $partialMinutes = (int) ($tsLine->leave_minutes ?? 0);
                        if ($partialMinutes > 0) {
                            $planned = (int) ($tsLine->planned_minutes ?? 0);
                            $share = $planned > 0 ? (int) round(min(1, $partialMinutes / $planned) * 100) : 0;
                            if ($isPaidType($tsLine->leave_type_code)) {
                                $paidLeaveHundredths += $share;
                            } else {
                                $unpaidLeaveHundredths += $share;
                            }
                            $totalLeaveMinutes += $partialMinutes;
                        }

                        continue;
                    }

                    $snapshot = $tsLine->source_snapshot ?? [];
                    $leaveRequests = $snapshot['leave_requests'] ?? [];

                    foreach ($leaveRequests as $lr) {
                        // final recipe F07 — the sheet's snapshot writes « type_code » : read as « leave_type_code » only, the type
                        // was never found and EVERY absence (paid leave included) was counted unpaid, then deducted
                        $leaveTypeCode = $lr['leave_type_code'] ?? $lr['type_code'] ?? null;
                        $daysHundredths = $lr['days_hundredths'] ?? 0;

                        $isPaid = false;
                        if ($leaveTypeCode) {
                            $leaveType = LeaveType::withoutGlobalScopes()
                                ->where('company_id', $run->company_id)
                                ->where('code', $leaveTypeCode)
                                ->first();
                            $isPaid = $leaveType?->is_paid ?? false;
                        }

                        if ($isPaid) {
                            $paidLeaveHundredths += $daysHundredths;
                        } else {
                            $unpaidLeaveHundredths += $daysHundredths;
                        }
                    }

                    $totalLeaveMinutes += $tsLine->leave_minutes ?? 0;
                }

                $totalLeaveHundredths = $paidLeaveHundredths + $unpaidLeaveHundredths;

                // Line anomalies
                $lineAnomalies = [];
                if ($source['across']) {
                    $lineAnomalies[] = ['type' => 'week_across_periods', 'severity' => 'info', 'message' => __('payroll_population.week_across_periods'), 'timesheets' => $timesheet->ids];
                }

                // C2 : a regime change inside the period is signalled (the split computation belongs to C4 / D06)
                $regimeChanges = \App\Modules\Workforce\Contract\Amendments\DatedContract::regimeChanges($employee, \Carbon\Carbon::parse($run->period_start)->toDateString(), \Carbon\Carbon::parse($run->period_end)->toDateString());
                if ($regimeChanges !== []) {
                    $lineAnomalies[] = [
                        'type' => 'regime_changed_in_period',
                        'severity' => 'info',
                        'message' => __('workforce_errors.payroll_regime_changes'),
                        'changes' => $regimeChanges,
                    ];
                }

                if ($timesheet->anomaly_count > 0) {
                    $lineAnomalies[] = [
                        'type' => PayrollRun::ANOMALY_TIMESHEET_HAS_ERRORS,
                        'severity' => 'warning',
                        'message' => __('workforce_errors.payroll_timesheet_anomalies', ['p1' => $timesheet->anomaly_count]),
                    ];
                }

                // C2.3 — a contract counted in DAYS : worked days (fractions), never hours nor hourly overtime
                $daysCounting = in_array($timesheet->counting ?? null, ['days', 'mixed'], true);
                $workedDaysCounted = $daysCounting ? (float) $timesheetLines->sum(fn ($l) => (float) ($l->day_fraction ?? 0)) : null;
                if ($daysCounting && $workedDaysCounted <= 0) {
                    $lineAnomalies[] = ['type' => 'zero_worked_days', 'severity' => 'warning', 'message' => __('time_policy.payroll_zero_days')];
                }
                if (($timesheet->counting ?? null) === 'mixed') {
                    $lineAnomalies[] = ['type' => 'counting_changed', 'severity' => 'warning', 'message' => __('time_policy.payroll_mixed_counting')];
                }

                // C4 (ADR-908 Lot 5) — a Company SWITCHED to the new counting (dated, after a simulation) : overtime and
                // complementary hours come from the engine (validated rules only, with their origin) ; otherwise the
                // legacy computation below is unchanged (no silent change for anyone)
                $periodFrom = \Carbon\Carbon::parse($run->period_start)->toDateString();
                $periodTo = \Carbon\Carbon::parse($run->period_end)->toDateString();
                $c4 = ! $daysCounting && \App\Modules\Workforce\Counting\CountingSwitch::modeAt((int) $run->company_id, $periodFrom) === 'c4'
                    ? app(\App\Modules\Workforce\Counting\TimeCountingEngine::class)->forPeriod($employee, $periodFrom, $periodTo) : null;
                $c4Tranches = $c4 ? array_merge(...array_map(fn ($w) => array_merge(
                    array_map(fn ($t) => $t + ['kind' => 'overtime'], $w['overtime']['tranches'] ?? []),
                    array_map(fn ($t) => $t + ['kind' => 'complementary'], $w['complementary']['tranches'] ?? [])), $c4['weeks'])) : [];
                $c4Unrated = (int) array_sum(array_map(fn ($t) => $t['rate_bps'] === null ? $t['minutes'] : 0, $c4Tranches));
                if ($c4 && $c4['status'] !== 'computed' && $c4['status'] !== 'not_applicable') {
                    $lineAnomalies[] = ['type' => 'counting_unverifiable', 'severity' => 'warning', 'reasons' => $c4['reasons'], 'message' => __('counting.payroll_unverifiable', ['reasons' => implode(', ', $c4['reasons'])])];
                }
                // ADR-924/925 — night / Sunday / public-holiday minutes : a validated rate → valued below (premium only, the
                // hours themselves are already in the base) ; « none » (a validated rule says no premium applies) → nothing ;
                // unknown → a quantity TO DECIDE (blocking, never exported as final, never an assumed rate)
                $premiumParts = [];
                foreach (['night', 'sunday', 'holiday'] as $kind) {
                    $pr = $c4['totals'][$kind] ?? null;
                    if (! $c4 || ! $pr || $pr['minutes'] <= 0 || $pr['status'] === 'none') {
                        continue;
                    }
                    if ($pr['status'] === 'rest_due') { // ADR-928 : a rest owed (convention), said with its minutes — no amount, no block
                        $lineAnomalies[] = ['type' => 'night_rest_due', 'severity' => 'info', 'kind' => $kind, 'minutes' => $pr['minutes'], 'rest_minutes' => $pr['rest_minutes'],
                            'message' => __('time_policy.payroll_night_rest_due', ['hours' => round($pr['rest_minutes'] / 60, 2)])];

                        continue;
                    }
                    if ($pr['status'] === 'computed') {
                        $premiumParts[$kind] = ['minutes' => $pr['minutes'], 'tranches' => $pr['tranches'] ?? [['rate_bps' => (int) $pr['rate_bps'], 'minutes' => $pr['minutes']]], 'origin' => $pr['origin']];
                    } else {
                        $lineAnomalies[] = ['type' => 'premium_rate_not_established', 'severity' => 'warning', 'kind' => $kind, 'minutes' => $pr['minutes'], 'rate_bps' => null, 'priority' => true,
                            'reason' => $pr['reason'] ?? ($pr['origin']['status'] ?? null),
                            'message' => __('time_policy.payroll_premium_rate_missing', ['hours' => round($pr['minutes'] / 60, 2), 'kind' => __('time_policy.premium_kind.'.$kind)])];
                    }
                }
                // PAY-FIX-PREM — legacy counting : the Sunday / public-holiday minutes MEASURED by the timesheet were silently
                // dropped (no premium, no mention). Without a rule they are a quantity TO DECIDE, never a zero amount ; the
                // night minutes cannot even be measured without a night window : said, never read as « 0 h of night ».
                if (! $c4 && ! $daysCounting) {
                    foreach (['sunday' => 'sunday_minutes', 'holiday' => 'holiday_minutes'] as $kind => $metaKey) {
                        $m = (int) $timesheetLines->sum(fn ($l) => (int) (($l->metadata ?? [])[$metaKey] ?? 0));
                        if ($m > 0) {
                            $lineAnomalies[] = ['type' => 'premium_rate_not_established', 'severity' => 'warning', 'kind' => $kind, 'minutes' => $m, 'rate_bps' => null, 'priority' => true,
                                'reason' => 'rule_missing', 'message' => __('time_policy.payroll_premium_rate_missing', ['hours' => round($m / 60, 2), 'kind' => __('time_policy.premium_kind.'.$kind)])];
                        }
                    }
                    $worked = $timesheetLines->filter(fn ($l) => (int) $l->worked_minutes > 0);
                    if ($worked->isNotEmpty() && $worked->contains(fn ($l) => (($l->metadata ?? [])['night_window'] ?? null) === null)) {
                        $lineAnomalies[] = ['type' => 'night_not_measured', 'severity' => 'info', 'kind' => 'night', 'minutes' => null, 'reason' => 'night_window_missing',
                            'message' => __('time_policy.payroll_night_not_measured')];
                    }
                }
                // C2.3.1 / ADR-910 R1.1 — hours no validated rule values (beyond the INHERITED daily threshold, or a C4 tranche
                // without validated rate) : kept as a QUANTITY, never valued, never turned into unpaid hours — the line is
                // blocked until an explicit decision on that quantity (PayrollPreparationService::decideHours)
                $unqualifiedOvertime = $daysCounting ? 0 : ($c4 ? $c4Unrated : (int) $timesheet->total_overtime_minutes);
                if ($unqualifiedOvertime > 0) {
                    $basis = $c4 ? ['c4_rate_not_validated'] : ($timesheetLines->pluck('metadata')->map(fn ($m) => $m['overtime_basis']['daily_source'] ?? null)->filter()->unique()->values()->all() ?: ['not_recorded']);
                    $lineAnomalies[] = ['type' => 'overtime_unqualified', 'severity' => 'warning', 'minutes' => $unqualifiedOvertime, 'basis' => $basis,
                        'missing_variables' => $c4 ? ['validated_rate'] : ['qualification', 'validated_rate'],
                        // ADR-926 — hours between the legal threshold and an agreement scale starting higher (IDCC 16 art. 12 :
                        // « 39 h », the former legal duration) : equivalence hours for driving staff, or overtime for the others —
                        // the regime depends on the job, never decided here, never paid by default
                        'cause' => $c4 && collect($c4Tranches)->contains(fn ($t) => $t['rate_bps'] === null && ($t['to'] ?? null) !== null) ? 'below_agreement_scale' : null,
                        'priority' => true,
                        'message' => __($c4 ? 'time_policy.payroll_overtime_unrated' : 'time_policy.payroll_overtime_unqualified', ['hours' => round($unqualifiedOvertime / 60, 2)])
                            .($c4 && collect($c4Tranches)->contains(fn ($t) => $t['rate_bps'] === null && ($t['to'] ?? null) !== null) ? ' '.__('time_policy.payroll_below_agreement_scale') : '')];
                }
                // R1.1 — hours an earlier closed period carried forward : still owed, still to qualify
                if ($carried = \App\Modules\Workforce\Payroll\PayrollCarriedHours::for((int) $run->company_id, (int) $employee->id, $periodFrom)) {
                    $lineAnomalies[] = ['type' => 'overtime_carried', 'severity' => 'warning', 'minutes' => $carried['minutes'], 'from_run_id' => $carried['run_id'],
                        'missing_variables' => ['qualification', 'validated_rate'],
                        'message' => __('time_policy.payroll_overtime_carried', ['hours' => round($carried['minutes'] / 60, 2), 'period' => $carried['period']])];
                }

                if (! $daysCounting && $timesheet->total_worked_minutes === 0) {
                    $lineAnomalies[] = [
                        'type' => PayrollRun::ANOMALY_ZERO_WORKED,
                        'severity' => 'warning',
                        'message' => __('workforce_errors.payroll_zero_worked'),
                    ];
                }

                // ADR-905 — presence decisions : an unjustified absence has no absence code in the referential (none is
                // invented) → reported as missing data ; a day still to qualify is reported (the timesheet cannot be
                // approved with one, this is a safety net). No deduction is derived from a presumed absence.
                if (\Illuminate\Support\Facades\Schema::hasTable('workforce_presence_incidents')) {
                    $presence = \App\Modules\Workforce\Presence\PresenceTimesheetGuard::summary((int) $run->company_id, (int) $employee->id,
                        \Carbon\Carbon::parse($run->period_start)->toDateString(), \Carbon\Carbon::parse($run->period_end)->toDateString());
                    if ($presence['unjustified_absence_days'] > 0) {
                        $lineAnomalies[] = ['type' => 'presence_unjustified_absence', 'severity' => 'warning',
                            'message' => __('presence.payroll_unjustified', ['days' => $presence['unjustified_absence_days']])];
                    }
                    if ($presence['to_qualify'] > 0) {
                        $lineAnomalies[] = ['type' => 'presence_to_qualify', 'severity' => 'error',
                            'message' => __('presence.payroll_to_qualify', ['count' => $presence['to_qualify']])];
                    }
                }

                // C6 (ADR-909) — absence decisions / documents and approved acts of the period (variables, never counted twice)
                $pre = \App\Modules\Workforce\Payroll\PrePayrollVariables::forEmployee((int) $run->company_id, (int) $employee->id,
                    \Carbon\Carbon::parse($run->period_start)->toDateString(), \Carbon\Carbon::parse($run->period_end)->toDateString());
                array_push($lineAnomalies, ...$pre['anomalies']);

                // Calculate gross_basis_cents — supports monthly, hourly, daily compensation
                $compensationType = $compensation->compensation_type ?? 'monthly';
                $baseSalaryCents = $compensation->base_salary_cents;
                $overtimeRateBps = $compensation->establishedOvertimeRateBps(); // ADR-924 : null when the contract set none (never assumed)
                $weeklyHours = (float) ($contract->weekly_hours ?? 35);

                // Resolve effective hourly rate (fallback hierarchy via Employee)
                $hourlyRateCents = $employee->effectiveHourlyRateCents() ?? 0;

                // Safety anomalies
                if ($compensationType === 'monthly' && $baseSalaryCents <= 0) {
                    $lineAnomalies[] = [
                        'type' => PayrollRun::ANOMALY_ZERO_BASE_SALARY,
                        'severity' => 'error',
                        'message' => __('workforce_errors.payroll_base_zero', ['p1' => trim($employee->first_name.' '.$employee->last_name)]),
                    ];
                }

                if ($compensationType === 'hourly' && $hourlyRateCents <= 0) {
                    $lineAnomalies[] = [
                        'type' => PayrollRun::ANOMALY_ZERO_BASE_SALARY,
                        'severity' => 'error',
                        'message' => __('workforce_errors.payroll_hourly_zero', ['p1' => trim($employee->first_name.' '.$employee->last_name)]),
                    ];
                }

                if ($compensationType === 'daily' && ($compensation->daily_rate_cents ?? 0) <= 0) {
                    $lineAnomalies[] = [
                        'type' => PayrollRun::ANOMALY_ZERO_BASE_SALARY,
                        'severity' => 'error',
                        'message' => __('workforce_errors.payroll_daily_zero', ['p1' => trim($employee->first_name.' '.$employee->last_name)]),
                    ];
                }

                if ($weeklyHours <= 0) {
                    $lineAnomalies[] = [
                        'type' => PayrollRun::ANOMALY_INVALID_WEEKLY_HOURS,
                        'severity' => 'error',
                        'message' => __('workforce_errors.payroll_weekly_invalid', ['p1' => $weeklyHours, 'p2' => trim($employee->first_name.' '.$employee->last_name)]),
                    ];
                }

                // Compute base pay per compensation type
                $monthlyHours = $daysCounting ? 0.0 : $weeklyHours * 52 / 12; // C2.3 : no implicit hours behind a days counting
                // ADR-910 R0 (GA-04) — legacy overtime comes from an inherited threshold : NOT qualified, so NEVER valued (kept
                // in minutes as a variable « to qualify ») ; only C4 tranches with a validated rate are valued below
                $overtimeHours = 0.0;
                $overtimeMultiplier = 1 + (($overtimeRateBps ?? 0) / 10000); // informative only : legacy overtime is never valued (ADR-910 R0)

                if ($compensationType === 'hourly') {
                    // Hourly: gross = worked_hours × hourly_rate (excluding overtime which is computed separately)
                    $baseWorkedMinutes = $timesheet->total_worked_minutes - ($c4 ? $c4['totals']['overtime_minutes'] + $c4['totals']['complementary_minutes'] : $timesheet->total_overtime_minutes);
                    $baseWorkedHours = max(0, $baseWorkedMinutes) / 60;
                    $baseSalaryCents = (int) round($baseWorkedHours * $hourlyRateCents);
                } elseif ($compensationType === 'daily') {
                    // Daily: gross = worked_days × daily_rate
                    // Count distinct worked days from timesheet lines
                    $workedDays = $daysCounting ? $workedDaysCounted // C2.3 : declared days and half days
                        : $timesheetLines->filter(fn ($line) => ($line->worked_minutes ?? 0) > 0 && ! $line->is_leave_day)->count();
                    $dailyRate = $compensation->daily_rate_cents ?? 0;
                    $baseSalaryCents = (int) round($workedDays * $dailyRate);
                }
                // monthly: $baseSalaryCents is already correct from $compensation->base_salary_cents
                // Lot 1 — paid per act : no fixed base ; mixed : the fixed base (as monthly) + the acts below
                if ($compensationType === 'piece') {
                    $baseSalaryCents = 0;
                }
                // Lot 1 — APPROVED acts of the period (priced at their date) : a remuneration variable of a salaried person
                $actsCents = 0;
                $actsDetail = [];
                if (\App\Core\System\SchemaGate::ready('acts')) {
                    $acts = \App\Modules\Workforce\Acts\ActRecord::withoutGlobalScopes()->with('type:id,key,name')->where('company_id', $run->company_id)
                        ->where('employee_id', $employee->id)->where('status', 'approved')
                        ->whereBetween('date', [\Carbon\Carbon::parse($run->period_start)->toDateString(), \Carbon\Carbon::parse($run->period_end)->toDateString()])->get();
                    foreach ($acts->groupBy('act_type_id') as $g) {
                        $actsDetail[] = ['key' => $g->first()->type?->key, 'name' => $g->first()->type?->name, 'quantity' => round($g->sum('quantity'), 2),
                            'total_cents' => (int) $g->sum('total_cents'), 'currency' => $g->first()->currency];
                    }
                    $foreign = $acts->filter(fn ($a) => $a->currency !== null && $a->currency !== ($compensation->currency ?? $a->currency));
                    if ($foreign->isNotEmpty()) {
                        $lineAnomalies[] = ['type' => 'acts_currency_mismatch', 'severity' => 'error', 'message' => __('acts.payroll_currency_mismatch')];
                    }
                    $actsCents = (int) $acts->reject(fn ($a) => $foreign->contains('id', $a->id))->sum('total_cents');
                    $pendingActs = \App\Modules\Workforce\Acts\ActRecord::withoutGlobalScopes()->where('company_id', $run->company_id)->where('employee_id', $employee->id)
                        ->whereIn('status', ['declared', 'contested'])->whereBetween('date', [\Carbon\Carbon::parse($run->period_start)->toDateString(), \Carbon\Carbon::parse($run->period_end)->toDateString()])->count();
                    if ($pendingActs > 0) {
                        $lineAnomalies[] = ['type' => 'acts_pending', 'severity' => 'warning', 'count' => $pendingActs, 'message' => __('acts.payroll_pending', ['count' => $pendingActs])];
                    }
                    if ($compensationType === 'piece') {
                        // the minimum remuneration of a salaried person paid per act is a legal rule the Market does not
                        // publish here : not checked, said (never assumed compliant)
                        $lineAnomalies[] = ['type' => 'piece_minimum_unverifiable', 'severity' => 'warning', 'message' => __('acts.payroll_piece_minimum')];
                    }
                }

                // Overtime valorization
                $overtimeCents = (int) round($overtimeHours * $hourlyRateCents * $overtimeMultiplier);

                // Overtime ventilation (Sprint 6.2 — DSN S21.G00.53 + RGDU)
                $dailyOvertimeMinutes = $timesheetLines->sum('daily_overtime_minutes');
                $weeklyOvertimeMinutes = $timesheet->total_overtime_minutes - $dailyOvertimeMinutes;
                $dailyOvertimeHours = $dailyOvertimeMinutes / 60;
                $weeklyOvertimeHours = $weeklyOvertimeMinutes / 60;

                $hs25ThresholdHours = 8.0;
                $weeklyHs25Hours = min($weeklyOvertimeHours, $hs25ThresholdHours);
                $weeklyHs50Hours = max(0, $weeklyOvertimeHours - $hs25ThresholdHours);

                $overtime25Cents = (int) round($weeklyHs25Hours * $hourlyRateCents * $overtimeMultiplier);
                $overtime50Cents = (int) round($weeklyHs50Hours * $hourlyRateCents * $overtimeMultiplier);
                $overtimeDailyCents = (int) round($dailyOvertimeHours * $hourlyRateCents * $overtimeMultiplier);

                if (! $c4) { // ADR-910 R0 (GA-04) — no amount for unqualified (legacy) overtime, hours kept for information
                    [$overtime25Cents, $overtime50Cents, $overtimeDailyCents] = [0, 0, 0];
                }
                // Rounding reconciliation
                $ventilatedSum = $overtime25Cents + $overtime50Cents + $overtimeDailyCents;
                if ($ventilatedSum !== $overtimeCents && $overtimeCents > 0) {
                    $overtime25Cents += ($overtimeCents - $ventilatedSum);
                }

                if ($c4) { // C4 : each RATED tranche valued at its validated rate ; an unrated minute is never valued
                    // PAY-FIX-B2 — a monthly salary computed on the contractual duration already pays the hours of the
                    // STRUCTURAL tranche (e.g. 35 → 39 h) : only their premium is added. Was : the hours paid twice.
                    $structuralPaidInBase = $compensationType === 'monthly';
                    $overtimeCents = (int) round(array_sum(array_map(fn ($t) => $t['rate_bps'] === null ? 0
                        : $t['minutes'] / 60 * $hourlyRateCents * ((! empty($t['structural']) && $structuralPaidInBase ? 0 : 1) + $t['rate_bps'] / 10000), $c4Tranches)));
                    [$overtime25Cents, $overtime50Cents, $overtimeDailyCents, $weeklyHs25Hours, $weeklyHs50Hours, $dailyOvertimeHours] = [0, 0, 0, 0.0, 0.0, 0.0];
                    $overtimeHours = array_sum(array_map(fn ($t) => $t['rate_bps'] === null ? 0 : $t['minutes'], $c4Tranches)) / 60;
                }

                // Unpaid leave deduction
                $workingDaysPerMonth = 260 / 12;
                $unpaidLeaveDays = $unpaidLeaveHundredths / 100;
                if ($compensationType === 'daily') {
                    $dailyDeductionRate = $compensation->daily_rate_cents ?? 0;
                } else {
                    $dailyDeductionRate = (int) round($baseSalaryCents / $workingDaysPerMonth);
                }
                $unpaidLeaveDeductionCents = (int) round($unpaidLeaveDays * $dailyDeductionRate);

                // ADR-928 — the annual overtime quota (validated) : hours of the year beyond it open a mandatory rest (validated
                // percentage by headcount). A rest right and an information duty (CSE) : said on the line, never an amount
                if ($c4) {
                    $lineAnomalies = array_merge($lineAnomalies, \App\Modules\Workforce\Payroll\OvertimeQuota::assess($run, $employee, $contract, $c4Tranches));
                }

                // ADR-925 — premiums at their validated rate (tranches : e.g. 0 % ordinary holidays, 100 % on the 1st of May)
                $premiumsCents = 0;
                foreach ($premiumParts as $kind => $part) {
                    $premiumParts[$kind]['cents'] = (int) round(array_sum(array_map(fn ($t) => $t['minutes'] / 60 * $hourlyRateCents * $t['rate_bps'] / 10000, $part['tranches'])));
                    $premiumsCents += $premiumParts[$kind]['cents'];
                }
                $grossBasisCents = $baseSalaryCents + $overtimeCents + $actsCents + $premiumsCents - $unpaidLeaveDeductionCents;

                // Build gross_breakdown
                $grossBreakdown = [
                    'compensation_type' => $compensationType,
                    'base_salary_cents' => $baseSalaryCents,
                    'overtime_cents' => $overtimeCents,
                    'unpaid_leave_deduction_cents' => $unpaidLeaveDeductionCents,
                    'gross_basis_cents' => $grossBasisCents,
                    'formula_version' => PayrollLine::FORMULA_VERSION,
                    'hourly_rate_cents' => $hourlyRateCents,
                    'overtime_hours' => round($overtimeHours, 2),
                    'overtime_multiplier' => $overtimeRateBps === null ? null : round($overtimeMultiplier, 4),
                    'unpaid_leave_days' => round($unpaidLeaveDays, 2),
                    'daily_rate_cents' => $compensationType === 'daily' ? ($compensation->daily_rate_cents ?? 0) : $dailyDeductionRate,
                    // Sprint 6.2: Ventilated overtime for DSN/RGDU
                    'overtime_25_cents' => $overtime25Cents,
                    'overtime_50_cents' => $overtime50Cents,
                    'overtime_daily_cents' => $overtimeDailyCents,
                    'overtime_25_hours' => round($weeklyHs25Hours, 2),
                    'overtime_50_hours' => round($weeklyHs50Hours, 2),
                    'overtime_daily_hours' => round($dailyOvertimeHours, 2),
                    'total_hours' => round($monthlyHours + $overtimeHours, 2),
                    'base_hours' => round($monthlyHours, 2),
                    // C2.3 — how the time was counted ; days are never converted into hours
                    'counting' => $timesheet->counting ?? 'hours',
                    'worked_days' => $workedDaysCounted,
                    // C2.3.1 — overtime from an inherited threshold : NOT qualified (no qualification engine before C4)
                    'overtime_qualified' => $c4 !== null && $c4Unrated === 0, // C4 : qualified only when every minute has a validated rate
                    'counting_engine' => $c4 ? 'c4' : 'legacy',
                    'counting_status' => $c4['status'] ?? null,
                    'overtime_tranches' => $c4 ? array_values(array_filter($c4Tranches, fn ($t) => $t['minutes'] > 0)) : null,
                    'premiums' => $premiumParts ?: null, 'premiums_cents' => $premiumsCents, // ADR-925
                    'complementary_minutes' => $c4['totals']['complementary_minutes'] ?? 0,
                    'overtime_unqualified_minutes' => $unqualifiedOvertime,
                    'overtime_unqualified_valued' => false, // ADR-910 R0 (GA-04)
                    'overtime_hours_to_qualify' => round($unqualifiedOvertime / 60, 2), // observed, never valued (R1.1 : a decision is required)
                    // Lot 1 — approved acts of the period (variable of remuneration), per act type
                    'acts_cents' => $actsCents,
                    'acts' => $actsDetail,
                ];

                // Build compensation_snapshot
                $compensationSnapshot = [
                    'compensation_plan_id' => $compensation->id,
                    'compensation_type' => $compensationType,
                    'base_salary_cents' => $compensation->base_salary_cents,
                    'hourly_rate_cents' => $compensation->hourly_rate_cents,
                    'daily_rate_cents' => $compensation->daily_rate_cents,
                    'effective_hourly_rate_cents' => $hourlyRateCents,
                    'overtime_rate_bps' => $overtimeRateBps,
                    'overtime_rate_status' => $compensation->overtimeRateStatus(),
                    'currency' => $compensation->currency,
                    'pay_frequency' => $compensation->pay_frequency,
                    // M-D.2 : the benefits in force, frozen with the period (the engine reads them from here only)
                    'benefits' => \App\Core\Workforce\Services\BenefitLines::normalize($compensation->benefits ?? []),
                    'effective_from' => $compensation->effective_from?->format('Y-m-d'),
                    'contract_id' => $contract->id,
                    'contract_type' => $contract->contract_type,
                    'work_model_key' => $contract->work_model_key,
                    'weekly_hours' => $contract->weekly_hours,
                    // C2.1 : the applicable convention and the employee's population, at the end of the period (frozen)
                    'convention' => $coreCompany ? \App\Core\Workforce\Conventions\ApplicableConvention::resolve($coreCompany, $contract) : null,
                    'population_profile' => \App\Core\Workforce\Conventions\ConventionPopulation::profile($contract),
                ];

                // Build timesheet_snapshot
                $timesheetSnapshot = [
                    'timesheet_period_id' => $timesheet->id,
                    'timesheet_period_ids' => $timesheet->ids, // ADR-910 R0 — every locked sheet read (day by day)
                    'period_start' => $timesheet->period_start->format('Y-m-d'),
                    'period_end' => $timesheet->period_end->format('Y-m-d'),
                    'status' => $timesheet->status,
                    'total_worked_minutes' => $timesheet->total_worked_minutes,
                    'total_break_minutes' => $timesheet->total_break_minutes,
                    'total_overtime_minutes' => $timesheet->total_overtime_minutes,
                    'total_planned_minutes' => $timesheet->total_planned_minutes,
                    'total_leave_days_hundredths' => $timesheet->total_leave_days_hundredths,
                    'counting' => $timesheet->counting ?? 'hours', 'total_worked_days' => $timesheet->total_worked_days ?? null, // C2.3
                    'anomaly_count' => $timesheet->anomaly_count,
                    'locked_at' => $timesheet->locked_at?->toIso8601String(),
                    'locked_by' => $timesheet->locked_by,
                ];

                // Create PayrollLine
                $line = PayrollLine::create([
                    'company_id' => $run->company_id,
                    'payroll_run_id' => $run->id,
                    'employee_id' => $employee->id,
                    'timesheet_period_id' => $timesheet->id,
                    'worked_minutes' => $timesheet->total_worked_minutes,
                    'break_minutes' => $timesheet->total_break_minutes,
                    'daily_overtime_minutes' => $timesheetLines->sum('daily_overtime_minutes'),
                    'weekly_overtime_minutes' => $timesheet->total_overtime_minutes - $timesheetLines->sum('daily_overtime_minutes'),
                    'total_overtime_minutes' => $timesheet->total_overtime_minutes,
                    'planned_minutes' => $timesheet->total_planned_minutes,
                    'leave_days_hundredths' => $totalLeaveHundredths,
                    'paid_leave_days_hundredths' => $paidLeaveHundredths,
                    'unpaid_leave_days_hundredths' => $unpaidLeaveHundredths,
                    'leave_minutes' => $totalLeaveMinutes,
                    'base_salary_cents' => $baseSalaryCents,
                    'overtime_rate_bps' => $overtimeRateBps ?? 0,
                    'gross_basis_cents' => $grossBasisCents,
                    'gross_breakdown' => $grossBreakdown,
                    'compensation_snapshot' => $compensationSnapshot,
                    'timesheet_snapshot' => $timesheetSnapshot,
                    'export_payload' => null, // Built on export
                    'anomalies' => ! empty($lineAnomalies) ? $lineAnomalies : null,
                    'metadata' => ['variables' => $pre['variables']], // C6
                ]);
            }

            // Determine pay_frequency_scope
            $uniqueFreqs = array_unique($payFrequencies);
            $payFrequencyScope = count($uniqueFreqs) === 1
                ? $uniqueFreqs[0]
                : (count($uniqueFreqs) > 1 ? 'mixed' : null);

            // Build policy_snapshot — captures actual business rules via CompanyPolicyResolver
            $policyResolver = app(CompanyPolicyResolver::class);
            $workforcePolicies = $policyResolver->snapshot($run->company_id, 'workforce');

            $policySnapshot = [
                'snapshot_version' => 'policy-snapshot-v1',
                'captured_at' => now()->toIso8601String(),
                'resolver_version' => 'CompanyPolicyResolver-v1',
                'workforce_policies' => $workforcePolicies,
                'compute_metadata' => [
                    'employee_count_at_compute' => $employees->count(),
                    'lines_created' => $run->lines()->count(),
                    'anomalies_at_run_level' => count($runAnomalies),
                    'formula_version' => PayrollLine::FORMULA_VERSION,
                ],
            ];

            // Recompute totals + transition
            $run->recomputeTotals();
            $run->anomalies = ! empty($runAnomalies) ? $runAnomalies : null;
            $run->anomaly_count = count($runAnomalies);
            $run->pay_frequency_scope = $payFrequencyScope;
            $run->policy_snapshot = $policySnapshot;
            $run->computed_by = $actorId;
            $run->computed_at = now();
            $run->transitionTo(PayrollRun::STATUS_COMPUTED);
            $run->save();
        });

        $run->refresh();

        app(AuditLogger::class)->logCompany(
            companyId: $run->company_id,
            action: 'payroll_run.computed',
            targetType: 'payroll_run',
            targetId: (string) $run->id,
            options: [
                'actorId' => $actorId,
                'metadata' => [
                    'category' => 'workforce.payroll',
                    'employee_count' => $run->employee_count,
                    'anomaly_count' => $run->anomaly_count,
                    'description' => "PayrollRun computed: {$run->employee_count} employees, gross {$run->total_gross_cents} cents",
                ],
            ],
        );

        return $run;
    }
}
