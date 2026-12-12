<?php

namespace App\Modules\Platform\Devices\Http;

use App\Core\Devices\DevicePairingFlow;
use App\Core\Devices\DeviceTokens;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * ADR-967.1 — endpoints called by the DEVICE (routes/device.php, no session, no CSRF middleware, no cookie
 * encryption ; module off = 403 module.active, like every module). Every response is `Cache-Control: no-store` ; no secret is ever logged or put in a URL.
 *
 *   POST /api/device/pair/start      anonymous : device_code + user_code (RFC 8628 §3.2)
 *   POST /api/device/pair/token      device polling with its device_code (RFC 8628 §3.4)
 *   POST /api/device/token/refresh   rotation (browser : cookie ; native : body)
 *   POST /api/device/token/forget    browser sign-out of the cookie
 *   GET  /api/device/me              the device's own identity (device.auth:device.config.read)
 */
class DeviceAuthController
{
    public function __construct(private readonly DevicePairingFlow $pairing, private readonly DeviceTokens $tokens) {}

    public function start(Request $request): JsonResponse
    {
        if ($bad = $this->browserGuard($request)) {
            return $bad;
        }
        $mode = DeviceClientMode::transport($request);
        $started = $this->pairing->start((array) $request->input('device', []), $request->ip(), $mode);

        return self::json([...$started, 'auth_mode' => $mode, 'verification_uri' => rtrim((string) config('app.url'), '/').'/platform/devices/pair']);
    }

    public function token(Request $request): JsonResponse
    {
        if ($bad = $this->browserGuard($request)) {
            return $bad;
        }
        $result = $this->pairing->exchange((string) $request->input('device_code', ''), $request->ip(), DeviceClientMode::transport($request));
        if (isset($result['error'])) {
            return self::json(array_filter(['error' => $result['error'], 'interval' => $result['interval'] ?? null]), 400);
        }

        return $this->deliver($request, $result['tokens'], ['device' => ['id' => $result['device']->public_id, 'name' => $result['device']->name]]);
    }

    public function refresh(Request $request): JsonResponse
    {
        if ($bad = $this->browserGuard($request)) {
            return $bad;
        }
        $plain = DeviceClientMode::isBrowser($request)
            ? (string) $request->cookies->get(DeviceClientMode::COOKIE, '')
            : (string) $request->input('refresh_token', '');
        $result = $this->tokens->refresh($plain, $request->ip(), DeviceClientMode::transport($request));
        if (! $result['ok']) {
            $response = self::json(['error' => $result['error']], 400);

            return DeviceClientMode::isBrowser($request) ? $response->withCookie(DeviceClientMode::forgetCookie()) : $response;
        }

        return $this->deliver($request, $result['tokens']);
    }

    public function forget(Request $request): JsonResponse
    {
        if ($bad = $this->browserGuard($request)) {
            return $bad;
        }

        return self::json(['ok' => true])->withCookie(DeviceClientMode::forgetCookie());
    }

    public function me(Request $request): JsonResponse
    {
        $device = $request->attributes->get('device');

        return self::json(['device' => ['id' => $device->public_id, 'name' => $device->name, 'application' => $device->application_key,
            'capabilities' => $device->capabilities, 'config_version' => $device->config_version]]);
    }

    /** Browser : refresh token in the cookie only. Native : in the body. */
    private function deliver(Request $request, array $tokens, array $extra = []): JsonResponse
    {
        $body = ['access_token' => $tokens['access_token'], 'token_type' => 'Bearer', 'expires_in' => $tokens['access_expires_in'], ...$extra];
        if (DeviceClientMode::isBrowser($request)) {
            return self::json($body)->withCookie(DeviceClientMode::refreshCookie($tokens['refresh_token'], $tokens['refresh_expires_at']));
        }

        return self::json([...$body, 'refresh_token' => $tokens['refresh_token'], 'refresh_expires_at' => $tokens['refresh_expires_at']]);
    }

    private function browserGuard(Request $request): ?JsonResponse
    {
        if (DeviceClientMode::isBrowser($request) && ($reason = DeviceClientMode::browserRefusal($request))) {
            return self::json(['error' => $reason], 403);
        }

        return null;
    }

    private static function json(array $body, int $status = 200): JsonResponse
    {
        return response()->json($body, $status)->header('Cache-Control', 'no-store')->header('Pragma', 'no-cache');
    }
}
