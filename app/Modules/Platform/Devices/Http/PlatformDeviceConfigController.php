<?php

namespace App\Modules\Platform\Devices\Http;

use App\Core\Devices\DeviceActor;
use App\Core\Devices\DeviceConfigHistory;
use App\Core\Devices\DeviceConfiguration;
use App\Core\Devices\Models\Device;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * ADR-967.11 (Mission 2, DM-4) — the configuration of a device seen from Platform : effective values, inherited values,
 * the groups the device overrides, desired vs applied version, and the history. Restoring re-applies a previous
 * PRESENTATION as a new version, without a second factor (it extends nothing) : capabilities and application are never
 * restored, and today's grant still filters what is shown.
 */
final class PlatformDeviceConfigController
{
    public function show(string $publicId, DeviceConfiguration $configuration): JsonResponse
    {
        $device = Device::query()->where('public_id', $publicId)->firstOrFail();

        return response()->json([
            ...$configuration->describe($device),
            'application' => $device->application_key,
            'profile_id' => $device->profile_id,
            'config_version' => (int) $device->config_version,
            'applied_config_version' => $device->applied_config_version !== null ? (int) $device->applied_config_version : null,
            'history' => DeviceConfigHistory::of($device),
        ]);
    }

    public function restore(Request $request, string $publicId, int $revision, DeviceConfigHistory $history, DeviceConfiguration $configuration): JsonResponse
    {
        $device = Device::query()->where('public_id', $publicId)->firstOrFail();
        $app = $configuration->application($device);
        try {
            $history->restore($device, $revision, DeviceActor::operator($request->user('platform')->id), fn (int $id) => $app?->acceptsProfile($id) ?? false);
        } catch (\DomainException $e) {
            return response()->json(['error' => 'refused', 'message' => $e->getMessage()], 422);
        }

        return $this->show($publicId, $configuration);
    }
}
