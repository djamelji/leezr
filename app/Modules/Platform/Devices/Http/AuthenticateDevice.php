<?php

namespace App\Modules\Platform\Devices\Http;

use App\Core\Devices\DeviceBearerAuthenticator;
use App\Core\Modules\ModuleGate;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/**
 * ADR-967.1 — `device.auth:{capability}` : the only entry point of a device into Leezr.
 *
 * Bearer access token only (never a session, never Sanctum). Refused when the Device Manager module is off, the token
 * or device is not valid, the application is no longer declared, the capabilities are no longer covered, or the
 * capability is not held. The device is exposed as the `device` request attribute — never as $request->user().
 */
final class AuthenticateDevice
{
    public const PER_DEVICE_PER_MINUTE = 300;

    public function __construct(private readonly DeviceBearerAuthenticator $authenticator) {}

    public function handle(Request $request, Closure $next, string $capability): Response
    {
        if (! ModuleGate::isEnabledGlobally('platform.devices')) {
            return self::deny(503, 'module_inactive');
        }
        $plain = (string) $request->bearerToken();
        $device = $plain !== '' ? $this->authenticator->deviceForAccessToken($plain) : null;
        if ($device === null) {
            return self::deny(401, 'invalid_token')->header('WWW-Authenticate', 'Bearer error="invalid_token"');
        }
        if (! $device->hasCapability($capability)) {
            return self::deny(403, 'insufficient_capability');
        }
        // per device (an office NAT must not share an IP quota). LC-2/LC-3 : 300/min — a realtime screen reads its feed
        // in bursts during a surge of facts (coalesced client-side : ≤ 2.5 feed reads/s + 1 values read/1.5 s + beat)
        $key = 'devices:req:'.$device->id;
        if (RateLimiter::tooManyAttempts($key, self::PER_DEVICE_PER_MINUTE)) {
            return self::deny(429, 'too_many_requests')->header('Retry-After', (string) RateLimiter::availableIn($key));
        }
        RateLimiter::hit($key, 60);

        $request->attributes->set('device', $device);
        $response = $next($request);
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }

    private static function deny(int $status, string $error): Response
    {
        return response()->json(['error' => $error], $status)->header('Cache-Control', 'no-store');
    }
}
