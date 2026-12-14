<?php

namespace App\Modules\Workforce\ReadModels;

use App\Core\Workforce\Employee;
use App\Core\Workforce\LeaveRequest;
use App\Core\Workforce\PayrollRun;
use App\Core\Workforce\Shift;
use App\Core\Workforce\TimeEntry;
use App\Core\Workforce\TimesheetLine;
use App\Core\Workforce\TimesheetPeriod;
use Carbon\CarbonImmutable;

/**
 * MF-2 (M-E J-09) — « Mes heures » : the employee's OWN time, day by day, over a short range. A reading of the data
 * that already exists — no second time engine, no value computed here that another engine owns :
 *
 *  - planned  = the person's published (or completed) shifts that were not replaced (same rule as « my shifts »),
 *               planned work minutes as the Shift model computes them ;
 *  - worked   = net minutes of COMPLETED time entries (breaks already deducted by TimeEntry), by work day ;
 *               a running entry is said apart, never counted ;
 *  - clockings = each entry's in / out times and its break minutes ;
 *  - a day covered by a line of the person's timesheet takes the line's planned / worked / break minutes : that is
 *    the figure the timesheet holds (possibly corrected, then submitted or validated) — `source` = timesheet ;
 *    otherwise the live data above — `source` = live ;
 *  - variance = worked − planned, only on a day that has a plan or worked time (an indication, never a decision) ;
 *  - absence  = approved leave covering the day (its type) ;
 *  - validation = the status of the person's timesheet period covering the day (none, draft, submitted, approved,
 *                 rejected, locked) ;
 *  - established overtime / complementary hours = ONLY what an engine has already established : the overtime of an
 *    approved or locked timesheet period, and, for a computed payroll run, the overtime and complementary hours of
 *    the person's payroll line with the engine that produced them. Nothing is estimated here.
 */
final class PersonalTimeHistoryReadModel
{
    public const MAX_DAYS = 62;

    private const ESTABLISHED_TIMESHEET = [TimesheetPeriod::STATUS_APPROVED, TimesheetPeriod::STATUS_LOCKED];

    private const ESTABLISHED_RUN = [PayrollRun::STATUS_COMPUTED, PayrollRun::STATUS_VALIDATED, PayrollRun::STATUS_EXPORTED];

    public static function forEmployee(Employee $employee, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $companyId = (int) $employee->company_id;
        $employeeId = (int) $employee->id;
        [$a, $b] = [$from->toDateString(), $to->toDateString()];

        $shifts = Shift::withoutGlobalScopes()->where('company_id', $companyId)->where('employee_id', $employeeId)
            ->whereIn('status', [Shift::STATUS_PUBLISHED, Shift::STATUS_COMPLETED])
            ->whereBetween('date', [$a, $b])
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('workforce_shifts as r')
                ->whereColumn('r.replaces_shift_id', 'workforce_shifts.id')->where('r.company_id', $companyId)->where('r.status', '!=', Shift::STATUS_CANCELLED))
            ->orderBy('start_at')->get();

        $entries = TimeEntry::withoutGlobalScopes()->where('company_id', $companyId)->where('employee_id', $employeeId)
            ->whereDate('date', '>=', $a)->whereDate('date', '<=', $b)->orderBy('clock_in')->get();

        $leaves = LeaveRequest::withoutGlobalScopes()->with('leaveType:id,name')
            ->where('company_id', $companyId)->where('employee_id', $employeeId)->where('status', LeaveRequest::STATUS_APPROVED)
            ->whereDate('date_from', '<=', $b)->whereDate('date_to', '>=', $a)->get();

        $periods = TimesheetPeriod::withoutGlobalScopes()->where('company_id', $companyId)->where('employee_id', $employeeId)
            // MF-2 — plus every finished sheet of mine still to SEND, whatever the range shown : the home counter « feuilles à
            // envoyer » leads here, so they are never out of sight (same rule as that counter)
            ->where(fn ($q) => $q->where(fn ($w) => $w->whereDate('period_start', '<=', $b)->whereDate('period_end', '>=', $a))
                ->orWhere(fn ($w) => $w->where('status', TimesheetPeriod::STATUS_DRAFT)->whereDate('period_end', '<', CarbonImmutable::today()->toDateString())))
            ->withCount(['lines' => fn ($q) => $q->withoutGlobalScopes()])->orderBy('period_start')->get();

        $lines = TimesheetLine::withoutGlobalScopes()->where('company_id', $companyId)->where('employee_id', $employeeId)
            ->whereIn('timesheet_period_id', $periods->pluck('id'))->whereDate('date', '>=', $a)->whereDate('date', '<=', $b)
            ->get()->keyBy(fn ($l) => CarbonImmutable::parse($l->date)->toDateString());

        $days = [];
        $totals = ['planned_minutes' => 0, 'worked_minutes' => 0, 'break_minutes' => 0];
        for ($d = $from; $d->lte($to); $d = $d->addDay()) {
            $date = $d->toDateString();
            $dayShifts = $shifts->filter(fn ($s) => $s->date?->toDateString() === $date);
            $dayEntries = $entries->filter(fn ($e) => CarbonImmutable::parse($e->date)->toDateString() === $date);
            $completed = $dayEntries->where('status', TimeEntry::STATUS_COMPLETED);
            $line = $lines->get($date);
            [$planned, $worked, $breaks, $source] = $line
                ? [(int) $line->planned_minutes, (int) $line->worked_minutes, (int) $line->break_minutes, 'timesheet']
                : [(int) $dayShifts->sum(fn ($s) => $s->plannedWorkMinutes()), (int) $completed->sum('total_worked_minutes'), (int) $completed->sum('total_break_minutes'), 'live'];
            $leave = $leaves->first(fn ($l) => CarbonImmutable::parse($l->date_from)->toDateString() <= $date && CarbonImmutable::parse($l->date_to)->toDateString() >= $date);
            $period = $periods->first(fn ($p) => CarbonImmutable::parse($p->period_start)->toDateString() <= $date && CarbonImmutable::parse($p->period_end)->toDateString() >= $date);

            $totals['planned_minutes'] += $planned;
            $totals['worked_minutes'] += $worked;
            $totals['break_minutes'] += $breaks;

            $days[] = [
                'date' => $date,
                'source' => $source,
                'planned_minutes' => $planned,
                'shifts' => $dayShifts->map(fn ($s) => ['start_at' => $s->start_at?->toIso8601String(), 'end_at' => $s->end_at?->toIso8601String()])->values()->all(),
                'worked_minutes' => $worked,
                'break_minutes' => $breaks,
                'clockings' => $dayEntries->map(fn ($e) => [
                    'clock_in' => $e->clock_in?->toIso8601String(),
                    'clock_out' => $e->clock_out?->toIso8601String(),
                    'worked_minutes' => $e->status === TimeEntry::STATUS_COMPLETED ? (int) $e->total_worked_minutes : null,
                    'break_minutes' => (int) $e->total_break_minutes,
                    'running' => in_array($e->status, [TimeEntry::STATUS_WORKING, TimeEntry::STATUS_ON_BREAK], true),
                ])->values()->all(),
                'variance_minutes' => ($planned > 0 || $worked > 0) ? $worked - $planned : null,
                'absence' => $leave ? ['type' => $leave->leaveType?->name, 'leave_request_id' => $leave->id]
                    : ($line?->is_leave_day ? ['type' => $line->leave_type_code, 'leave_request_id' => null] : null),
                'rest_day' => (bool) ($line?->is_rest_day ?? false),
                'validation' => $period?->status ?? 'none',
                'established_overtime_minutes' => ($line && $period && in_array($period->status, self::ESTABLISHED_TIMESHEET, true))
                    ? (int) $line->daily_overtime_minutes : null,
            ];
        }
        $totals['variance_minutes'] = $totals['worked_minutes'] - $totals['planned_minutes'];

        return [
            'from' => $a,
            'to' => $b,
            'days' => $days,
            'totals' => $totals,
            'periods' => $periods->map(fn ($p) => [
                'id' => $p->id, // my own period : the existing submit action (guarded on ownership) applies to a draft
                'from' => CarbonImmutable::parse($p->period_start)->toDateString(),
                'to' => CarbonImmutable::parse($p->period_end)->toDateString(),
                'status' => $p->status,
                // MF-2 — sendable only with its lines (the submission refuses an empty sheet : HR generates it first)
                'submittable' => $p->status === TimesheetPeriod::STATUS_DRAFT && $p->lines_count > 0,
                'worked_minutes' => (int) $p->total_worked_minutes, // the timesheet's own total (it may hold no daily line)
                'planned_minutes' => (int) $p->total_planned_minutes,
                'established_overtime_minutes' => in_array($p->status, self::ESTABLISHED_TIMESHEET, true) ? (int) $p->total_overtime_minutes : null,
                'rejection_reason' => $p->status === TimesheetPeriod::STATUS_REJECTED ? $p->rejection_reason : null,
            ])->values()->all(),
            'payroll' => self::payroll($companyId, $employeeId, $a, $b),
        ];
    }

    /** Overtime and complementary hours a computed payroll run has established for this person — with the engine. */
    private static function payroll(int $companyId, int $employeeId, string $a, string $b): array
    {
        return \App\Core\Workforce\PayrollLine::withoutGlobalScopes()
            ->join('workforce_payroll_runs as r', 'r.id', '=', 'workforce_payroll_lines.payroll_run_id')
            ->where('workforce_payroll_lines.company_id', $companyId)->where('workforce_payroll_lines.employee_id', $employeeId)
            ->whereIn('r.status', self::ESTABLISHED_RUN)
            ->whereDate('r.period_start', '<=', $b)->whereDate('r.period_end', '>=', $a)
            ->orderBy('r.period_start')
            ->get(['workforce_payroll_lines.total_overtime_minutes', 'workforce_payroll_lines.metadata', 'r.period_start', 'r.period_end', 'r.status'])
            ->map(function ($l) {
                $meta = is_array($l->metadata) ? $l->metadata : (json_decode((string) $l->metadata, true) ?: []);
                $engine = $meta['counting_engine'] ?? 'legacy';

                return [
                    'from' => CarbonImmutable::parse($l->period_start)->toDateString(),
                    'to' => CarbonImmutable::parse($l->period_end)->toDateString(),
                    'run_status' => $l->status,
                    'engine' => $engine,
                    'overtime_minutes' => (int) $l->total_overtime_minutes,
                    // complementary hours are only established by the C4 engine (part time) ; never inferred under legacy
                    'complementary_minutes' => $engine === 'c4' ? (int) ($meta['complementary_minutes'] ?? 0) : null,
                    'overtime_qualified' => (bool) ($meta['overtime_qualified'] ?? false),
                ];
            })->values()->all();
    }
}
