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

        return [
            'total' => Device::query()->whereIn('status', [DeviceStatus::ACTIVE, DeviceStatus::SUSPENDED])->count(),
            'online' => self::apply($active(), 'online')->count(),
            'unstable' => self::apply($active(), 'unstable')->count(),
            'offline' => self::apply($active(), 'offline')->count(),
            'never_seen' => self::apply($active(), 'unknown')->count(),
            'suspended' => Device::query()->where('status', DeviceStatus::SUSPENDED)->count(),
        ];
    }
}
