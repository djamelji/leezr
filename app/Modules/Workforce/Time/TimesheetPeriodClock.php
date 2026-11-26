<?php

namespace App\Modules\Workforce\Time;

use App\Core\Workforce\Shift;
use App\Core\Workforce\ShiftTime;
use App\Core\Workforce\TimesheetPeriod;
use Carbon\CarbonImmutable;

/**
 * ADR-910 R1 (GA-14) — a timesheet is approved (and locked) only once its period is over in the company's time zone,
 * or early when NO published shift of the period is still to end (a week whose last planned shift is over) : never with
 * future planned days that would read « missing » or « nothing recorded ».
 */
final class TimesheetPeriodClock
{
    public static function assertDecidable(TimesheetPeriod $period): void
    {
        $today = CarbonImmutable::now(ShiftTime::companyZone((int) $period->company_id))->toDateString();
        $end = CarbonImmutable::parse($period->period_end)->toDateString();
        if ($end < $today) {
            return;
        }
        $from = max($today, CarbonImmutable::parse($period->period_start)->toDateString());
        $now = CarbonImmutable::now('UTC');
        $days = Shift::withoutGlobalScopes()->where('company_id', $period->company_id)->where('employee_id', $period->employee_id)
            ->whereIn('status', [Shift::STATUS_PUBLISHED])->whereDate('date', '>=', $from)->whereDate('date', '<=', $end)->orderBy('date')->get()
            ->filter(fn ($s) => ShiftTime::endInstant($s)?->gt($now) ?? true) // a shift already ended today is done work, not « to come »
            ->map(fn ($s) => CarbonImmutable::parse($s->date)->toDateString())->unique()->values();
        if ($days->isNotEmpty()) {
            throw new \DomainException(__('time.period_not_finished', ['dates' => $days->take(5)->map(fn ($d) => CarbonImmutable::parse($d)->locale(app()->getLocale())->isoFormat('D MMM'))->implode(', ')]));
        }
    }
}
