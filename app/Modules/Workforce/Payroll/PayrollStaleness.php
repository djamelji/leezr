<?php

namespace App\Modules\Workforce\Payroll;

use App\Core\Workforce\EmploymentContract;
use App\Core\Workforce\LeaveRequest;
use App\Core\Workforce\PayrollRun;
use App\Core\Workforce\TimesheetPeriod;

/**
 * ADR-912 (U5, UX-21) — « À recalculer » : a COMPUTED period whose sources changed after its computation (a timesheet
 * of the period, a contract covering it, an absence in it, modified after `computed_at`). Read at display time from
 * the records themselves — no stored flag, no migration. It never blocks anything by itself : the existing rules
 * (validation, R1.1) stay the authority ; it tells the reader that the figures shown predate a change.
 */
final class PayrollStaleness
{
    /** @return array{stale: bool, reasons: array<string, int>} */
    public static function of(PayrollRun $run): array
    {
        if ($run->status !== PayrollRun::STATUS_COMPUTED || ! $run->computed_at) {
            return ['stale' => false, 'reasons' => []];
        }
        $from = $run->period_start->toDateString();
        $to = $run->period_end->toDateString();
        $after = $run->computed_at;
        $company = (int) $run->company_id;

        $reasons = array_filter([
            'timesheets' => TimesheetPeriod::withoutGlobalScopes()->where('company_id', $company)
                ->whereDate('period_start', '<=', $to)->whereDate('period_end', '>=', $from)->where('updated_at', '>', $after)->count(),
            'contracts' => EmploymentContract::withoutGlobalScopes()->where('company_id', $company)
                ->whereDate('start_date', '<=', $to)->where(fn ($q) => $q->whereNull('end_date')->orWhereDate('end_date', '>=', $from))->where('updated_at', '>', $after)->count(),
            'absences' => LeaveRequest::withoutGlobalScopes()->where('company_id', $company)
                ->whereDate('date_from', '<=', $to)->whereDate('date_to', '>=', $from)->where('updated_at', '>', $after)->count(),
        ]);

        return ['stale' => $reasons !== [], 'reasons' => $reasons];
    }
}
