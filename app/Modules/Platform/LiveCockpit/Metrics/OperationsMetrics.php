<?php

namespace App\Modules\Platform\LiveCockpit\Metrics;

use App\Core\Alerts\PlatformAlert;
use App\Core\Automation\ScheduledTaskRegistry;
use App\Core\Devices\DeviceAvailability;
use App\Core\Models\User;
use App\Modules\Platform\Devices\DevicePresenceFilter;
use App\Modules\Platform\Live\OutboxSupervisionController;
use App\Platform\Models\PlatformUser;
use Illuminate\Support\Facades\DB;

/**
 * ADR-967.6 (LC-1) — activity and technical families : accounts, HTTP sessions (NOT human presence), scheduler,
 * queues (named partial measure), outbox, Platform alerts, devices. Device presence is not measured while the
 * supervision is unreliable (ADR-967.4) : unavailable, never a number.
 */
final class OperationsMetrics
{
    /** @return CockpitMetric[] */
    public static function all(): array
    {
        // Recent HTTP sessions : exact for that definition only when sessions are stored in the database
        $sessions = function (string $column): array {
            if (config('session.driver') !== 'database') {
                return ['quality' => 'unavailable', 'reason' => 'session_driver_not_database'];
            }

            return ['value' => DB::table('sessions')->whereNotNull($column)->where('last_activity', '>=', now()->subMinutes(5)->getTimestamp())->distinct()->count($column)];
        };
        $devices = function (string $presence): array {
            if (! DeviceAvailability::supervisionReliable()) {
                return ['quality' => 'unavailable', 'reason' => 'device_supervision_unreliable'];
            }

            return ['value' => DevicePresenceFilter::summary()[$presence]];
        };

        return [
            new CockpitMetric('users.company_accounts', 'activity', 'count', 'instant', 'canonical', 'view_company_users', 'User (company user accounts)', 120,
                fn () => ['value' => User::query()->count(), 'today' => CockpitDailyMovements::of('registered')]),
            new CockpitMetric('users.platform_accounts', 'activity', 'count', 'instant', 'canonical', 'manage_platform_users', 'PlatformUser', 120,
                fn () => ['value' => PlatformUser::query()->count()]),
            new CockpitMetric('sessions.company_5m', 'activity', 'count', 'rolling_5m', 'canonical', 'view_usage_monitoring', 'sessions (distinct user_id, last_activity within 5 min)', 30,
                fn () => $sessions('user_id')),
            new CockpitMetric('sessions.platform_5m', 'activity', 'count', 'rolling_5m', 'canonical', 'view_usage_monitoring', 'sessions (distinct platform_user_id, last_activity within 5 min)', 30,
                fn () => $sessions('platform_user_id')),
            // Mission 2 — the activity scene : successful company sign-ins per hour (connections, not distinct people)
            new CockpitMetric('users.logins_hourly_24h', 'activity', 'series', 'hours_24', 'canonical', 'view_usage_monitoring', 'CockpitSeries::loginsHourly24h (company_audit_logs auth.login per hour, counts only)', 60,
                fn () => CockpitSeries::loginsHourly24h()),
            CockpitMetric::unavailable('users.human_presence', 'activity', 'count', 'instant', 'view_usage_monitoring', 'no_interaction_tracking'),

            new CockpitMetric('system.scheduler', 'technical', 'state', 'instant', 'canonical', 'view_system_health', 'ScheduledTaskRegistry::globalHealth', 30,
                fn () => ['value' => ScheduledTaskRegistry::globalHealth()['status']]),
            // Every queue DECLARED by the platform's queue topology (billing included since ADR-968.7) : the definition never
            // lists them by name, so a new queue (ADR-973 : long, exports) is counted without the label going stale
            new CockpitMetric('system.queue_pending', 'technical', 'count', 'instant', 'canonical', 'view_system_health', 'ScheduledTaskRegistry::queueStats queue_pending_total (every queue, database driver only)', 30,
                function () {
                    $q = ScheduledTaskRegistry::queueStats();

                    return $q['measurable'] ? ['value' => (int) $q['queue_pending_total']] : ['quality' => 'unavailable', 'reason' => 'queue_driver_not_measurable'];
                }),
            new CockpitMetric('system.outbox_pending', 'technical', 'count', 'instant', 'canonical', 'realtime.metrics.view', 'OutboxSupervisionController::show (domain events not dispatched)', 30,
                fn () => ['value' => (int) app(OutboxSupervisionController::class)->show()->getData(true)['pending']]),
            new CockpitMetric('system.alerts_active', 'technical', 'count', 'instant', 'canonical', 'view_alerts', 'PlatformAlert::active', 30,
                fn () => ['value' => PlatformAlert::query()->active()->count()]),
            new CockpitMetric('system.alerts_critical', 'technical', 'count', 'instant', 'canonical', 'view_alerts', 'PlatformAlert::active + critical', 30,
                fn () => ['value' => PlatformAlert::query()->active()->critical()->count()]),

            new CockpitMetric('devices.total', 'technical', 'count', 'instant', 'canonical', 'view_devices', 'DevicePresenceFilter::summary (active + suspended)', 30,
                fn () => ['value' => DevicePresenceFilter::summary()['total']]),
            new CockpitMetric('devices.online', 'technical', 'count', 'instant', 'canonical', 'view_devices', 'DevicePresenceFilter::summary (ADR-967.3)', 30, fn () => $devices('online')),
            new CockpitMetric('devices.unstable', 'technical', 'count', 'instant', 'canonical', 'view_devices', 'DevicePresenceFilter::summary (ADR-967.3)', 30, fn () => $devices('unstable')),
            new CockpitMetric('devices.offline', 'technical', 'count', 'instant', 'canonical', 'view_devices', 'DevicePresenceFilter::summary (ADR-967.3)', 30, fn () => $devices('offline')),
            new CockpitMetric('devices.suspended', 'technical', 'count', 'instant', 'canonical', 'view_devices', 'DevicePresenceFilter::summary', 30,
                fn () => ['value' => DevicePresenceFilter::summary()['suspended']]),
        ];
    }
}
