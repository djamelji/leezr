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

    /** @return array<string, string>|null date => name, null = no calendar for that Market and year */
    public static function calendarFor(?string $marketKey, int $year): ?array
    {
        if (! $marketKey) {
            return null;
        }
        $key = $marketKey.'|'.$year;
        if (! array_key_exists($key, self::$memo)) {
            $rows = DB::table('market_public_holidays')->where('market_key', $marketKey)->where('scope', 'national')
                ->whereBetween('date', ["$year-01-01", "$year-12-31"])->pluck('name', 'date')->all();
            self::$memo[$key] = $rows ? collect($rows)->mapWithKeys(fn ($n, $d) => [substr((string) $d, 0, 10) => $n])->all() : null;
        }

        return self::$memo[$key];
    }

    public static function flush(): void
    {
        self::$memo = [];
    }
}
