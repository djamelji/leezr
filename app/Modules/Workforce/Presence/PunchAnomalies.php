<?php

namespace App\Modules\Workforce\Presence;

use App\Core\Workforce\Employee;
use App\Core\Workforce\Shift;
use App\Core\Workforce\ShiftTime;
use App\Core\Workforce\TimeEntry;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * P1-4 — THE « punch to correct » (one definition for the Vue RH, Temps & pointages and Demandes & validations) : an
 * open punch whose clock-out deadline has passed. The deadline is the presence engine's own rule (PresenceEvaluator,
 * missing clock-out) : the end of the day's shift + the effective `missing_clock_out_after_minutes` ; without a shift
 * that day, 12 h after the clock-in. A person still within her shift (or its grace) is AT WORK, never an anomaly.
 * Before : the Vue RH and the inbox counted punches open for 12 h, Temps & pointages counted every open punch of the
 * day (people at work included), the engine used the shift end + 120 min — three numbers for one question.
 */
final class PunchAnomalies
{
    public const NO_SHIFT_HOURS = 12;

    /**
     * @param  array<int>|null  $visibleIds  perimeter (null = all)
     * @return Collection<int, array{entry: TimeEntry, deadline: Carbon}>
     */
    public static function open(int $companyId, ?array $visibleIds = null, ?Carbon $now = null): Collection
    {
        $now ??= Carbon::now();
        $entries = TimeEntry::withoutGlobalScopes()->where('company_id', $companyId)->whereNull('clock_out')
            ->where('clock_in', '<', $now)
            ->when($visibleIds !== null, fn ($q) => $q->whereIn('employee_id', $visibleIds))
            ->with('employee')->orderBy('clock_in')->get();

        return $entries->map(fn (TimeEntry $e) => ['entry' => $e, 'deadline' => self::deadline($e)])
            ->filter(fn ($x) => $x['deadline']->lt($now))->values();
    }

    /** The instant after which an open punch is a missing clock-out (same rule as the presence engine). */
    public static function deadline(TimeEntry $entry): Carbon
    {
        $day = $entry->date?->toDateString() ?? $entry->clock_in->toDateString();
        $shift = Shift::withoutGlobalScopes()->where('company_id', $entry->company_id)->where('employee_id', $entry->employee_id)
            ->whereDate('date', $day)->where('status', '!=', 'cancelled')->orderByDesc('end_at')->first();
        if ($shift && $entry->employee instanceof Employee) {
            $grace = (int) PresenceRules::for($entry->employee, $day)['missing_clock_out_after_minutes'];

            return Carbon::instance(ShiftTime::endInstant($shift))->addMinutes($grace);
        }

        return $entry->clock_in->copy()->addHours(self::NO_SHIFT_HOURS);
    }
}
