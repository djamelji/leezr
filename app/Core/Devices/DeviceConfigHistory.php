<?php

namespace App\Core\Devices;

use App\Core\Audit\AuditAction;
use App\Core\Audit\AuditLogger;
use App\Core\Devices\Models\Device;
use App\Core\Devices\Models\DeviceConfigRevision;
use Illuminate\Support\Facades\DB;

/**
 * ADR-967.11 (Mission 2, DM-4) — the history of a device's configuration, and its safe restoration.
 *
 * - record() is called INSIDE the transaction that moved config_version (same lock), with the explicit actor
 *   (DeviceActor : never inferred from a request). Append-only ; the last KEEP rows per device are kept.
 * - restore() re-applies the PRESENTATION of a revision (profile + overrides) as a NEW version. It never re-grants a
 *   capability nor switches the application : those extend access and go through their own, second-factor guarded,
 *   change. A revision of another application is refused. What is restored is normalised at read time against TODAY's
 *   capabilities : a withdrawn indicator stays withdrawn.
 */
final class DeviceConfigHistory
{
    public const KEEP = 50;

    public function __construct(private readonly AuditLogger $audit) {}

    public static function record(Device $locked, DeviceActor $actor, string $change, ?int $restoredFrom = null): DeviceConfigRevision
    {
        $rev = DeviceConfigRevision::create([
            'device_id' => $locked->id, 'config_version' => (int) $locked->config_version, 'change' => $change,
            'application_key' => $locked->application_key, 'capabilities' => array_values($locked->capabilities ?? []),
            'profile_id' => $locked->profile_id, 'config_overrides' => $locked->config_overrides ?: null,
            'actor_type' => $actor->type, 'actor_id' => $actor->id, 'restored_from' => $restoredFrom,
        ]);
        $stale = DeviceConfigRevision::query()->where('device_id', $locked->id)->orderByDesc('id')->skip(self::KEEP)->take(1000)->pluck('id');
        if ($stale->isNotEmpty()) {
            DeviceConfigRevision::query()->whereIn('id', $stale)->delete();
        }

        return $rev;
    }

    /** @return list<array<string, mixed>> newest first — never a token, never a secret */
    public static function of(Device $device, int $limit = self::KEEP): array
    {
        return DeviceConfigRevision::query()->where('device_id', $device->id)->orderByDesc('id')->limit($limit)->get()
            ->map(fn (DeviceConfigRevision $r) => [
                'id' => $r->id, 'config_version' => $r->config_version, 'change' => $r->change, 'application' => $r->application_key,
                'capabilities' => $r->capabilities ?? [], 'profile_id' => $r->profile_id, 'overrides' => array_keys((array) ($r->config_overrides ?? [])),
                'actor_type' => $r->actor_type, 'actor_id' => $r->actor_id, 'restored_from' => $r->restored_from,
                'created_at' => $r->created_at?->toIso8601String(),
                'restorable' => $r->application_key === $device->application_key,
            ])->all();
    }

    /** @param  callable(?int): bool  $profileUsable  whether a profile id still exists for this application */
    public function restore(Device $device, int $revisionId, DeviceActor $actor, callable $profileUsable): Device
    {
        $restored = DB::transaction(function () use ($device, $revisionId, $actor, $profileUsable) {
            $locked = Device::query()->whereKey($device->getKey())->lockForUpdate()->firstOrFail();
            if ($locked->status === DeviceStatus::REVOKED) {
                throw new \DomainException('A revoked device has no configuration to restore.');
            }
            $rev = DeviceConfigRevision::query()->whereKey($revisionId)->where('device_id', $locked->id)->first()
                ?? throw new \DomainException('Unknown revision for this device.');
            if ($rev->application_key !== $locked->application_key) {
                throw new \DomainException('This revision belongs to another application : change the application first.');
            }
            $profile = $rev->profile_id !== null && $profileUsable($rev->profile_id) ? $rev->profile_id : null;
            $overrides = $rev->config_overrides ?: null;
            if ($locked->profile_id === $profile && ($locked->config_overrides ?: null) == $overrides) {
                return null; // already what it shows
            }
            $locked->forceFill(['profile_id' => $profile, 'config_overrides' => $overrides, 'config_version' => (int) $locked->config_version + 1])->save();
            self::record($locked, $actor, 'restore', $rev->id);
            $device->setRawAttributes($locked->getAttributes(), true);

            return $rev;
        });
        if ($restored !== null) {
            $this->audit->logPlatform(AuditAction::DEVICE_CONFIG_RESTORED, 'device', $device->public_id, [
                ...$actor->auditOptions(), 'severity' => 'info',
                'metadata' => ['revision' => $restored->id, 'revision_version' => $restored->config_version, 'config_version' => (int) $device->config_version],
            ]);
        }

        return $device;
    }
}
