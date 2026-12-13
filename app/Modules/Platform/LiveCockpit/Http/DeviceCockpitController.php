<?php

namespace App\Modules\Platform\LiveCockpit\Http;

use App\Core\Modules\ModuleGate;
use App\Modules\Platform\LiveCockpit\LiveCockpitDeviceApplication;
use App\Modules\Platform\LiveCockpit\Metrics\CockpitMetricCache;
use App\Modules\Platform\LiveCockpit\Metrics\CockpitMetricRegistry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * ADR-967.8 (LC-1.2) — GET /api/device/cockpit/metrics. `device.auth` has already checked the token, the device status,
 * the declared application, the responsible operator's CURRENT coverage of every capability and the Device Manager
 * module. Here : the Live Cockpit module, the application, then ONLY the metrics this device was granted — read through
 * the same registry and cache as Platform › Indicators. A metric not granted is never computed nor mentioned.
 * Aggregates only (Q3) : no metric of the registry carries a company name. `granted` lets the screen drop at once what
 * was withdrawn. No-store (middleware).
 */
final class DeviceCockpitController
{
    public function __invoke(Request $request, CockpitMetricRegistry $registry, CockpitMetricCache $cache): JsonResponse
    {
        if (! ModuleGate::isEnabledGlobally('platform.live_cockpit')) {
            return response()->json(['error' => 'module_inactive'], 503);
        }
        $device = $request->attributes->get('device');
        if ($device->application_key !== LiveCockpitDeviceApplication::KEY) {
            return response()->json(['error' => 'application_mismatch'], 403);
        }

        $all = $registry->all();
        // in the registry's order (families, then the declared order) — the stored capability list is sorted alphabetically
        $held = array_flip(LiveCockpitDeviceApplication::metricKeys($device->capabilities ?? []));
        $granted = array_values(array_filter(array_keys($all), fn ($k) => isset($held[$k])));
        // LC-2/LC-3 : the operator's layout — order and hidden indicators, ALWAYS within the grant
        $displayed = \App\Modules\Platform\LiveCockpit\LiveCockpitDisplayLayout::displayed($device, $granted);
        $metrics = array_map(fn ($k) => $cache->read($all[$k]), array_slice($displayed, 0, CockpitMetricRegistry::MAX_KEYS_PER_CALL));
        $layout = \App\Modules\Platform\LiveCockpit\LiveCockpitDisplayLayout::effective($device);

        return response()->json(['granted' => $granted, 'metrics' => $metrics, 'celebrations' => LiveCockpitDeviceApplication::celebratedTypes($device->capabilities ?? []), 'ordered' => $layout['order'] !== [], 'generated_at' => now()->toIso8601String(),
            'transport' => 'polling', 'poll_interval_ms' => 30000]);
    }
}
