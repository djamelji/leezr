<?php

namespace App\Modules\Workforce\Payroll;

use App\Core\Workforce\EmploymentContract;
use App\Core\Workforce\LeaveRequest;
use App\Core\Workforce\PayrollRun;
use App\Core\Workforce\TimesheetPeriod;

/**
 * ADR-912 (U5, UX-21) — « À recalculer » : a COMPUTED period whose sources changed after its computation (a timesheet
 * of the period, a contract covering it, an absence in it, modified after `computed_at`). Read at display time from
 * the records themselves — no stored flag, no migration.
 */
final class PayrollStaleness
{
    /** @return array{stale: bool, reasons: array<string, int>, line_count?: int} */
    public static function of(PayrollRun $run): array
    {
        if ($run->status !== PayrollRun::STATUS_COMPUTED) {
            return ['stale' => false, 'reasons' => []];
        }
        $totals = $run->lines()->where('company_id', $run->company_id)
            ->selectRaw('COUNT(*) AS line_count, COALESCE(SUM(gross_basis_cents), 0) AS gross')->first();
        $count = (int) $totals->line_count;
        $mismatch = $count !== (int) $run->employee_count
            || (($run->computed_at || $run->total_gross_cents) && (int) $totals->gross !== (int) $run->total_gross_cents);
        $reasons = $mismatch ? ['lines' => 1] : [];
        if (! $run->computed_at) {
            return ['stale' => $mismatch, 'reasons' => $reasons, 'line_count' => $count];
        }
        $from = $run->period_start->toDateString();
        $to = $run->period_end->toDateString();
        $after = $run->computed_at;
        $company = (int) $run->company_id;

        $reasons += array_filter([
            'timesheets' => TimesheetPeriod::withoutGlobalScopes()->where('company_id', $company)
                ->whereDate('period_start', '<=', $to)->whereDate('period_end', '>=', $from)->where('updated_at', '>', $after)->count(),
            'contracts' => EmploymentContract::withoutGlobalScopes()->where('company_id', $company)
                ->whereDate('start_date', '<=', $to)->where(fn ($q) => $q->whereNull('end_date')->orWhereDate('end_date', '>=', $from))->where('updated_at', '>', $after)->count(),
            'absences' => LeaveRequest::withoutGlobalScopes()->where('company_id', $company)
                ->whereDate('date_from', '<=', $to)->whereDate('date_to', '>=', $from)->where('updated_at', '>', $after)->count(),
        ]);

        return ['stale' => $reasons !== [], 'reasons' => $reasons, 'line_count' => $count];
    }

    public static function assertUsable(PayrollRun $run): void
    {
        $state = self::of($run);
        if ($state['stale'] || empty($state['line_count'])) {
            throw new \DomainException(__('payroll_population.recompute_required'));
        }
    }
}
