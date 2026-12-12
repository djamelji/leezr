<?php

namespace App\Core\Queue;

/**
 * ADR-973 — the single declaration of WHERE every asynchronous job runs : queue name → connection PROFILE.
 *
 * Why profiles : the database (and redis) queue reclaims a reserved job after the CONNECTION's `retry_after`, whatever
 * the job's own `$timeout`. A job allowed to run longer than that is handed to a second worker while the first still
 * runs (double execution) — or, with `$tries = 1`, marked failed while it is running. So a job's effective timeout,
 * plus a safety margin, must stay below the retry_after of the connection its worker pops with. Jobs are grouped by
 * execution profile (not one connection per module) :
 *  - `database`         short work (≤ worker timeout 60 s) — the default connection, unchanged ;
 *  - `database-long`    work up to 5 min (AI analysis, on-demand scheduled tasks, billing batches) ;
 *  - `database-exports` company data extraction, up to 30 min, its own worker (never blocks billing, mails, AI).
 *
 * The profiles apply when the default connection is the database driver (DEV and PROD, see .env.example). Under any
 * other default (sync in tests, a future redis) routing keeps the default connection : the invariant test documents
 * that a non-database default must bring its own profiles before going live.
 *
 * Every job routes itself through RoutesQueue::routeTo() — never a bare onQueue() — and every worker (deploy units,
 * prepared templates, the DEV runner) pops a queue with the connection declared here. `QueueTopologyInspector` proves
 * both, structurally, in `Adr973QueueTopologyTest`.
 */
final class QueueTopology
{
    /** Seconds kept between a job's effective timeout and the retry_after of its connection (I/O, shutdown). */
    public const MARGIN_SECONDS = 15;

    /** queue name => connection profile. */
    public const QUEUES = [
        'default' => 'database',
        'ai' => 'database-long',
        'long' => 'database-long',
        'billing' => 'database-long',
        'billing-slow' => 'database-long',
        'exports' => 'database-exports',
        'p0d2-proof' => 'database',
    ];

    /** Queues processed by an in-process worker of a proof command, never by a deployed worker. */
    public const PROOF_QUEUES = ['p0d2-proof'];

    /** Connection a job of this queue must be dispatched on — null keeps the default (non-database default driver). */
    public static function connectionFor(string $queue): ?string
    {
        if (! isset(self::QUEUES[$queue])) {
            throw new \InvalidArgumentException("Queue « {$queue} » is not declared in QueueTopology::QUEUES (ADR-973).");
        }
        $default = (string) config('queue.default');

        return config("queue.connections.{$default}.driver") === 'database' ? self::QUEUES[$queue] : null;
    }
}
