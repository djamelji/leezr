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
            $response->headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        }

        return $response;
    }
}
