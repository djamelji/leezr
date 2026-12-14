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
 *   POST /api/device/heartbeat       supervision (device.auth:device.heartbeat) — ADR-967.3
 */
class DeviceAuthController
{
    public function __construct(private readonly DevicePairingFlow $pairing, private readonly DeviceTokens $tokens) {}

    /**
     * Declared telemetry : bounded, untrusted, informative only (never a right). Server time only. A suspended or
     * revoked device never gets here (401 invalid_token from device.auth, its state is not disclosed).
     */
    public function heartbeat(Request $request, \App\Core\Devices\DeviceHeartbeat $heartbeat): JsonResponse
    {
        if (strlen((string) $request->getContent()) > (int) config('devices.presence.max_payload_bytes')) {
            return self::json(['error' => 'payload_too_large'], 413);
        }
        $data = validator($request->all(), [
            'app_version' => ['sometimes', 'string', 'max:40'], 'os_version' => ['sometimes', 'string', 'max:60'],
            'screen' => ['sometimes', 'string', 'in:on,off,unknown'], 'battery' => ['sometimes', 'integer', 'between:0,100'],
            'power' => ['sometimes', 'string', 'in:ac,usb,battery,unknown'], 'charging' => ['sometimes', 'boolean'], 'battery_source' => ['sometimes', 'string', 'in:web,native,esp32'], 'transport' => ['sometimes', 'string', 'in:websocket,sse,polling,none'],
            'config_version' => ['sometimes', 'integer', 'min:0', 'max:4294967295'], 'live_cursor' => ['sometimes', 'string', 'max:64'],
            'wake_lock' => ['sometimes', 'string', 'in:active,released,denied,unsupported,idle'], // ADR-967.8 : the screen says whether it is kept on
            // Mission 2 (owner's Smart TV) : the browser as it really is — its engine and what its CSS supports, to
            // diagnose a screen remotely. Informative only, bounded, no personal data.
            'client' => ['sometimes', 'array:ua,viewport,dpr,missing'],
            'client.ua' => ['sometimes', 'string', 'max:300'],
            'client.viewport' => ['sometimes', 'string', 'regex:/^\d{1,5}x\d{1,5}$/'],
            'client.dpr' => ['sometimes', 'numeric', 'between:0.1,10'],
            'client.missing' => ['sometimes', 'array', 'max:12'],
            'client.missing.*' => ['string', 'in:container-queries,dvh,has,flex-gap,grid,min-max,logical-properties,custom-properties,resize-observer,wake-lock,fullscreen,battery'],
        ]);
        if ($data->fails()) {
            return self::json(['error' => 'invalid_payload', 'fields' => array_keys($data->errors()->toArray())], 422);
        }
        $result = $heartbeat->record($request->attributes->get('device'), $data->validated(), $request->ip());

        return self::json(['server_time' => $result['server_time'], 'next_heartbeat_in' => $result['next_heartbeat_in'],
            'config_version' => $result['config_version']]);
    }

    public function start(Request $request): JsonResponse
    {
        if ($bad = $this->browserGuard($request)) {
            return $bad;
        }
        $mode = DeviceClientMode::transport($request);
        $started = $this->pairing->start((array) $request->input('device', []), $request->ip(), $mode);

        $uri = rtrim((string) config('app.url'), '/').'/platform/live-cockpit/devices/pair'; // LC-1.3 canonical ; /platform/devices/pair still redirects (printed QR)

        // RFC 8628 §3.3.1 : the complete URI (QR code on the device) ; the operator still checks the request and
        // confirms with a fresh second factor (ADR-967.5). M-A (2026-12-14) : the code travels in the FRAGMENT — a browser
        // never sends it, so it is in no access log (web server, proxy, monitoring) ; the page reads it then cleans the address
        return self::json([...$started, 'auth_mode' => $mode, 'verification_uri' => $uri,
            'verification_uri_complete' => $uri.'#'.rawurlencode($started['user_code'])]);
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
