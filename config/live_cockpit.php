<?php

/*
 * LC-2 (ADR-967.10) — Live Cockpit realtime transport. PREPARED, NOT WIRED (ADR-973) : realtime is offered to the
 * screens only when LIVE_COCKPIT_REALTIME=true AND the broadcast connection is reverb. Otherwise every screen polls —
 * and shows it (never a false « LIVE »). The client endpoint is served by the API (not baked into the JS build), so
 * an environment without Reverb never sends a browser to a socket that does not exist.
 */
return [
    'realtime' => (bool) env('LIVE_COCKPIT_REALTIME', false),

    // what the BROWSER connects to (the public WSS endpoint behind the reverse proxy), not the server-side REVERB_HOST
    'client' => [
        'host' => env('LIVE_COCKPIT_WS_HOST', env('REVERB_HOST')),
        'port' => (int) env('LIVE_COCKPIT_WS_PORT', 443),
        'scheme' => env('LIVE_COCKPIT_WS_SCHEME', 'https'),
    ],

    // polling : fallback and reconciliation. With realtime, the screens still reconcile, less often.
    'poll_interval_ms' => (int) env('LIVE_COCKPIT_POLL_MS', 15000),
    'reconcile_interval_ms' => (int) env('LIVE_COCKPIT_RECONCILE_MS', 60000),

    // journal retention (days) — a reader older than that resyncs
    'retention_days' => (int) env('LIVE_COCKPIT_EVENTS_RETENTION_DAYS', 7),
];
