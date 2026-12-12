<?php

namespace App\Modules\Dashboard;

use Carbon\Carbon;

/**
 * Dashboard periods. Rolling windows end at the reference instant : 7d, 30d (default), 90d. ADR-968.5 — calendar period
 * « mtd » (month to date) : from the 1st of the current month 00:00 in the reporting time zone (billing.reporting_timezone,
 * the application's otherwise) to the reference instant — never confused with the last 30 days.
 */
final class PeriodParser
{
    public const PERIODS = ['7d', '30d', '90d', 'mtd'];

    public static function parse(string $period): Carbon
    {
        return match ($period) {
            '7d' => now()->subDays(7),
            '90d' => now()->subDays(90),
            'mtd' => now()->setTimezone(self::timezone())->startOfMonth()->utc(),
            default => now()->subDays(30),
        };
    }

    public static function timezone(): string
    {
        return (string) config('billing.reporting_timezone', config('app.timezone', 'UTC'));
    }
}
