<?php

namespace App\Modules\Platform\Devices;

use App\Core\Devices\DeviceStatus;
use App\Core\Devices\Models\Device;
use Illuminate\Database\Eloquent\Builder;

/**
 * ADR-967.4 — presence as a QUERY (list filter, fleet summary), with exactly the thresholds of DevicePresence ; presence
 * stays computed, never stored.
 */
final class DevicePresenceFilter
{
    public static function apply(Builder $q, string $presence): Builder
    {
        $online = now()->subSeconds((int) config('devices.presence.online_within'));
        $offline = now()->subSeconds((int) config('devices.presence.offline_after'));

        return match ($presence) {
            'online' => $q->where('last_seen_at', '>', $online),
            'unstable' => $q->where('last_seen_at', '<=', $online)->where('last_seen_at', '>', $offline),
            'offline' => $q->where('last_seen_at', '<=', $offline),
            default => $q->whereNull('last_seen_at'),
        };
    }

    /** @return array{total: int, online: int, unstable: int, offline: int, never_seen: int, suspended: int} active fleet presence + suspended */
    public static function summary(): array
    {
        $active = fn () => Device::query()->where('status', DeviceStatus::ACTIVE);
        // ADR-967.6 (LC-1) : while the supervision is not reliable, presence counts are not measured (null, never a
        // number) — the same rule as the presence of each device (unknown). Statuses (total, suspended) stay exact.
        $reliable = \App\Core\Devices\DeviceAvailability::supervisionReliable();
        $presence = fn (string $p) => $reliable ? self::apply($active(), $p)->count() : null;

        return [
            'total' => Device::query()->whereIn('status', [DeviceStatus::ACTIVE, DeviceStatus::SUSPENDED])->count(),
            'online' => $presence('online'),
            'unstable' => $presence('unstable'),
            'offline' => $presence('offline'),
            'never_seen' => self::apply($active(), 'unknown')->count(),
            'suspended' => Device::query()->where('status', DeviceStatus::SUSPENDED)->count(),
            'reliable' => $reliable,
        ];
    }
}
