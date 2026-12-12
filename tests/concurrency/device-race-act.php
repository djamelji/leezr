<?php

// ADR-967.2/967.3 — one side of a race. RACE_ACT : exchange | refresh | suspend | revoke | detach | prune. Echoes the outcome.
require __DIR__.'/device-race-app.php';

use App\Core\Devices\DeviceActor;
use App\Core\Devices\Models\Device;

$s = json_decode(getenv('RACE_SETUP'), true);
race_barrier();
try {
    $r = match (getenv('RACE_ACT')) {
        'exchange' => app(\App\Core\Devices\DevicePairingFlow::class)->exchange(getenv('RACE_CODE') ?: $s['device_code'], '127.0.0.1'),
        'refresh' => app(\App\Core\Devices\DeviceTokens::class)->refresh($s['refresh'], '127.0.0.1'),
        'suspend' => app(\App\Core\Devices\DeviceLifecycle::class)->suspend(Device::findOrFail($s['device']), 'race', DeviceActor::operator($s['operator'])),
        'revoke' => app(\App\Core\Devices\DeviceLifecycle::class)->revoke(Device::findOrFail($s['device']), 'race', DeviceActor::operator($s['operator'])),
        'beat' => app(\App\Core\Devices\DeviceHeartbeat::class)->record(Device::findOrFail($s['device']), ['battery' => 50], '127.0.0.1')['written'] ? 'written' : 'throttled',
        'sweep' => (string) app(\App\Core\Devices\DeviceAvailability::class)->evaluate()['alerts_raised'],
        'prune' => app(\App\Core\Devices\DeviceRetention::class)->purge() ? 'ok' : 'ok',
        'detach' => \App\Platform\Models\PlatformRole::findOrFail($s['role'])->permissions()->detach(\App\Platform\Models\PlatformPermission::where('key', 'view_billing')->value('id')),
    };
    echo is_array($r) ? ($r['error'] ?? 'ok') : (is_string($r) ? $r : 'ok');
} catch (\Throwable $e) {
    echo 'exception:'.class_basename($e);
}
