<?php

namespace App\Modules\Workforce\Payroll;

use App\Core\Workforce\Employee;
use App\Core\Workforce\TimesheetLine;
use App\Core\Workforce\TimesheetPeriod;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * ADR-910 R0 (GA-02) — the time of ONE employee for ONE payroll period, read from EVERY locked timesheet that covers
 * it (weekly, fortnightly or monthly ; a week across two months included), day by day :
 *  - only the days of the payroll period AND of the employment (hire / termination) are expected ;
 *  - every expected day must be covered by exactly one LOCKED sheet (sheets never overlap : generation forbids it) ;
 *  - an uncovered day, or a day covered by a sheet that is not locked yet, makes the source « missing », with the
 *    exact ranges and the sheets to finish — nothing is guessed, nothing is counted twice ;
 *  - the aggregate keeps the shape the payroll computation reads (totals + lines), clipped to the period.
 * Weekly overtime of a sheet (its total minus its daily overtime) belongs to the payroll period that contains the end
 * of that sheet — said on the line (`week_across_periods`), never split.
 */
final class PayrollTimeSource
{
    /**
     * @return array{status: string, expected_from: ?string, expected_to: ?string, uncovered: list<array{from: string, to: string}>,
     *   pending: list<array{id: int, from: string, to: string, status: string}>, sheets: list<int>, aggregate: ?object, across: bool}
     */
    public static function for(Employee $employee, string $periodStart, string $periodEnd): array
    {
        [$from, $to] = self::employmentWindow($employee, $periodStart, $periodEnd);
        $empty = ['expected_from' => $from, 'expected_to' => $to, 'uncovered' => [], 'free' => [], 'pending' => [], 'sheets' => [], 'aggregate' => null, 'across' => false];
        if ($from === null) {
            return ['status' => 'not_employed'] + $empty;
        }
        $sheets = TimesheetPeriod::withoutGlobalScopes()->where('company_id', $employee->company_id)->where('employee_id', $employee->id)
            ->whereDate('period_start', '<=', $to)->whereDate('period_end', '>=', $from)->orderBy('period_start')->get();
        $locked = $sheets->where('status', TimesheetPeriod::STATUS_LOCKED);

        // day → covering locked sheet
        $cover = [];
        foreach ($locked as $s) {
            for ($d = CarbonImmutable::parse(max($from, $s->period_start->toDateString())); $d->toDateString() <= min($to, $s->period_end->toDateString()); $d = $d->addDay()) {
                $cover[$d->toDateString()] = $s->id;
            }
        }
        $uncovered = [];
        for ($d = CarbonImmutable::parse($from); $d->toDateString() <= $to; $d = $d->addDay()) {
            if (! isset($cover[$d->toDateString()])) {
                $last = array_key_last($uncovered);
                if ($last !== null && CarbonImmutable::parse($uncovered[$last]['to'])->addDay()->toDateString() === $d->toDateString()) {
                    $uncovered[$last]['to'] = $d->toDateString();
                } else {
                    $uncovered[] = ['from' => $d->toDateString(), 'to' => $d->toDateString()];
                }
            }
        }
        // days covered by NO sheet at all (those a generation may create ; the others wait for their sheet's approval / lock)
        $any = [];
        foreach ($sheets as $sh) {
            for ($d = CarbonImmutable::parse(max($from, $sh->period_start->toDateString())); $d->toDateString() <= min($to, $sh->period_end->toDateString()); $d = $d->addDay()) {
                $any[$d->toDateString()] = true;
            }
        }
        $free = [];
        foreach ($uncovered as $r) {
            for ($d = CarbonImmutable::parse($r['from']); $d->toDateString() <= $r['to']; $d = $d->addDay()) {
                if (isset($any[$d->toDateString()])) {
                    continue;
                }
                $last = array_key_last($free);
                if ($last !== null && CarbonImmutable::parse($free[$last]['to'])->addDay()->toDateString() === $d->toDateString()) {
                    $free[$last]['to'] = $d->toDateString();
                } else {
                    $free[] = ['from' => $d->toDateString(), 'to' => $d->toDateString()];
                }
            }
        }
        $pending = $sheets->where('status', '!=', TimesheetPeriod::STATUS_LOCKED)->map(fn ($s) => ['id' => $s->id, 'from' => $s->period_start->toDateString(),
            'to' => $s->period_end->toDateString(), 'status' => $s->status])->values()->all();
        $base = ['expected_from' => $from, 'expected_to' => $to, 'uncovered' => $uncovered, 'free' => $free, 'pending' => $pending, 'sheets' => $locked->pluck('id')->values()->all()];
        if ($uncovered !== []) {
            return ['status' => 'missing', 'aggregate' => null, 'across' => false] + $base;
        }

        return ['status' => 'complete'] + $base + self::aggregate($locked->values(), $from, $to, $periodStart, $periodEnd);
    }

    /** [first, last] expected day : the payroll period intersected with the employment ; [null, null] when none. */
    public static function employmentWindow(Employee $employee, string $periodStart, string $periodEnd): array
    {
        $start = CarbonImmutable::parse($periodStart)->toDateString();
        $end = CarbonImmutable::parse($periodEnd)->toDateString();
        $hire = $employee->hire_date ? CarbonImmutable::parse($employee->hire_date)->toDateString() : null;
        $leave = $employee->termination_date ? CarbonImmutable::parse($employee->termination_date)->toDateString() : null;
        $from = $hire && $hire > $start ? $hire : $start;
        $to = $leave && $leave < $end ? $leave : $end;

        return $from <= $to ? [$from, $to] : [null, null];
    }

    private static function aggregate(Collection $locked, string $from, string $to, string $periodStart, string $periodEnd): array
    {
        $lines = TimesheetLine::withoutGlobalScopes()->whereIn('timesheet_period_id', $locked->pluck('id'))
            ->whereDate('date', '>=', $from)->whereDate('date', '<=', $to)->orderBy('date')->get();
        $pStart = CarbonImmutable::parse($periodStart)->toDateString();
        $pEnd = CarbonImmutable::parse($periodEnd)->toDateString();
        $t = ['worked' => 0, 'break' => 0, 'planned' => 0, 'overtime' => 0, 'leave' => 0, 'anomalies' => 0, 'days' => 0.0];
        $clipped = false;
        $across = false;
        foreach ($locked as $s) {
            $inside = $s->period_start->toDateString() >= $from && $s->period_end->toDateString() <= $to;
            if ($inside) { // the sheet's own totals, exactly as before (a monthly sheet gives the same result)
                [$t['worked'], $t['break'], $t['planned'], $t['overtime'], $t['leave'], $t['anomalies']] = [$t['worked'] + (int) $s->total_worked_minutes, $t['break'] + (int) $s->total_break_minutes,
                    $t['planned'] + (int) $s->total_planned_minutes, $t['overtime'] + (int) $s->total_overtime_minutes, $t['leave'] + (int) $s->total_leave_days_hundredths, $t['anomalies'] + (int) $s->anomaly_count];
                $t['days'] += (float) ($s->total_worked_days ?? 0);

                continue;
            }
            // Hiring or leaving mid-period also clips a sheet, without crossing a payroll boundary.
            $clipped = true;
            $across = $across || $s->period_start->toDateString() < $pStart || $s->period_end->toDateString() > $pEnd;
            $own = $lines->where('timesheet_period_id', $s->id);
            $t['worked'] += (int) $own->sum('worked_minutes');
            $t['break'] += (int) $own->sum('break_minutes');
            $t['planned'] += (int) $own->sum('planned_minutes');
            $t['overtime'] += (int) $own->sum('daily_overtime_minutes');
            if ($s->period_end->toDateString() <= $pEnd) {
                $t['overtime'] += max(0, (int) $s->total_overtime_minutes - (int) TimesheetLine::withoutGlobalScopes()->where('timesheet_period_id', $s->id)->sum('daily_overtime_minutes'));
            }
            $t['leave'] += (int) $own->where('is_leave_day', true)->sum(fn ($l) => collect(($l->source_snapshot ?? [])['leave_requests'] ?? [])->sum('days_hundredths'));
            $t['anomalies'] += (int) $own->sum(fn ($l) => count($l->technicalAnomalies()));
            $t['days'] += (float) $own->sum(fn ($l) => (float) ($l->day_fraction ?? 0));
        }
        $countings = $locked->pluck('counting')->map(fn ($c) => $c ?? 'hours')->unique()->values();
        $first = $locked->first();
        $agg = (object) [
            'id' => $first->id,
            'ids' => $locked->pluck('id')->values()->all(),
            'period_start' => CarbonImmutable::parse($from),
            'period_end' => CarbonImmutable::parse($to),
            'status' => TimesheetPeriod::STATUS_LOCKED,
            'lines' => $lines,
            'total_worked_minutes' => $t['worked'],
            'total_break_minutes' => $t['break'],
            'total_planned_minutes' => $t['planned'],
            'total_overtime_minutes' => $t['overtime'],
            'total_leave_days_hundredths' => $t['leave'],
            'anomaly_count' => $t['anomalies'],
            'counting' => $countings->count() === 1 ? $countings->first() : 'mixed',
            'total_worked_days' => $locked->every(fn ($s) => $s->total_worked_days !== null) || $clipped ? round($t['days'], 2) : null,
            'locked_at' => $locked->max('locked_at'),
            'locked_by' => $first->locked_by,
        ];

        return ['aggregate' => $agg, 'across' => $across];
    }
}
