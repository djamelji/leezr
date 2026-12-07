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
        // ADR-945 : the dated capture shipped with the release (official LEGI text read from code.travail.gouv.fr), per Market
        'snapshots' => ['FR' => base_path('resources/data/labour-code/fr-2026-12-06.json')],
        'extractors' => ['FR' => \App\Modules\Platform\Markets\Law\FrLabourCode::class],
    ],
    // ADR-916
    'extraction' => ['ai' => (bool) env('CONVENTIONS_EXTRACTION_AI', false)],
    'correspondence' => ['pages' => 4, 'min_share' => 0.10, 'min_sample' => 20],
    'kali_archive' => env('CONVENTIONS_KALI_ARCHIVE'), // extracted DILA open-data archive (…/kali/global)
    'kali_archive_edition' => env('CONVENTIONS_KALI_ARCHIVE_EDITION'), // ADR-932 : the date of that DILA edition (shown as the source)
    // ADR-933 : the published DILA editions (full + daily increments) ; listing and applying them is an OUTBOUND source,
    // OFF unless enabled after a GO per environment
    'kali_updates' => ['enabled' => (bool) env('CONVENTIONS_KALI_UPDATES_ENABLED', false), 'index' => env('CONVENTIONS_KALI_INDEX', 'https://echanges.dila.gouv.fr/OPENDATA/KALI/')],
    // ADR-932 : the official activity nomenclature per Market (data file + its reference)
    'nomenclature' => ['FR' => ['path' => 'resources/data/naf-rev2-fr.json', 'reference' => 'INSEE — NAF rév. 2 (2008), sous-classes',
        'previous' => 'resources/data/naf-rev1-to-rev2-fr.json', // ADR-933 : INSEE table de passage NAF rév. 1 → rév. 2
        // INSEE NAF rév. 2 sections : division ranges
        'sections' => ['A' => [1, 3], 'B' => [5, 9], 'C' => [10, 33], 'D' => [35, 35], 'E' => [36, 39], 'F' => [41, 43], 'G' => [45, 47], 'H' => [49, 53], 'I' => [55, 56], 'J' => [58, 63],
            'K' => [64, 66], 'L' => [68, 68], 'M' => [69, 75], 'N' => [77, 82], 'O' => [84, 84], 'P' => [85, 85], 'Q' => [86, 88], 'R' => [90, 93], 'S' => [94, 96], 'T' => [97, 98], 'U' => [99, 99]]]],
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
