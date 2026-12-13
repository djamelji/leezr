<?php

namespace App\Modules\Platform\LiveCockpit\Http;

use App\Core\Devices\Models\Device;
use App\Modules\Platform\LiveCockpit\LiveCockpitDisplayLayout;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * LC-2/LC-3 — PUT /api/platform/devices/{publicId}/display : order and hide the indicators a screen was GRANTED.
 * manage_devices + authenticated session + CSRF (Sanctum) ; audited ; no second factor (nothing is extended — see
 * LiveCockpitDisplayLayout). A key outside the grant is refused.
 */
final class CockpitDeviceLayoutController
{
    public function __invoke(Request $request, string $publicId, LiveCockpitDisplayLayout $layout): JsonResponse
    {
        $request->validate(['order' => ['present', 'array', 'max:100'], 'order.*' => ['string', 'max:80'],
            'hidden' => ['present', 'array', 'max:100'], 'hidden.*' => ['string', 'max:80']]);
        $device = Device::query()->where('public_id', $publicId)->firstOrFail();
        try {
            $layout->change($request->user('platform'), $device, (array) $request->input('order', []), (array) $request->input('hidden', []));
        } catch (\DomainException $e) {
            return response()->json(['error' => 'refused', 'message' => $e->getMessage()], 422);
        }

        return response()->json(['display' => LiveCockpitDisplayLayout::of($device), 'config_version' => (int) $device->config_version]);
    }
}
