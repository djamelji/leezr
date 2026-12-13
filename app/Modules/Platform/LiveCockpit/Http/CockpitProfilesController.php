<?php

namespace App\Modules\Platform\LiveCockpit\Http;

use App\Core\Devices\DeviceConfiguration;
use App\Core\Devices\DeviceStatus;
use App\Core\Devices\Models\Device;
use App\Modules\Platform\LiveCockpit\LiveCockpitDeviceApplication;
use App\Modules\Platform\LiveCockpit\Profiles\CockpitDisplaySettings;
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
    public function __construct(private readonly CockpitProfiles $profiles) {}

    public function index(): JsonResponse
    {
        $profiles = CockpitProfile::query()->orderBy('name')->withCount(['devices' => fn ($q) => $q->where('status', '!=', DeviceStatus::REVOKED)])->get();

        return response()->json(['profiles' => $profiles->map(fn (CockpitProfile $p) => self::present($p))->all(), 'defaults' => CockpitDisplaySettings::defaults(),
            'views' => CockpitDisplaySettings::VIEWS]);
    }

    public function show(string $publicId): JsonResponse
    {
        $p = CockpitProfile::query()->where('public_id', $publicId)->firstOrFail();
        $devices = Device::query()->where('profile_id', $p->id)->where('status', '!=', DeviceStatus::REVOKED)->orderBy('name')->get(['public_id', 'name', 'status', 'config_overrides']);

        return response()->json(['profile' => self::present($p), 'devices' => $devices->map(fn ($d) => [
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

        return response()->json(['profile' => self::present($this->profiles->update($request->user('platform'), $p, trim($input['name']), (array) $input['settings']))]);
    }

    public function destroy(Request $request, string $publicId): JsonResponse
    {
        $this->profiles->delete($request->user('platform'), CockpitProfile::query()->where('public_id', $publicId)->firstOrFail());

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
        return ['id' => $p->public_id, 'name' => $p->name, 'settings' => $p->settings, 'screens' => $p->devices_count ?? null,
            'updated_at' => $p->updated_at?->toIso8601String()];
    }
}
