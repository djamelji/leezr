<?php

namespace App\Core\Devices;

use App\Core\Devices\Models\DevicePairing;
use App\Core\Devices\Models\DeviceSession;
use App\Core\Devices\Models\DeviceToken;

/**
 * ADR-967 — retention of device technical data (config/devices.php « retention »). Devices themselves are never purged
 * here : a revoked device stays as an audit anchor. Scheduling comes with DM-1B (presence sweeper) ; the policy and its
 * test exist from DM-1A (ChatGPT review D).
 */
final class DeviceRetention
{
    /** @return array{pairings: int, tokens: int, sessions: int} rows deleted */
    public function purge(): array
    {
        $r = config('devices.retention');

        // a request is decided before it expires (minutes) : its expiry bounds every pairing, whatever its status
        $pairings = DevicePairing::query()->where('expires_at', '<', now()->subDays($r['pairings_days']))->delete();

        $tokens = DeviceToken::query()
            ->where(fn ($q) => $q->where('expires_at', '<', now()->subDays($r['tokens_days']))
                ->orWhere('revoked_at', '<', now()->subDays($r['tokens_days'])))
            ->delete();

        $sessions = DeviceSession::query()
            ->whereNotNull('ended_at')->where('ended_at', '<', now()->subDays($r['sessions_days']))
            ->delete();

        return ['pairings' => $pairings, 'tokens' => $tokens, 'sessions' => $sessions];
    }
}
