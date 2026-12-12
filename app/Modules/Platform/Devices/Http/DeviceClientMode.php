<?php

namespace App\Modules\Platform\Devices\Http;

use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * ADR-967.1 — browser vs native client, decided by the SERVER (ChatGPT review 4.3) : what a client declares about
 * itself is never trusted.
 *
 * A browser always sends `Origin` and `Sec-Fetch-*` on a fetch : they are forbidden headers, scripts can neither
 * remove nor forge them. Any request carrying one is a BROWSER request :
 *  - its origin must be an allowed origin (config devices.web_origins, default APP_URL) ;
 *  - it must carry `X-Leezr-Device: 1` (a custom header : a cross-site form can not send it, a cross-origin fetch
 *    needs a preflight that is never granted) — the CSRF protection of the cookie endpoints, without a session ;
 *  - the refresh token travels ONLY in an HttpOnly, Secure, SameSite=Strict, host-only cookie limited to
 *    /api/device/token ; it never appears in a JSON body readable by a script.
 * A request without them (Android app, ESP32) is NATIVE : the refresh token is returned in the body, to be kept in the
 * platform keystore. A browser can not pass for a native client, since it can not drop those headers.
 */
final class DeviceClientMode
{
    public const COOKIE = 'lzd_rt';

    public const COOKIE_PATH = '/api/device/token';

    public static function isBrowser(Request $request): bool
    {
        return $request->headers->has('Origin') || $request->headers->has('Sec-Fetch-Mode') || $request->headers->has('Sec-Fetch-Site');
    }

    /** null when the browser request is acceptable ; otherwise the refusal reason. */
    public static function browserRefusal(Request $request): ?string
    {
        $allowed = array_map(fn ($u) => rtrim((string) $u, '/'), (array) config('devices.web_origins', [config('app.url')]));
        if (! in_array(rtrim((string) $request->headers->get('Origin'), '/'), $allowed, true)) {
            return 'origin_not_allowed';
        }
        if ($request->headers->get('X-Leezr-Device') !== '1') {
            return 'csrf_header_missing';
        }

        return null;
    }

    public static function refreshCookie(string $plain, string $expiresAtIso): Cookie
    {
        return Cookie::create(self::COOKIE, $plain, new \DateTimeImmutable($expiresAtIso), self::COOKIE_PATH, null, true, true, true, Cookie::SAMESITE_STRICT);
    }

    /** Same name, path and attributes as at creation, already expired. */
    public static function forgetCookie(): Cookie
    {
        return Cookie::create(self::COOKIE, '', 1, self::COOKIE_PATH, null, true, true, true, Cookie::SAMESITE_STRICT);
    }
}
