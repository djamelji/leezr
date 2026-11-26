<?php

namespace App\Modules\Workforce\Time\Tracking;

use App\Core\Workforce\DayDeclaration;
use App\Core\Workforce\Employee;
use App\Core\Workforce\LeaveRequest;
use App\Core\Workforce\TimeEntry;
use App\Modules\Workforce\Contract\Amendments\ContractSituation;
use App\Modules\Workforce\Time\Policies\TimePolicyResolver;
use Carbon\CarbonImmutable;

/**
 * C2.3 (ADR-907) — the counter of a contract counted in DAYS : the cap is the contract's (`forfait_days`, C2, as the
 * contract stands at the end of the window) ; worked days are the declared days and half days (not rejected) — or the
 * punched days of a person in mode A — never on an approved leave (a worked declaration on a leave is a CONFLICT, not
 * counted) ; leaves are shown apart. Nothing is converted into hours. The reference period of the cap is not published
 * as data : the window shown is the calendar year, said as a presentation, never as a rule.
 */
final class ForfaitDaysCounter
{
    public static function for(Employee $employee, int $year): array
    {
        $from = CarbonImmutable::create($year, 1, 1);
        $to = $from->endOfYear()->startOfDay();
        $at = min($to, CarbonImmutable::today()->max($from));
        $values = ContractSituation::at($employee, $at)['values'] ?? [];
        $cap = isset($values['forfait_days']) && $values['forfait_days'] !== null ? (int) $values['forfait_days'] : null;

        $leaveDates = [];
        $leaves = LeaveRequest::withoutGlobalScopes()->where('company_id', $employee->company_id)->where('employee_id', $employee->id)
            ->whereIn('status', [LeaveRequest::STATUS_APPROVED, LeaveRequest::STATUS_CONSUMED])
            ->whereDate('date_from', '<=', $to->toDateString())->whereDate('date_to', '>=', $from->toDateString())->get(['date_from', 'date_to']);
        foreach ($leaves as $l) {
            for ($d = CarbonImmutable::parse($l->date_from)->max($from); $d->lte(CarbonImmutable::parse($l->date_to)->min($to)); $d = $d->addDay()) {
                $leaveDates[$d->toDateString()] = true;
            }
        }

        $decl = DayDeclaration::withoutGlobalScopes()->where('company_id', $employee->company_id)->where('employee_id', $employee->id)
            ->whereBetween('date', [$from->toDateString(), $to->toDateString()])->where('status', '!=', 'rejected')->get();
        $worked = 0.0;
        $pending = 0.0;
        $rest = 0;
        $absence = 0;
        $conflicts = [];
        $byMonth = array_fill(1, 12, 0.0);
        foreach ($decl as $d) {
            $date = $d->date->toDateString();
            if (! (TimePolicyResolver::at($employee, $date)['eligible_days'] ?? false)) {
                continue; // a day of the contract counted in hours (before / after a regime change) is not a forfait day
            }
            $days = $d->days();
            if ($days > 0 && isset($leaveDates[$date])) {
                $conflicts[] = $date;

                continue;
            }
            $worked += $days;
            $byMonth[(int) $d->date->month] += $days;
            $d->status === 'declared' && $pending += $days;
            $d->kind === 'rest' && $rest++;
            $d->kind === 'absence' && $absence++;
        }
        // a person counted in days but in mode A (punch) : the punched days count, never their hours
        $declared = $decl->map(fn ($d) => $d->date->toDateString())->flip();
        $punched = TimeEntry::withoutGlobalScopes()->where('company_id', $employee->company_id)->where('employee_id', $employee->id)
            ->whereBetween('date', [$from->toDateString(), $to->toDateString()])->whereNotNull('clock_in')->pluck('date')
            ->map(fn ($d) => CarbonImmutable::parse($d)->toDateString())->unique();
        foreach ($punched as $date) {
            if ($declared->has($date) || isset($leaveDates[$date]) || ! (TimePolicyResolver::at($employee, $date)['eligible_days'] ?? false)) {
                continue;
            }
            $worked += 1;
            $byMonth[(int) substr($date, 5, 2)] += 1;
        }

        return [
            'year' => $year, 'cap' => $cap, 'cap_source' => $cap !== null ? 'contract' : null,
            'worked_days' => $worked, 'pending_days' => $pending, 'remaining_days' => $cap !== null ? $cap - $worked : null,
            'over_cap' => $cap !== null && $worked > $cap, 'rest_days_declared' => $rest, 'absence_days_declared' => $absence,
            'leave_days' => count($leaveDates), 'conflicts' => array_values(array_unique($conflicts)),
            'by_month' => array_map(fn ($v) => round($v, 1), $byMonth),
            'reference' => 'calendar_year', 'reference_published' => false, // a presentation, not a published rule
        ];
    }
}
