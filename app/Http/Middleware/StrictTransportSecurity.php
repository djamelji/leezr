<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * SSL diagnostic (2026-12-11) — HSTS on the web pages, not only on the API : production only (never locks DEV or a local
 * host to HTTPS) and only on a response served over HTTPS (a header sent over plain HTTP is ignored by browsers anyway).
 */
class StrictTransportSecurity
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        if (app()->environment('production') && $request->isSecure() && ! $response->headers->has('Strict-Transport-Security')) {
            $response->headers->set('Strict-Transport-Security', self::value());
        }

        return $response;
    }

    /** The one HSTS value of the application (SSL runbook §9.3 : progressive, no preload). */
    public static function value(): string
    {
        $value = 'max-age='.max(0, (int) config('security.hsts.max_age', 300));

        return config('security.hsts.include_subdomains') ? $value.'; includeSubDomains' : $value;
    }
}
