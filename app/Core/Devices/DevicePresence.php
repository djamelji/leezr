<?php

namespace App\Core\Devices;

use Carbon\CarbonInterface;

/**
 * ADR-967.3 — presence of a device, COMPUTED at read time from the server-side time of its last heartbeat ; never stored
 * (no redundant state to keep in sync). Independent of the administrative status : an active device can be offline,
 * a suspended one keeps its historical presence. An estimate of availability, not a proof that a screen is lit.
 *
 *   online   : last heartbeat < online_within (90 s)
 *   unstable : online_within <= age < offline_after (90 s … 5 min)
 *   offline  : age >= offline_after (5 min)
 *   unknown  : never any heartbeat, or supervision not reliable
 */
final class DevicePresence
{
    public const ONLINE = 'online';
    public const UNSTABLE = 'unstable';
    public const OFFLINE = 'offline';
    public const UNKNOWN = 'unknown';

    public static function of(?CarbonInterface $lastSeenAt, bool $supervisionReliable = true, ?CarbonInterface $now = null): string
    {
        if ($lastSeenAt === null || ! $supervisionReliable) {
            return self::UNKNOWN;
        }
        $age = max(0, ($now ?? now())->getTimestamp() - $lastSeenAt->getTimestamp());

        return match (true) {
            $age < (int) config('devices.presence.online_within') => self::ONLINE,
            $age < (int) config('devices.presence.offline_after') => self::UNSTABLE,
            default => self::OFFLINE,
        };
    }
}
