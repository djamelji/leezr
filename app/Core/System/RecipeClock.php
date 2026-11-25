<?php

namespace App\Core\System;

use App\Console\Recipe\RecipeDatabaseGuard;
use Carbon\Carbon;
use Carbon\CarbonImmutable;

/**
 * ADR-903 — the CONTROLLED CLOCK of browser recipes : a recipe sets « now » (to show 08:59, 09:16, 17:01… of a shift)
 * without touching the machine's clock. Only when ALL hold : APP_ENV=local, RECIPE_CLOCK_FILE set, the connection is a
 * recipe clone by name (the serve script already proved the clone MARKER), the cache is not the machine's shared file
 * cache, the file holds an instant. Never elsewhere.
 *
 * Why the cache condition : under a simulated « now », everything stamped with an expiry (login limiter counters,
 * locks, cached values) is dated by the simulated clock. In the shared file cache (storage/framework/cache) those
 * entries outlive the recipe and pollute every other server and command of the machine (a whole E2E campaign was
 * locked out by the login limiter, Retry-After ~27 h). The recipe server keeps its cache in the clone itself.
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
        if (! self::cacheIsIsolated()) {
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

    /** The default cache store does not write to the machine-wide file cache. */
    public static function cacheIsIsolated(): bool
    {
        $store = (string) config('cache.default');

        return config("cache.stores.{$store}.driver") !== 'file';
    }
}
