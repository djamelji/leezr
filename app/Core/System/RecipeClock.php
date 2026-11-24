<?php

namespace App\Core\System;

use App\Console\Recipe\RecipeDatabaseGuard;
use Carbon\Carbon;
use Carbon\CarbonImmutable;

/**
 * ADR-903 — the CONTROLLED CLOCK of browser recipes : a recipe sets « now » (to show 08:59, 09:16, 17:01… of a shift)
 * without touching the machine's clock. Only when ALL hold : APP_ENV=local, RECIPE_CLOCK_FILE set, the connection is a
 * recipe clone by name (the serve script already proved the clone MARKER), the file holds an instant. Never elsewhere.
 */
final class RecipeClock
{
    public static function apply(): ?CarbonImmutable
    {
        $file = (string) env('RECIPE_CLOCK_FILE', '');
        if ($file === '' || ! app()->environment('local') || ! is_file($file)) {
            return null;
        }
        $db = (string) config('database.connections.'.config('database.default').'.database');
        if (! preg_match(RecipeDatabaseGuard::CLONE_PATTERN, $db)) {
            return null;
        }
        $value = trim((string) @file_get_contents($file));
        if ($value === '') {
            return null;
        }
        $now = CarbonImmutable::parse($value)->utc();
        Carbon::setTestNow($now);
        CarbonImmutable::setTestNow($now);

        return $now;
    }
}
