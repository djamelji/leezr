<?php

namespace App\Core\Devices;

use App\Core\Audit\AuditAction;
use App\Core\Audit\AuditLogger;
use App\Core\Devices\Models\Device;
use App\Core\Devices\Models\DeviceSession;
use App\Core\Devices\Models\DeviceToken;
use Illuminate\Support\Facades\DB;

/**
 * ADR-967 / 967.1 — state changes of a device after its first pairing.
 *
 * - Transitions checked against DeviceStatus::TRANSITIONS, under a row lock on the device.
 * - Lock order everywhere in the Device Manager : pairing → device → tokens (no deadlock between pairing, refresh,
 *   suspension and revocation).
 * - Suspending or revoking cuts every credential at once (tokens revoked, open sessions closed). A suspended device
 *   comes back only through a re-pairing (new credentials, same identity) — never automatically.
 * - The actor is always explicit (DeviceActor) ; audited on the Platform log (V1 devices are Platform devices).
 */
final class DeviceLifecycle
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function suspend(Device $device, string $reason, DeviceActor $actor, string $action = AuditAction::DEVICE_SUSPENDED): Device
    {
        return $this->transition($device, DeviceStatus::SUSPENDED, $action, $actor, ['suspend_reason' => mb_substr($reason, 0, 300)], 'suspended',
            ['reason' => mb_substr($reason, 0, 300)]);
    }

    /**
     * Back to active WITHOUT credentials : only the re-pairing flow calls it, inside its own transaction, right before
     * issuing new tokens. Exposed for that flow only.
     */
    public function reactivateWithinPairing(Device $lockedDevice): void
    {
        DeviceStatus::assertTransition($lockedDevice->status, DeviceStatus::ACTIVE);
        $lockedDevice->forceFill(['status' => DeviceStatus::ACTIVE, 'suspend_reason' => null])->save();
    }

    public function revoke(Device $device, string $reason, DeviceActor $actor): Device
    {
        return $this->transition($device, DeviceStatus::REVOKED, AuditAction::DEVICE_REVOKED, $actor,
            ['revoked_at' => now(), 'revoked_by' => $actor->operatorId(), 'revoke_reason' => mb_substr($reason, 0, 300)], 'revoked',
            ['reason' => mb_substr($reason, 0, 300)]);
    }

    /**
     * Hand the device over to another operator, who must cover every capability it holds ($newHolds : that operator's
     * rights today). The previous responsible operator keeps nothing on the device.
     */
    public function transferResponsibility(Device $device, int $newOperatorId, DeviceActor $actor, DeviceCapabilities $capabilities, callable $newHolds): Device
    {
        $before = DB::transaction(function () use ($device, $newOperatorId, $capabilities, $newHolds) {
            $locked = Device::query()->whereKey($device->getKey())->lockForUpdate()->firstOrFail();
            if ($locked->status === DeviceStatus::REVOKED) {
                throw new \DomainException('A revoked device has no responsible operator any more.');
            }
            if (($missing = $capabilities->uncovered($locked, $newHolds)) !== []) {
                throw new \DomainException('The new responsible operator does not cover : '.implode(', ', $missing));
            }
            $before = $locked->responsible_user_id;
            $locked->forceFill(['responsible_user_id' => $newOperatorId])->save();
            $device->setRawAttributes($locked->getAttributes(), true);

            return $before;
        });

        $this->audit->logPlatform(AuditAction::DEVICE_RESPONSIBILITY_TRANSFERRED, 'device', $device->public_id, [
            ...$actor->auditOptions(), 'diffBefore' => ['responsible_user_id' => $before], 'diffAfter' => ['responsible_user_id' => $newOperatorId],
            'severity' => 'warning',
        ]);

        return $device;
    }

    /**
     * ADR-967.8 — change what a device may do (e.g. the metrics a screen shows) WITHOUT re-pairing. The new set is validated
     * like an approval (declared by the application, every capability held by the operator now) AND must stay covered by
     * the responsible operator (else the device would be refused at its next request). Its credentials stay valid : the
     * capabilities are read from the device row on every request, never from the token, so a withdrawal applies at once.
     * The configuration version moves so the device knows its content changed.
     *
     * @param  list<string>  $requested
     */
    /**
     * ADR-967.8 / LC-1.3 — what a device shows, changed WITHOUT re-pairing : its capabilities and, optionally, its
     * application ($applicationKey, e.g. a generic screen becoming a Live Cockpit screen). Same rules as an approval :
     * the application must run on Platform devices, the operator grants only what he holds, the responsible covers it.
     * Credentials and authentication mode are untouched ; config_version moves so the device picks it up at its
     * next heartbeat. An application change is a distinct, audited event.
     */
    public function changeCapabilities(Device $device, array $requested, DeviceActor $actor, DeviceCapabilities $capabilities,
        DeviceApplicationRegistry $applications, callable $operatorHolds, callable $responsibleHolds, ?string $applicationKey = null,
        bool $factorVerified = false): Device
    {
        [$before, $after] = DB::transaction(function () use ($device, $requested, $actor, $capabilities, $applications, $operatorHolds, $responsibleHolds, $applicationKey, $factorVerified) {
            $locked = Device::query()->whereKey($device->getKey())->lockForUpdate()->firstOrFail();
            if ($locked->status === DeviceStatus::REVOKED) {
                throw new \DomainException('A revoked device can not be given capabilities.');
            }
            $key = $applicationKey ?? (string) $locked->application_key;
            $application = $applications->get($key);
            if (! in_array(DeviceOwnerScope::PLATFORM, $application->ownerScopes(), true)) {
                throw new \DomainException("Application « $key » does not run on Platform devices.");
            }
            $granted = $capabilities->grant($application, $requested, $operatorHolds);
            if (($missing = $capabilities->uncoveredGrant($key, $granted, $responsibleHolds)) !== []) {
                throw new \DomainException('The responsible operator does not cover : '.implode(', ', $missing));
            }
            $before = ['application' => $locked->application_key, 'capabilities' => $locked->capabilities ?? []];
            $after = ['application' => $key, 'capabilities' => $granted];
            // LC-2/LC-3 (owner) : a fresh second factor only for what EXTENDS access — another application, or a capability
            // the device does not hold yet. Withdrawing is never blocked. Decided on the LOCKED state (no race).
            if (! $factorVerified && self::extendsAccess($before, $after)) {
                throw new FreshFactorRequired;
            }
            if ($before === $after) {
                return [$before, $after];
            }
            $switched = $key !== $locked->application_key;
            $locked->forceFill(['application_key' => $key, 'capabilities' => $granted, 'config_version' => (int) $locked->config_version + 1,
                // ADR-967.11 : another application starts from its own defaults — never the previous application's settings
                ...($switched ? ['profile_id' => null, 'config_overrides' => null] : []),
            ])->save();
            DeviceConfigHistory::record($locked, $actor, $switched ? 'application' : 'capabilities');
            $device->setRawAttributes($locked->getAttributes(), true);

            return [$before, $after];
        });
        if ($before['application'] !== $after['application']) {
            $this->audit->logPlatform(AuditAction::DEVICE_APPLICATION_CHANGED, 'device', $device->public_id, [
                ...$actor->auditOptions(), 'diffBefore' => $before, 'diffAfter' => $after, 'severity' => 'warning',
            ]);
        }
        elseif ($before !== $after) {
            $this->audit->logPlatform(AuditAction::DEVICE_CAPABILITIES_CHANGED, 'device', $device->public_id, [
                ...$actor->auditOptions(), 'diffBefore' => ['capabilities' => $before['capabilities']], 'diffAfter' => ['capabilities' => $after['capabilities']],
                'severity' => 'warning',
            ]);
        }

        return $device;
    }

    /** Another application, or one capability more than the device holds : a sensitive change (fresh second factor). */
    public static function extendsAccess(array $before, array $after): bool
    {
        return $before['application'] !== $after['application']
            || array_diff($after['capabilities'], $before['capabilities']) !== [];
    }

    /** Cut every live credential of a (locked) device ; open sessions end with $reason. */
    public static function cutCredentials(Device $lockedDevice, string $reason): void
    {
        DeviceToken::query()->where('device_id', $lockedDevice->id)->whereNull('revoked_at')->update(['revoked_at' => now()]);
        DeviceSession::query()->where('device_id', $lockedDevice->id)->whereNull('ended_at')
            ->update(['ended_at' => now(), 'closed_at' => now(), 'last_heartbeat_at' => $lockedDevice->last_seen_at, 'end_reason' => $reason]);
    }

    private function transition(Device $device, string $to, string $action, DeviceActor $actor, array $attributes, string $cutReason, array $metadata): Device
    {
        $from = DB::transaction(function () use ($device, $to, $attributes, $cutReason) {
            $locked = Device::query()->whereKey($device->getKey())->lockForUpdate()->firstOrFail();
            DeviceStatus::assertTransition($locked->status, $to);
            $from = $locked->status;
            $locked->forceFill(['status' => $to, ...$attributes])->save();
            self::cutCredentials($locked, $cutReason);
            $device->setRawAttributes($locked->getAttributes(), true);

            return $from;
        });

        $this->audit->logPlatform($action, 'device', $device->public_id, [
            ...$actor->auditOptions(),
            'diffBefore' => ['status' => $from], 'diffAfter' => ['status' => $to],
            'severity' => $to === DeviceStatus::REVOKED || $actor->type === 'system' ? 'warning' : 'info',
            'metadata' => $metadata,
        ]);

        return $device;
    }
}
