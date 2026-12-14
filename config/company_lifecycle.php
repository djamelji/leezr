<?php

/*
 * ADR-845 (Leezr 4.2 M8) — company end-of-relationship settings.
 *
 * `retention.markets` : data retention policy PER MARKET, as decided by the owner with legal counsel. EMPTY by
 * default : Leezr does not invent legal durations. While a market has no policy, the interface says so and NOTHING is
 * ever deleted automatically. Permanent deletion is not implemented (separate, documented and tested decision).
 * Example of the expected shape (illustrative, not a legal value) :
 *   'FR' => ['invoices' => ['years' => null, 'basis' => 'to be decided'], 'payslips' => [...], 'contracts' => [...]],
 */
return [
    'export' => [
        'ttl_days' => (int) env('COMPANY_EXPORT_TTL_DAYS', 7),          // archive kept, then the file is pruned
        // ADR-974.8 (P1c-5.9) — retrieving an archive : one-time ticket, simultaneous streams (provisional limits, to be
        // confronted with the PHP-FPM pool : each stream holds a worker for its whole transfer)
        'download' => [
            'ticket_ttl' => 60,      // seconds a download ticket stays valid (consumed once)
            'per_export' => (int) env('COMPANY_EXPORT_STREAMS_PER_EXPORT', 2),
            'per_company' => (int) env('COMPANY_EXPORT_STREAMS_PER_COMPANY', 4),
            'global' => (int) env('COMPANY_EXPORT_STREAMS_GLOBAL', 16),
            'stale_seconds' => 300,  // a stream not refreshed for that long is the trace of a dead process : reclaimed
            'retry_after' => 30,
        ],
        'max_document_bytes' => (int) env('COMPANY_EXPORT_MAX_DOCUMENT_BYTES', 500 * 1024 * 1024), // documents beyond → listed as excluded
        'cooldown_minutes' => (int) env('COMPANY_EXPORT_COOLDOWN_MINUTES', 10), // one new request per company per window
        // ADR-974.2 (P1c-5.4b) — possession of a build : lease, renewal cadence (cooperative checkpoints, SQL at most this
        // often) and the attempt's own deadline (declares its failure itself before the worker's 1800 s timeout kills it)
        'lease_seconds' => (int) env('COMPANY_EXPORT_LEASE_SECONDS', 600),
        'lease_renew_seconds' => (int) env('COMPANY_EXPORT_LEASE_RENEW_SECONDS', 30),
        'deadline_seconds' => (int) env('COMPANY_EXPORT_DEADLINE_SECONDS', 1740),
        // ADR-974.4 (P1c-5.5) — volumes : a TARGET (uncompressed bytes added per volume ; the L benchmark is 390 MB in one
        // archive, so a typical company stays single-volume, v2) and ABSOLUTE limits : reaching one fails the build explicitly,
        // nothing is ever truncated. A new volume needs its target + the margin free on the export disk and the temp directory.
        'volume_target_bytes' => (int) env('COMPANY_EXPORT_VOLUME_TARGET_BYTES', 1024 ** 3),
        'max_volumes' => (int) env('COMPANY_EXPORT_MAX_VOLUMES', 100),
        'max_total_bytes' => (int) env('COMPANY_EXPORT_MAX_TOTAL_BYTES', 100 * 1024 ** 3),
        'disk_margin_bytes' => (int) env('COMPANY_EXPORT_DISK_MARGIN_BYTES', 2 * 1024 ** 3),
        // ADR-974.4 — one generation per MACHINE (every environment sharing the disk) : a flock on this file — outside any
        // release directory, never deleted ; empty = storage/app/locks (shared storage, stable across releases). A delivery
        // finding it held is replaced by one delayed delivery (retry + jitter seconds), never failed for waiting.
        'machine_lock' => env('COMPANY_EXPORT_MACHINE_LOCK'),
        // ADR-974.5 (P1c-5.6) — recovery after interruption : at most max_attempts generations per request (a temporary failure
        // — abandoned build, lost delivery, database connection, disk short of space — re-queues after retry_delays[n] + jitter
        // seconds ; a definitive one fails at once). Every new attempt regenerates everything.
        'max_attempts' => (int) env('COMPANY_EXPORT_MAX_ATTEMPTS', 3),
        'retry_delays' => [120, 600],
        'retry_jitter_seconds' => (int) env('COMPANY_EXPORT_RETRY_JITTER_SECONDS', 30),
        // ADR-974.6 (P1c-5.7) — secure cleanup, run by company-exports:reconcile (one engine) : bounded per pass (directories
        // inspected per physical sweep, seconds of physical work) ; a directory younger than min_age_seconds is never removed ;
        // a real failure is retried after a capped progressive delay and reported after report_after_failures ; an unsafe
        // finding is reported at once and kept.
        'cleanup' => [
            'batch' => (int) env('COMPANY_EXPORT_CLEANUP_BATCH', 200),
            'sweep_directories' => (int) env('COMPANY_EXPORT_CLEANUP_SWEEP_DIRECTORIES', 200),
            'max_seconds' => (int) env('COMPANY_EXPORT_CLEANUP_MAX_SECONDS', 60),
            'min_age_seconds' => (int) env('COMPANY_EXPORT_CLEANUP_MIN_AGE_SECONDS', 3600),
            'report_after_failures' => 3,
            'retry_base_seconds' => 300,
            'retry_cap_seconds' => 21600,
        ],
        'lock_retry_seconds' => (int) env('COMPANY_EXPORT_LOCK_RETRY_SECONDS', 45),
        'lock_retry_jitter_seconds' => (int) env('COMPANY_EXPORT_LOCK_RETRY_JITTER_SECONDS', 15),
    ],
    // ADR-846 (M8.1) — exceptional export started from Platform when the owner is unavailable. The request / double
    // approval / audit path exists, but EXECUTION stays OFF until the way a representative's authority is verified
    // (identity + mandate) is validated : approving then answers 409 and nothing is built.
    'exceptional_export' => [
        'enabled' => (bool) env('COMPANY_EXCEPTIONAL_EXPORT_ENABLED', false),
        'min_justification_chars' => 30,
    ],
    // P4-a (D-P4-1) — after the effective end of a contract, the recovery window (history readable, extraction) ; a Market
    // may set its own (markets.recovery_window_days). The deadline is frozen on each closure when it opens.
    'closure' => [
        'recovery_window_days' => 30,
        'ending_reminder_days' => [30, 7, 1],   // D-P4-3 : before the end of the contract
        'recovery_reminder_days' => [7, 1],     // D-P4-3 : before the recovery window closes
    ],
    'retention' => [
        'markets' => [],
    ],
];
