<?php

namespace App\Modules\Platform\LiveCockpit\Http;

use App\Core\Devices\DeviceConfiguration;
use App\Core\Devices\DeviceStatus;
use App\Core\Devices\Models\Device;
use App\Modules\Platform\LiveCockpit\LiveCockpitDeviceApplication;
use App\Modules\Platform\LiveCockpit\Profiles\CockpitDisplaySettings;
use App\Modules\Platform\LiveCockpit\Profiles\CockpitNativeProfiles;
use App\Modules\Platform\LiveCockpit\Profiles\CockpitProfile;
use App\Modules\Platform\LiveCockpit\Profiles\CockpitProfiles;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * ADR-967.12 (Mission 2, LC-4) — Platform › Live Cockpit › Profils d'affichage, and the presentation of one screen.
 * Read : view_devices | manage_devices ; write : manage_devices. No second factor : presentation extends nothing.
 */
final class CockpitProfilesController
{
    public function __construct(private readonly CockpitProfiles $profiles, private readonly CockpitNativeProfiles $natives) {}

    public function index(): JsonResponse
    {
        $this->natives->ensure(); // Leezr's ready-made profiles are always there (Mission 2, owner)
        $order = array_flip(CockpitNativeProfiles::keys());
        $profiles = CockpitProfile::query()->orderBy('name')->withCount(['devices' => fn ($q) => $q->where('status', '!=', DeviceStatus::REVOKED)])->get()
            ->sortBy(fn (CockpitProfile $p) => $p->native_key !== null ? sprintf('0%02d', $order[$p->native_key] ?? 99) : '1'.$p->name)->values();

        return response()->json(['profiles' => $profiles->map(fn (CockpitProfile $p) => $this->presentWithRecommendation($p))->all(), 'defaults' => CockpitDisplaySettings::defaults(),
            'views' => CockpitDisplaySettings::VIEWS]);
    }

    public function show(string $publicId): JsonResponse
    {
        $p = CockpitProfile::query()->where('public_id', $publicId)->firstOrFail();
        $devices = Device::query()->where('profile_id', $p->id)->where('status', '!=', DeviceStatus::REVOKED)->orderBy('name')->get(['public_id', 'name', 'status', 'config_overrides']);

        return response()->json(['profile' => $this->presentWithRecommendation($p), 'devices' => $devices->map(fn ($d) => [
            'id' => $d->public_id, 'name' => $d->name, 'status' => $d->status,
            'overrides' => array_values(array_intersect(CockpitDisplaySettings::GROUPS, array_keys((array) ($d->config_overrides ?? [])))),
        ])->all(), 'defaults' => CockpitDisplaySettings::defaults(), 'views' => CockpitDisplaySettings::VIEWS]);
    }

    public function store(Request $request): JsonResponse
    {
        $input = $request->validate(['name' => ['required', 'string', 'max:80', Rule::unique('platform_cockpit_profiles', 'name')], ...CockpitDisplaySettings::rules('settings')]);

        return response()->json(['profile' => self::present($this->profiles->create($request->user('platform'), trim($input['name']), (array) $input['settings']))], 201);
    }

    public function update(Request $request, string $publicId): JsonResponse
    {
        $p = CockpitProfile::query()->where('public_id', $publicId)->firstOrFail();
        $input = $request->validate(['name' => ['required', 'string', 'max:80', Rule::unique('platform_cockpit_profiles', 'name')->ignore($p->id)], ...CockpitDisplaySettings::rules('settings')]);
        if ($p->native_key !== null && trim($input['name']) !== $p->name) {
            return response()->json(['error' => 'refused', 'message' => 'A Leezr profile keeps its name.'], 422);
        }

        return response()->json(['profile' => self::present($this->profiles->update($request->user('platform'), $p, trim($input['name']), (array) $input['settings']))]);
    }

    /**
     * Mission 2 : a Leezr profile back to its presentation of origin (its screens apply it by themselves). Presentation
     * only — it never extends what a screen may show (the indicators stay those granted to each screen).
     */
    public function restore(Request $request, string $publicId): JsonResponse
    {
        $p = CockpitProfile::query()->where('public_id', $publicId)->firstOrFail();
        $origin = $this->natives->originSettings($p->native_key);
        if ($origin === null) {
            return response()->json(['error' => 'refused', 'message' => 'Only a Leezr profile has settings of origin.'], 422);
        }

        return response()->json(['profile' => $this->presentWithRecommendation($this->profiles->update($request->user('platform'), $p, $p->name, $origin))]);
    }

    public function destroy(Request $request, string $publicId): JsonResponse
    {
        $p = CockpitProfile::query()->where('public_id', $publicId)->firstOrFail();
        if ($p->native_key !== null) {
            return response()->json(['error' => 'refused', 'message' => 'A Leezr profile can not be deleted.'], 422);
        }
        $this->profiles->delete($request->user('platform'), $p);

        return response()->json(['deleted' => true]);
    }

    /** PUT /devices/{id}/presentation : { profile: public_id|null (optional), overrides: { group: values|null } } */
    public function presentation(Request $request, string $publicId, DeviceConfiguration $configuration): JsonResponse
    {
        $input = $request->validate(['profile' => ['sometimes', 'nullable', 'string', 'max:40'], ...CockpitDisplaySettings::rules('overrides', true)]);
        $device = Device::query()->where('public_id', $publicId)->firstOrFail();
        $profileId = null;
        if (! empty($input['profile'])) {
            $profileId = CockpitProfile::query()->where('public_id', $input['profile'])->value('id');
            if ($profileId === null) {
                return response()->json(['error' => 'refused', 'message' => 'Unknown display profile.'], 422);
            }
        }
        try {
            $this->profiles->present($request->user('platform'), $device, $request->has('profile'), $profileId, (array) ($input['overrides'] ?? []));
        } catch (\DomainException $e) {
            return response()->json(['error' => 'refused', 'message' => $e->getMessage()], 422);
        }

        return response()->json(self::presentationOf($device->fresh(), $configuration));
    }

    public function showPresentation(string $publicId, DeviceConfiguration $configuration): JsonResponse
    {
        $device = Device::query()->where('public_id', $publicId)->firstOrFail();
        if ($device->application_key !== LiveCockpitDeviceApplication::KEY) {
            return response()->json(['error' => 'application_mismatch'], 422);
        }

        return response()->json(self::presentationOf($device, $configuration));
    }

    private static function presentationOf(Device $device, DeviceConfiguration $configuration): array
    {
        $profile = $device->profile_id ? CockpitProfile::query()->find($device->profile_id) : null;

        return [...$configuration->describe($device), 'profile' => $profile ? ['id' => $profile->public_id, 'name' => $profile->name] : null,
            'own' => array_intersect_key((array) ($device->config_overrides ?? []), array_flip(CockpitDisplaySettings::GROUPS)),
            'granted' => LiveCockpitDeviceApplication::metricKeys($device->capabilities ?? []), 'views' => CockpitDisplaySettings::VIEWS,
            'config_version' => (int) $device->config_version];
    }

    private static function present(CockpitProfile $p): array
    {
        return ['id' => $p->public_id, 'name' => $p->name, 'native' => $p->native_key, 'settings' => $p->settings, 'screens' => $p->devices_count ?? null,
            'updated_at' => $p->updated_at?->toIso8601String()];
    }

    /** With the capabilities a native profile RECOMMENDS (shown to the operator, ticked only by them — never a grant). */
    private function presentWithRecommendation(CockpitProfile $p): array
    {
        $origin = $this->natives->originSettings($p->native_key);

        return [...self::present($p), 'recommended' => [...array_map(fn ($k) => LiveCockpitDeviceApplication::PREFIX.$k, $this->natives->recommended($p->native_key)),
            ...$this->natives->recommendedCelebrations($p->native_key)],
            'modified' => $origin !== null && $origin != $p->settings];
    }
}
