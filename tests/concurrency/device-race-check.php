<?php

// ADR-967.2 — final state of a race, from the database only. Echoes one line : the facts the shell script asserts on.
require __DIR__.'/device-race-app.php';

use App\Core\Devices\Models\{Device, DeviceToken};

$s = json_decode(getenv('RACE_SETUP'), true);
$devices = isset($s['device']) ? Device::whereKey($s['device'])->get()
    : Device::where('responsible_user_id', $s['operator'])->get();
$live = DeviceToken::whereIn('device_id', $devices->pluck('id'))->where('type', 'refresh')->whereNull('revoked_at')->whereNull('used_at');
$coverage = app(\App\Core\Devices\DeviceCoverage::class);
echo json_encode([
    'devices' => $devices->count(),
    'status' => $devices->pluck('status')->implode(','),
    'live_refresh' => $live->count(),
    'live_families' => $live->distinct('family_id')->count('family_id'),
    'closed_left' => DeviceToken::whereIn('device_id', $devices->pluck('id'))->where('family_id', 'like', 'OLDrace%')->count(),
    'open_sessions' => \App\Core\Devices\Models\DeviceSession::whereIn('device_id', $devices->pluck('id'))->whereNull('ended_at')->count(),
    'offline_alerts' => \App\Core\Security\SecurityAlert::where('alert_type', 'device.offline')->where('evidence', 'like', '%'.($devices->first()->public_id ?? '-').'%')->count(),
    'mass_open' => \App\Core\Security\SecurityAlert::where('alert_type', 'device.offline_mass')->where('status', 'open')->count(),
    'usable_but_uncovered' => $devices->filter(fn ($d) => $d->isUsable() && ! $coverage->deviceStillValid($d))->count(),
]);
