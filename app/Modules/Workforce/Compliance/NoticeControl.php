<?php

namespace App\Modules\Workforce\Compliance;

use App\Core\Models\Company;
use App\Core\Workforce\Employee;
use App\Core\Workforce\EmploymentContract;
use App\Modules\Workforce\Conventions\ConventionalParameters;
use App\Modules\Workforce\Counting\CountingRules;
use Carbon\CarbonImmutable;

/**
 * ADR-928 — the notice of an end of collaboration : the longest of the validated convention's notice (by kind and
 * seniority) and the validated legal minimum (dismissal, by seniority, never for gross misconduct). An end date earlier
 * than notified date + notice needs an explicit decision (gross misconduct, notice waived by the employer — paid —, or
 * agreed by both) : never a silent shortening. No validated rule : nothing is claimed (the notice is said « unknown »).
 */
final class NoticeControl
{
    public const DECISIONS = ['gross_misconduct', 'waived_by_employer', 'agreed_by_both'];

    /** @return array{kind: string, required_months: ?float, required_days: ?int, required_end: ?string, sources: list<string>, shortened: bool, status: string} */
    public static function assess(Employee $employee, string $kind, ?string $notifiedAt, ?string $endDate): array
    {
        $out = ['kind' => $kind, 'required_months' => null, 'required_days' => null, 'required_end' => null, 'sources' => [], 'shortened' => false, 'status' => 'not_applicable'];
        if (! in_array($kind, ['resignation', 'dismissal'], true) || ! $notifiedAt) {
            return $out;
        }
        $company = Company::find($employee->company_id);
        $contract = EmploymentContract::withoutGlobalScopes()->where('company_id', $employee->company_id)->where('employee_id', $employee->id)->where('is_current', true)->first();
        $start = $employee->hire_date ? CarbonImmutable::parse($employee->hire_date) : ($contract?->start_date ? CarbonImmutable::parse($contract->start_date) : null);
        $seniority = $start ? (int) $start->diffInMonths(CarbonImmutable::parse($notifiedAt)) : 0;
        $months = [];
        $days = [];
        $conv = app(ConventionalParameters::class)->notice($company, $contract, $kind, $seniority, $notifiedAt);
        if (($conv['status'] ?? null) === 'applicable' && ! empty($conv['duration'])) {
            ($conv['duration']['unit'] ?? 'month') === 'month' ? $months[] = (float) $conv['duration']['value'] : $days[] = (int) round(((float) $conv['duration']['value']) * (($conv['duration']['unit'] ?? 'day') === 'week' ? 7 : 1));
            $out['sources'][] = (string) $conv['reference'];
        }
        if ($kind === 'dismissal') {
            $law = CountingRules::read($company, $contract, $notifiedAt, 'dismissal_notice_min');
            if ($law['usable']) {
                $tier = collect((array) ($law['value']['tiers'] ?? []))->first(fn ($t) => $seniority >= $t['from_months'] && ($t['to_months'] === null || $seniority < $t['to_months']));
                if ($tier) {
                    $months[] = (float) $tier['months'];
                    $out['sources'][] = (string) $law['reference'];
                }
            }
        }
        if ($months === [] && $days === []) {
            return $out + ['status' => 'unknown'];
        }
        $from = CarbonImmutable::parse($notifiedAt);
        $byMonths = $months ? $from->addMonthsNoOverflow((int) max($months)) : $from;
        $byDays = $days ? $from->addDays(max($days)) : $from;
        $end = $byMonths->gt($byDays) ? $byMonths : $byDays;
        $out['required_months'] = $months ? max($months) : null;
        $out['required_days'] = $days ? max($days) : null;
        $out['required_end'] = $end->toDateString();
        $out['shortened'] = $endDate !== null && $endDate < $end->toDateString();
        $out['status'] = 'computed';

        return $out;
    }
}
