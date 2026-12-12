<?php

namespace App\Core\Devices\Contracts;

use App\Core\Devices\Models\Device;

/**
 * ADR-967 — prepared for DM-2 (pairing and tokens), NOT implemented nor bound in DM-1A : no authentication endpoint is
 * exposed before the whole flow is secured (RFC 8628 pairing with physical code confirmation, rotating refresh tokens
 * with reuse detection, immediate revocation).
 */
interface DeviceAuthenticator
{
    /** The usable device behind a bearer access token, or null (unknown, expired, revoked, device not active). */
    public function deviceForAccessToken(string $plainToken): ?Device;
}
