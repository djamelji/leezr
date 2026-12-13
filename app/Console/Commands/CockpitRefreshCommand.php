<?php

namespace App\Console\Commands;

use App\Core\Devices\Models\Device;
use App\Core\Live\Platform\PlatformLiveEvent;
use App\Core\Live\Platform\PlatformLiveEvents;
use App\Core\Modules\ModuleGate;
use App\Modules\Platform\LiveCockpit\Live\CockpitLiveDispatch;
use App\Modules\Platform\LiveCockpit\LiveCockpitDeviceApplication;
use App\Modules\Platform\LiveCockpit\Metrics\CockpitMetricCache;
use App\Modules\Platform\LiveCockpit\Metrics\CockpitMetricRegistry;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

/**
 * LC-2 (ADR-967.10) — the Live Cockpit beat, every 15 s, SYNCHRONOUS (ADR-973 : no job, nothing to route) :
 *  1. sweeper : numbers and dispatches the journal facts a crash left pending (the normal path is immediate, after
 *     commit) — recovery, not latency ;
 *  2. beat : the metrics that are not driven by facts (sessions, scheduler, queues, presence…) are read again ONLY if a
 *     live screen displays them (a Live Cockpit device seen in the last 2 minutes), through the shared cache : ONE
 *     computation per metric whatever the number of screens (TTL respected). If a value changed since the previous
 *     beat, one `metrics.changed` signal (keys only) to the screens holding it ;
 *  3. retention : journal facts older than the retention are purged (once an hour).
 */
class CockpitRefreshCommand extends Command
{
    protected $signature = 'cockpit:refresh';

    protected $description = 'Live Cockpit beat: journal recovery, refresh of displayed metrics, retention';

    private const SEEN_WITHIN_SECONDS = 120;

    public function handle(CockpitMetricRegistry $registry, CockpitMetricCache $cache, CockpitLiveDispatch $dispatch): int
    {
        $sequenced = PlatformLiveEvents::sequence();
        $dispatched = PlatformLiveEvents::dispatchPending();

        if (! ModuleGate::isEnabledGlobally('platform.live_cockpit')) {
            $this->info("recovered: sequenced {$sequenced}, dispatched {$dispatched} ; platform.live_cockpit inactive : beat paused.");

            return self::SUCCESS;
        }

        // who displays what (only recently seen screens)
        $byMetric = [];
        Device::query()->where('status', 'active')->where('application_key', LiveCockpitDeviceApplication::KEY)
            ->where('last_seen_at', '>=', now()->subSeconds(self::SEEN_WITHIN_SECONDS))->get(['public_id', 'capabilities'])
            ->each(function (Device $d) use (&$byMetric) {
                foreach (LiveCockpitDeviceApplication::metricKeys($d->capabilities ?? []) as $key) {
                    $byMetric[$key][] = $d->public_id;
                }
            });

        $all = $registry->all();
        $changed = [];
        foreach (array_keys($byMetric) as $key) {
            if (! isset($all[$key]) || $all[$key]->resolve === null) {
                continue;
            }
            $v = $cache->read($all[$key]);
            $fingerprint = md5(json_encode([$v['value'], $v['by_currency'], $v['quality'], $v['error']]));
            $previous = Cache::get("cockpit:beat:{$key}");
            Cache::put("cockpit:beat:{$key}", $fingerprint, 3600);
            if ($previous !== null && $previous !== $fingerprint) {
                $changed[] = $key;
            }
        }

        $byDevice = [];
        foreach ($changed as $key) {
            foreach ($byMetric[$key] as $publicId) {
                $byDevice[$publicId][] = $key;
            }
        }
        foreach ($byDevice as $publicId => $keys) {
            $dispatch->metricsChanged($publicId, $keys);
        }

        $purged = 0;
        if (Cache::add('cockpit:retention:hourly', 1, 3600)) {
            $purged = PlatformLiveEvent::query()->whereNotNull('dispatched_at')
                ->where('occurred_at', '<', now()->subDays(max(1, (int) config('live_cockpit.retention_days'))))->delete();
        }

        $this->info(sprintf('recovered: sequenced %d, dispatched %d ; displayed metrics %d, changed %d, screens signalled %d ; purged %d',
            $sequenced, $dispatched, count($byMetric), count($changed), count($byDevice), $purged));

        return self::SUCCESS;
    }
}
