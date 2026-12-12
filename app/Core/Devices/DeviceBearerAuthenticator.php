<?php

namespace App\Core\Devices;

use App\Core\Devices\Contracts\DeviceAuthenticator;
use App\Core\Devices\Models\Device;
use App\Core\Devices\Models\DeviceToken;

/**
 * ADR-967.1 — resolves the device behind a bearer access token, re-checking everything at each request :
 * token known, of type access, not revoked, not expired ; device active ; application still declared ;
 * capabilities still covered by the responsible operator (the effective guarantee, whether or not an RBAC event
 * was delivered). last_used_at is written at most once a minute, quietly.
 */
final class DeviceBearerAuthenticator implements DeviceAuthenticator
{
    public function __construct(private readonly DeviceApplicationRegistry $applications, private readonly DeviceCoverage $coverage) {}

    public function deviceForAccessToken(string $plainToken): ?Device
    {
        if (! str_starts_with($plainToken, DeviceSecrets::PREFIX_ACCESS)) {
            return null;
        }
        $token = DeviceToken::query()->where('token_hash', DeviceSecrets::hash($plainToken))->where('type', DeviceToken::ACCESS)
            ->whereNull('revoked_at')->where('expires_at', '>', now())->first();
        $device = $token?->device;
        if ($device === null || ! $device->isUsable()) {
            return null;
        }
        if ($device->application_key === null || $this->applications->find($device->application_key) === null) {
            return null;
        }
        if (! $this->coverage->covers($device)) {
            return null;
        }
        if ($token->last_used_at === null || $token->last_used_at->diffInSeconds(now(), true) >= 60) {
            $token->forceFill(['last_used_at' => now()])->saveQuietly();
        }

        return $device;
    }
}
