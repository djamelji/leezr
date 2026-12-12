<?php

// ADR-967.2 — creates an operator, a pairing (approved) and, for MODE != exchange, the paired device. Echoes JSON.
require __DIR__.'/device-race-app.php';

use App\Core\Devices\DeviceActor;
use App\Core\Devices\DevicePairingFlow;
use App\Platform\Models\{PlatformPermission, PlatformRole, PlatformUser};

$tag = 'race'.bin2hex(random_bytes(4));
$op = PlatformUser::create(['first_name' => 'Race', 'last_name' => $tag, 'email' => "$tag@race.invalid", 'password' => 'Race!'.bin2hex(random_bytes(8))]);
$role = PlatformRole::create(['key' => $tag, 'name' => $tag]);
$role->permissions()->sync(PlatformPermission::whereIn('key', ['manage_devices', 'view_billing'])->pluck('id')->all());
$op->roles()->attach($role);
$flow = app(DevicePairingFlow::class);
$holds = fn (string $p) => $op->hasPermission($p);

$approve = function (?\App\Core\Devices\Models\Device $repair = null) use ($flow, $op, $holds) {
    $started = $flow->start(['kind' => 'web'], '127.0.0.1');
    $pairing = $flow->pendingForUserCode($started['user_code']);
    $flow->approve($pairing, DeviceActor::operator($op->id), 'race', 'Race screen', ['race.finance'], $holds, $repair, 'native_bearer');

    return $started['device_code'];
};

// supervision races start from a clean fleet : earlier race devices are retired (this database is the isolated one)
if (in_array(getenv('RACE_MODE'), ['silent', 'mass'], true)) {
    \App\Core\Devices\Models\Device::where('name', 'Race screen')->where('status', 'active')->update(['status' => 'revoked', 'revoked_at' => now()]);
    \App\Core\Security\SecurityAlert::where('alert_type', 'like', 'device.offline%')->where('status', 'open')->update(['status' => 'resolved', 'resolved_at' => now()]);
    \Illuminate\Support\Facades\Cache::forget('devices:availability:mass_alert');
}
$out = ['operator' => $op->id, 'role' => $role->id];
$mode = getenv('RACE_MODE');
if (in_array($mode, ['exchange', 'rbac'], true)) {
    $out['device_code'] = $approve();
} else {
    $codeA = $approve();
    $ex = $flow->exchange($codeA, '127.0.0.1');
    $out['device'] = $ex['device']->id;
    $out['refresh'] = $ex['tokens']['refresh_token'];
    if ($mode === 'mass') {
        for ($i = 0; $i < 5; $i++) {                       // 6 silent devices in all : a collective episode
            $more = $flow->exchange($approve(), '127.0.0.1');
            \App\Core\Devices\Models\Device::whereKey($more['device']->id)->update(['last_seen_at' => now()->subMinutes(11)]);
        }
        $mode = 'silent';
    }
    if ($mode === 'silent') {
        // silent for 11 min, sweep history fresh (no supervision-gap grace) : two sweeps race to alert the episode
        \App\Core\Devices\Models\Device::whereKey($ex['device']->id)->update(['last_seen_at' => now()->subMinutes(11)]);
        \Illuminate\Support\Facades\Cache::put('devices:availability:last_run', now()->getTimestamp(), 3600);
        \Illuminate\Support\Facades\Cache::forget('devices:availability:grace_until');
    }
    if ($mode === 'prune') {
        // an aged closed family on the same device : the purge must delete it while the live family rotates untouched
        \App\Core\Devices\Models\DeviceToken::create(['device_id' => $ex['device']->id, 'type' => 'refresh', 'auth_mode' => 'native_bearer',
            'token_hash' => hash('sha256', $tag.'old'), 'prefix' => 'lzd_rt_old', 'family_id' => 'OLD'.$tag, 'expires_at' => now()->subDays(60),
            'family_expires_at' => now()->addYear(), 'revoked_at' => now()->subDays(40)]);
    }
    if ($mode === 'repair') {
        app(\App\Core\Devices\DeviceLifecycle::class)->suspend($ex['device'], 'race', DeviceActor::operator($op->id));
        $out['code_a'] = $approve($ex['device']->fresh());
        $out['code_b'] = $approve($ex['device']->fresh());
    }
}
echo json_encode($out);
