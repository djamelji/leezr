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
    // ADR-921 : the recurring watch (own entry scripts/conventions-watch.sh, own lock, retries with back-off, alert)
    'watch' => [
        'enabled' => (bool) env('CONVENTIONS_WATCH_ENABLED', false),
        'backoff_seconds' => [30, 120, 600],
        // ADR-924 : beyond this age without a successful run, nothing is shown as « automatic »
        'max_age_hours' => (int) env('CONVENTIONS_WATCH_MAX_AGE_HOURS', 48),
    ],
    // ADR-918 : outbound lookups of the official company directory (signup, company evidence) — OFF unless enabled (GO per environment)
    'registry' => ['enabled' => (bool) env('CONVENTIONS_REGISTRY_ENABLED', false)],
    // ADR-925 : the Market labour code, read from its official publication (OFF unless enabled) or a dated capture ;
    // extractors per Market (data adapters : no country test in the engines)
    'law' => [
        'enabled' => (bool) env('MARKET_LAW_SYNC_ENABLED', false),
        'snapshot_path' => env('MARKET_LAW_SNAPSHOT_PATH'),
        'extractors' => ['FR' => \App\Modules\Platform\Markets\Law\FrLabourCode::class],
    ],
    // ADR-916
    'extraction' => ['ai' => (bool) env('CONVENTIONS_EXTRACTION_AI', false)],
    'correspondence' => ['pages' => 4, 'min_share' => 0.10, 'min_sample' => 20],
    'kali_archive' => env('CONVENTIONS_KALI_ARCHIVE'), // extracted DILA open-data archive (…/kali/global)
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
