<?php

namespace App\Core\Devices;

use App\Core\Devices\Contracts\ConfigurableDeviceApplication;
use App\Core\Devices\Models\Device;

/**
 * ADR-967.11 (Mission 2, DM-4) — the effective configuration of a device, generic : defaults ← base ← overrides, group
 * by group and key by key (a partial override keeps the inherited rest), normalised by the application against the device's CURRENT capabilities. An application that is not
 * configurable has an empty configuration.
 *
 * The ETag covers everything that changes what the device must show : identity, status, application, capabilities,
 * version and the effective values. It is only ever compared AFTER the device was authenticated and its rights
 * re-checked (device.auth) : an unchanged configuration never vouches for unchanged rights.
 */
final class DeviceConfiguration
{
    public function __construct(private readonly DeviceApplicationRegistry $applications) {}

    public function application(Device $device): ?ConfigurableDeviceApplication
    {
        $app = $device->application_key ? $this->applications->find($device->application_key) : null;

        return $app instanceof ConfigurableDeviceApplication ? $app : null;
    }

    /** @return array<string, array<string, mixed>> */
    public function effective(Device $device): array
    {
        $app = $this->application($device);
        if ($app === null) {
            return [];
        }

        return $app->normalizeConfig($device, self::merge($app->configDefaults(), $app->baseConfig($device), self::overrides($device)));
    }

    /** What the Platform shows : every layer, and which groups the device overrides. */
    public function describe(Device $device): array
    {
        $app = $this->application($device);
        if ($app === null) {
            return ['configurable' => false, 'effective' => [], 'inherited' => [], 'overrides' => [], 'groups' => []];
        }
        $overrides = self::overrides($device);
        $groups = array_keys($app->configDefaults());

        return [
            'configurable' => true,
            'effective' => $this->effective($device),
            // what the device would show without its own overrides (the profile, else the defaults)
            'inherited' => $app->normalizeConfig($device, self::merge($app->configDefaults(), $app->baseConfig($device))),
            'overrides' => array_values(array_intersect($groups, array_keys($overrides))),
            'groups' => $groups,
        ];
    }

    public function etag(Device $device, array $effective): string
    {
        $caps = $device->capabilities ?? [];
        sort($caps);

        return '"'.hash('sha256', json_encode([$device->public_id, $device->status, $device->application_key, $caps, (int) $device->config_version, $effective])).'"';
    }

    /** @return array<string, mixed> the device's own groups (only arrays : a group is a map) */
    public static function overrides(Device $device): array
    {
        return array_filter((array) ($device->config_overrides ?? []), 'is_array');
    }

    /** Group by group, key by key : a later layer's value replaces the earlier one (a list is a value). */
    public static function merge(array ...$layers): array
    {
        $out = [];
        foreach ($layers as $layer) {
            foreach ($layer as $group => $values) {
                if (is_array($values)) {
                    $out[$group] = array_replace($out[$group] ?? [], $values);
                }
            }
        }

        return $out;
    }
}
