<?php

namespace App\Modules\Platform\LiveCockpit\Http;

use App\Core\Live\Platform\PlatformLiveEvent;
use App\Core\Modules\ModuleGate;
use App\Modules\Platform\LiveCockpit\Live\CockpitCelebrationDetails;
use App\Modules\Platform\LiveCockpit\Live\CockpitEventFeed;
use App\Modules\Platform\LiveCockpit\Live\CockpitTransport;
use App\Modules\Platform\LiveCockpit\LiveCockpitDeviceApplication;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * LC-2 (ADR-967.10) — GET /api/device/cockpit/events?since=<opaque cursor>. `device.auth` has checked the token, the
 * device and the responsible operator's CURRENT coverage. A device reads a fact only if it is CURRENTLY granted one of
 * the metrics the fact affects (evaluated at read time : a withdrawn metric hides its facts at once). Payloads are
 * aggregates-level only (no company name, no person) ; amounts only on facts tied to billing metrics, which the device
 * displays anyway. Mission 2 : a celebration's trade name / plan are added HERE, at read time, only for a screen
 * CURRENTLY granted the matching celebration capability (CockpitCelebrationDetails) — never stored in the journal,
 * never in a realtime signal.
 */
final class DeviceCockpitEventsController
{
    public function __invoke(Request $request, CockpitEventFeed $feed): JsonResponse
    {
        if (! ModuleGate::isEnabledGlobally('platform.live_cockpit')) {
            return response()->json(['error' => 'module_inactive'], 503);
        }
        $device = $request->attributes->get('device');
        if ($device->application_key !== LiveCockpitDeviceApplication::KEY) {
            return response()->json(['error' => 'application_mismatch'], 403);
        }
        $request->validate(['since' => ['sometimes', 'nullable', 'string', 'max:64']]);

        // the facts of the indicators this screen SHOWS (granted, minus those the operator hid — LC-2/LC-3 layout)
        $keys = LiveCockpitDeviceApplication::metricKeys($device->capabilities ?? []);
        $granted = array_flip(\App\Modules\Platform\LiveCockpit\LiveCockpitDisplayLayout::displayed($device, $keys));
        $celebrated = array_flip(LiveCockpitDeviceApplication::celebratedTypes($device->capabilities ?? []));
        $page = $feed->read($request->query('since'), function (PlatformLiveEvent $e) use ($granted, $celebrated) {
            if ($e->priority === 'celebration' && isset($celebrated[$e->type])) {
                return true; // its own capability (owner / ChatGPT) : independent from the indicators shown
            }
            foreach ($e->metric_keys ?? [] as $key) {
                if (isset($granted[$key])) {
                    return true;
                }
            }

            return false;
        }, fn (PlatformLiveEvent $e) => CockpitCelebrationDetails::for($e, $device->capabilities ?? []));

        // the server's clock : a screen measures the age of a fact with it, never with its own (a TV's clock drifts)
        return response()->json($page + CockpitTransport::describe() + ['channel' => 'private-device.'.$device->public_id, 'server_time' => now()->format('Y-m-d\TH:i:s.vP')]);
    }
}
