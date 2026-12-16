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
 *
 * R0 — a RUNNING clock : the file's first line is the instant ; a second line « running » makes the clock start at that
 * instant when the file was written (its modification time) and advance in real time. A frozen clock never lets a time
 * window close : the per-minute limiters of a whole campaign (15 logins per minute…) stayed exhausted for the life of
 * the clone, so a reference campaign — or its second run — could not pass. The reference environment
 * (scripts/recipe/reference-env.sh) writes a running clock ; a file without the second line keeps the frozen instant.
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
        $content = (string) @file_get_contents($file);
        if (trim($content) === '') {
            return null;
        }
        $now = self::instant($content, (int) @filemtime($file), time());
        Carbon::setTestNow($now);
        CarbonImmutable::setTestNow($now);

        return $now;
    }

    /** The simulated « now » of a clock file : its instant, plus the real time elapsed since it was written when « running ». */
    public static function instant(string $content, int $writtenAt, int $realNow): CarbonImmutable
    {
        $lines = array_values(array_filter(array_map('trim', explode("\n", $content)), fn ($l) => $l !== ''));
        $now = CarbonImmutable::parse($lines[0])->utc();

        return ($lines[1] ?? '') === 'running' ? $now->addSeconds(max(0, $realNow - $writtenAt)) : $now;
    }

    /** The default cache store does not write to the machine-wide file cache. */
    public static function cacheIsIsolated(): bool
    {
        $store = (string) config('cache.default');

        return config("cache.stores.{$store}.driver") !== 'file';
    }
}
