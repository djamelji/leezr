<?php

namespace App\Modules\Platform\Devices\Http;

use App\Core\Devices\DeviceConfiguration;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * ADR-967.11 (Mission 2, DM-4) — GET /api/device/config : the effective configuration of the calling device.
 *
 * Reached only through device.auth : the token, the device status and the responsible operator's coverage of every
 * capability were checked on THIS request. Only then is If-None-Match compared — a 304 never vouches for rights that
 * were not re-checked. The ETag also moves when the capabilities or the status change. no-store : the device keeps
 * its configuration in memory only, and sends the validator itself.
 */
final class DeviceConfigController
{
    public function __invoke(Request $request, DeviceConfiguration $configuration): JsonResponse|Response
    {
        $device = $request->attributes->get('device');
        $effective = $configuration->effective($device);
        $etag = $configuration->etag($device, $effective);
        $headers = ['ETag' => $etag, 'Cache-Control' => 'no-store', 'Pragma' => 'no-cache'];

        $candidates = array_map('trim', explode(',', (string) $request->header('If-None-Match', '')));
        if (in_array($etag, $candidates, true)) {
            return response('', 304, $headers);
        }

        return response()->json([
            'application' => $device->application_key,
            'config_version' => (int) $device->config_version,
            'config' => (object) $effective,
        ], 200, $headers);
    }
}
