<?php

namespace App\Core\Devices;

use App\Core\Devices\Models\DevicePairing;
use App\Core\Devices\Models\DeviceSession;
use App\Core\Devices\Models\DeviceToken;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * ADR-967.3 — retention of device technical data (devices:prune, daily). Devices themselves are never purged : an
 * identity stays as an audit anchor ; audit logs follow the Platform policy.
 *
 *   pairings  : expired for more than pairings_days (7)
 *   tokens    : by FAMILY. A live family (one usable refresh token) is never touched, so a late reuse stays detectable.
 *               A family is purged tokens_days (30) after it closed (its last token revoked or expired) or after its
 *               absolute expiry.
 *   sessions  : ended for more than sessions_days (180)
 *
 * Batches of 1 000. Eligibility is re-checked at deletion, under the lock of the family's rows (the rows a rotation
 * locks) : a family with a usable refresh token is left alone. Dry run : counts only.
 */
final class DeviceRetention
{
    private const BATCH = 1000;

    /** @return array{pairings: int, tokens: int, sessions: int} rows deleted (or that would be, in dry run) */
    public function purge(bool $dryRun = false): array
    {
        $r = config('devices.retention');
        $now = now();
        $tokenCut = $now->copy()->subDays((int) $r['tokens_days']);

        $pairings = $this->inBatches(
            fn () => DevicePairing::query()->where('expires_at', '<', $now->copy()->subDays((int) $r['pairings_days'])),
            $dryRun);

        $sessions = $this->inBatches(
            fn () => DeviceSession::query()->whereNotNull('ended_at')->where('ended_at', '<', $now->copy()->subDays((int) $r['sessions_days'])),
            $dryRun);

        $tokens = 0;
        foreach ($this->closedFamilies($tokenCut)->chunk(self::BATCH) as $families) {
            $tokens += $dryRun
                ? DeviceToken::query()->whereIn('family_id', $families->all())->count()
                : DB::transaction(function () use ($families) {
                    // re-checked at deletion, under lock (same rows a rotation locks) ; MySQL refuses a DELETE whose
                    // sub-query reads the same table, hence the check in PHP on the locked rows
                    $rows = DeviceToken::query()->whereIn('family_id', $families->all())->lockForUpdate()->get(['family_id', 'type', 'revoked_at', 'used_at', 'expires_at', 'family_expires_at']);
                    $live = $rows->filter(fn ($t) => $t->type === DeviceToken::REFRESH && $t->revoked_at === null && $t->used_at === null
                        && $t->expires_at->isFuture() && ($t->family_expires_at === null || $t->family_expires_at->isFuture()))->pluck('family_id')->unique();
                    $dead = $families->diff($live)->values()->all();

                    return $dead === [] ? 0 : DeviceToken::query()->whereIn('family_id', $dead)->delete();
                });
        }

        return ['pairings' => $pairings, 'tokens' => $tokens, 'sessions' => $sessions];
    }

    /** Families with no usable refresh token, closed (last revocation / expiry) or absolutely expired before $cut. */
    private function closedFamilies($cut): \Illuminate\Support\Collection
    {
        return DB::table('platform_device_tokens as t')
            ->whereNotExists(fn (Builder $live) => self::liveRefresh($live, now(), 't.family_id'))
            ->groupBy('t.family_id')
            ->havingRaw('MAX(COALESCE(t.revoked_at, t.expires_at)) < ? OR MAX(t.family_expires_at) < ?', [$cut, $cut])
            ->pluck('t.family_id');
    }

    /** A usable refresh token of the same family as the outer row. */
    private static function liveRefresh(Builder $q, $now, string $outerFamily): void
    {
        $q->select(DB::raw(1))->from('platform_device_tokens as l')
            ->whereColumn('l.family_id', $outerFamily)
            ->where('l.type', DeviceToken::REFRESH)->whereNull('l.revoked_at')->whereNull('l.used_at')
            ->where('l.expires_at', '>', $now)
            ->where(fn ($f) => $f->whereNull('l.family_expires_at')->orWhere('l.family_expires_at', '>', $now));
    }

    private function inBatches(callable $query, bool $dryRun): int
    {
        if ($dryRun) {
            return $query()->count();
        }
        $deleted = 0;
        do {
            $ids = $query()->orderBy('id')->limit(self::BATCH)->pluck('id');
            $n = $ids->isEmpty() ? 0 : $query()->whereIn('id', $ids)->delete();        // condition re-applied at deletion (own column only)
            $deleted += $n;
        } while ($n === self::BATCH);

        return $deleted;
    }
}
