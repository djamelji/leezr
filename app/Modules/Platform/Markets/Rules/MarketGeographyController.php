<?php

namespace App\Modules\Platform\Markets\Rules;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** C1 (ADR-907, D52 / D53) — admitted zones and subdivisions of a Market (see MarketGeographyService). */
class MarketGeographyController
{
    public function __construct(private readonly MarketGeographyService $geo) {}

    public function show(string $marketKey): JsonResponse
    {
        return response()->json($this->geo->show($marketKey));
    }

    public function zones(Request $request, string $marketKey): JsonResponse
    {
        $zones = $request->validate(['admitted_timezones' => 'present|array', 'admitted_timezones.*' => 'string|timezone:all'])['admitted_timezones'];

        return response()->json($this->geo->setZones($marketKey, $zones));
    }

    public function storeSubdivision(Request $request, string $marketKey): JsonResponse
    {
        return response()->json($this->geo->create($marketKey, $this->validated($request, true)));
    }

    public function updateSubdivision(Request $request, string $marketKey, string $subKey): JsonResponse
    {
        return response()->json($this->geo->update($marketKey, $subKey, $this->validated($request, false)));
    }

    public function destroySubdivision(string $marketKey, string $subKey): JsonResponse
    {
        return response()->json($this->geo->delete($marketKey, $subKey));
    }

    private function validated(Request $request, bool $creating): array
    {
        $data = $request->validate(array_filter([
            'key' => $creating ? 'required|string|max:40|regex:/^[a-z0-9][a-z0-9_-]*$/' : null,
            'name' => 'required|string|max:120',
            'timezone' => 'nullable|string|timezone:all',
            'sort_order' => 'nullable|integer|min:0|max:9999',
        ]));

        return array_filter($data, fn ($v) => $v !== null) + ['timezone' => $data['timezone'] ?? null];
    }
}
