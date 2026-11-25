<?php

namespace App\Core\Workforce;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * ADR-893 (Lot 3) — THE time convention of Workforce, in one place.
 *
 *  - A SHIFT (and its activities) is WALL-CLOCK time : `start_at` / `end_at` hold the local hour of the place of work, in
 *    the zone of the shift's `timezone` column (fallback : the application zone). « 06:15 » means 06:15 in Paris. They are
 *    displayed as stored, never converted by the browser.
 *  - A PUNCH (time entry, break) and every system timestamp is an INSTANT in UTC.
 *  - Anything comparing a shift with « now » or with a punch converts the shift to an instant first (this class), so the
 *    comparison is right in every market and across daylight-saving changes ; a duration is the real elapsed time
 *    between the two instants (a 22:00 → 06:00 night lasts 7 h or 9 h on a DST night, 8 h otherwise).
 *  - A local time that does not exist (spring-forward gap, e.g. 02:30) resolves to the next valid instant (Carbon).
 */
final class ShiftTime
{
    public static function zone(?string $timezone): string
    {
        return $timezone ?: (string) config('app.timezone', 'UTC');
    }

    /** Zone of a company = the timezone of its market (fallback : the application zone). One query, never cached. */
    public static function companyZone(?int $companyId): string
    {
        $tz = $companyId ? \Illuminate\Support\Facades\DB::table('companies')->join('markets', 'markets.key', '=', 'companies.market_key')
            ->where('companies.id', $companyId)->value('markets.timezone') : null;

        return self::zone($tz);
    }

    /**
     * CU (ADR-907, universality) — THE zone of a shift being CREATED : the work location's zone, else the zone of the
     * company's Market. Never a hard-coded zone, never a silent fallback : a company whose Market has no zone and no
     * location zone gets an explicit refusal (was : « Europe/Paris » forced by templates / bulk, the application zone
     * — UTC — in bulk creation without a location).
     */
    public static function placeZone(int $companyId, ?int $workLocationId = null, ?int $establishmentId = null): string
    {
        $db = \Illuminate\Support\Facades\DB::class;
        $estId = $establishmentId; // C2 : the contract's establishment when the place says nothing
        if ($workLocationId) {
            $loc = $db::table('workforce_work_locations')->where('company_id', $companyId)->where('id', $workLocationId)->first();
            if (is_string($loc?->timezone) && $loc->timezone !== '') {
                return $loc->timezone;
            }
            $estId = $loc->establishment_id ?? $estId;
        }
        // C1 (D51) — then the establishment of the place, else the company's primary establishment, else the Market.
        if (\Illuminate\Support\Facades\Schema::hasTable('workforce_establishments')) {
            $est = $db::table('workforce_establishments')->where('company_id', $companyId)->whereNull('archived_at');
            $tz = $estId ? (clone $est)->where('id', $estId)->value('timezone') : $est->where('is_primary', true)->value('timezone');
            if (is_string($tz) && $tz !== '') {
                return $tz;
            }
        }
        $tz = \App\Core\Markets\CompanyMarket::of($companyId)?->timezone;
        if (! is_string($tz) || $tz === '') {
            throw new \DomainException(__('shift_rules.zone_not_configured'));
        }

        return $tz;
    }

    /**
     * C3 (ADR-907, D51) — the zone of an EMPLOYEE's day when no shift says it : the work location of the current
     * contract → its establishment → the company's primary establishment → the Market (never a hard-coded zone).
     */
    public static function employeeZone(int $companyId, int $employeeId): string
    {
        $contract = \App\Core\Workforce\EmploymentContract::withoutGlobalScopes()->where('company_id', $companyId)->where('employee_id', $employeeId)
            ->where('is_current', true)->first();
        $loc = $contract?->metadata['work_location_id'] ?? null;

        // D51 / C2 : place → its establishment → the contract's establishment → primary establishment → Market
        return self::placeZone($companyId, $loc ? (int) $loc : null, $contract?->establishment_id ? (int) $contract->establishment_id : null);
    }

    /**
     * C3.1 (ADR-907) — every zone a company works in : its Market's, its places', its establishments'. A company may
     * span several zones (sites, territories) : « today » is not the same everywhere at the same instant.
     *
     * @return list<string>
     */
    public static function companyZones(int $companyId): array
    {
        $db = \Illuminate\Support\Facades\DB::class;
        $zones = [\App\Core\Markets\CompanyMarket::of($companyId)?->timezone];
        $zones = array_merge($zones, $db::table('workforce_work_locations')->where('company_id', $companyId)->whereNotNull('timezone')->where('timezone', '!=', '')->distinct()->pluck('timezone')->all());
        if (\Illuminate\Support\Facades\Schema::hasTable('workforce_establishments')) {
            $zones = array_merge($zones, $db::table('workforce_establishments')->where('company_id', $companyId)->whereNull('archived_at')->whereNotNull('timezone')->distinct()->pluck('timezone')->all());
        }

        return array_values(array_unique(array_filter($zones, fn ($z) => is_string($z) && $z !== '' && in_array($z, \DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC), true))));
    }

    /** Local calendar day of an instant in a zone (a punch at 23:30 UTC is the next day in Paris). */
    public static function localDate(CarbonInterface $instant, ?string $timezone): string
    {
        return CarbonImmutable::instance($instant)->setTimezone(self::zone($timezone))->toDateString();
    }

    /** Wall-clock value (as stored) → UTC instant in the given zone. */
    public static function instant(CarbonInterface|string|null $wall, ?string $timezone): ?CarbonImmutable
    {
        if ($wall === null || $wall === '') {
            return null;
        }
        $local = $wall instanceof CarbonInterface ? $wall->format('Y-m-d H:i:s') : (string) $wall;

        return CarbonImmutable::parse($local, self::zone($timezone))->utc();
    }

    public static function startInstant(Shift $shift): ?CarbonImmutable
    {
        return self::instant($shift->start_at, $shift->timezone);
    }

    public static function endInstant(Shift $shift): ?CarbonImmutable
    {
        return self::instant($shift->end_at, $shift->timezone);
    }

    /** Real elapsed minutes between start and end (DST-aware). */
    public static function durationMinutes(Shift $shift): int
    {
        $a = self::startInstant($shift);
        $b = self::endInstant($shift);

        return ($a && $b) ? max(0, (int) $a->diffInMinutes($b)) : 0;
    }

    /** « Now » expressed as a wall-clock value of the zone (to compare with stored wall-clock values in SQL). */
    public static function wallNow(?string $timezone): CarbonImmutable
    {
        return CarbonImmutable::parse(CarbonImmutable::now(self::zone($timezone))->format('Y-m-d H:i:s'), 'UTC');
    }

    public static function hasStarted(Shift $shift, ?CarbonInterface $at = null): bool
    {
        return self::startInstant($shift)?->lte($at ?? CarbonImmutable::now()) ?? false;
    }

    public static function hasEnded(Shift $shift, ?CarbonInterface $at = null): bool
    {
        return self::endInstant($shift)?->lte($at ?? CarbonImmutable::now()) ?? false;
    }
}
