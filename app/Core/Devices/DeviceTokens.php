<?php

namespace App\Core\Devices;

use App\Core\Audit\AuditAction;
use App\Core\Devices\Models\Device;
use App\Core\Devices\Models\DeviceSession;
use App\Core\Devices\Models\DeviceToken;
use App\Core\Security\SecurityDetector;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * ADR-967.1 — device credentials (RFC 9700 rotation).
 *
 * - Access token : short (15 min), bearer, never stored in clear.
 * - Refresh token : single use, rotated at each use inside its family ; idle life 30 days, family capped at 365 days.
 * - Reuse of a consumed refresh token = compromise : the device is suspended by the system (every token revoked,
 *   sessions closed), a security alert is raised, the operator must re-pair it. No tolerance window in V1.
 * - Lock order : device → tokens (the token row is read first WITHOUT lock to learn its device).
 */
class DeviceTokens
{
    public const ERROR_INVALID = 'invalid_grant';
    public const ERROR_REUSED = 'token_reused';

    public const ERROR_MODE = 'auth_mode_mismatch';

    public function __construct(private readonly DeviceLifecycle $lifecycle, private readonly DeviceCoverage $coverage) {}

    /**
     * Issue a fresh pair in a NEW family (first pairing or re-pairing). Must run inside the caller's transaction, with
     * the device locked.
     *
     * @return array{access_token: string, access_expires_in: int, refresh_token: string, refresh_expires_at: string}
     */
    public function issueNewFamily(Device $lockedDevice, ?string $ip): array
    {
        $familyExpires = now()->addSeconds((int) config('devices.tokens.family_ttl'));
        DeviceSession::create(['device_id' => $lockedDevice->id, 'started_at' => now(), 'ip' => $ip, 'app_version' => $lockedDevice->app_version]);

        return $this->issuePair($lockedDevice, (string) Str::ulid(), $familyExpires, $ip, $lockedDevice->auth_mode ?? DeviceAuthMode::NATIVE_BEARER);
    }

    /**
     * Rotate a refresh token, presented through $transport (the request's mode, decided by the server).
     *
     * Order of the checks (ADR-967.2) :
     *  1. unknown token, wrong transport                         → refused, nothing touched ;
     *  2. family CLOSED (token revoked : suspension, revocation, replacement by re-pairing) or family expired
     *                                                            → refused, never a suspension : an old stolen secret
     *                                                              can not suspend a re-paired device again and again ;
     *  3. consumed token of a LIVE family                        → reuse = compromise : suspension + critical alert ;
     *  4. device unusable or its grant no longer valid           → refused ;
     *  5. otherwise                                              → rotation.
     *
     * @return array{ok: true, tokens: array}|array{ok: false, error: string}
     */
    public function refresh(string $plainRefresh, ?string $ip, string $transport = DeviceAuthMode::NATIVE_BEARER): array
    {
        if (! str_starts_with($plainRefresh, DeviceSecrets::PREFIX_REFRESH)) {
            return ['ok' => false, 'error' => self::ERROR_INVALID];
        }
        $hash = DeviceSecrets::hash($plainRefresh);
        $probe = DeviceToken::query()->where('token_hash', $hash)->where('type', DeviceToken::REFRESH)->first();
        if ($probe === null) {
            return ['ok' => false, 'error' => self::ERROR_INVALID];
        }
        if ($probe->auth_mode !== $transport) {
            return ['ok' => false, 'error' => self::ERROR_MODE];                 // a cookie credential never becomes JSON, and back
        }

        $outcome = DB::transaction(function () use ($probe, $hash, $ip) {
            $device = Device::query()->whereKey($probe->device_id)->lockForUpdate()->firstOrFail();
            $token = DeviceToken::query()->where('token_hash', $hash)->lockForUpdate()->firstOrFail();

            if ($token->revoked_at !== null || ($token->family_expires_at && $token->family_expires_at->isPast())) {
                return ['error' => self::ERROR_INVALID];                      // closed or expired family : refusal only
            }
            if ($token->used_at !== null) {
                return ['reuse' => $device];                                  // live family : handled after commit (own transaction)
            }
            if (! $device->isUsable() || $token->expires_at->isPast() || ! $this->coverage->deviceStillValid($device)) {
                return ['error' => self::ERROR_INVALID];
            }

            $token->forceFill(['used_at' => now(), 'last_used_at' => now(), 'last_ip' => $ip])->save();
            // the access tokens of the family issued before this rotation stop now
            DeviceToken::query()->where('family_id', $token->family_id)->where('type', DeviceToken::ACCESS)->whereNull('revoked_at')
                ->update(['revoked_at' => now()]);

            return ['tokens' => $this->issuePair($device, $token->family_id, $token->family_expires_at, $ip, $token->auth_mode)];
        });

        if (isset($outcome['reuse'])) {
            $device = $outcome['reuse'];
            if ($device->status === DeviceStatus::ACTIVE) {
                $this->lifecycle->suspend($device, 'Refresh token reused', DeviceActor::system(), AuditAction::DEVICE_REFRESH_REUSE_DETECTED);
            }
            SecurityDetector::check('device.refresh_reuse', 'device:'.$device->public_id, null, null, ['device' => $device->public_id, 'ip' => $ip]);

            return ['ok' => false, 'error' => self::ERROR_REUSED];
        }

        return isset($outcome['error']) ? ['ok' => false, 'error' => $outcome['error']] : ['ok' => true, 'tokens' => $outcome['tokens']];
    }

    private function issuePair(Device $device, string $familyId, $familyExpires, ?string $ip, string $mode): array
    {
        $access = DeviceSecrets::token(DeviceSecrets::PREFIX_ACCESS);
        $refresh = DeviceSecrets::token(DeviceSecrets::PREFIX_REFRESH);
        $accessTtl = (int) config('devices.tokens.access_ttl');
        $refreshExpires = now()->addSeconds((int) config('devices.tokens.refresh_idle_ttl'));
        if ($familyExpires && $refreshExpires->greaterThan($familyExpires)) {
            $refreshExpires = $familyExpires->copy();
        }

        foreach ([[DeviceToken::ACCESS, $access, now()->addSeconds($accessTtl)], [DeviceToken::REFRESH, $refresh, $refreshExpires]] as [$type, $plain, $expires]) {
            DeviceToken::create(['device_id' => $device->id, 'type' => $type, 'auth_mode' => $mode, 'token_hash' => DeviceSecrets::hash($plain),
                'prefix' => DeviceSecrets::displayPrefix($plain), 'family_id' => $familyId, 'expires_at' => $expires,
                'family_expires_at' => $familyExpires, 'last_ip' => $ip]);
        }

        return ['access_token' => $access, 'access_expires_in' => $accessTtl, 'refresh_token' => $refresh, 'refresh_expires_at' => $refreshExpires->toIso8601String()];
    }
}
