<?php

namespace App\Modules\Platform\LiveCockpit\Live;

/**
 * LC-2 (ADR-967.10) — the transport a screen may use, served by the API. `reverb` only when explicitly enabled and the
 * broadcast connection really is Reverb with a client endpoint ; the public app key is not a secret (it only names the
 * app, every subscription is still authorised by /broadcasting/auth).
 */
final class CockpitTransport
{
    public static function realtimeEnabled(): bool
    {
        return (bool) config('live_cockpit.realtime')
            && config('broadcasting.default') === 'reverb'
            && filled(config('broadcasting.connections.reverb.key'))
            && filled(config('live_cockpit.client.host'));
    }

    /** @return array<string, mixed> */
    public static function describe(): array
    {
        $realtime = self::realtimeEnabled();

        return [
            'transport' => $realtime ? 'reverb' : 'polling',
            'poll_interval_ms' => (int) config($realtime ? 'live_cockpit.reconcile_interval_ms' : 'live_cockpit.poll_interval_ms'),
            'fallback_poll_interval_ms' => (int) config('live_cockpit.poll_interval_ms'),
            'realtime' => $realtime ? [
                'key' => (string) config('broadcasting.connections.reverb.key'),
                'host' => (string) config('live_cockpit.client.host'),
                'port' => (int) config('live_cockpit.client.port'),
                'scheme' => (string) config('live_cockpit.client.scheme'),
            ] : null,
        ];
    }
}
