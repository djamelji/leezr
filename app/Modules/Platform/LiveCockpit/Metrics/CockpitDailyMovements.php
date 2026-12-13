<?php

namespace App\Modules\Platform\LiveCockpit\Metrics;

use App\Core\Audit\AuditAction;
use App\Core\Markets\Market;
use App\Core\Models\Company;
use App\Core\Models\User;
use App\Modules\Platform\LiveCockpit\Profiles\CockpitDisplaySettings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * ChatGPT closing mandate, lot 2 — what happened TODAY under a stock counter (« 128 actives · +3 activées aujourd'hui »).
 *
 * An EVENT count, never a net variation of the stock : each kind reads one canonical source —
 *   created    : companies.created_at
 *   activated  : companies active NOW that were created, reactivated by the Platform (audit company.reactivated) or
 *                reactivated after payment (subscription journal « reactivated ») today
 *   suspended  : companies suspended NOW that were suspended by the Platform (audit company.suspended) or by dunning
 *                (subscription journal « suspended ») today
 *   registered : users.created_at
 *   subscribed : new paying subscriptions today (subscription journal « activated » / « converted »)
 *   cancelled  : paid subscriptions terminated today (subscription journal « cancelled » — not a replacement, not a trial)
 * Every kind is computed ONCE for the whole platform and cached briefly under the day's key (shared by every counter
 * and every screen) ; each value carries its day, so a value of yesterday is never shown after midnight.
 * « Today » starts at midnight in the platform's REPORTING time zone (the default market's), else the cockpit's zone.
 * A source that cannot be read gives null (nothing shown) — never a zero presented as a measure.
 */
final class CockpitDailyMovements
{
    public static function timezone(): string
    {
        try { // the market the platform declares as default — not the in-memory fallback of an unconfigured install
            $tz = Market::query()->where('is_default', true)->value('timezone');
        } catch (\Throwable) {
            $tz = null;
        }

        return is_string($tz) && in_array($tz, \DateTimeZone::listIdentifiers(), true) ? $tz : CockpitDisplaySettings::defaultTimezone();
    }

    public static function dayStart(): CarbonImmutable
    {
        return CarbonImmutable::now(self::timezone())->startOfDay()->utc();
    }

    public const KINDS = ['created', 'activated', 'suspended', 'registered', 'subscribed', 'cancelled'];

    /** @return array{count: int, kind: string, day: string}|null */
    public static function of(string $kind): ?array
    {
        $all = self::all();

        return isset($all['counts'][$kind]) ? ['count' => $all['counts'][$kind], 'kind' => $kind, 'day' => $all['day']] : null;
    }

    /** the day (ISO start, UTC) a value of today must belong to, to be shown */
    public static function currentDay(): string
    {
        return self::dayStart()->toIso8601String();
    }

    /** @return array{day: string, counts: array<string, int>} an unreadable kind is absent (never zero) */
    public static function all(): array
    {
        $day = self::currentDay();

        return Cache::remember('cockpit:daily-movements:'.$day, 30, function () use ($day) {
            $since = self::dayStart();
            $counts = [];
            foreach (self::KINDS as $kind) {
                try {
                    $counts[$kind] = match ($kind) {
                        'created' => Company::query()->where('created_at', '>=', $since)->count(),
                        'activated' => self::companiesNow('active', AuditAction::COMPANY_REACTIVATED, ['reactivated'], true),
                        'suspended' => self::companiesNow('suspended', AuditAction::COMPANY_SUSPENDED, ['suspended'], false),
                        'registered' => User::query()->where('created_at', '>=', $since)->count(),
                        'subscribed' => self::journal(['activated', 'converted']),
                        'cancelled' => self::journal(['cancelled']),
                    };
                } catch (\Throwable) {
                    // this source cannot be read : nothing is shown for it
                }
            }

            return ['day' => $day, 'counts' => $counts];
        });
    }

    private static function journal(array $events): int
    {
        return DB::table('subscription_lifecycle_events')->where('occurred_at', '>=', self::dayStart())->where('source', 'live')
            ->whereIn('event', $events)->distinct()->count('subscription_id');
    }

    /** distinct companies whose status is $status NOW and that reached it today (audit or subscription journal) */
    private static function companiesNow(string $status, string $auditAction, array $journalEvents, bool $withCreated): int
    {
        $since = self::dayStart();
        $ids = DB::table('platform_audit_logs')->where('action', $auditAction)->where('target_type', 'company')->where('created_at', '>=', $since)
            ->pluck('target_id')->map(fn ($id) => (int) $id)
            ->merge(DB::table('subscription_lifecycle_events')->where('occurred_at', '>=', $since)->whereIn('event', $journalEvents)->pluck('company_id')->map(fn ($id) => (int) $id));
        if ($withCreated) {
            $ids = $ids->merge(Company::query()->where('created_at', '>=', $since)->pluck('id'));
        }
        $ids = $ids->filter()->unique()->values();

        return $ids->isEmpty() ? 0 : Company::query()->whereIn('id', $ids->all())->where('status', $status)->count();
    }
}
