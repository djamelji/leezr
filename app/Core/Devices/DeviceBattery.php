<?php

namespace App\Core\Devices;

use App\Core\Devices\Models\Device;
use App\Core\Security\SecurityAlert;
use App\Core\Security\SecurityDetector;

/**
 * Mission 2 closing mandate, lot 5 — battery and power supervision of a device. Generic (not Live Cockpit) : the
 * same contract serves the web screen today, a native application or an ESP32 tomorrow (`battery_source`).
 *
 * - Only what the device MEASURED : level 0–100, charging yes/no, the measuring source. Nothing is inferred — a
 *   browser saying « charging » does not say mains or USB (power stays what a native source declares, else absent).
 * - Timestamped by the server at the written heartbeat that carried it ; older than the offline delay : STALE.
 * - Alerts : low under 20 %, critical under 5 %, only when NOT charging, only from a FRESH measure (a written
 *   heartbeat) — a stale value never raises an alert presented as current. One open alert per device (the worse
 *   replaces the lighter one), resolved automatically when charging or back above the threshold.
 */
final class DeviceBattery
{
    public const LOW = 20;

    public const CRITICAL = 5;

    public const ALERTS = ['device.battery_low', 'device.battery_critical'];

    /** @return array{level: int, charging: ?bool, source: string, measured_at: string, stale: bool}|null */
    public static function present(Device $d): ?array
    {
        $t = $d->telemetry ?? [];
        if (! isset($t['battery'], $t['battery_at']) || ! is_int($t['battery'])) {
            return null;
        }
        $at = \Carbon\CarbonImmutable::parse($t['battery_at']);

        return ['level' => $t['battery'], 'charging' => isset($t['charging']) ? (bool) $t['charging'] : null, 'source' => (string) ($t['battery_source'] ?? 'web'),
            'measured_at' => $at->toIso8601String(), 'stale' => $at->getTimestamp() <= now()->getTimestamp() - (int) config('devices.presence.offline_after')];
    }

    /** Called with the device row LOCKED, right after a written heartbeat (a fresh measure, or none). */
    public static function evaluate(Device $locked): void
    {
        $t = $locked->telemetry ?? [];
        $level = isset($t['battery']) && is_int($t['battery']) ? $t['battery'] : null;
        if ($level === null || ! isset($t['charging'])) {
            return; // no measure (or charging unknown) : nothing raised, nothing resolved — never a guess
        }
        $wanted = $t['charging'] ? null : ($level < self::CRITICAL ? 'device.battery_critical' : ($level < self::LOW ? 'device.battery_low' : null));

        $open = SecurityAlert::query()->whereIn('alert_type', self::ALERTS)->whereIn('status', ['open', 'acknowledged'])
            ->where('evidence->device', $locked->public_id)->get();
        foreach ($open->where('alert_type', '!==', $wanted) as $alert) {
            DeviceAvailability::resolveAlert((string) $alert->id);
        }
        if ($wanted !== null && ! $open->contains('alert_type', $wanted)) {
            SecurityDetector::raiseEpisode($wanted, ['device' => $locked->public_id, 'name' => $locked->name, 'battery' => $level,
                'source' => (string) ($t['battery_source'] ?? 'web'), 'measured_at' => $t['battery_at'] ?? now()->toIso8601String()]);
        }
    }
}
