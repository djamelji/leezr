<?php

/*
 * ADR-796.1 — documents configuration. `generated_disk` keeps the historical default ('local').
 * `scanner.driver` : none (default, fail-closed : no quarantined file is ever usable) | clamav |
 * simulated (DEV/tests only, refused in production — it is NOT an analysis).
 */
return [
    'generated_disk' => env('DOCUMENTS_GENERATED_DISK', 'local'),

    // ADR-963 — the quota reads the canonical storage counter (stored_files / company_storage_usage) instead of the
    // legacy two-table sum. Switched on per environment only after the backfill (storage:reconcile --apply).
    // ADR-963 addendum 1 : ON by default on the staging environment (DEV, backfilled, gap 0) ; OFF everywhere else —
    // PROD only after 5bis-2 + simulation report + owner's authorization. An explicit STORAGE_CANONICAL wins (rollback).
    'storage_canonical' => (bool) env('STORAGE_CANONICAL', env('APP_ENV') === 'staging'),

    'scanner' => [
        'driver' => env('DOCUMENT_SCANNER', 'none'),
        'clamav_socket' => env('CLAMAV_SOCKET', 'unix:///var/run/clamav/clamd.ctl'),
        'timeout' => (int) env('DOCUMENT_SCANNER_TIMEOUT', 30),
        'max_attempts' => (int) env('DOCUMENT_SCANNER_MAX_ATTEMPTS', 5),
    ],
];
