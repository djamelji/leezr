<?php

namespace App\Core\Markets;

use Illuminate\Support\Facades\DB;

/**
 * P1-8 — reads the public-holiday calendar of a Market (data only). `calendarFor()` returns null when the Market has no
 * calendar for that year : the screens say « calendar not configured », the holiday hours are never guessed.
 */
final class PublicHolidays
{
    /** @var array<string, ?array<string, string>> */
    private static array $memo = [];

    /**
     * @return array<string, string>|null date => name, null = no calendar for that Market and year
     *
     * C1 (ADR-907, D53) — with a Market subdivision (region / territory of the place's establishment), the national
     * holidays PLUS that subdivision's own ones (`scope` = subdivision key, data with a source). Without, national only.
     */
    public static function calendarFor(?string $marketKey, int $year, ?string $subdivision = null): ?array
    {
        if (! $marketKey) {
            return null;
        }
        $key = $marketKey.'|'.$year.'|'.($subdivision ?? '');
        if (! array_key_exists($key, self::$memo)) {
            $rows = DB::table('market_public_holidays')->where('market_key', $marketKey)->whereIn('scope', array_values(array_filter(['national', $subdivision])))
                ->whereBetween('date', ["$year-01-01", "$year-12-31"])->orderBy('date')->pluck('name', 'date')->all();
            self::$memo[$key] = $rows ? collect($rows)->mapWithKeys(fn ($n, $d) => [substr((string) $d, 0, 10) => $n])->all() : null;
        }

        return self::$memo[$key];
    }

    public static function flush(): void
    {
        self::$memo = [];
    }
}
