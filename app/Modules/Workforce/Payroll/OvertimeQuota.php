<?php

namespace App\Modules\Workforce\Payroll;

use App\Core\Models\Company;
use App\Core\Workforce\Employee;
use App\Core\Workforce\PayrollLine;
use App\Core\Workforce\PayrollRun;
use App\Modules\Workforce\Counting\CountingRules;

/**
 * ADR-928 — the annual overtime quota and the mandatory rest beyond it, from the validated rules (convention, then law) :
 * the overtime of the civil year = the previous prepared periods of the year (their counted tranches) + this one. Beyond
 * the quota : the rest owed = the hours beyond × the validated percentage for the company's headcount. Information only
 * (a rest right and the CSE opinion) — no amount, never blocking ; nothing said without validated rules.
 */
final class OvertimeQuota
{
    /** @return list<array<string, mixed>> anomalies */
    public static function assess(PayrollRun $run, Employee $employee, $contract, array $tranches): array
    {
        $company = Company::withoutGlobalScopes()->find($run->company_id);
        $date = \Carbon\Carbon::parse($run->period_end)->toDateString();
        $quota = CountingRules::read($company, $contract, $date, 'overtime_annual_quota');
        if (! $quota['usable'] || ! is_numeric($quota['value']['amount'] ?? null)) {
            return [];
        }
        $now = (int) collect($tranches)->where('kind', 'overtime')->sum('minutes');
        if ($now <= 0) {
            return [];
        }
        $year = substr($date, 0, 4);
        $before = (int) PayrollLine::withoutGlobalScopes()->where('company_id', $run->company_id)->where('employee_id', $employee->id)->where('payroll_run_id', '!=', $run->id)
            ->whereHas('payrollRun', fn ($q) => $q->withoutGlobalScopes()->whereYear('period_start', $year)->where('period_start', '<', $run->period_start))->get(['gross_breakdown'])
            ->sum(fn ($l) => (int) collect((array) ($l->gross_breakdown['overtime_tranches'] ?? []))->where('kind', 'overtime')->sum('minutes'));
        $limit = (int) round((float) $quota['value']['amount'] * 60);
        $beyond = max(0, min($now, $before + $now - $limit));
        if ($beyond <= 0) {
            return [];
        }
        $cor = CountingRules::read($company, $contract, $date, 'overtime_compensatory_rest');
        $headcount = Employee::withoutGlobalScopes()->where('company_id', $run->company_id)->whereIn('status', [Employee::STATUS_ACTIVE, Employee::STATUS_ON_LEAVE])->count();
        $percent = $cor['usable'] ? (collect((array) ($cor['value']['beyond_quota'] ?? []))->first(fn ($t) => isset($t['max_headcount']) ? $headcount <= $t['max_headcount'] : $headcount >= ($t['min_headcount'] ?? 0))['percent'] ?? null) : null;

        return [['type' => 'overtime_quota_exceeded', 'severity' => 'info', 'quota_hours' => (float) $quota['value']['amount'], 'year_minutes' => $before + $now, 'beyond_minutes' => $beyond,
            'rest_percent' => $percent, 'rest_minutes' => $percent !== null ? (int) round($beyond * $percent / 100) : null, 'reference' => $quota['reference'],
            'message' => __('time_policy.payroll_quota_exceeded', ['quota' => (float) $quota['value']['amount'], 'beyond' => round($beyond / 60, 2)])
                .($percent !== null ? ' '.__('time_policy.payroll_quota_rest', ['rest' => round($beyond * $percent / 100 / 60, 2), 'percent' => $percent]) : '')]];
    }
}
