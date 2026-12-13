<?php

use App\Modules\Platform\Devices\Http\DeviceAuthController;
use Illuminate\Support\Facades\Route;

/*
 * ADR-967.1 — routes called by paired DEVICES (prefix api/device). Own stack, like api/v1 (ADR-871) : no session, no
 * Sanctum, no CSRF middleware, no cookie encryption. Authentication = device bearer access token (device.auth:{capability}) ;
 * browser cookie protections : DeviceClientMode. Named throttles (ADR-809.1 / 830).
 */
Route::middleware(['module.active:platform.devices'])->group(function () {
    Route::post('/pair/start', [DeviceAuthController::class, 'start'])->middleware('throttle:10,1,devices-pair-start');
    Route::post('/pair/token', [DeviceAuthController::class, 'token'])->middleware('throttle:60,1,devices-pair-token');
    Route::post('/token/refresh', [DeviceAuthController::class, 'refresh'])->middleware('throttle:30,1,devices-token-refresh');
    Route::post('/token/forget', [DeviceAuthController::class, 'forget'])->middleware('throttle:30,1,devices-token-forget');

    Route::get('/me', [DeviceAuthController::class, 'me'])->middleware('device.auth:device.config.read');
    Route::get('/config', \App\Modules\Platform\Devices\Http\DeviceConfigController::class)->middleware('device.auth:device.config.read'); // ADR-967.11 (DM-4)
    Route::post('/heartbeat', [DeviceAuthController::class, 'heartbeat'])->middleware('device.auth:device.heartbeat');   // ADR-967.3
    // ADR-967.8 (LC-1.2) — the metrics granted to a Live Cockpit screen (aggregates only, same registry and cache as Platform)
    Route::get('/cockpit/metrics', \App\Modules\Platform\LiveCockpit\Http\DeviceCockpitController::class)
        ->middleware('device.auth:device.config.read'); // per-device limit in device.auth (an office NAT must not share an IP quota)
    // ADR-967.10 (LC-2) — the facts of the granted metrics (opaque cursor) and the authorisation of the device's OWN channel
    Route::get('/cockpit/events', \App\Modules\Platform\LiveCockpit\Http\DeviceCockpitEventsController::class)
        ->middleware('device.auth:device.config.read');
    Route::post('/broadcasting/auth', [\App\Modules\Platform\LiveCockpit\Http\CockpitBroadcastAuthController::class, 'device'])
        ->middleware('device.auth:device.config.read');
});
