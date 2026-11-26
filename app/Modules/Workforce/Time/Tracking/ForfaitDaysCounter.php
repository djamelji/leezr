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
 *
 * C2.3.1 — the cap belongs to a CONTRACTUAL reference period that no data records (neither the contract nor the
 * Market) : the counter therefore never computes « remaining days » nor « over the cap » against the calendar year
 * (they would read as contractual) ; it shows the declared days of the window and the contract's cap side by side.
 * A declared days package whose eligibility the Market does not establish is counted the same way, marked
 * « unverifiable » (`eligibility`).
 */
final class ForfaitDaysCounter
{
    public static function for(Employee $employee, int $year): array
    {
        // Lot 4 — the CONTRACTUAL reference period (start « MM-DD », entered from the package agreement) when recorded ;
        // otherwise the calendar year, as a presentation only (no balance computed against it)
        $probe = CarbonImmutable::today()->year === $year ? CarbonImmutable::today() : CarbonImmutable::create($year, 6, 30);
        $reference = ContractSituation::at($employee, $probe->toDateString())['values']['forfait_reference_start'] ?? null;
        if (is_string($reference) && preg_match('/^(\d\d)-(\d\d)$/', $reference, $m)) {
            $from = CarbonImmutable::create($year, (int) $m[1], (int) $m[2]);
            $from = $from->gt($probe) ? $from->subYear() : $from;
            $to = $from->addYear()->subDay();
        } else {
            $reference = null;
            $from = CarbonImmutable::create($year, 1, 1);
            $to = $from->endOfYear()->startOfDay();
        }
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
            if (! self::daysDay($employee, $date)) {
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
            if ($declared->has($date) || isset($leaveDates[$date]) || ! self::daysDay($employee, $date)) {
                continue;
            }
            $worked += 1;
            $byMonth[(int) substr($date, 5, 2)] += 1;
        }

        $eligibility = TimePolicyResolver::at($employee, $at->toDateString())['days_eligibility'] ?? null;
        $computable = $reference !== null && $cap !== null && ($eligibility['status'] ?? null) === 'eligible';

        return [
            'year' => $year, 'cap' => $cap, 'cap_source' => $cap !== null ? 'contract' : null,
            // C2.3.1 / Lot 4 — a balance only against the CONTRACTUAL period and an eligibility the Market establishes
            'worked_days' => $worked, 'pending_days' => $pending,
            'remaining_days' => $computable ? round($cap - $worked, 2) : null, 'over_cap' => $computable ? $worked > $cap : null,
            'cap_period' => ['from' => $from->toDateString(), 'to' => $to->toDateString(), 'source' => $reference ? 'contract' : 'calendar_presentation'],
            'cap_comparison' => $computable ? 'computed' : ($reference ? 'eligibility_unverifiable' : 'not_computed'), 'eligibility' => $eligibility,
            'review' => self::review($employee),
            'rest_days_declared' => $rest, 'absence_days_declared' => $absence,
            'leave_days' => count($leaveDates), 'conflicts' => array_values(array_unique($conflicts)),
            'by_month' => array_map(fn ($v) => round($v, 1), $byMonth),
            'reference' => $reference ? 'contract' : 'calendar_year', 'reference_published' => false, // never a Market rule
            'reference_start' => $reference,
        ];
    }

    /**
     * Lot 4 — workload follow-up : last review, its findings as alerts ; the review FREQUENCY is Market data
     * (`workforce_time / time.forfait_review_frequency`, months) — none published = « not determinable », never invented.
     */
    public static function review(Employee $employee): array
    {
        $last = \App\Core\System\SchemaGate::ready('tracking_modes') ? \App\Core\Workforce\WorkloadReview::withoutGlobalScopes()
            ->where('company_id', $employee->company_id)->where('employee_id', $employee->id)->orderByDesc('review_date')->first() : null;
        $company = \App\Core\Models\Company::withoutGlobalScopes()->where('id', $employee->company_id)->first();
        $rule = $company?->market_key ? \App\Core\Markets\MarketRuleSet::query()->where('market_key', $company->market_key)->where('domain', 'workforce_time')
            ->where('rule_key', 'time.forfait_review_frequency')->activeAt(now()->toDateString())->orderByDesc('effective_from')->first() : null;
        $months = is_numeric($rule?->value['months'] ?? null) ? (int) $rule->value['months'] : null;
        $next = $months && $last ? $last->review_date->copy()->addMonths($months)->toDateString() : null;
        $alerts = [];
        if ($last && in_array($last->workload, ['heavy', 'excessive'], true)) {
            $alerts[] = 'workload_'.$last->workload;
        }
        if ($last && ! $last->rest_respected) {
            $alerts[] = 'rest_not_respected';
        }
        if ($last && ! $last->balance_ok) {
            $alerts[] = 'balance_to_review';
        }
        if ($next && $next < now()->toDateString()) {
            $alerts[] = 'review_overdue';
        }

        return ['last_date' => $last?->review_date?->toDateString(), 'frequency_months' => $months, 'frequency_review' => $rule?->effectiveReviewStatus(),
            'next_due' => $next, 'determinable' => $months !== null, 'alerts' => $alerts];
    }

    /** A day of a contract counted in days, or declaring a days package (eligibility unverifiable) — never an hourly day. */
    private static function daysDay(Employee $employee, string $date): bool
    {
        return in_array(TimePolicyResolver::at($employee, $date)['counting'] ?? 'hours', ['days', 'unknown'], true);
    }
}
