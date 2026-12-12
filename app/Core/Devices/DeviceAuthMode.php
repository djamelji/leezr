<?php

namespace App\Core\Devices;

/**
 * ADR-967.2 — how a device's refresh token travels. Chosen by the SERVER at pairing start, acknowledged by the
 * approver, then fixed for the device and every token of its families ; it only changes through a new approved
 * pairing.
 *
 * - browser_cookie : HttpOnly cookie only ; every request must come from an allowed Origin with the CSRF header.
 * - native_bearer  : JSON body only ; refused to any request that shows browser markers (Origin, Sec-Fetch-*).
 *
 * This is NOT hardware attestation : an HTTP client can imitate another one. The mode stops a BROWSER (where scripts
 * run and can be injected) from ever reading a refresh token, and stops a credential from changing transport during
 * its life. It proves nothing about the device itself.
 */
final class DeviceAuthMode
{
    public const BROWSER_COOKIE = 'browser_cookie';

    public const NATIVE_BEARER = 'native_bearer';

    public const ALL = [self::BROWSER_COOKIE, self::NATIVE_BEARER];
}
