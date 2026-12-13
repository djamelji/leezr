<?php

namespace App\Modules\Platform\LiveCockpit\Http;

use App\Core\Live\Platform\PlatformLiveEvent;
use App\Modules\Platform\LiveCockpit\Live\CockpitEventFeed;
use App\Modules\Platform\LiveCockpit\Live\CockpitTransport;
use App\Modules\Platform\LiveCockpit\Metrics\CockpitMetric;
use App\Modules\Platform\LiveCockpit\Metrics\CockpitMetricCache;
use App\Modules\Platform\LiveCockpit\Metrics\CockpitMetricRegistry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * ADR-967.6 (LC-1) — Platform › Live Cockpit › Indicators. Route : module.active:platform.live_cockpit +
 * platform.permission:view_live_cockpit ; here, every metric is filtered by ITS source permission before anything
 * is read or computed (catalog and values alike). A metric outside the operator's rights is never mentioned.
 */
class CockpitMetricsController
{
    public function __construct(private readonly CockpitMetricRegistry $registry) {}

    public function catalog(Request $request): JsonResponse
    {
        $metrics = array_values(array_map(fn (CockpitMetric $m) => $m->describe(), $this->registry->forOperator($request->user('platform'))));

        return response()->json(['metrics' => $metrics])->header('Cache-Control', 'no-store');
    }

    public function values(Request $request, CockpitMetricCache $cache): JsonResponse
    {
        $request->validate([
            'keys' => ['sometimes', 'array', 'max:'.CockpitMetricRegistry::MAX_KEYS_PER_CALL],
            'keys.*' => ['string', 'max:80'],
        ]);
        $allowed = $this->registry->forOperator($request->user('platform'));
        $keys = $request->input('keys', array_keys($allowed));
        if (count($keys) > CockpitMetricRegistry::MAX_KEYS_PER_CALL) {
            $keys = array_slice($keys, 0, CockpitMetricRegistry::MAX_KEYS_PER_CALL);
        }

        // registry order, whatever the request order : a screen and its preview list the same metrics the same way
        // (LC-1.3) ; unknown or not permitted keys are silently absent (no oracle on what exists)
        $wanted = array_flip($keys);
        $out = [];
        foreach ($allowed as $key => $metric) {
            if (isset($wanted[$key])) {
                $out[] = $cache->read($metric);
            }
        }

        return response()->json(['metrics' => $out, 'generated_at' => now()->toIso8601String()])->header('Cache-Control', 'no-store');
    }

    /**
     * LC-2 (ADR-967.10) — GET /api/platform/cockpit/events?since=<opaque cursor>. The facts the operator may read NOW
     * (each one's permission is checked at read time) ; no cursor = start at the head, nothing replayed.
     */
    public function events(Request $request, CockpitEventFeed $feed): JsonResponse
    {
        $request->validate(['since' => ['sometimes', 'nullable', 'string', 'max:64']]);
        $operator = $request->user('platform');
        $held = [];
        $page = $feed->read($request->query('since'), function (PlatformLiveEvent $e) use ($operator, &$held) {
            return $e->required_permission === null || ($held[$e->required_permission] ??= $operator->hasPermission($e->required_permission));
        });

        return response()->json($page + CockpitTransport::describe() + ['server_time' => now()->format('Y-m-d\TH:i:s.vP')])->header('Cache-Control', 'no-store');
    }
}
