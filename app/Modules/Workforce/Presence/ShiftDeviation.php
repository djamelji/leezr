<?php

namespace App\Modules\Workforce\Presence;

use App\Core\Workforce\LeaveRequest;
use App\Core\Workforce\Shift;
use App\Core\Workforce\ShiftTime;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * ADR-962.77 (D3) — THE rule of a shift's late arrival / early departure, pure : one shift, its punches, the approved
 * absences, the tolerances → minutes or null. Consumed by the presence engine (PresenceEvaluator : incidents) and by the
 * timesheet generation (TimesheetLine.anomalies : snapshot at generation) — two representations, one calculation.
 *
 * - per SHIFT (a late return on the afternoon shift is a late arrival, never hidden by the morning one) ;
 * - an approved absence at hours moves the expected start (or end) to its edge ; a whole covered shift expects nothing ;
 * - only mode A (hourly punch) is subject : B (daily declaration) and C (no punch) never produce one (PresenceRules) ;
 * - the tolerance QUALIFIES the gap (beyond it, a fact), it never changes the time worked ; the minutes are the real gap.
 */
final class ShiftDeviation
{
    /** Punch kept with a shift : one overlapping the shift widened by this margin on each side (PresenceEvaluator). */
    public const ATTACH_MARGIN_MINUTES = 120;

    /** @return array{0: ?CarbonImmutable, 1: ?CarbonImmutable} the real interval of an absence at hours, in the shift's zone */
    public static function leaveWindow(LeaveRequest $l, Shift $s): array
    {
        if ($l->start_time === null || $l->end_time === null) {
            return [null, null];
        }
        // ADR-910 R3 (GA-07) — the real interval (an absence 23:00 → 02:00 crosses midnight with the night shift)
        $iv = $l->absentInterval(ShiftTime::zone($s->timezone));

        return $iv ? [CarbonImmutable::instance($iv[0]), CarbonImmutable::instance($iv[1])] : [null, null];
    }

    /**
     * The expected [start, end] of a shift once the approved absences at hours are taken out ; null when one absence
     * (at hours, or a whole day) covers the whole shift : nothing is expected.
     *
     * @param  iterable<LeaveRequest>  $leaves  approved absences touching the day
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}|null
     */
    public static function expectedWindow(Shift $s, iterable $leaves, string $date): ?array
    {
        $S = ShiftTime::startInstant($s);
        $E = ShiftTime::endInstant($s);
        foreach ($leaves as $l) {
            if ($l->start_time === null && $l->date_from->toDateString() <= $date && $l->date_to->toDateString() >= $date) {
                return null;
            }
            [$ls, $le] = self::leaveWindow($l, $s);
            if ($ls && $ls->lte($S) && $le->gte($E)) {
                return null;
            }
        }
        foreach ($leaves as $l) {
            [$ls, $le] = self::leaveWindow($l, $s);
            if ($ls && $ls->lte($S) && $le->gt($S)) {
                $S = $le;
            } elseif ($ls && $ls->lt($E) && $le->gte($E)) {
                $E = $ls;
            }
        }

        return [$S, $E];
    }

    /** The punches kept with a shift (an open punch runs until $now). */
    public static function associated(Collection $entries, CarbonImmutable $S, CarbonImmutable $E, CarbonImmutable $now): Collection
    {
        return $entries->filter(fn ($e) => $e->clock_in && $e->clock_in->lt($E->addMinutes(self::ATTACH_MARGIN_MINUTES))
            && ($e->clock_out ?? $now)->gt($S->subMinutes(self::ATTACH_MARGIN_MINUTES)))->values();
    }

    /** Minutes late beyond the tolerance (the real gap from the expected start), else null. */
    public static function lateMinutes(CarbonImmutable $expectedStart, $firstIn, int $toleranceMinutes): ?int
    {
        if ($firstIn === null) {
            return null;
        }
        $in = CarbonImmutable::instance($firstIn);

        return $in->gt($expectedStart->addMinutes($toleranceMinutes)) ? (int) $expectedStart->diffInMinutes($in) : null;
    }

    /** Minutes left early beyond the tolerance (the real gap to the expected end), else null. */
    public static function earlyMinutes(CarbonImmutable $expectedEnd, $lastOut, int $toleranceMinutes): ?int
    {
        if ($lastOut === null) {
            return null;
        }
        $out = CarbonImmutable::instance($lastOut);

        return $out->lt($expectedEnd->subMinutes($toleranceMinutes)) ? (int) $out->diffInMinutes($expectedEnd) : null;
    }
}
