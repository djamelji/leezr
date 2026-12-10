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

    /**
     * The punches kept with a shift (an open punch runs until $now). Final recipe R03/R07 — on a day of SEVERAL slots
     * ($siblings : the [start, end] instants of the employee's other shifts that day), a punch within reach of several
     * slots only through the margin is kept with the slot it really overlaps, else the nearest one (ties : the earlier
     * slot) ; a punch really overlapping a slot always stays with it (one punch over a split shift covers both). It
     * was kept with every slot within the margin : the second slot read the first slot's punch as its arrival, and a
     * late return on it was never seen.
     *
     * @param  list<array{0: CarbonImmutable, 1: CarbonImmutable}>  $siblings
     */
    public static function associated(Collection $entries, CarbonImmutable $S, CarbonImmutable $E, CarbonImmutable $now, array $siblings = []): Collection
    {
        $reach = fn ($e, CarbonImmutable $s, CarbonImmutable $end) => $e->clock_in && $e->clock_in->lt($end->addMinutes(self::ATTACH_MARGIN_MINUTES))
            && ($e->clock_out ?? $now)->gt($s->subMinutes(self::ATTACH_MARGIN_MINUTES));
        // closeness of a punch to a slot : real overlap in seconds (positive), else minus the gap
        $score = function ($e, CarbonImmutable $s, CarbonImmutable $end) use ($now): int {
            $in = CarbonImmutable::instance($e->clock_in);
            $out = CarbonImmutable::instance($e->clock_out ?? $now);
            $overlap = min($out->getTimestamp(), $end->getTimestamp()) - max($in->getTimestamp(), $s->getTimestamp());

            return $overlap > 0 ? $overlap : -max($s->getTimestamp() - $out->getTimestamp(), $in->getTimestamp() - $end->getTimestamp(), 0);
        };

        return $entries->filter(function ($e) use ($reach, $score, $S, $E, $siblings) {
            if (! $reach($e, $S, $E)) {
                return false;
            }
            $mine = $score($e, $S, $E);
            if ($mine > 0) {
                return true; // a punch really inside the slot (one punch may cover a split shift : both parts)
            }
            foreach ($siblings as [$s, $end]) {
                if ($s->eq($S) && $end->eq($E)) {
                    continue;
                }
                if ($reach($e, $s, $end) && (($other = $score($e, $s, $end)) > $mine || ($other === $mine && $s->lt($S)))) {
                    return false;
                }
            }

            return true;
        })->values();
    }

    /** @return list<array{0: CarbonImmutable, 1: CarbonImmutable}> the instants of a set of shifts (siblings of associated()) */
    public static function windows(iterable $shifts): array
    {
        $out = [];
        foreach ($shifts as $s) {
            $out[] = [\App\Core\Workforce\ShiftTime::startInstant($s), \App\Core\Workforce\ShiftTime::endInstant($s)];
        }

        return $out;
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
