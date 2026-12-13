<?php

namespace App\Modules\Platform\LiveCockpit\Live;

use App\Core\Live\Platform\PlatformLiveEvent;
use App\Core\Live\Platform\PlatformLiveEvents;

/**
 * LC-2 (ADR-967.10) — the authorised read of the Platform journal, shared by the operator API and the device API.
 *
 *  - no cursor : nothing is replayed, the reader starts at the current head (a screen that connects never celebrates
 *    yesterday's payment) ;
 *  - cursor : the facts after it that THIS reader may see NOW (the filter is evaluated at read time : a withdrawn right
 *    or metric hides the facts at once, whatever the transport) ;
 *  - unreadable cursor, cursor beyond the head, or facts purged since (retention) → `resync_required` : the reader
 *    reloads its values and restarts from the returned cursor ;
 *  - the cursor advances over the facts filtered out too, so a reader never loops on what it may not see.
 * The dedup key and internal ids never leave the server (toWire).
 */
final class CockpitEventFeed
{
    public const PAGE = 100;

    /**
     * @param  callable(PlatformLiveEvent): bool  $visible
     * @param  (callable(PlatformLiveEvent): ?array)|null  $details  what THIS reader may read about the fact, computed now
     * @return array{events: array<int, array<string, mixed>>, cursor: string, has_more: bool, resync_required: bool}
     */
    public function read(?string $cursor, callable $visible, ?callable $details = null): array
    {
        $head = PlatformLiveEvents::head();
        $since = PlatformLiveEvents::seqFromCursor($cursor);
        if ($since === null) {
            return $this->page([], $head, false, false);
        }
        if ($since < 0 || $since > $head || $this->purgedAfter($since)) {
            return $this->page([], $head, false, true);
        }

        $rows = PlatformLiveEvent::query()->whereNotNull('seq')->where('seq', '>', $since)->orderBy('seq')->limit(self::PAGE + 1)->get();
        $hasMore = $rows->count() > self::PAGE;
        $rows = $rows->take(self::PAGE);
        $last = $rows->last()?->seq ?? $since;

        $wire = function (PlatformLiveEvent $e) use ($details): array {
            $w = $e->toWire();
            if ($details !== null && ($d = $details($e)) !== null && $d !== []) {
                $w['details'] = $d;
            }

            return $w;
        };

        return $this->page($rows->filter($visible)->map($wire)->values()->all(), $last, $hasMore, false);
    }

    /** A fact after $since was purged (retention) : the reader missed something it cannot read any more. */
    private function purgedAfter(int $since): bool
    {
        $oldest = PlatformLiveEvent::query()->whereNotNull('seq')->min('seq');

        return $since < PlatformLiveEvents::head() && ($oldest === null || (int) $oldest > $since + 1);
    }

    private function page(array $events, int $seq, bool $hasMore, bool $resync): array
    {
        return ['events' => $events, 'cursor' => PlatformLiveEvents::cursor($seq), 'has_more' => $hasMore, 'resync_required' => $resync];
    }
}
