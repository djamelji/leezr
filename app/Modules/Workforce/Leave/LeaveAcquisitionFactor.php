<?php

namespace App\Modules\Workforce\Leave;

use App\Core\Models\Company;
use App\Core\Workforce\Employee;
use App\Core\Workforce\EmploymentContract;
use App\Core\Workforce\LeaveRequest;
use App\Modules\Workforce\Counting\CountingRules;
use Carbon\Carbon;

/**
 * C5 (ADR-909) — the fraction of a month that ACQUIRES leave for one employee : calendar days covered by the employment
 * (entry and exit inside the month), minus the days of absences that SUSPEND acquisition. Which absence categories
 * suspend is NEVER decided here : it comes from the validated rule `leave_accrual_suspension` (convention, then Market).
 * Without a validated rule nothing is deducted and the result says so (`suspension` = 'not_evaluated'), never a guess.
 */
class LeaveAcquisitionFactor
{
    /** @return array{factor: float, covered_days: int, suspended_days: int, days_in_month: int, suspension: string, reason: string} */
    public static function forMonth(Employee $employee, string $periodKey): array
    {
        $start = Carbon::parse($periodKey.'-01')->startOfDay();
        $end = $start->copy()->endOfMonth()->startOfDay();
        $dim = (int) $start->daysInMonth;
        $from = $start->copy();
        $to = $end->copy();
        if ($employee->hire_date && $employee->hire_date->gt($from)) {
            $from = $employee->hire_date->copy()->startOfDay();
        }
        $contract = EmploymentContract::withoutGlobalScopes()->where('company_id', $employee->company_id)->where('employee_id', $employee->id)
            ->whereIn('status', [EmploymentContract::STATUS_ACTIVE, EmploymentContract::STATUS_SUSPENDED, EmploymentContract::STATUS_TERMINATED])->orderByDesc('start_date')->first();
        if ($contract?->end_date && $contract->end_date->lt($to)) {
            $to = $contract->end_date->copy()->startOfDay();
        }
        if ($to->lt($from)) {
            return ['factor' => 0.0, 'covered_days' => 0, 'suspended_days' => 0, 'days_in_month' => $dim, 'suspension' => 'none', 'reason' => 'not_employed'];
        }
        $covered = (int) $from->diffInDays($to) + 1;

        // suspensions : only with a validated rule
        $company = Company::find($employee->company_id);
        $rule = $company ? CountingRules::read($company, $contract, $start->toDateString(), 'leave_accrual_suspension') : ['usable' => false];
        $suspended = 0;
        $reducedOut = [];
        $status = 'not_evaluated';
        if ($rule['usable'] ?? false) {
            $cats = (array) ($rule['value']['categories'] ?? []);
            $status = 'applied';
            if ($cats) {
                $days = [];
                $leaves = LeaveRequest::withoutGlobalScopes()->with('leaveType')->where('company_id', $employee->company_id)->where('employee_id', $employee->id)
                    ->whereIn('status', [LeaveRequest::STATUS_APPROVED, LeaveRequest::STATUS_CONSUMED])
                    ->whereDate('date_from', '<=', $to->toDateString())->whereDate('date_to', '>=', $from->toDateString())->get();
                foreach ($leaves as $l) {
                    if (! in_array($l->leaveType?->category, $cats, true) || $l->start_time) { // a partial absence never suspends a day
                        continue;
                    }
                    for ($d = max($l->date_from->copy(), $from->copy()); $d->lte(min($l->date_to->copy(), $to->copy())); $d->addDay()) {
                        $days[$d->toDateString()] = true;
                    }
                }
                $suspended = count($days);
            }
            // ADR-926 — absences that acquire at a REDUCED rate (L3141-5-1 : non-occupational sickness, 2 ouvrables / month) :
            // counted apart (never suspended, never full) ; the paid-leave types with a setup value them (AccrueLeaveUseCase)
            foreach ((array) ($rule['value']['reduced'] ?? []) as $spec) {
                $rd = [];
                $leaves = LeaveRequest::withoutGlobalScopes()->with('leaveType')->where('company_id', $employee->company_id)->where('employee_id', $employee->id)
                    ->whereIn('status', [LeaveRequest::STATUS_APPROVED, LeaveRequest::STATUS_CONSUMED])
                    ->whereDate('date_from', '<=', $to->toDateString())->whereDate('date_to', '>=', $from->toDateString())->get();
                foreach ($leaves as $l) {
                    if ($l->leaveType?->category !== ($spec['category'] ?? null) || $l->start_time) {
                        continue;
                    }
                    for ($d = max($l->date_from->copy(), $from->copy()); $d->lte(min($l->date_to->copy(), $to->copy())); $d->addDay()) {
                        $rd[$d->toDateString()] = true;
                    }
                }
                if ($rd) {
                    $reducedOut[] = ['category' => $spec['category'], 'days' => count($rd), 'spec' => $spec];
                }
            }
        }
        $net = max(0, $covered - $suspended);

        return ['factor' => round($net / $dim, 6), 'covered_days' => $covered, 'suspended_days' => $suspended, 'days_in_month' => $dim, 'suspension' => $status,
            'reason' => $covered < $dim ? 'partial_month' : 'full_month', 'reduced' => $reducedOut, 'contract_id' => $contract?->id];
    }
}
