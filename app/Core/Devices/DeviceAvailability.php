<?php

namespace App\Core\Devices;

use App\Core\Devices\Models\Device;
use App\Core\Devices\Models\DeviceSession;
use App\Core\Security\SecurityAlert;
use App\Core\Security\SecurityDetector;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * ADR-967.3 — availability sweep (devices:evaluate-presence, every minute).
 *
 * 1. Sessions : the open session of a device silent for >= offline_after is closed as « timeout » at its last heartbeat
 *    (a silence is never presented as a voluntary sign-out).
 * 2. Alerts, ACTIVE devices only (a suspended or revoked device never raises an availability alert), never for a device
 *    that never sent a heartbeat (presence unknown : counted apart as never_seen) :
 *    - silent >= alert_after and no open alert : ONE device.offline alert for the episode, kept on the device ;
 *    - back (written heartbeat) or no longer active : the alert is resolved automatically ;
 *    - when >= mass_min devices AND >= mass_ratio of the supervised fleet are silent together, ONE device.offline_mass
 *      alert replaces the individual ones (no avalanche when the network or Leezr itself is the problem).
 * 3. Supervision gap : if the previous sweep is older than supervision_gap, the server / scheduler was down, devices
 *    could not report : no alert before one more alert_after (grace).
 */
final class DeviceAvailability
{
    private const LAST_RUN = 'devices:availability:last_run';
    private const GRACE_UNTIL = 'devices:availability:grace_until';
    private const MASS_ALERT = 'devices:availability:mass_alert';

    /** @return array{sessions_closed: int, alerts_raised: int, alerts_resolved: int, never_seen: int, mass: bool, grace: bool} */
    public function evaluate(): array
    {
        $now = now();
        $cfg = config('devices.availability');
        $offlineAfter = (int) config('devices.presence.offline_after');

        $last = Cache::get(self::LAST_RUN);
        if ($last !== null && $now->getTimestamp() - (int) $last > (int) $cfg['supervision_gap']) {
            Cache::put(self::GRACE_UNTIL, $now->getTimestamp() + (int) $cfg['alert_after'], (int) $cfg['alert_after'] * 2);
        }
        Cache::put(self::LAST_RUN, $now->getTimestamp(), 86400);
        $grace = (int) Cache::get(self::GRACE_UNTIL, 0) > $now->getTimestamp();

        $out = ['sessions_closed' => 0, 'alerts_raised' => 0, 'alerts_resolved' => 0, 'never_seen' => 0, 'mass' => false, 'grace' => $grace];

        // 1. silent sessions
        $silentIds = Device::query()->where('last_seen_at', '<=', $now->copy()->subSeconds($offlineAfter))
            ->whereIn('id', DeviceSession::query()->select('device_id')->whereNull('ended_at'))->pluck('id');
        foreach ($silentIds as $id) {
            $out['sessions_closed'] += DB::transaction(function () use ($id, $now, $offlineAfter) {
                $d = Device::query()->whereKey($id)->lockForUpdate()->first();
                if ($d === null || $d->last_seen_at === null || $d->last_seen_at->getTimestamp() > $now->getTimestamp() - $offlineAfter) {
                    return 0;                                                       // re-checked under lock : it came back
                }

                return DeviceSession::query()->where('device_id', $id)->whereNull('ended_at')
                    ->update(['ended_at' => $d->last_seen_at, 'closed_at' => now(), 'last_heartbeat_at' => $d->last_seen_at, 'end_reason' => 'timeout']);
            });
        }

        // 2. resolutions : back online, or no longer active
        Device::query()->whereNotNull('offline_alert_id')
            ->where(fn ($q) => $q->where('status', '!=', DeviceStatus::ACTIVE)->orWhere('last_seen_at', '>', $now->copy()->subSeconds($offlineAfter)))
            ->each(function (Device $d) use (&$out) {
                self::resolveAlert($d->offline_alert_id);
                Device::query()->whereKey($d->id)->where('offline_alert_id', $d->offline_alert_id)->update(['offline_alert_id' => null]);
                $out['alerts_resolved']++;
            });

        $out['never_seen'] = Device::query()->where('status', DeviceStatus::ACTIVE)->whereNull('last_seen_at')->count();
        $supervised = Device::query()->where('status', DeviceStatus::ACTIVE)->whereNotNull('last_seen_at');
        $silent = (clone $supervised)->where('last_seen_at', '<=', $now->copy()->subSeconds((int) $cfg['alert_after']));
        $silentCount = $silent->count();
        $mass = $silentCount >= (int) $cfg['mass_min'] && $silentCount >= (float) $cfg['mass_ratio'] * max(1, $supervised->count());
        $out['mass'] = $mass;

        // the collective episode is decided under an ATOMIC lock (two sweeps may overlap : found by the MySQL race
        // « double sweep », where each raised its own device.offline_mass) ; the stored id is re-read inside the lock
        $massOutcome = Cache::lock('devices:availability:mass', 30)->block(10, function () use ($mass, $grace, $silentCount, $supervised, $cfg) {
            $raised = $resolved = 0;
            $massAlert = Cache::get(self::MASS_ALERT);
            if (! $mass && $massAlert !== null) {
                self::resolveAlert((string) $massAlert);
                Cache::forget(self::MASS_ALERT);
                $resolved++;
            }
            if ($mass && ! $grace && $massAlert === null) {
                // factual : how many were silent together ; never a claim about the cause
                $alert = SecurityDetector::raiseEpisode('device.offline_mass', ['silent_devices' => $silentCount, 'supervised' => $supervised->count(),
                    'silent_for_seconds_at_least' => (int) $cfg['alert_after']]);
                Cache::forever(self::MASS_ALERT, $alert->id);
                $raised++;
            }

            return [$raised, $resolved];
        });
        $out['alerts_raised'] += $massOutcome[0];
        $out['alerts_resolved'] += $massOutcome[1];
        if ($grace || $mass) {
            return $out;
        }

        // 3. one alert per episode — decided under the device row lock, re-checked there : a concurrent sweep (or a
        //    heartbeat) waits, then finds the episode already alerted (or the device back) ; no alert is ever created
        //    then deleted, so none is published or logged twice (ChatGPT review of DM-1B)
        $alertAfter = (int) $cfg['alert_after'];
        (clone $silent)->whereNull('offline_alert_id')->pluck('id')->each(function (int $id) use (&$out, $now, $alertAfter) {
            $out['alerts_raised'] += DB::transaction(function () use ($id, $now, $alertAfter) {
                $d = Device::query()->whereKey($id)->lockForUpdate()->first();
                if ($d === null || $d->offline_alert_id !== null || $d->status !== DeviceStatus::ACTIVE || $d->last_seen_at === null
                    || $d->last_seen_at->getTimestamp() > $now->getTimestamp() - $alertAfter) {
                    return 0;
                }
                $alert = SecurityDetector::raiseEpisode('device.offline', ['device' => $d->public_id, 'name' => $d->name,
                    'last_seen_at' => $d->last_seen_at->toIso8601String()]);
                $d->forceFill(['offline_alert_id' => $alert->id])->saveQuietly();

                return 1;
            });
        });

        return $out;
    }

    /**
     * ADR-967.4 — can presence be trusted right now ? Not during the grace that follows a supervision gap : devices may
     * look silent only because Leezr itself could not receive them. Presence is then « unknown ».
     */
    public static function supervisionReliable(): bool
    {
        return (int) Cache::get(self::GRACE_UNTIL, 0) <= now()->getTimestamp();
    }

    /** Automatic resolution (resolved_by null = the system). An alert already handled by an operator is left as it is. */
    public static function resolveAlert(string $alertId): void
    {
        SecurityAlert::query()->whereKey($alertId)->whereIn('status', ['open', 'acknowledged'])
            ->update(['status' => 'resolved', 'resolved_at' => now()]);
    }
}
