<?php

namespace App\Core\Devices;

use App\Core\Devices\Models\Device;
use App\Core\Devices\Models\DeviceSession;
use Illuminate\Support\Facades\DB;

/**
 * ADR-967.3 — authenticated heartbeat of a device. Generic supervision : nothing Live Cockpit specific.
 *
 * - Server time only : last_seen_at is the server clock, never a device timestamp.
 * - At most ONE write per device per write_min_interval, decided under the device row lock (two simultaneous heartbeats
 *   can not both write). A heartbeat inside the window answers normally without writing.
 * - Declared telemetry is untrusted and informative : it never grants a capability nor changes a right.
 * - Session = connection episode : the first written heartbeat after a silence >= offline_after closes the previous
 *   session as « timeout » (ended at the last heartbeat) and opens a new one ; one open session at most (same lock).
 * - A written heartbeat resolves the open device.offline alert of the episode.
 * Lock order : device → sessions (same as DeviceLifecycle).
 */
final class DeviceHeartbeat
{
    /** @return array{written: bool, server_time: string, next_heartbeat_in: int, config_version: int} */
    public function record(Device $device, array $telemetry, ?string $ip): array
    {
        $written = DB::transaction(function () use ($device, $telemetry, $ip) {
            $locked = Device::query()->whereKey($device->id)->lockForUpdate()->first();
            if ($locked === null || ! $locked->isUsable()) {
                return false;
            }
            $now = now();
            $previous = $locked->last_seen_at;
            if ($previous !== null && $previous->getTimestamp() > $now->getTimestamp() - (int) config('devices.presence.write_min_interval')) {
                // throttled : presence not rewritten — but a NEWLY confirmed configuration is recorded at once (LC-1.3 :
                // the sheet must not say « pending » for a content the device already applied)
                if (isset($telemetry['config_version']) && (int) $telemetry['config_version'] !== (int) $locked->applied_config_version) {
                    $locked->forceFill(['applied_config_version' => (int) $telemetry['config_version']])->saveQuietly();
                }

                return false;
            }

            $open = DeviceSession::query()->where('device_id', $locked->id)->whereNull('ended_at')->orderByDesc('id')->get();
            $silent = $previous === null || $previous->getTimestamp() <= $now->getTimestamp() - (int) config('devices.presence.offline_after');
            foreach ($open as $i => $session) {
                if ($silent || $i > 0) {                                            // the episode ended by silence (or a stray duplicate)
                    $session->forceFill(['ended_at' => $previous ?? $now, 'closed_at' => $now, 'last_heartbeat_at' => $previous, 'end_reason' => 'timeout'])->save();
                }
            }
            if ($silent || $open->isEmpty()) {
                DeviceSession::create(['device_id' => $locked->id, 'started_at' => $now, 'ip' => $ip, 'app_version' => $telemetry['app_version'] ?? $locked->app_version]);
            }

            $alertId = $locked->offline_alert_id;
            $locked->forceFill([
                'last_seen_at' => $now, 'last_ip' => $ip,
                'app_version' => $telemetry['app_version'] ?? $locked->app_version,
                'applied_config_version' => $telemetry['config_version'] ?? $locked->applied_config_version,
                'telemetry' => (array_diff_key($telemetry, array_flip(['app_version', 'config_version'])) + (isset($telemetry['battery']) ? ['battery_at' => $now->toIso8601String()] : [])) ?: null,
                'offline_alert_id' => null,
            ])->saveQuietly();
            if ($alertId !== null) {
                DeviceAvailability::resolveAlert($alertId);
            }
            DeviceBattery::evaluate($locked); // a fresh measure only (lot 5)

            return true;
        });

        $device->refresh();

        return ['written' => $written, 'server_time' => now()->toIso8601String(),
            'next_heartbeat_in' => (int) config('devices.presence.heartbeat_interval'), 'config_version' => (int) $device->config_version];
    }
}
