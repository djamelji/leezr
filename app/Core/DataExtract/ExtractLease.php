<?php

namespace App\Core\DataExtract;

use Illuminate\Support\Facades\DB;

/**
 * ADR-974.2 (P1c-5.4b) — the possession of one build attempt : its fencing token (attempt), its unique identity (owner)
 * and its lease on the export row. checkpoint() is cheap and called often by the engine (before a dataset, every 1 000
 * CSV rows, per stream chunk, per document, around the archive close, before publication) : it costs an in-memory clock
 * comparison, and an SQL renewal only once every « renew » seconds. The renewal only extends a lease that is STILL
 * this attempt's AND not expired : an expired lease is never revived — the attempt stops (LeaseLost).
 * The attempt's own deadline is measured on the MONOTONIC clock (an adjusted system clock cannot extend it) ; the
 * persisted instants stay UTC (app clock, one machine — no guarantee across machines with diverging clocks).
 * A blocking call (libzip close, a large copy) cannot be interrupted : the checkpoints before and after it, and the
 * fenced publication (lease still valid at the very UPDATE), make an expiry during it forbid any late publication.
 */
final class ExtractLease
{
    public int $renewals = 0;

    private float $startedAt;

    private float $confirmedAt;

    public function __construct(
        public readonly int $exportId,
        public readonly int $attempt,
        public readonly string $owner,
        private readonly int $leaseSeconds,
        private readonly int $renewSeconds,
        private readonly int $deadlineSeconds,
    ) {
        $this->startedAt = $this->confirmedAt = self::monotonic();
    }

    /** a new, unique attempt identity (never a reusable process identity) */
    public static function newOwner(): string
    {
        return substr(gethostname() ?: 'host', 0, 40).':'.getmypid().':'.bin2hex(random_bytes(16));
    }

    /** @throws LeaseLost|LeaseDeadline */
    public function checkpoint(): void
    {
        $now = self::monotonic();
        if ($now - $this->startedAt >= $this->deadlineSeconds) {
            throw new LeaseDeadline('extract attempt deadline reached');
        }
        if ($now - $this->confirmedAt >= $this->leaseSeconds) {
            throw new LeaseLost('lease expired locally'); // not confirmed for a whole lease : never revived
        }
        if ($now - $this->confirmedAt >= $this->renewSeconds) {
            $this->renew();
        }
    }

    /** @throws LeaseLost */
    public function renew(): void
    {
        $at = now();
        $held = fn () => DB::table('company_data_exports')->where('id', $this->exportId)->where('status', 'running')
            ->where('attempt', $this->attempt)->where('lease_owner', $this->owner)->where('lease_expires_at', '>', $at);
        $renewed = $held()->update(['lease_expires_at' => $at->copy()->addSeconds($this->leaseSeconds), 'last_heartbeat_at' => $at]);
        // MySQL counts CHANGED rows : a renewal within the same second writes identical values and reports 0 — the same
        // conditions, read back, tell a held lease from a lost one
        if ($renewed !== 1 && ! $held()->exists()) {
            throw new LeaseLost('lease no longer held');
        }
        $this->renewals++;
        $this->confirmedAt = self::monotonic();
    }

    private static function monotonic(): float
    {
        return hrtime(true) / 1e9;
    }
}
