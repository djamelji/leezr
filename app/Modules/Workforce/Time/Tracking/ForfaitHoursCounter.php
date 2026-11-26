<?php

namespace App\Modules\Workforce\Time\Tracking;

use App\Core\Workforce\DayDeclaration;
use App\Core\Workforce\Employee;
use App\Core\Workforce\TimeEntry;
use App\Modules\Workforce\Contract\Amendments\ContractSituation;
use Carbon\CarbonImmutable;

/**
 * Lot 4 (ADR-907) — the counter of an HOURS package : the contractual volume and its period (week / month / year,
 * from the contract — the year starts at the contractual reference start when recorded), the hours really worked in
 * that period (punches, or declared hours for a person who declares) and the overrun. An overrun is a FINDING to
 * qualify (no overtime is computed here, C4 decides with validated rules) ; no volume recorded = not computable.
 */
final class ForfaitHoursCounter
{
    public static function for(Employee $employee, ?string $date = null): array
    {
        $day = CarbonImmutable::parse($date ?? now());
        $v = ContractSituation::at($employee, $day->toDateString())['values'] ?? [];
        $volume = isset($v['forfait_hours_volume']) && $v['forfait_hours_volume'] !== null ? (float) $v['forfait_hours_volume'] : null;
        $period = $v['forfait_hours_period'] ?? null;
        [$from, $to] = match ($period) {
            'week' => [$day->startOfWeek(), $day->endOfWeek()->startOfDay()],
            'month' => [$day->startOfMonth(), $day->endOfMonth()->startOfDay()],
            'year' => self::year($day, $v['forfait_reference_start'] ?? null),
            default => [$day->startOfMonth(), $day->endOfMonth()->startOfDay()],
        };
        $worked = (int) TimeEntry::withoutGlobalScopes()->where('company_id', $employee->company_id)->where('employee_id', $employee->id)
            ->whereBetween('date', [$from->toDateString(), $to->toDateString()])->where('status', TimeEntry::STATUS_COMPLETED)->sum('total_worked_minutes');
        $punched = TimeEntry::withoutGlobalScopes()->where('company_id', $employee->company_id)->where('employee_id', $employee->id)
            ->whereBetween('date', [$from->toDateString(), $to->toDateString()])->pluck('date')->map(fn ($d) => CarbonImmutable::parse($d)->toDateString())->flip();
        if (\App\Core\System\SchemaGate::ready('tracking_modes')) {
            foreach (DayDeclaration::withoutGlobalScopes()->where('company_id', $employee->company_id)->where('employee_id', $employee->id)
                ->whereBetween('date', [$from->toDateString(), $to->toDateString()])->whereIn('status', ['declared', 'approved'])->get() as $d) {
                if (! $punched->has($d->date->toDateString())) {
                    $worked += (int) ($d->worked_minutes ?? 0);
                }
            }
        }
        $volumeMinutes = $volume !== null && $period ? (int) round($volume * 60) : null;

        return [
            'volume_hours' => $volume, 'period' => $period, 'from' => $from->toDateString(), 'to' => $to->toDateString(),
            'worked_minutes' => $worked, 'remaining_minutes' => $volumeMinutes !== null ? $volumeMinutes - $worked : null,
            'overrun_minutes' => $volumeMinutes !== null ? max(0, $worked - $volumeMinutes) : null,
            'computable' => $volumeMinutes !== null, 'overrun_qualified' => false, // a finding to qualify, never overtime here
        ];
    }

    private static function year(CarbonImmutable $day, ?string $start): array
    {
        if (is_string($start) && preg_match('/^(\d\d)-(\d\d)$/', $start, $m)) {
            $from = CarbonImmutable::create($day->year, (int) $m[1], (int) $m[2]);
            $from = $from->gt($day) ? $from->subYear() : $from;

            return [$from, $from->addYear()->subDay()];
        }

        return [$day->startOfYear(), $day->endOfYear()->startOfDay()];
    }
}
