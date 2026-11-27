<?php

/*
 * ADR-915 — convention catalogue synchronisation. OFF by default : it runs only where explicitly enabled, through its
 * own command and lock, never from the global scheduler. Credentials are secrets (environment only, separate GO).
 */
return [
    'sync' => [
        'enabled' => (bool) env('CONVENTIONS_SYNC_ENABLED', false),
        'default_source' => env('CONVENTIONS_SYNC_SOURCE', 'snapshot'),
        'lock_seconds' => 900,
    ],
    'sources' => [
        'snapshot' => ['path' => env('CONVENTIONS_SNAPSHOT_PATH')],
        'legifrance' => [
            'market_key' => 'FR',
            'oauth_url' => env('LEGIFRANCE_OAUTH_URL'),
            'api_url' => env('LEGIFRANCE_API_URL'),
            'client_id' => env('LEGIFRANCE_CLIENT_ID'),
            'client_secret' => env('LEGIFRANCE_CLIENT_SECRET'),
        ],
    ],
];
