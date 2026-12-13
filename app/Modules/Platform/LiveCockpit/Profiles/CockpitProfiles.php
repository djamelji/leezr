<?php

namespace App\Modules\Platform\LiveCockpit\Profiles;

use App\Core\Audit\AuditAction;
use App\Core\Audit\AuditLogger;
use App\Core\Devices\DeviceActor;
use App\Core\Devices\DeviceConfigHistory;
use App\Core\Devices\DeviceStatus;
use App\Core\Devices\Models\Device;
use App\Modules\Platform\LiveCockpit\LiveCockpitDeviceApplication;
use App\Modules\Platform\LiveCockpit\Metrics\CockpitMetricRegistry;
use App\Platform\Models\PlatformUser;
use Illuminate\Support\Facades\DB;

/**
 * ADR-967.12 (Mission 2, LC-4) — shared display profiles and per-screen presentation.
 *
 * - A profile is presentation : saved normalised against the whole metric REGISTRY ; each screen then keeps only what
 *   it is granted (DM-4 normalisation). Changing, assigning or overriding never needs a second factor.
 * - Propagation : saving or deleting a profile moves the configuration version of EVERY screen using it (row lock,
 *   revision « profile », config.changed signal) — each applies it by itself, keeping its own overrides.
 * - Per-screen overrides : a group present = « custom for this screen » ; null = back to the inherited value.
 * Every change is audited with its operator.
 */
final class CockpitProfiles
{
    public function __construct(private readonly AuditLogger $audit, private readonly CockpitMetricRegistry $registry) {}

    public function settings(array $input): array
    {
        return CockpitDisplaySettings::normalize($input, array_keys($this->registry->all()));
    }

    public function create(PlatformUser $operator, string $name, array $settings): CockpitProfile
    {
        $profile = CockpitProfile::create(['name' => $name, 'settings' => $this->settings($settings), 'created_by' => $operator->id, 'updated_by' => $operator->id]);
        $this->audit->logPlatform(AuditAction::COCKPIT_PROFILE_CREATED, 'cockpit_profile', $profile->public_id, [
            ...DeviceActor::operator($operator->id)->auditOptions(), 'severity' => 'info', 'metadata' => ['name' => $name],
        ]);

        return $profile;
    }

    public function update(PlatformUser $operator, CockpitProfile $profile, string $name, array $settings): CockpitProfile
    {
        $before = ['name' => $profile->name, 'settings' => $profile->settings];
        $after = ['name' => $name, 'settings' => $this->settings($settings)];
        if ($before === $after) {
            return $profile;
        }
        $profile->forceFill([...$after, 'updated_by' => $operator->id])->save();
        $touched = $before['settings'] !== $after['settings'] ? $this->propagate($profile->id, $profile->id, DeviceActor::operator($operator->id)) : 0;
        $this->audit->logPlatform(AuditAction::COCKPIT_PROFILE_UPDATED, 'cockpit_profile', $profile->public_id, [
            ...DeviceActor::operator($operator->id)->auditOptions(), 'severity' => 'info', 'diffBefore' => $before, 'diffAfter' => $after,
            'metadata' => ['screens' => $touched],
        ]);

        return $profile;
    }

    /** The screens using it fall back to their own configuration (defaults ← their overrides), each applied by itself. */
    public function delete(PlatformUser $operator, CockpitProfile $profile): void
    {
        $touched = DB::transaction(function () use ($operator, $profile) {
            $n = $this->propagate($profile->id, null, DeviceActor::operator($operator->id));
            $profile->delete();

            return $n;
        });
        $this->audit->logPlatform(AuditAction::COCKPIT_PROFILE_DELETED, 'cockpit_profile', $profile->public_id, [
            ...DeviceActor::operator($operator->id)->auditOptions(), 'severity' => 'warning', 'metadata' => ['name' => $profile->name, 'screens' => $touched],
        ]);
    }

    /**
     * A screen's presentation : its profile (null = its own configuration) and its overrides, group by group
     * (array = custom, null = inherited). Groups not given are left as they are.
     */
    public function present(PlatformUser $operator, Device $device, bool $setProfile, ?int $profileId, array $overrides): Device
    {
        [$before, $after] = DB::transaction(function () use ($operator, $device, $setProfile, $profileId, $overrides) {
            $locked = Device::query()->whereKey($device->getKey())->lockForUpdate()->firstOrFail();
            if ($locked->status === DeviceStatus::REVOKED) {
                throw new \DomainException('A revoked device has no presentation.');
            }
            if ($locked->application_key !== LiveCockpitDeviceApplication::KEY) {
                throw new \DomainException('Only a Live Cockpit screen has a display profile.');
            }
            if ($setProfile && $profileId !== null && ! CockpitProfile::query()->whereKey($profileId)->exists()) {
                throw new \DomainException('Unknown display profile.');
            }
            $own = array_intersect_key((array) ($locked->config_overrides ?? []), array_flip(CockpitDisplaySettings::GROUPS));
            $granted = LiveCockpitDeviceApplication::metricKeys($locked->capabilities ?? []);
            foreach ($overrides as $group => $values) {
                if (! in_array($group, CockpitDisplaySettings::GROUPS, true)) {
                    continue;
                }
                if ($values === null) {
                    unset($own[$group]);
                } else {
                    // stored bounded ; display keys outside the grant are refused, never stored (DM-4 : no grant by configuration)
                    if ($group === 'display' && ($outside = array_values(array_diff([...(array) ($values['order'] ?? []), ...(array) ($values['hidden'] ?? [])], $granted))) !== []) {
                        throw new \DomainException('Not granted to this device : '.implode(', ', $outside));
                    }
                    $own[$group] = CockpitDisplaySettings::normalize([$group => $values], $granted)[$group];
                }
            }
            $before = ['profile_id' => $locked->profile_id, 'overrides' => (array) ($locked->config_overrides ?? [])];
            $after = ['profile_id' => $setProfile ? $profileId : $locked->profile_id, 'overrides' => $own];
            if ($before == $after) {
                return [$before, $after];
            }
            $locked->forceFill(['profile_id' => $after['profile_id'], 'config_overrides' => $own ?: null, 'config_version' => (int) $locked->config_version + 1])->save();
            DeviceConfigHistory::record($locked, DeviceActor::operator($operator->id), $before['profile_id'] !== $after['profile_id'] ? 'profile' : 'presentation');
            $device->setRawAttributes($locked->getAttributes(), true);

            return [$before, $after];
        });
        if ($before != $after) {
            $this->audit->logPlatform(AuditAction::DEVICE_PRESENTATION_CHANGED, 'device', $device->public_id, [
                ...DeviceActor::operator($operator->id)->auditOptions(), 'severity' => 'info',
                'diffBefore' => ['profile_id' => $before['profile_id'], 'overrides' => array_keys($before['overrides'])],
                'diffAfter' => ['profile_id' => $after['profile_id'], 'overrides' => array_keys($after['overrides'])],
            ]);
        }

        return $device;
    }

    /** Moves the version of every non-revoked screen on profile $from (to profile $to) ; one row lock at a time. */
    private function propagate(int $from, ?int $to, DeviceActor $actor): int
    {
        $n = 0;
        foreach (Device::query()->where('profile_id', $from)->where('status', '!=', DeviceStatus::REVOKED)->pluck('id') as $id) {
            DB::transaction(function () use ($id, $from, $to, $actor, &$n) {
                $locked = Device::query()->whereKey($id)->lockForUpdate()->first();
                if ($locked === null || (int) $locked->profile_id !== $from) {
                    return;
                }
                $locked->forceFill(['profile_id' => $to, 'config_version' => (int) $locked->config_version + 1])->save();
                DeviceConfigHistory::record($locked, $actor, 'profile');
                $n++;
            });
        }
        if ($to === null) { // revoked screens keep no dangling profile either
            Device::query()->where('profile_id', $from)->update(['profile_id' => null]);
        }

        return $n;
    }
}
