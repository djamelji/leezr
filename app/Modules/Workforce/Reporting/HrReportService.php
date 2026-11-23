<?php

namespace App\Modules\Workforce\Reporting;

use App\Core\Workforce\Department;
use App\Core\Workforce\Employee;
use App\Core\Workforce\Expense;
use App\Core\Workforce\LeaveRequest;
use App\Core\Workforce\TimesheetPeriod;
use Carbon\CarbonImmutable;

/**
 * ADR-873 — HR reporting from REAL data only (no estimate, no fake counter): headcount (by department), hires / exits
 * per month, approved absence days per month and type, approved worked hours per month, approved expenses per month.
 * Collective figures: reserved to the domain's « see all » authority (ADR-816), enforced by the controller.
 */
final class HrReportService
{
    public function summary(int $companyId, int $months = 12): array
    {
        $to = CarbonImmutable::now()->endOfMonth();
        $from = $to->subMonths($months - 1)->startOfMonth();
        $keys = collect(range(0, $months - 1))->map(fn ($i) => $from->addMonths($i)->format('Y-m'))->all();
        $series = fn () => array_fill_keys($keys, 0);

        $employees = Employee::query()->where('company_id', $companyId)->get(['id', 'status', 'department_id', 'hire_date', 'termination_date']);
        $deptNames = Department::query()->where('company_id', $companyId)->pluck('name', 'id');
        $hires = $series(); $exits = $series();
        foreach ($employees as $e) {
            if ($e->hire_date && isset($hires[$e->hire_date->format('Y-m')])) { $hires[$e->hire_date->format('Y-m')]++; }
            if ($e->termination_date && isset($exits[$e->termination_date->format('Y-m')])) { $exits[$e->termination_date->format('Y-m')]++; }
        }
        $absence = [];
        LeaveRequest::query()->where('company_id', $companyId)->whereIn('status', [LeaveRequest::STATUS_APPROVED, LeaveRequest::STATUS_CONSUMED])
            ->whereDate('date_from', '>=', $from->toDateString())->with('leaveType:id,code,name')->get()
            ->each(function ($l) use (&$absence, $series) {
                $type = $l->leaveType?->name ?? $l->leaveType?->code ?? '—';
                $absence[$type] ??= $series();
                $m = $l->date_from->format('Y-m');
                if (isset($absence[$type][$m])) { $absence[$type][$m] += round($l->days_count_hundredths / 100, 2); }
            });
        $hours = $series();
        TimesheetPeriod::query()->where('company_id', $companyId)->whereIn('status', [TimesheetPeriod::STATUS_APPROVED, TimesheetPeriod::STATUS_LOCKED])
            ->whereDate('period_start', '>=', $from->toDateString())->get(['period_start', 'total_worked_minutes'])
            ->each(function ($t) use (&$hours) { $m = $t->period_start->format('Y-m'); if (isset($hours[$m])) { $hours[$m] += round($t->total_worked_minutes / 60, 1); } });
        $expenses = $series();
        Expense::query()->where('company_id', $companyId)->where('status', 'approved')->whereDate('spent_on', '>=', $from->toDateString())->get(['spent_on', 'amount_cents'])
            ->each(function ($x) use (&$expenses) { $m = $x->spent_on->format('Y-m'); if (isset($expenses[$m])) { $expenses[$m] += $x->amount_cents / 100; } });

        return [
            'period' => ['from' => $from->toDateString(), 'to' => $to->toDateString(), 'months' => $keys],
            'headcount' => ['active' => $employees->where('status', 'active')->count(),
                'by_department' => $employees->where('status', 'active')->groupBy('department_id')->map(fn ($g, $d) => ['department' => $deptNames[$d] ?? null, 'count' => $g->count()])->values()->all()],
            'hires' => $hires, 'exits' => $exits, 'absence_days' => $absence, 'worked_hours' => $hours, 'expenses' => $expenses,
        ];
    }

    public function csv(array $s): string
    {
        $rows = [array_merge(['indicateur'], $s['period']['months'])];
        $rows[] = array_merge(['embauches'], array_values($s['hires']));
        $rows[] = array_merge(['sorties'], array_values($s['exits']));
        $rows[] = array_merge(['heures_travaillees_validees'], array_values($s['worked_hours']));
        $rows[] = array_merge(['notes_de_frais_validees'], array_values($s['expenses']));
        foreach ($s['absence_days'] as $type => $vals) {
            $rows[] = array_merge(['absence_jours:'.$type], array_values($vals));
        }
        $cell = fn ($v) => (is_string($v) && $v !== '' && in_array($v[0], ['=', '+', '-', '@'], true)) ? "'".$v : (string) $v;

        return implode("\n", array_map(fn ($r) => implode(';', array_map(fn ($v) => str_contains((string) $v, ';') ? '"'.str_replace('"', '""', (string) $v).'"' : $cell($v), $r)), $rows))."\n";
    }
}
