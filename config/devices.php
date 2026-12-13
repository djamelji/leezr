<?php

/**
 * ADR-967 — Device Manager (DM-1A). Every threshold is configurable (ChatGPT review E) ; the values below are the
 * initial ones documented in docs/bmad/device-manager-live-cockpit/DM-0-audit-architecture.md.
 */
return [

    /*
     * Client applications a device can run (classes implementing App\Core\Devices\Contracts\DeviceApplication).
     * The Core never references them : modules register theirs here. DM-3 (ADR-967.5) : the generic display shell ;
     * the Live Cockpit (LC-1.2, ADR-967.8).
     */
    'applications' => [
        \App\Modules\Platform\Devices\DisplayShellApplication::class,
        \App\Modules\Platform\LiveCockpit\LiveCockpitDeviceApplication::class, // ADR-967.8 (LC-1.2)
    ],

    /* ADR-967.1 — per owner scope, the class that tells whether an operator holds a permission today. */
    'coverage_policies' => [
        'platform' => \App\Modules\Platform\Devices\PlatformDeviceCoveragePolicy::class,
    ],

    // ADR-967.15 — the application a device of the scope falls back to when every capability of its own application was
    // withdrawn (its responsible operator lost the rights) : the generic Leezr waiting screen, still active
    'generic_applications' => [
        'platform' => 'display_shell',
    ],

    'pairing' => [
        'expires_in' => (int) env('DEVICES_PAIRING_EXPIRES_IN', 600),   // seconds a user code stays valid
        'interval' => (int) env('DEVICES_PAIRING_INTERVAL', 5),         // minimal polling interval of the device
        'max_attempts' => (int) env('DEVICES_PAIRING_MAX_ATTEMPTS', 5), // wrong confirmations before the request locks
    ],

    'tokens' => [
        'access_ttl' => (int) env('DEVICES_ACCESS_TTL', 900),             // 15 min
        'refresh_idle_ttl' => (int) env('DEVICES_REFRESH_IDLE_TTL', 2592000),   // 30 days without use, single use, rotated
        'family_ttl' => (int) env('DEVICES_FAMILY_TTL', 31536000),            // 365 days : absolute life of a refresh chain
    ],

    /* ADR-967.3 (DM-1B) — supervision. Presence is COMPUTED at read time from last_seen_at, never stored. */
    'presence' => [
        'heartbeat_interval' => (int) env('DEVICES_HEARTBEAT_INTERVAL', 30),   // recommended to the device
        'write_min_interval' => (int) env('DEVICES_HEARTBEAT_WRITE_MIN', 25),  // at most one write per device per window (jitter margin under 30 s)
        'online_within' => (int) env('DEVICES_ONLINE_WITHIN', 90),        // last heartbeat younger : online
        'offline_after' => (int) env('DEVICES_OFFLINE_AFTER', 300),       // older or equal : offline ; between both : unstable
        'max_payload_bytes' => 2048,
    ],

    'availability' => [
        'alert_after' => (int) env('DEVICES_ALERT_AFTER', 600),           // silence before a device.offline alert (one per episode)
        'mass_min' => 5,                  // at least this many devices AND
        'mass_ratio' => 0.5,              // this share of the supervised fleet silent together : ONE device.offline_mass alert
        'supervision_gap' => 180,         // the sweep did not run for longer : supervision was down, alerts wait one alert_after
    ],

    /* Retention (days) — platform tables are outside the tenant Data Extract invariant, the policy is written here. */
    'retention' => [
        'pairings_days' => 7,      // after expiry / decision
        'tokens_days' => 30,       // after the family CLOSED (revoked, replaced, idle-expired) or its absolute expiry ; a live family is never touched
        'sessions_days' => 180,    // connection history
    ],
];
