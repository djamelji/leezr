<?php

namespace App\Modules\Workforce\Time;

use App\Core\Workforce\Shift;
use App\Core\Workforce\ShiftTime;
use App\Core\Workforce\TimesheetPeriod;
use Carbon\CarbonImmutable;

/**
 * ADR-910 R1 (GA-14) — a timesheet is approved (and locked) only once its period is over in the company's time zone,
 * or early when NO published work remains in it from today on (a week whose last planned day is past) : never with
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
        $days = Shift::withoutGlobalScopes()->where('company_id', $period->company_id)->where('employee_id', $period->employee_id)
            ->whereIn('status', [Shift::STATUS_PUBLISHED])->whereDate('date', '>=', $from)->whereDate('date', '<=', $end)
            ->orderBy('date')->pluck('date')->map(fn ($d) => CarbonImmutable::parse($d)->toDateString())->unique()->values();
        if ($days->isNotEmpty()) {
            throw new \DomainException(__('time.period_not_finished', ['dates' => $days->take(5)->map(fn ($d) => CarbonImmutable::parse($d)->locale(app()->getLocale())->isoFormat('D MMM'))->implode(', ')]));
        }
    }
}
