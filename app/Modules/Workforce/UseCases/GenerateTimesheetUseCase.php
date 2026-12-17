<?php

namespace App\Modules\Workforce\UseCases;

use App\Core\Audit\AuditLogger;
use App\Core\Workforce\Employee;
use App\Core\Workforce\LeaveRequest;
use App\Core\Workforce\Shift;
use App\Core\Workforce\TimeEntry;
use App\Core\Workforce\TimesheetLine;
use App\Core\Workforce\TimesheetPeriod;
use App\Core\Workforce\Services\AccountingDayAllocator;
use App\Core\Policies\CompanyPolicyResolver;
use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Illuminate\Support\Facades\DB;

class GenerateTimesheetUseCase
{
    public function execute(
        int $companyId,
        int $employeeId,
        string $periodStart,
        string $periodEnd,
    ): TimesheetPeriod {
        $start = Carbon::parse($periodStart);
        $end = Carbon::parse($periodEnd);

        if ($end->lt($start)) { // ADR-910 R0 — a one-day sheet is legitimate (a range left uncovered, a leaver's last day)
            throw new \DomainException(__('workforce_errors.period_end_must_be_after_period_start'));
        }

        // I10: Employee not terminated
        $employee = Employee::withoutGlobalScopes()
            ->where('id', $employeeId)
            ->where('company_id', $companyId)
            ->first();

        if (! $employee) {
            throw new \DomainException(__('workforce_errors.employee_not_found_in_this_company'));
        }

        if ($employee->status === Employee::STATUS_TERMINATED) {
            throw new \DomainException(__('workforce_errors.cannot_generate_timesheet_for_a_terminated_employee'));
        }

        return DB::transaction(function () use ($companyId, $employeeId, $start, $end, $employee) {
            // Check for existing period (regenerate if draft, fail if other status).
            // B3-checkpoint (ADR-699) — verrou de ligne : sérialise une régénération concurrente du même
            // brouillon (double-clic). NB : deux générations d'une période INÉDITE restent théoriquement
            // concurrentes (pas d'index unique DB) — limite documentée ; le front garde déjà via loading.
            $existing = TimesheetPeriod::withoutGlobalScopes()
                ->where('company_id', $companyId)
                ->where('employee_id', $employeeId)
                ->forPeriod($start->toDateString(), $end->toDateString())
                ->lockForUpdate()
                ->first();

            if ($existing) {
                // ADR-910 R7 — a SUBMITTED sheet made stale by a decision (an incident qualified, an absence recorded) is
                // regenerated in place, in one action, and stays submitted for its approver (was : reject → reopen →
                // regenerate → submit) ; said on the sheet and audited. Approved / locked sheets are never regenerated.
                if (! in_array($existing->status, [TimesheetPeriod::STATUS_DRAFT, TimesheetPeriod::STATUS_SUBMITTED], true)) {
                    throw new \DomainException(__('workforce_errors.a_timesheet_for_this_period_already_exists', ['p1' => $existing->status]));
                }
                if ($existing->status === TimesheetPeriod::STATUS_SUBMITTED) {
                    $existing->forceFill(['metadata' => array_merge($existing->metadata ?? [], ['regenerated_after_submission' => now()->toIso8601String()])])->saveQuietly();
                    app(\App\Core\Audit\AuditLogger::class)->logCompany(companyId: $companyId, action: 'timesheet.regenerated_after_submission', targetType: 'timesheet_period',
                        targetId: (string) $existing->id, options: ['actorId' => auth()->id(), 'metadata' => ['category' => 'workforce.time', 'employee_id' => $employeeId]]);
                }

                // Delete existing lines for regeneration
                $existing->lines()->delete();
                $period = $existing;
            } else {
                // I2/I11: No overlapping periods
                $hasOverlap = TimesheetPeriod::withoutGlobalScopes()
                    ->where('company_id', $companyId)
                    ->where('employee_id', $employeeId)
                    ->overlapping($start->toDateString(), $end->toDateString())
                    ->exists();

                if ($hasOverlap) {
                    throw new \DomainException(__('workforce_errors.an_overlapping_timesheet_period_already_exists_for'));
                }

                try {
                    $period = TimesheetPeriod::create([
                        'company_id' => $companyId,
                        'employee_id' => $employeeId,
                        'period_start' => $start->toDateString(),
                        'period_end' => $end->toDateString(),
                        'status' => TimesheetPeriod::STATUS_DRAFT,
                    ]);
                } catch (\Illuminate\Database\UniqueConstraintViolationException $e) {
                    // Course concurrente : une autre requête a créé la même période (identité métier) entre-temps.
                    // La contrainte d'unicité DB (ADR-699) ferme la fenêtre → réponse 422 cohérente, pas de doublon.
                    throw new \DomainException(__('workforce_errors.a_timesheet_for_this_period_already_exists_2'));
                }
            }

            // Resolve policies for overtime/anomaly thresholds.
            $policyResolver = app(CompanyPolicyResolver::class);
            $contract = \App\Modules\Workforce\Contract\Amendments\DatedContract::at($employee, $start); // C2 : the contract at the period
            $weeklyHours = $contract?->weekly_hours ?? 35.00;

            // LOT H: effective work-time / break rules from the normative resolver take precedence;
            // the historical CompanyPolicyResolver fallbacks are preserved so a company that has not
            // configured a normative rule keeps its previous behaviour (no silent regression).
            $coreCompany = \App\Core\Models\Company::withoutGlobalScopes()->find($companyId);
            $workTimeRules = $coreCompany ? app(\App\Core\Workforce\Services\WorkforceRuleResolver::class)->resolveWorkTimeRules($coreCompany, $start, $contract) : [];
            $breakRules = $coreCompany ? app(\App\Core\Workforce\Services\WorkforceRuleResolver::class)->resolveBreakRules($coreCompany, $start, $contract) : [];
            $ruleHours = fn (string $k) => is_numeric($workTimeRules[$k]['value'] ?? null) ? (float) $workTimeRules[$k]['value'] : null;
            $ruleMinutes = fn (string $k) => is_numeric($breakRules[$k]['value'] ?? null) ? (int) $breakRules[$k]['value'] : null;

            // Effective weekly reference (resolver → contract → 35), used for the weekly OT threshold.
            // PAY-FIX-B2 — a FULL-TIME contract above the legal reference (39 h for 35 h) schedules its structural hours : the
            // overtime FINDING starts beyond the contract (the structural tranche is counted and valued by C4, never as a
            // finding to qualify). Was : the 4 contractual hours of every week reported as overtime.
            $legalWeekly = $ruleHours('weekly_hours_reference');
            $contractWeekly = $contract?->weekly_hours !== null ? (float) $contract->weekly_hours : null;
            $weeklyHours = ($legalWeekly !== null && $contractWeekly !== null && $contractWeekly > $legalWeekly) ? $contractWeekly : ($legalWeekly ?? $weeklyHours);

            // Daily overtime threshold: resolver hours → legacy policy → weekly/5.
            $otThresholdHours = $ruleHours('overtime_daily_threshold_hours');
            $legacyDailyThreshold = $otThresholdHours === null ? $policyResolver->get($companyId, 'workforce', 'overtime_daily_threshold') : null;
            $dailyThreshold = $otThresholdHours !== null
                ? (int) round($otThresholdHours * 60)
                : (int) (($legacyDailyThreshold ?? ($weeklyHours / 5)) * 60);
            // C2.3.1 — WHERE the daily threshold comes from. Hours beyond it are a FINDING to qualify, never a
            // regulatory variable before C4 (no overtime qualification engine exists) : the provenance is recorded on
            // every line so no screen or export presents them as reliable overtime.
            $otRule = $workTimeRules['overtime_daily_threshold_hours'] ?? null;
            $overtimeBasis = [
                'daily_source' => $otThresholdHours !== null ? 'rule:'.($otRule['source'] ?? 'unknown') : ($legacyDailyThreshold !== null ? 'company_policy' : 'derived_weekly_over_5'),
                'daily_threshold_minutes' => $dailyThreshold,
                'weekly_source' => $legalWeekly !== null && $weeklyHours === $legalWeekly ? 'rule' : ($contract?->weekly_hours !== null ? 'contract' : 'default_35'),
                'qualified' => false,
            ];

            // Minimum break: resolver legal_min → legacy policy → 20.
            $minimumBreak = $ruleMinutes('min_duration_minutes')
                ?? (int) ($policyResolver->get($companyId, 'workforce', 'minimum_break_minutes') ?? 20);

            // P1-1 — ONE tolerance : the effective presence rules (employee → position → company policy → company / Market
            // rule → product default), the very values the presence engine, the Vue RH and the reporting use. Was : the
            // company rule only, so a tolerance set in Réglages › Retards et absences never reached the timesheets.
            $marketKey = $coreCompany?->market_key; // the company already loaded above (no new scope bypass)
            $presenceRules = fn (string $day) => \App\Modules\Workforce\Presence\PresenceRules::for($employee, $day);
            $standardDayMinutes = (int) ($policyResolver->get($companyId, 'workforce', 'standard_day_minutes') ?? ($weeklyHours / 5 * 60));

            // Paid breaks that COUNT as working time are added back to worked minutes (default: excluded).
            $breakIncludedInWorktime = (bool) ($breakRules['included_in_worktime']['value'] ?? false);
            $breakPaid = (bool) ($breakRules['paid']['value'] ?? false);
            // Night-work window (effective, may be undocumented → null → night minutes stay 0).
            $nightWindowMemo = [];
            $nightWindowAt = function (Carbon $day) use (&$nightWindowMemo, $coreCompany, $contract) {
                $k = $day->toDateString();
                if (! array_key_exists($k, $nightWindowMemo)) {
                    $r = $coreCompany ? app(\App\Core\Workforce\Services\WorkforceRuleResolver::class)->resolveWorkTimeRules($coreCompany, $day->copy(), $contract) : [];
                    $nightWindowMemo[$k] = [$r['night_work_start']['value'] ?? null, $r['night_work_end']['value'] ?? null];
                }

                return $nightWindowMemo[$k];
            };

            // Load source data for the period
            $allocator = app(AccountingDayAllocator::class);
            $zone = \App\Core\Workforce\ShiftTime::companyZone($companyId);

            $completedEntries = TimeEntry::withoutGlobalScopes()
                ->where('company_id', $companyId)
                ->where('employee_id', $employeeId)
                ->whereBetween('date', [$start->toDateString(), $end->toDateString()])
                ->completed()
                ->with('breaks')
                ->get();

            // CORR #11: Also load non-completed entries for anomaly detection only
            $nonCompletedEntries = TimeEntry::withoutGlobalScopes()
                ->where('company_id', $companyId)
                ->where('employee_id', $employeeId)
                ->whereBetween('date', [$start->toDateString(), $end->toDateString()])
                ->where('status', '!=', TimeEntry::STATUS_COMPLETED)
                ->whereIn('status', [TimeEntry::STATUS_WORKING, TimeEntry::STATUS_ON_BREAK])
                ->get();

            $shifts = Shift::withoutGlobalScopes()
                ->where('company_id', $companyId)
                ->where('employee_id', $employeeId)
                ->whereBetween('date', [$start->toDateString(), $end->toDateString()])
                // ADR-910 R1 (GA-14) — only what the employee was told : a draft is not planned (same as the canonical day)
                ->whereIn('status', [Shift::STATUS_PUBLISHED, Shift::STATUS_COMPLETED])
                ->get();

            // ADR-910 R4 (GA-39) — the shifts around the period (the night shift of the day before its first day included)
            $shiftsAround = Shift::withoutGlobalScopes()->where('company_id', $companyId)->where('employee_id', $employeeId)
                ->whereDate('date', '>=', $start->copy()->subDay()->toDateString())->whereDate('date', '<=', $end->toDateString())
                ->whereIn('status', [Shift::STATUS_PUBLISHED, Shift::STATUS_COMPLETED])->get();

            $leaveRequests = LeaveRequest::withoutGlobalScopes()
                ->where('company_id', $companyId)
                ->where('employee_id', $employeeId)
                ->whereIn('status', [LeaveRequest::STATUS_APPROVED, LeaveRequest::STATUS_CONSUMED])
                ->where('date_from', '<=', $end->toDateString())
                ->where('date_to', '>=', $start->toDateString())
                ->with('leaveType')
                ->get();

            // Pre-compute allocated minutes per day from completed entries
            $allocatedByDate = [];
            foreach ($completedEntries as $entry) {
                $allocated = $allocator->allocate($entry, $zone);
                foreach ($allocated as $alloc) {
                    $allocatedByDate[$alloc['date']][] = [
                        'entry' => $entry,
                        'minutes' => $alloc['minutes'],
                        'break_minutes' => $alloc['break_minutes'],
                    ];
                }
            }

            // C2.3 — how EACH day is tracked (the mode and the contract may change inside the period) ; the declarations
            // of mode B (hours or days, not rejected). Before the C2.3 migration : punches only, as before.
            $c23 = \App\Core\System\SchemaGate::ready('tracking_modes');
            $trackMemo = [];
            $trackingAt = function (string $d) use (&$trackMemo, $employee, $c23) {
                if (! $c23) {
                    return ['tracking' => 'clock', 'counting' => 'hours'];
                }

                return $trackMemo[$d] ??= array_intersect_key(\App\Modules\Workforce\Time\Policies\TimePolicyResolver::at($employee, $d) + ['tracking' => 'clock'], array_flip(['tracking', 'counting']));
            };
            $declarations = $c23 ? \App\Core\Workforce\DayDeclaration::withoutGlobalScopes()->where('company_id', $companyId)->where('employee_id', $employeeId)
                ->whereBetween('date', [$start->toDateString(), $end->toDateString()])->where('status', '!=', 'rejected')->get()
                ->keyBy(fn ($d) => $d->date->toDateString()) : collect();
            $countingSeen = [];
            $unknownReported = false;
            $todayLocal = \Carbon\CarbonImmutable::now($zone)->toDateString();

            // PAY-FIX-B5 — days whose presence incident was DECIDED an unjustified absence (presence file) : an absence of the
            // day on the sheet (unpaid, no leave type), not only a warning on the payroll line
            $unjustifiedDays = \App\Modules\Workforce\Presence\PresenceIncident::withoutGlobalScopes()->where('company_id', $companyId)->where('employee_id', $employeeId)
                ->where('status', \App\Modules\Workforce\Presence\PresenceIncident::STATUS_CONFIRMED)->where('qualification', 'unjustified_absence')
                ->whereDate('local_date', '>=', $start->toDateString())->whereDate('local_date', '<=', $end->toDateString())
                ->pluck('local_date')->map(fn ($d) => \Carbon\Carbon::parse($d)->toDateString())->unique()->flip();

            // Generate lines for each day in the period
            $dates = CarbonPeriod::create($start, $end);

            foreach ($dates as $dateCarbon) {
                $dateString = $dateCarbon->toDateString();
                $anomalies = [];

                // --- TimeEntry data (completed only for worked/break) ---
                $dayAllocations = $allocatedByDate[$dateString] ?? [];
                $workedMinutes = 0;
                $breakMinutes = 0;
                $timeEntrySnapshots = [];

                foreach ($dayAllocations as $alloc) {
                    $entry = $alloc['entry'];
                    // PAY-FIX-B1 — worked = presence minus the breaks of that day (allocator) ; a break the rules count
                    // as working time (included_in_worktime) is added back. Was : presence, breaks included.
                    $workedMinutes += $alloc['minutes'] + ($breakIncludedInWorktime ? $alloc['break_minutes'] : 0);
                    $breakMinutes += $alloc['break_minutes'];

                    $timeEntrySnapshots[] = [
                        'id' => $entry->id,
                        'clock_in' => $entry->clock_in?->toIso8601String(),
                        'clock_out' => $entry->clock_out?->toIso8601String(),
                        'worked_minutes' => $entry->total_worked_minutes,
                        'break_minutes' => $entry->total_break_minutes,
                    ];
                }

                // LOT H: classify the break against the effective rule for payroll-prep provenance.
                // worked_minutes = effective work time of the day (PAY-FIX-B1 : breaks excluded unless the rule counts
                // them as working time) ; the paid/included classification is recorded in metadata for downstream pay.
                $paidBreakMinutes = ($breakPaid || $breakIncludedInWorktime) ? $breakMinutes : 0;

                // CORR #11: Non-completed entries → anomaly only
                $nonCompletedForDay = $nonCompletedEntries->filter(
                    fn ($e) => $e->date->toDateString() === $dateString
                );
                foreach ($nonCompletedForDay as $ncEntry) {
                    $anomalies[] = [
                        'type' => TimesheetLine::ANOMALY_MISSING_CLOCK_OUT,
                        'severity' => TimesheetLine::SEVERITY_WARNING,
                        'details' => [
                            'time_entry_id' => $ncEntry->id,
                            'clock_in' => $ncEntry->clock_in?->toIso8601String(),
                            'status' => $ncEntry->status,
                        ],
                    ];
                }

                // --- Shift data ---
                $dayShifts = $shifts->filter(fn ($s) => $s->date->toDateString() === $dateString);
                $plannedMinutes = $dayShifts->sum(fn ($s) => $s->plannedWorkMinutes());
                // Final recipe F01 — the worked time of a night is split at local midnight (allocator) : the PLANNED time
                // of a worked day is split the same way (prorata of the slot on each civil day), so that a 22:00 → 06:00
                // slot no longer reads « 8 h planned, 1 h 58 worked, −6 h 02 » on its first day and « 6 h unplanned » on the
                // next. A slot inside one day is unchanged ; a day with no punch keeps the whole slot (absence on its day).
                $plannedOnDay = self::plannedOnDay($shiftsAround, $dateString, $zone);
                $shiftSnapshots = $dayShifts->map(fn ($s) => [
                    'id' => $s->id,
                    'start_at' => $s->start_at->toIso8601String(),
                    'end_at' => $s->end_at->toIso8601String(),
                    'planned_minutes' => $s->plannedWorkMinutes(),
                    'template_name' => $s->template_snapshot['template_name'] ?? null,
                ])->values()->toArray();

                // --- Leave data ---
                $dayLeaves = $leaveRequests->filter(
                    fn ($lr) => $lr->date_from->lte($dateCarbon) && $lr->date_to->gte($dateCarbon)
                );
                // Lot 3 — an absence AT HOURS (C3 partial absence) is not a leave day : its real minutes count, the rest of
                // the day stays a working day (was : the whole day flagged as leave with 0 minute)
                $isLeaveDay = $dayLeaves->contains(fn ($lr) => $lr->start_time === null);
                $leaveTypeCode = $dayLeaves->first()?->leaveType?->code;
                $leaveMinutes = 0;
                $leaveSnapshots = [];

                // ADR-910 R3 (GA-07, GA-28) — an absence AT HOURS counts the minutes of its REAL interval that fall in this
                // day's PUBLISHED shifts (a night absence 23:00 → 02:00 belongs once to the night shift, never twice ; an
                // absence outside any shift removes no planned time) ; a whole day of absence is worth the time planned
                // that day (the canonical day), the contractual day only when nothing was planned
                $dayPlannedIv = $dayShifts->map(fn ($s) => [\App\Core\Workforce\ShiftTime::startInstant($s), \App\Core\Workforce\ShiftTime::endInstant($s)])
                    ->filter(fn ($iv) => $iv[0] && $iv[1])->values()->all();
                $dayZone = \App\Core\Workforce\ShiftTime::zone($dayShifts->first()?->timezone ?: \App\Core\Workforce\ShiftTime::employeeZone($companyId, $employeeId));
                foreach ($leaveRequests->filter(fn ($lr) => $lr->start_time !== null) as $lr) { // partial : wherever its real interval meets this day's shifts
                    $iv = $lr->absentInterval($dayZone);
                    $leaveMinutes += $iv ? \App\Core\Workforce\WorkDay\Intervals::minutes(\App\Core\Workforce\WorkDay\Intervals::intersect([$iv], $dayPlannedIv)) : 0;
                }
                foreach ($dayLeaves as $lr) {
                    $leaveDays = $lr->date_from->diffInDays($lr->date_to) + 1;
                    $dailyHundredths = $leaveDays > 0 ? (int) round($lr->days_count_hundredths / $leaveDays) : 0;
                    if ($lr->start_time === null) {
                        $leaveMinutes += $plannedMinutes > 0 ? (int) round($plannedMinutes * min(1, $dailyHundredths / 100)) : (int) round($standardDayMinutes * ($dailyHundredths / 100));
                    }

                    $leaveSnapshots[] = [
                        'id' => $lr->id,
                        'type_code' => $lr->leaveType?->code,
                        'days_hundredths' => $dailyHundredths,
                    ];
                }

                $unjustifiedAbsence = $unjustifiedDays->has($dateString) && ! $isLeaveDay && empty($dayAllocations) && $plannedMinutes > 0;
                if ($unjustifiedAbsence) {
                    $leaveTypeCode ??= TimesheetLine::ABSENCE_UNJUSTIFIED;
                    $leaveMinutes = max($leaveMinutes, $plannedMinutes);
                }

                // --- C2.3 : the day as it is tracked ---
                $track = $trackingAt($dateString);
                $countingSeen[$track['counting']] = true;
                $decl = $declarations->get($dateString);
                $dayFraction = null;
                $declaredDay = in_array($track['tracking'], ['hours', 'days'], true);
                if ($track['tracking'] === 'hours' && $decl && $decl->kind === 'worked' && (int) $decl->worked_minutes > 0 && empty($dayAllocations)) {
                    $workedMinutes = (int) $decl->worked_minutes; // declared hours (never a punch invented)
                    $breakMinutes = (int) ($decl->break_minutes ?? 0);
                }
                // D — a day confirmed in the former mode B (« journée confirmée », no hours) on a contract counted in hours :
                // kept as it is (never deleted, never read as zero worked minutes without saying so) and to complete
                if ($track['tracking'] === 'hours' && $decl && $decl->days() > 0 && $decl->worked_minutes === null && empty($dayAllocations)) {
                    $anomalies[] = ['type' => TimesheetLine::ANOMALY_DECLARATION_WITHOUT_HOURS, 'severity' => TimesheetLine::SEVERITY_WARNING,
                        'details' => ['declaration_id' => $decl->id, 'declared_kind' => $decl->kind, 'status' => $decl->status]];
                }
                if ($track['counting'] === 'unknown' && ! $unknownReported) {
                    // A — a contract DECLARING a days package whose eligibility the Market does not establish : the regime is
                    // kept, nothing is counted in hours, the calculations that need it (payroll) are refused
                    $unknownReported = true;
                    $anomalies[] = ['type' => TimesheetLine::ANOMALY_COUNTING_UNKNOWN, 'severity' => TimesheetLine::SEVERITY_ERROR,
                        'details' => ['work_model' => $contract?->work_model_key, 'market_key' => $marketKey]];
                }
                if (in_array($track['counting'], ['days', 'unknown'], true)) {
                    // a worked day or half day (declared, or punched in mode A) ; never hours ; never on a leave day
                    $dayFraction = $decl ? $decl->days() : (! empty($dayAllocations) ? 1.0 : 0.0);
                    if ($isLeaveDay && $dayFraction > 0) {
                        $anomalies[] = ['type' => TimesheetLine::ANOMALY_LEAVE_CONFLICT, 'severity' => TimesheetLine::SEVERITY_ERROR,
                            'details' => ['leave_request_ids' => $dayLeaves->pluck('id')->toArray(), 'declared_kind' => $decl?->kind, 'day_fraction' => $dayFraction]];
                        $dayFraction = 0.0;
                    }
                }
                if ($declaredDay && ! $isLeaveDay && $dateString <= $todayLocal) {
                    if (! $decl && $dayShifts->isNotEmpty()) {
                        $anomalies[] = ['type' => TimesheetLine::ANOMALY_DECLARATION_MISSING, 'severity' => TimesheetLine::SEVERITY_INFO,
                            'details' => ['tracking' => $track['tracking'], 'shift_ids' => $dayShifts->pluck('id')->toArray()]];
                    } elseif ($decl && $decl->status === 'declared') {
                        $anomalies[] = ['type' => TimesheetLine::ANOMALY_DECLARATION_PENDING, 'severity' => TimesheetLine::SEVERITY_INFO,
                            'details' => ['tracking' => $track['tracking'], 'declaration_id' => $decl->id]];
                    }
                }

                // --- Anomaly detection ---

                // Missing time entry: shift exists but no completed entry — only for a day tracked by PUNCH (C2.3)
                if (! $declaredDay && $dayShifts->isNotEmpty() && empty($dayAllocations) && ! $isLeaveDay && ! $unjustifiedAbsence) {
                    $anomalies[] = [
                        'type' => TimesheetLine::ANOMALY_MISSING_TIME_ENTRY,
                        'severity' => TimesheetLine::SEVERITY_INFO,
                        'details' => [
                            'shift_ids' => $dayShifts->pluck('id')->toArray(),
                            'planned_minutes' => $plannedMinutes,
                        ],
                    ];
                }

                // Unplanned work: time entry without shift — ADR-910 R4 (GA-39) : minutes after midnight of a punch inside
                // the previous day's night shift are planned work (PunchDay), never « unplanned »
                $unplannedAlloc = array_filter($dayAllocations, fn ($a) => ! ($a['entry']->clock_in
                    && \App\Core\Workforce\PunchDay::containing(\Carbon\CarbonImmutable::instance($a['entry']->clock_in)->utc(), $shiftsAround)));
                if ($unplannedAlloc !== [] && $dayShifts->isEmpty()) {
                    $anomalies[] = [
                        'type' => TimesheetLine::ANOMALY_UNPLANNED_WORK,
                        'severity' => TimesheetLine::SEVERITY_INFO,
                        'details' => [
                            'time_entry_ids' => collect($unplannedAlloc)->map(fn ($a) => $a['entry']->id)->values()->toArray(),
                            'worked_minutes' => $workedMinutes,
                        ],
                    ];
                }

                // Leave conflict: worked on leave day
                if ($isLeaveDay && $workedMinutes > 0) {
                    $anomalies[] = [
                        'type' => TimesheetLine::ANOMALY_LEAVE_CONFLICT,
                        'severity' => TimesheetLine::SEVERITY_ERROR,
                        'details' => [
                            'time_entry_ids' => collect($unplannedAlloc)->map(fn ($a) => $a['entry']->id)->values()->toArray(),
                            'leave_request_ids' => $dayLeaves->pluck('id')->toArray(),
                            'worked_minutes' => $workedMinutes,
                        ],
                    ];
                }

                // Heures supplémentaires journalières — P0 (ADR-701) : la QUANTITÉ constatée est conservée
                // dans la colonne `daily_overtime_minutes` (ci-dessous) ; elle N'EST PLUS écrite comme une
                // anomalie technique. Une heure sup est un CONSTAT à qualifier, pas une anomalie de pointage.
                $dailyOvertimeMinutes = $track['counting'] !== 'hours' ? 0 : max(0, $workedMinutes - $dailyThreshold); // C2.3 : no hourly overtime on days (nor on an unknown counting)

                // Insufficient break
                if ($track['counting'] === 'hours' && $workedMinutes > 360 && $breakMinutes < $minimumBreak) {
                    $anomalies[] = [
                        'type' => TimesheetLine::ANOMALY_INSUFFICIENT_BREAK,
                        'severity' => TimesheetLine::SEVERITY_WARNING,
                        'details' => [
                            'break_actual' => $breakMinutes,
                            'break_required' => $minimumBreak,
                            'worked' => $workedMinutes,
                        ],
                    ];
                }

                // ADR-962.77 (D3) — late arrival / early departure : THE presence engine's rule (ShiftDeviation), per SHIFT
                // (a late return on the afternoon shift is seen), approved absences at hours move the expected edges, a
                // covered shift expects nothing, mode A only (B / C are not punched). A snapshot at generation : a locked
                // sheet is never regenerated.
                $dayRules = $presenceRules($dateString);
                if ($dayShifts->isNotEmpty() && ! empty($dayAllocations) && ($dayRules['mode'] ?? null) === 'A') {
                    $dayEntries = collect($dayAllocations)->map(fn ($a) => $a['entry'])->unique('id')->values();
                    $nowUtc = \Carbon\CarbonImmutable::now('UTC');
                    $siblings = \App\Modules\Workforce\Presence\ShiftDeviation::windows($dayShifts); // one punch, one slot
                    foreach ($dayShifts->sortBy('start_at') as $shift) {
                        $window = \App\Modules\Workforce\Presence\ShiftDeviation::expectedWindow($shift, $leaveRequests, $dateString);
                        if ($window === null) {
                            continue;
                        }
                        [$expStart, $expEnd] = $window;
                        $assoc = \App\Modules\Workforce\Presence\ShiftDeviation::associated($dayEntries,
                            \App\Core\Workforce\ShiftTime::startInstant($shift), \App\Core\Workforce\ShiftTime::endInstant($shift), $nowUtc, $siblings);
                        if ($assoc->isEmpty()) {
                            continue;
                        }
                        $firstIn = $assoc->sortBy('clock_in')->first()->clock_in;
                        $late = \App\Modules\Workforce\Presence\ShiftDeviation::lateMinutes($expStart, $firstIn, (int) $dayRules['arrival_tolerance_minutes']);
                        if ($late !== null) {
                            $anomalies[] = [
                                'type' => TimesheetLine::ANOMALY_LATE_ARRIVAL,
                                'severity' => TimesheetLine::SEVERITY_INFO,
                                'details' => [
                                    'shift_id' => $shift->id,
                                    'clock_in' => $firstIn->toIso8601String(),
                                    'shift_start' => $shift->start_at->toIso8601String(),
                                    'expected_at' => $expStart->toIso8601String(),
                                    'delay_minutes' => $late,
                                ],
                            ];
                        }
                        if ($assoc->contains(fn ($e) => $e->clock_out === null)) {
                            continue; // still open : no departure yet (the presence engine alike)
                        }
                        $lastOut = $assoc->sortByDesc('clock_out')->first()->clock_out;
                        $early = \App\Modules\Workforce\Presence\ShiftDeviation::earlyMinutes($expEnd, $lastOut, (int) $dayRules['departure_tolerance_minutes']);
                        if ($early !== null) {
                            $anomalies[] = [
                                'type' => TimesheetLine::ANOMALY_EARLY_DEPARTURE,
                                'severity' => TimesheetLine::SEVERITY_INFO,
                                'details' => [
                                    'shift_id' => $shift->id,
                                    'clock_out' => $lastOut->toIso8601String(),
                                    'shift_end' => $shift->end_at->toIso8601String(),
                                    'expected_at' => $expEnd->toIso8601String(),
                                    'early_minutes' => $early,
                                ],
                            ];
                        }
                    }
                }

                // LOT H: premium-hour buckets. Night minutes from the effective night-work window;
                // Sunday minutes from the calendar day (no invented data). Holiday majoration is NOT
                // computed — it requires a per-Market public-holiday calendar that does not exist yet
                // (documented in ADR); omitted rather than guessed.
                $nightMinutes = 0;
                // P1-8 — the night window in force ON THAT DAY (a company setting has an effective date : a period across
                // it applies the window from that date on ; was : the window of the period's first day for every day)
                [$nightStart, $nightEnd] = $nightWindowAt($dateCarbon);
                if (is_string($nightStart) && is_string($nightEnd)) {
                    foreach ($dayAllocations as $alloc) {
                        $e = $alloc['entry'];
                        if ($e->clock_in && $e->clock_out) {
                            $nightMinutes += $this->nightOverlapMinutes($e->clock_in, $e->clock_out, $dateCarbon, $nightStart, $nightEnd, $zone);
                            // PAY-FIX-B1 — a break taken at night is not night WORK (unless counted as working time)
                            foreach ($breakIncludedInWorktime ? [] : $e->breaks as $b) {
                                if ($b->start_at && $b->end_at && $b->end_at->gt($b->start_at)) {
                                    $nightMinutes -= $this->nightOverlapMinutes($b->start_at->max($e->clock_in), $b->end_at->min($e->clock_out), $dateCarbon, $nightStart, $nightEnd, $zone);
                                }
                            }
                            $nightMinutes = max(0, $nightMinutes);
                        }
                    }
                }
                $sundayMinutes = $dateCarbon->isSunday() ? $workedMinutes : 0;
                // P1-8 — hours worked on a public holiday, from the Market's calendar (DATA, no majoration computed) ;
                // no calendar for that year → `holiday_calendar` = missing, the screens say so, nothing is guessed.
                // ADR-910 R4 — the SAME territorial calendar as the planning (national + subdivision of the place)
                $holidaySubdivision ??= app(\App\Core\Workforce\Services\WorkforceRuleResolver::class)->subdivisionFor(
                    \App\Core\Models\Company::withoutGlobalScopes()->find($companyId), $contract) ?? '';
                $holidays = \App\Core\Markets\PublicHolidays::calendarFor($marketKey, (int) $dateCarbon->year, $holidaySubdivision ?: null);
                $holidayName = $holidays[$dateString] ?? null;
                $holidayMinutes = $holidayName !== null ? $workedMinutes : 0;

                // --- Create line ---
                TimesheetLine::create([
                    'company_id' => $companyId,
                    'timesheet_period_id' => $period->id,
                    'employee_id' => $employeeId,
                    'date' => $dateString,
                    'worked_minutes' => $workedMinutes,
                    'break_minutes' => $breakMinutes,
                    'daily_overtime_minutes' => $dailyOvertimeMinutes,
                    'planned_minutes' => empty($dayAllocations) ? $plannedMinutes : $plannedOnDay,
                    'leave_minutes' => $leaveMinutes,
                    'leave_type_code' => $leaveTypeCode,
                    'is_leave_day' => $isLeaveDay,
                    'is_rest_day' => false,
                    'anomalies' => ! empty($anomalies) ? $anomalies : null,
                ] + ($c23 ? ['tracking_mode' => $track['tracking'], 'day_fraction' => $dayFraction] : []) + [
                    'metadata' => [
                        'night_minutes' => $nightMinutes,
                        'sunday_minutes' => $sundayMinutes,
                        'holiday_minutes' => $holidayMinutes,
                        'holiday_name' => $holidayName,
                        'holiday_calendar' => $holidays === null ? 'missing' : 'market',
                        // P1-8 — the night window applied (convention / company setting) ; null = not defined : the night
                        // hours are then unknown (said on screen), not zero
                        'night_window' => (is_string($nightStart) && is_string($nightEnd)) ? $nightStart.'–'.$nightEnd : null,
                        'weekly_overtime_minutes' => 0, // renseigné après la boucle (dernier jour de semaine)
                        'paid_break_minutes' => $paidBreakMinutes,
                        'break_included_in_worktime' => $breakIncludedInWorktime,
                        'break_paid' => $breakPaid,
                        'declaration' => $decl ? ['id' => $decl->id, 'kind' => $decl->kind, 'status' => $decl->status, 'declared_by' => $decl->declared_by] : null, // C2.3
                        // C2.3.1 — the hours beyond the threshold are a finding to qualify (C4), with their provenance
                        'overtime_basis' => $dailyOvertimeMinutes > 0 ? $overtimeBasis : null,
                    ],
                    'source_snapshot' => [
                        'time_entries' => $timeEntrySnapshots,
                        'shifts' => $shiftSnapshots,
                        'leave_requests' => $leaveSnapshots,
                    ],
                ]);
            }

            // Weekly overtime detection
            $weeklyWorked = [];
            $allLines = $period->lines()->get();
            foreach ($allLines as $line) {
                $weekNum = $line->date->isoWeek();
                $weeklyWorked[$weekNum] = ($weeklyWorked[$weekNum] ?? 0) + $line->worked_minutes;
            }
            $weeklyThreshold = (int) ($weeklyHours * 60);
            foreach ($weeklyWorked as $weekNum => $total) {
                // C2.3 — a week counted in days has no hourly overtime (whatever was punched)
                $daysWeek = $allLines->filter(fn ($l) => $l->date->isoWeek() === $weekNum)->contains(fn ($l) => $l->day_fraction !== null);
                if (! $daysWeek && $total > $weeklyThreshold) {
                    // Add weekly overtime anomaly to the last day of that week in the period
                    $lastDayOfWeek = $allLines
                        ->filter(fn ($l) => $l->date->isoWeek() === $weekNum)
                        ->sortByDesc('date')
                        ->first();

                    if ($lastDayOfWeek) {
                        // P0 (ADR-701) : heures sup HEBDOMADAIRES conservées comme QUANTITÉ en metadata
                        // (dernier jour de la semaine), N'EST PLUS une anomalie. Distincte des HS journalières
                        // (pas de somme automatique → pas de double comptage jour/semaine à l'affichage).
                        $meta = $lastDayOfWeek->metadata ?? [];
                        $meta['weekly_overtime_minutes'] = $total - $weeklyThreshold;
                        $meta['weekly_overtime_details'] = [
                            'actual_weekly' => $total,
                            'threshold' => $weeklyThreshold,
                            'week_number' => $weekNum,
                            'weekly_source' => $overtimeBasis['weekly_source'], 'qualified' => false, // C2.3.1
                        ];
                        $lastDayOfWeek->metadata = $meta;
                        // ADR-979 (anomaly H) — this line was created by THIS generation, in this transaction, for a period
                        // accepted at the top under its lock : draft, or submitted (ADR-910 R7) ; approved and locked sheets
                        // never reach here. The line guard (« draft only ») protects lines from every other path ; applied
                        // here, it made each regeneration of a submitted sheet with weekly overtime fail.
                        $lastDayOfWeek->saveQuietly();
                    }
                }
            }

            // Recompute totals
            $period->recomputeTotals();
            if ($c23) { // C2.3 — the period's counting (from the contract) and its worked days (never hours)
                // C2.3.1 — an unknown counting (days package not established by the Market) wins : nothing is computed on it
                $period->counting = isset($countingSeen['unknown']) ? 'unknown' : (isset($countingSeen['days']) ? (isset($countingSeen['hours']) ? 'mixed' : 'days') : 'hours');
                $period->total_worked_days = isset($countingSeen['days']) || isset($countingSeen['unknown']) ? round((float) $period->lines()->sum('day_fraction'), 2) : null;
            }
            $period->save();

            app(AuditLogger::class)->logCompany(
                companyId: $companyId,
                action: 'timesheet.generated',
                targetType: 'timesheet_period',
                targetId: (string) $period->id,
                options: [
                    'metadata' => [
                        'category' => 'workforce.timesheet',
                        'employee_id' => $employeeId,
                        'period_start' => $start->toDateString(),
                        'period_end' => $end->toDateString(),
                        'line_count' => $period->lines()->count(),
                        'anomaly_count' => $period->anomaly_count,
                    ],
                ],
            );

            return $period;
        });
    }

    /**
     * Minutes of [clockIn, clockOut] that fall inside the night-work window anchored on $day.
     * Handles a window crossing midnight (e.g. 21:00 → 06:00) by testing the current and previous
     * night windows. "HH:MM" strings; returns 0 when the window is malformed.
     */
    private function nightOverlapMinutes(Carbon $clockIn, Carbon $clockOut, Carbon $day, string $start, string $end, string $zone = 'UTC'): int
    {
        if (! str_contains($start, ':') || ! str_contains($end, ':')) {
            return 0;
        }

        [$sh, $sm] = array_map('intval', explode(':', $start));
        [$eh, $em] = array_map('intval', explode(':', $end));

        // ADR-893 — the night window is LOCAL time (21:00 Paris), punches are UTC instants : build the window in the zone
        $winStart = Carbon::parse($day->toDateString(), $zone)->setTime($sh, $sm)->utc();
        $winEnd = Carbon::parse($day->toDateString(), $zone)->setTime($eh, $em);
        if ($winEnd->lte(Carbon::parse($day->toDateString(), $zone)->setTime($sh, $sm))) {
            $winEnd->addDay();
        }
        $winEnd = $winEnd->utc();

        // P1-8 — only the part of the punch that belongs to THIS local day (the line's day, ADR-893) : a punch across
        // midnight is split between two lines ; counting it whole on both doubled the night hours (5 h → 10 h).
        $dayStart = Carbon::parse($day->toDateString(), $zone)->startOfDay()->utc();
        $dayEnd = $dayStart->copy()->addDay();
        $clockIn = $clockIn->greaterThan($dayStart) ? $clockIn : $dayStart;
        $clockOut = $clockOut->lessThan($dayEnd) ? $clockOut : $dayEnd;
        if ($clockOut->lte($clockIn)) {
            return 0;
        }

        $minutes = 0;
        foreach ([0, -1] as $offset) {
            $ws = $winStart->copy()->addDays($offset);
            $we = $winEnd->copy()->addDays($offset);
            $overlapStart = $clockIn->greaterThan($ws) ? $clockIn : $ws;
            $overlapEnd = $clockOut->lessThan($we) ? $clockOut : $we;
            if ($overlapEnd->greaterThan($overlapStart)) {
                $minutes += $overlapStart->diffInMinutes($overlapEnd);
            }
        }

        return $minutes;
    }

    /** Planned minutes of the slots falling on one civil day of the zone (a slot across midnight shared prorata). */
    private static function plannedOnDay(\Illuminate\Support\Collection $shifts, string $date, string $zone): int
    {
        $dayStart = \Carbon\CarbonImmutable::parse($date, $zone)->startOfDay();
        $dayEnd = $dayStart->addDay();
        $total = 0.0;
        foreach ($shifts as $s) {
            $S = \App\Core\Workforce\ShiftTime::startInstant($s);
            $E = \App\Core\Workforce\ShiftTime::endInstant($s);
            $length = $S->diffInMinutes($E);
            if ($length <= 0) {
                continue;
            }
            $overlap = max(0, min($E->getTimestamp(), $dayEnd->getTimestamp()) - max($S->getTimestamp(), $dayStart->getTimestamp())) / 60;
            $total += $s->plannedWorkMinutes() * $overlap / $length;
        }

        return (int) round($total);
    }

}
