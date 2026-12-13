<?php

namespace App\Modules\Platform\LiveCockpit\Http;

use App\Modules\Platform\LiveCockpit\Live\CockpitLiveDispatch;
use App\Modules\Platform\LiveCockpit\Live\CockpitTransport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * LC-2 (ADR-967.10) — subscription authorisation of the Live Cockpit private channels (Pusher protocol, Reverb).
 * Distinct from the Company `/broadcasting/auth` (Sanctum `web` guard), which is not touched.
 *
 *  - device   : POST /api/device/broadcasting/auth  (device.auth) — ONLY `private-device.{its own public id}` ;
 *  - operator : POST /api/platform/broadcasting/auth (platform guard + view_live_cockpit) — ONLY
 *               `private-platform.cockpit.p.{permission}` for a permission the operator holds NOW.
 * The channel only carries signals (no value) : a subscription that outlives a withdrawal learns that « something
 * changed », and the API it then calls refuses. Anything else : 403, no detail.
 */
final class CockpitBroadcastAuthController
{
    public function device(Request $request): JsonResponse
    {
        [$socket, $channel] = $this->input($request);
        $device = $request->attributes->get('device');

        return $channel === 'private-'.CockpitLiveDispatch::DEVICE_CHANNEL.$device->public_id
            ? $this->sign($socket, $channel)
            : response()->json(['error' => 'forbidden'], 403);
    }

    public function platform(Request $request): JsonResponse
    {
        [$socket, $channel] = $this->input($request);
        $prefix = 'private-'.CockpitLiveDispatch::PLATFORM_CHANNEL;
        $permission = str_starts_with($channel, $prefix) ? substr($channel, strlen($prefix)) : '';

        return ($permission !== '' && preg_match('/^[a-z0-9_.]{1,60}$/', $permission) && $request->user('platform')->hasPermission($permission))
            ? $this->sign($socket, $channel)
            : response()->json(['error' => 'forbidden'], 403);
    }

    /** @return array{0: string, 1: string} */
    private function input(Request $request): array
    {
        abort_unless(CockpitTransport::realtimeEnabled(), 404);
        $data = $request->validate([
            'socket_id' => ['required', 'string', 'regex:/^\d{1,20}\.\d{1,20}$/'],
            'channel_name' => ['required', 'string', 'max:120'],
        ]);

        return [$data['socket_id'], $data['channel_name']];
    }

    private function sign(string $socket, string $channel): JsonResponse
    {
        $key = (string) config('broadcasting.connections.reverb.key');
        $signature = hash_hmac('sha256', $socket.':'.$channel, (string) config('broadcasting.connections.reverb.secret'));

        return response()->json(['auth' => $key.':'.$signature])->header('Cache-Control', 'no-store');
    }
}
