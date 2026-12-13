<?php

namespace App\Core\Devices\Contracts;

use App\Core\Devices\Models\Device;

/**
 * ADR-967.11 (Mission 2, DM-4) — the generic configuration contract of a device application. The Device Manager never
 * knows what a setting means : it merges, versions, serves and records ; the application declares and normalises.
 *
 * A configuration is a map of GROUPS (e.g. "display", "rotation"). The effective configuration of a device is
 *   defaults  ←  base (e.g. a shared profile)  ←  the device's own overrides
 * group by group : a group present in the overrides replaces the inherited one (removing it = back to the inherited
 * value). The result is then normalised against the device's CURRENT capabilities : a configuration can order, hide,
 * time or style what the device is granted — it can never grant anything (ChatGPT review F).
 */
interface ConfigurableDeviceApplication extends DeviceApplication
{
    /** @return array<string, array<string, mixed>> group => default values */
    public function configDefaults(): array;

    /** The inherited layer of this device (a shared profile…) ; [] when none. @return array<string, array<string, mixed>> */
    public function baseConfig(Device $device): array;

    /**
     * Clean, bounded values for every group, restricted to what $device is granted today. Must be pure (no I/O beyond the
     * device row) and idempotent. @param array<string, mixed> $config @return array<string, array<string, mixed>>
     */
    public function normalizeConfig(Device $device, array $config): array;

    /** Whether a shared profile id exists today for this application (a restored revision may name a deleted one). */
    public function acceptsProfile(int $profileId): bool;

    /** Validation rules of ONE group of overrides, keyed relative to the group (e.g. ['seconds' => [...]]). @return array<string, array<string, mixed>> group => rules */
    public function groupRules(): array;
}
