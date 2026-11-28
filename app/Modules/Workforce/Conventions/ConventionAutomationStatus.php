<?php

namespace App\Modules\Workforce\Conventions;

use App\Core\Alerts\PlatformAlert;

/**
 * ADR-924 — the ONLY answer to « are conventions kept up to date automatically here ? ». `active` requires the three at
 * once : the watch is ENABLED in this environment, SUPERVISED (a failure raises a platform alert and none is open) and
 * FUNCTIONAL (a successful run recently). Otherwise the reason is said and no screen may claim « automatic ».
 *   disabled  — the watch is off in this environment (changes are not detected) ;
 *   never_run — enabled, but no run recorded ;
 *   failing   — the last run failed or a failure alert is open ;
 *   stale     — the last success is older than the allowed age (the recurring entry does not run).
 */
final class ConventionAutomationStatus
{
    public static function for(string $market = 'FR'): array
    {
        $enabled = (bool) config('conventions.watch.enabled') && (bool) config('conventions.sync.enabled');
        $maxAge = (int) config('conventions.watch.max_age_hours', 48);
        $runs = ConventionSyncRun::query()->where('source', 'watch')->where('market_key', $market);
        $last = (clone $runs)->latest('id')->first();
        $success = (clone $runs)->where('status', 'succeeded')->latest('id')->first();
        $successAt = $success ? ($success->finished_at ?? $success->started_at) : null;
        $alert = PlatformAlert::query()->active()->where('fingerprint', PlatformAlert::fingerprint('conventions', ConventionWatch::ALERT_TYPE, 'market', crc32($market)))->exists();

        $state = match (true) {
            ! $enabled => 'disabled',
            ! $last => 'never_run',
            $alert || ! in_array($last->status, ['succeeded', 'running'], true) => 'failing',
            ! $successAt || $successAt->lt(now()->subHours($maxAge)) => 'stale',
            default => 'active',
        };

        return ['state' => $state, 'automatic' => $state === 'active', 'enabled' => $enabled, 'max_age_hours' => $maxAge,
            'last_run' => $last ? ['status' => $last->status, 'at' => ($last->finished_at ?? $last->started_at)?->toIso8601String()] : null,
            'last_success_at' => $successAt?->toIso8601String(), 'alert_open' => $alert];
    }
}
