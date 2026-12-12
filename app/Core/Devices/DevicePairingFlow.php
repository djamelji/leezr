<?php

namespace App\Core\Devices;

use App\Core\Audit\AuditAction;
use App\Core\Audit\AuditLogger;
use App\Core\Devices\Models\Device;
use App\Core\Devices\Models\DevicePairing;
use Illuminate\Support\Facades\DB;

/**
 * ADR-967.1 — device authorization flow (RFC 8628).
 *
 * 1. start()    : the device (anonymous) gets a device_code (secret, kept on the device) and a user_code (shown).
 * 2. approve()  : an operator who READ the user code on the device confirms it and grants a name, an application,
 *                 capabilities (capped by their own rights) — or re-pairs an existing, non revoked device.
 *                 Only the decision is stored ; no device is activated yet.
 * 3. exchange() : the device polls with its device_code. Once approved, in ONE transaction (lock order pairing →
 *                 device → tokens) : the pairing is consumed, the device created or re-attached and activated, and
 *                 its first credentials issued. Any failure rolls everything back : no active device without
 *                 credentials, no half-consumed pairing.
 *
 * The QR code shown by a client carries only the verification URL with the user code : never the device_code.
 */
final class DevicePairingFlow
{
    public const PENDING = 'authorization_pending';
    public const SLOW_DOWN = 'slow_down';
    public const DENIED = 'access_denied';
    public const EXPIRED = 'expired_token';
    public const INVALID = 'invalid_grant';

    public function __construct(
        private readonly DeviceApplicationRegistry $applications,
        private readonly DeviceCapabilities $capabilities,
        private readonly DeviceTokens $tokens,
        private readonly DeviceLifecycle $lifecycle,
        private readonly AuditLogger $audit,
    ) {}

    /** @return array{device_code: string, user_code: string, expires_in: int, interval: int} */
    public function start(array $declared, ?string $ip): array
    {
        $deviceCode = DeviceSecrets::token(DeviceSecrets::PREFIX_DEVICE_CODE);
        for ($try = 0; ; $try++) {
            $userCode = DeviceSecrets::userCode();
            $userHash = DeviceSecrets::hashUserCode((string) DeviceSecrets::normaliseUserCode($userCode));
            if (! DevicePairing::where('user_code_hash', $userHash)->exists()) {
                break;
            }
            if ($try >= 5) {
                throw new \RuntimeException('Could not allocate a unique user code.');
            }
        }

        DevicePairing::create([
            'device_code_hash' => DeviceSecrets::hash($deviceCode), 'user_code_hash' => $userHash, 'status' => DevicePairing::PENDING,
            'expires_at' => now()->addSeconds((int) config('devices.pairing.expires_in')),
            'interval' => (int) config('devices.pairing.interval'), 'declared_info' => self::declared($declared), 'request_ip' => $ip,
        ]);

        return ['device_code' => $deviceCode, 'user_code' => $userCode, 'expires_in' => (int) config('devices.pairing.expires_in'),
            'interval' => (int) config('devices.pairing.interval')];
    }

    /** The pending, unexpired request behind a code typed by the operator — or null (no hint about why). */
    public function pendingForUserCode(string $typed): ?DevicePairing
    {
        $normalised = DeviceSecrets::normaliseUserCode($typed);
        if ($normalised === null) {
            return null;
        }

        return DevicePairing::query()->where('user_code_hash', DeviceSecrets::hashUserCode($normalised))
            ->where('status', DevicePairing::PENDING)->where('expires_at', '>', now())->first();
    }

    /**
     * Record the operator's approval. $approverHolds : permission => whether the operator holds it now.
     * $repairDevice : re-pair this existing device (same identity, history, configuration) instead of creating one.
     */
    public function approve(DevicePairing $pairing, DeviceActor $operator, string $applicationKey, string $name, array $capabilities,
        callable $approverHolds, ?Device $repairDevice = null): DevicePairing
    {
        $application = $this->applications->get($applicationKey);
        DeviceOwnerScope::assertSupported(DeviceOwnerScope::PLATFORM);
        if (! in_array(DeviceOwnerScope::PLATFORM, $application->ownerScopes(), true)) {
            throw new \DomainException("Application « $applicationKey » does not run on Platform devices.");
        }
        $granted = $this->capabilities->grant($application, $capabilities, $approverHolds);
        if ($repairDevice !== null && $repairDevice->status === DeviceStatus::REVOKED) {
            throw new \DomainException('A revoked device can not be re-paired : pair a new device.');
        }

        $updated = DB::transaction(function () use ($pairing, $operator, $applicationKey, $name, $granted, $repairDevice) {
            $locked = DevicePairing::query()->whereKey($pairing->getKey())->lockForUpdate()->firstOrFail();
            if ($locked->status !== DevicePairing::PENDING || $locked->isExpired()) {
                throw new \DomainException('This pairing request is no longer pending.');
            }
            $locked->forceFill([
                'status' => DevicePairing::APPROVED, 'decided_by' => $operator->operatorId(), 'decided_at' => now(),
                'device_id' => $repairDevice?->id,
                'approved_grant' => ['name' => mb_substr($name, 0, 100), 'application_key' => $applicationKey, 'capabilities' => $granted,
                    'responsible_user_id' => $operator->operatorId()],
            ])->save();

            return $locked;
        });

        $this->audit->logPlatform($repairDevice ? AuditAction::DEVICE_REPAIR_APPROVED : AuditAction::DEVICE_PAIRING_APPROVED, 'device_pairing',
            (string) $updated->id, [...$operator->auditOptions(), 'metadata' => ['application' => $applicationKey, 'capabilities' => $granted,
                'device' => $repairDevice?->public_id]]);

        return $updated;
    }

    public function deny(DevicePairing $pairing, DeviceActor $operator): void
    {
        $denied = DevicePairing::query()->whereKey($pairing->getKey())->where('status', DevicePairing::PENDING)
            ->update(['status' => DevicePairing::DENIED, 'decided_by' => $operator->operatorId(), 'decided_at' => now()]);
        if ($denied === 1) {
            $this->audit->logPlatform(AuditAction::DEVICE_PAIRING_DENIED, 'device_pairing', (string) $pairing->id, $operator->auditOptions());
        }
    }

    /**
     * Device polling (RFC 8628 §3.4/§3.5).
     *
     * @return array{error: string, interval?: int}|array{device: Device, tokens: array}
     */
    public function exchange(string $plainDeviceCode, ?string $ip): array
    {
        if (! str_starts_with($plainDeviceCode, DeviceSecrets::PREFIX_DEVICE_CODE)) {
            return ['error' => self::INVALID];
        }
        $hash = DeviceSecrets::hash($plainDeviceCode);

        return DB::transaction(function () use ($hash, $ip) {
            $pairing = DevicePairing::query()->where('device_code_hash', $hash)->lockForUpdate()->first();
            if ($pairing === null || $pairing->status === DevicePairing::CONSUMED) {
                return ['error' => self::INVALID];
            }
            if ($pairing->status === DevicePairing::DENIED) {
                return ['error' => self::DENIED];
            }
            if ($pairing->isExpired()) {
                if ($pairing->status !== DevicePairing::EXPIRED) {
                    $pairing->forceFill(['status' => DevicePairing::EXPIRED])->save();
                }

                return ['error' => self::EXPIRED];
            }
            if ($pairing->status === DevicePairing::PENDING) {
                $tooSoon = $pairing->last_polled_at && $pairing->last_polled_at->diffInSeconds(now(), true) < $pairing->interval;
                $pairing->forceFill(['last_polled_at' => now(), 'interval' => $tooSoon ? $pairing->interval + 5 : $pairing->interval])->save();

                return $tooSoon ? ['error' => self::SLOW_DOWN, 'interval' => $pairing->interval] : ['error' => self::PENDING];
            }

            // approved : consume, create or re-attach the device, issue credentials — all or nothing
            $grant = $pairing->approved_grant;
            if ($pairing->device_id !== null) {
                $device = Device::query()->whereKey($pairing->device_id)->lockForUpdate()->firstOrFail();
                if ($device->status === DeviceStatus::REVOKED) {
                    return ['error' => self::INVALID];
                }
                DeviceLifecycle::cutCredentials($device, 'replaced');
                if ($device->status !== DeviceStatus::ACTIVE) {
                    $this->lifecycle->reactivateWithinPairing($device);
                }
            } else {
                $info = $pairing->declared_info ?? [];
                $device = Device::create(['owner_scope' => DeviceOwnerScope::PLATFORM, 'name' => $grant['name'],
                    'kind' => in_array($info['kind'] ?? null, Device::KINDS, true) ? $info['kind'] : 'web', 'status' => DeviceStatus::PENDING]);
                $device = Device::query()->whereKey($device->id)->lockForUpdate()->firstOrFail();
                DeviceStatus::assertTransition($device->status, DeviceStatus::ACTIVE);
            }
            $device->forceFill([
                'status' => DeviceStatus::ACTIVE, 'name' => $grant['name'], 'application_key' => $grant['application_key'],
                'capabilities' => $grant['capabilities'], 'approved_by' => $pairing->decided_by, 'approved_at' => $pairing->decided_at,
                'responsible_user_id' => $grant['responsible_user_id'], 'last_ip' => $ip,
                'app_version' => $pairing->declared_info['app_version'] ?? $device->app_version,
                'platform_info' => $pairing->declared_info ?? $device->platform_info,
            ])->save();
            $pairing->forceFill(['status' => DevicePairing::CONSUMED, 'device_id' => $device->id])->save();

            return ['device' => $device, 'tokens' => $this->tokens->issueNewFamily($device, $ip)];
        });
    }

    /** Only plain, bounded, declarative fields are kept from what an anonymous device says about itself. */
    private static function declared(array $declared): array
    {
        $out = [];
        foreach (['kind' => 16, 'model' => 80, 'os' => 60, 'app_version' => 40, 'screen' => 40] as $key => $max) {
            if (isset($declared[$key]) && is_scalar($declared[$key])) {
                $out[$key] = mb_substr((string) $declared[$key], 0, $max);
            }
        }

        return $out;
    }
}
