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

        $every = (int) ($last?->stats['schedule']['every_seconds'] ?? 0);
        $next = $every > 0 && $last?->started_at ? $last->started_at->copy()->addSeconds($every) : null;
        $failed = (clone $runs)->where('status', 'failed')->latest('id')->first();
        $state = match (true) {
            ! $enabled => 'disabled',
            ! $last => 'never_run',
            $alert || ! in_array($last->status, ['succeeded', 'running'], true) => 'failing',
            ! $successAt || $successAt->lt(now()->subHours($maxAge)) => 'stale',
            // ADR-932 : a recurring job that missed its run (beyond one interval of grace) is not « active »
            $next !== null && $next->lt(now()->subSeconds($every)) => 'stale',
            default => 'active',
        };

        return ['state' => $state, 'automatic' => $state === 'active', 'enabled' => $enabled, 'max_age_hours' => $maxAge,
            'next_run_at' => $next?->toIso8601String(), 'runner' => $last?->stats['schedule']['runner'] ?? null,
            'source' => $last?->stats['source'] ?? null, 'edition' => $last?->stats['edition'] ?? null,
            // ADR-933 — the REAL freshness of the sources, apart from the run's success : installed edition, latest
            // published one (when checked), pending updates, or « not verified »
            'freshness' => self::freshness($last?->stats['freshness'] ?? null, $last?->stats['edition'] ?? null),
            'last_error' => $failed && (! $success || $failed->id > $success->id) ? ['at' => ($failed->finished_at ?? $failed->started_at)?->toIso8601String(), 'message' => mb_substr((string) $failed->error, 0, 300)] : null,
            'last_run' => $last ? ['status' => $last->status, 'at' => ($last->finished_at ?? $last->started_at)?->toIso8601String()] : null,
            'last_success_at' => $successAt?->toIso8601String(), 'alert_open' => $alert];
    }

    private static function freshness(?array $f, ?string $edition): array
    {
        if ($f === null || ($f['status'] ?? null) === 'not_checked') {
            return ['state' => 'not_verified', 'installed' => $edition, 'reason' => $f['reason'] ?? null];
        }
        if (($f['status'] ?? null) === 'failed') {
            return ['state' => 'check_failed', 'installed' => $edition, 'error' => $f['error'] ?? null, 'checked_at' => $f['checked_at'] ?? null];
        }
        $latest = $f['latest'] ?? null;
        $current = $latest === null || ($f['installed'] ?? null) >= substr((string) $latest, 0, 10);

        return ['state' => $current ? 'up_to_date' : 'behind', 'installed' => $f['installed'] ?? $edition, 'latest' => $latest, 'applied' => count((array) ($f['applied'] ?? [])),
            'checked_at' => $f['checked_at'] ?? null];
    }
}
