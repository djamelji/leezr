<?php

/**
 * ADR-967 — Device Manager (DM-1A). Every threshold is configurable (ChatGPT review E) ; the values below are the
 * initial ones documented in docs/bmad/device-manager-live-cockpit/DM-0-audit-architecture.md.
 */
return [

    /*
     * Client applications a device can run (classes implementing App\Core\Devices\Contracts\DeviceApplication).
     * The Core never references them : modules register theirs here. Empty in DM-1A (the Live Cockpit comes later).
     */
    'applications' => [],

    'pairing' => [
        'expires_in' => (int) env('DEVICES_PAIRING_EXPIRES_IN', 600),   // seconds a user code stays valid
        'interval' => (int) env('DEVICES_PAIRING_INTERVAL', 5),         // minimal polling interval of the device
        'max_attempts' => (int) env('DEVICES_PAIRING_MAX_ATTEMPTS', 5), // wrong confirmations before the request locks
    ],

    'tokens' => [
        'access_ttl' => (int) env('DEVICES_ACCESS_TTL', 900),             // 15 min
        'refresh_ttl' => (int) env('DEVICES_REFRESH_TTL', 2592000),       // 30 days, single use, rotated
    ],

    'presence' => [
        'heartbeat_interval' => (int) env('DEVICES_HEARTBEAT_INTERVAL', 30),
        'online_within' => (int) env('DEVICES_ONLINE_WITHIN', 90),        // last heartbeat younger : online
        'offline_after' => (int) env('DEVICES_OFFLINE_AFTER', 300),       // older : offline ; between both : unstable
    ],

    /* Retention (days) — platform tables are outside the tenant Data Extract invariant, the policy is written here. */
    'retention' => [
        'pairings_days' => 7,      // after expiry / decision
        'tokens_days' => 30,       // after expiry / revocation
        'sessions_days' => 180,    // connection history
    ],
];
