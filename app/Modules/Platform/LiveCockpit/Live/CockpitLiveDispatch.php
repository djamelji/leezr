<?php

namespace App\Modules\Platform\LiveCockpit\Live;

use App\Core\Devices\Models\Device;
use App\Core\Live\Platform\PlatformLiveEvent;
use App\Core\Modules\ModuleGate;
use App\Modules\Platform\LiveCockpit\LiveCockpitDeviceApplication;
use App\Modules\Platform\LiveCockpit\Metrics\CockpitMetricCache;
use Illuminate\Support\Facades\Log;

/**
 * LC-2 (ADR-967.10) — what the Live Cockpit does with a committed, numbered fact of the Platform journal :
 *  1. invalidate exactly the metrics it affects (generation-guarded, CockpitMetricCache) — this MUST succeed, otherwise
 *     the fact stays undispatched and the sweeper retries ;
 *  2. signal the readers who may care : operators on `platform.cockpit.p.{permission}`, and every active Live Cockpit
 *     device granted at least one of the affected metrics on `device.{public_id}`. The signal carries the journal head
 *     and metric KEYS, never a value. It is best effort : when Reverb is down the screens keep polling, so a failed
 *     broadcast is reported, not retried (it would only delay the next facts).
 */
final class CockpitLiveDispatch
{
    public const PLATFORM_CHANNEL = 'platform.cockpit.p.';

    public const DEVICE_CHANNEL = 'device.';

    public function __construct(private readonly CockpitMetricCache $cache) {}

    public function __invoke(PlatformLiveEvent $event): void
    {
        if (! ModuleGate::isEnabledGlobally('platform.live_cockpit')) {
            return;
        }
        $keys = $event->metric_keys ?? [];
        foreach ($keys as $key) {
            $this->cache->forget($key);
        }

        $channels = [];
        if ($event->required_permission) {
            $channels[self::PLATFORM_CHANNEL.$event->required_permission] = $keys;
        }
        foreach ($this->devicesFor($keys) as $publicId => $granted) {
            $channels[self::DEVICE_CHANNEL.$publicId] = $granted;
        }
        foreach ($channels as $channel => $metrics) {
            $this->signal($channel, 'events.available', ['head' => $event->seq, 'metrics' => array_values($metrics)]);
        }
    }

    /** Active Live Cockpit devices granted one of $keys → the granted subset, by public id. */
    private function devicesFor(array $keys): array
    {
        if ($keys === []) {
            return [];
        }
        $wanted = array_flip($keys);
        $out = [];
        Device::query()->where('status', 'active')->where('application_key', LiveCockpitDeviceApplication::KEY)
            ->get(['public_id', 'capabilities'])
            ->each(function (Device $d) use ($wanted, &$out) {
                $granted = array_values(array_filter(LiveCockpitDeviceApplication::metricKeys($d->capabilities ?? []), fn ($k) => isset($wanted[$k])));
                if ($granted !== []) {
                    $out[$d->public_id] = $granted;
                }
            });

        return $out;
    }

    /** The beat saw values change (metrics not driven by facts) : keys only, the screen reads them again. */
    public function metricsChanged(string $publicId, array $keys): void
    {
        $this->signal(self::DEVICE_CHANNEL.$publicId, 'metrics.changed', ['metrics' => array_values($keys)]);
    }

    /** A device-control signal (content or application changed, suspended, revoked) : read /me again now. */
    public function deviceChanged(Device $device): void
    {
        $this->signal(self::DEVICE_CHANNEL.$device->public_id, 'config.changed', ['config_version' => (int) $device->config_version, 'status' => $device->status]);
    }

    private function signal(string $channel, string $name, array $data): void
    {
        if (! CockpitTransport::realtimeEnabled()) { // polling only : nothing listens, nothing to send
            return;
        }
        try {
            broadcast(new CockpitSignal([$channel], $name, $data + ['emitted_at' => now()->getTimestampMs()]));
        } catch (\Throwable $e) {
            Log::warning('[live-cockpit] signal not sent (screens keep polling)', ['channel' => $channel, 'error' => $e->getMessage()]);
        }
    }
}
