<?php

/*
 * ADR-866 — server-side outbound calls towards destinations chosen by a Company (OutboundUrlGuard).
 */
return [
    'outbound' => [
        // http:// is refused everywhere except when explicitly allowed (local/testing recipes only).
        'allow_http' => (bool) env('OUTBOUND_ALLOW_HTTP', false),
        'allowed_ports' => array_map('intval', array_filter(explode(',', (string) env('OUTBOUND_ALLOWED_PORTS', '443,8443')))),
        // The application's own host and any Platform-declared internal domains are never a destination.
        'denied_hosts' => array_values(array_filter(array_merge(
            [parse_url((string) env('APP_URL', ''), PHP_URL_HOST)],
            explode(',', (string) env('OUTBOUND_DENIED_HOSTS', '')),
        ))),
        'connect_timeout' => 3,
        'timeout' => 10,
    ],

    // SSL runbook §9.3 — progressive HSTS (production + HTTPS only) : short max-age first, includeSubDomains only after the
    // full sub-domain inventory is HTTPS-valid, never preload. Raised by configuration, without a deploy of code.
    'hsts' => [
        'max_age' => (int) env('HSTS_MAX_AGE', 300),
        'include_subdomains' => (bool) env('HSTS_INCLUDE_SUBDOMAINS', false),
    ],
];
