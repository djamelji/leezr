<?php

namespace App\Core\Workforce;

use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * ADR-910 R4 (GA-39) — the REFERENCE DAY of a punch, one rule for presence, the journée and the timesheet : the day of
 * the published shift whose instants contain its arrival (with the attachment margin of presence), otherwise its local
 * date. A resumption at 02:00 inside the night shift of the 21st belongs to the 21st — never « unplanned work » on the
 * 22nd. Instants only (night, DST, zones). The civil-day split of worked minutes (ADR-893) is unchanged.
 */
final class PunchDay
{
    public const MARGIN_MINUTES = 120;

    /** @param  Collection<int, Shift>  $shifts  published / completed shifts of the person around the punch */
    public static function of(TimeEntry $e, Collection $shifts): ?string
    {
        if (! $e->clock_in) {
            return $e->date?->toDateString();
        }
        $in = CarbonImmutable::instance($e->clock_in)->utc();
        $s = self::containing($in, $shifts);

        return $s ? $s->date->toDateString() : $e->date?->toDateString();
    }

    public static function containing(CarbonImmutable $instant, Collection $shifts): ?Shift
    {
        return $shifts->first(function ($s) use ($instant) {
            $S = ShiftTime::startInstant($s);
            $E = ShiftTime::endInstant($s);

            return $S && $E && $instant->gte($S->subMinutes(self::MARGIN_MINUTES)) && $instant->lt($E);
        });
    }
}
