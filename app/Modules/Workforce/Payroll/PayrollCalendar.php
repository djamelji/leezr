<?php

namespace App\Modules\Workforce\Payroll;

use App\Core\Models\Company;
use App\Core\Workforce\CompensationPlan;
use App\Core\Workforce\EmploymentContract;
use App\Core\Workforce\PayrollRun;
use App\Modules\Workforce\Support\WeekStartResolver;
use Carbon\CarbonImmutable;

/** Read-only schedule. Opening payroll never creates a run, locks time or changes a counting rule. */
final class PayrollCalendar
{
    public static function forCompany(int $companyId): array
    {
        $company = Company::findOrFail($companyId);
        $today = CarbonImmutable::today($company->market?->timezone ?: config('app.timezone'));
        $firstDay = $today->subYearNoOverflow()->startOfMonth();
        $lastDay = $today->addMonthNoOverflow()->endOfMonth();
        $runs = PayrollRun::withoutGlobalScopes()->where('company_id', $companyId)
            ->whereDate('period_start', '<=', $lastDay->toDateString())->whereDate('period_end', '>=', $firstDay->toDateString())
            ->orderBy('period_start')->get(['period_start', 'period_end']);
        $plans = CompensationPlan::withoutGlobalScopes()->from('workforce_compensation_plans as p')
            ->join('workforce_employment_contracts as c', 'c.id', '=', 'p.contract_id')
            ->where('p.company_id', $companyId)->where('c.company_id', $companyId)
            ->where('c.status', EmploymentContract::STATUS_ACTIVE)
            ->where('p.effective_from', '<=', $lastDay->toDateString())->where('c.start_date', '<=', $lastDay->toDateString())
            ->toBase()->get(['p.pay_frequency', 'p.effective_from', 'p.effective_until', 'c.start_date', 'c.end_date']);
        $frequencies = static fn (string $from, string $to) => $plans->filter(static fn ($p) =>
            $p->effective_from <= $to && $p->start_date <= $to && (! $p->effective_until || $p->effective_until >= $from)
            && (! $p->end_date || $p->end_date >= $from))->pluck('pay_frequency')->unique()->values();
        $current = $frequencies($today->toDateString(), $today->toDateString());
        $frequency = $current->count() > 1 ? 'mixed' : $current->first();
        $result = ['frequency' => $frequency, 'periods' => [], 'review' => null];
        if (! in_array($frequency, ['monthly', 'weekly', 'biweekly'], true)) {
            $result['review'] = $frequency === 'mixed' ? 'mixed' : 'missing';

            return $result;
        }

        // A fortnight requires a known anchor. A company's first weekday alone cannot determine parity.
        $weekStart = WeekStartResolver::resolve($company);
        $start = $today->min($runs->first()?->period_start?->toDateString() ?? $today)->max($firstDay);
        if ($frequency === 'monthly') {
            $start = $start->startOfMonth();
        } elseif ($frequency === 'weekly') {
            $start = $start->startOfWeek($weekStart);
        } else {
            $anchor = $runs->first(fn ($r) => $r->period_start->diffInDays($r->period_end) == 13 && $r->period_start->dayOfWeek === $weekStart);
            if (! $anchor) {
                $result['review'] = 'anchor';

                return $result;
            }
            $start = $today->setDateFrom($anchor->period_start);
            while ($start->gt($today)) {
                $start = $start->subWeeks(2);
            }
        }

        // Show uncovered intervals since the first run in the window, through the current cycle and one ahead.
        do {
            $next = match ($frequency) {
                'monthly' => $start->addMonth(),
                'weekly' => $start->addWeek(),
                'biweekly' => $start->addWeeks(2),
            };
            $from = $start->toDateString();
            $to = $next->subDay()->toDateString();
            $covered = $runs->filter(fn ($r) => $r->period_start->toDateString() <= $to && $r->period_end->toDateString() >= $from);
            if ($covered->isEmpty()) {
                $active = $frequencies($from, $to);
                if ($active->all() === [$frequency]) {
                    $result['periods'][] = ['period_start' => $from, 'period_end' => $to];
                } elseif ($active->isNotEmpty()) {
                    $result['review'] = 'mixed';
                }
            } elseif ($covered->count() !== 1 || $covered->first()->period_start->toDateString() !== $from || $covered->first()->period_end->toDateString() !== $to) {
                $result['review'] = 'irregular';
            }
            $future = $start->gt($today);
            $start = $next;
        } while (! $future);

        return $result;
    }
}
