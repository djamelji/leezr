<?php

namespace App\Core\Live\Platform;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * LC-2 (ADR-967.10) — the Platform live journal, generic infrastructure (no business here : the facts are produced by
 * modules, which call record() from their own hooks).
 *
 *  1. record()  — INSIDE the business transaction : a pending row (no seq). Rolled back with the business change.
 *                 Same dedup_key twice → ignored (a fact is journaled once, whatever the number of writers).
 *  2. after commit — sequence() : one short transaction locks the single sequence row and numbers the pending rows in
 *                 insertion order. Numbers become visible only once this transaction commits, so a reader never sees
 *                 n+1 before n (DM-0 §10 : not holding a global lock during business transactions).
 *  3. dispatch() — every registered consumer (the cockpit invalidates its metrics and sends its signal) ; marked
 *                 dispatched when all succeeded. A crash between 1 and 3 is recovered by the sweeper (dispatchPending).
 */
final class PlatformLiveEvents
{
    /** @var array<int, callable(PlatformLiveEvent): void> */
    private static array $consumers = [];

    /** @param callable(PlatformLiveEvent): void $consumer */
    public static function consume(string $key, callable $consumer): void
    {
        self::$consumers[$key] = $consumer;
    }

    /**
     * @param  string[]  $metricKeys  metrics invalidated by the fact (also : a device reads the fact if granted one)
     * @param  array<string, scalar|null>  $payload  minimal, no personal data
     */
    public static function record(string $type, string $dedupKey, string $priority, ?string $requiredPermission, array $metricKeys, array $payload = [], $occurredAt = null): void
    {
        if (! in_array($priority, PlatformLiveEvent::PRIORITIES, true)) {
            throw new \InvalidArgumentException("Unknown live priority [$priority].");
        }
        DB::table('platform_live_events')->insertOrIgnore([
            'uuid' => (string) Str::uuid(), 'type' => $type, 'priority' => $priority, 'dedup_key' => mb_substr($dedupKey, 0, 160),
            'required_permission' => $requiredPermission, 'metric_keys' => json_encode(array_values(array_unique($metricKeys))),
            'payload' => $payload === [] ? null : json_encode($payload), 'occurred_at' => ($occurredAt ?? now())->format('Y-m-d H:i:s.v'), 'created_at' => now(),
        ]);

        // after THIS transaction commits (immediately when there is none) ; discarded with a rollback. One callback per
        // fact : the first flush numbers and dispatches everything, the next ones find nothing to do.
        DB::afterCommit(fn () => self::flush());
    }

    /** After commit : number then dispatch. Never breaks the request (the sweeper retries). */
    public static function flush(): void
    {
        try {
            self::sequence();
            self::dispatchPending();
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** Number the committed pending rows, in insertion order, under the single sequence lock. */
    public static function sequence(int $limit = 500): int
    {
        return DB::transaction(function () use ($limit) {
            DB::table('platform_live_sequence')->insertOrIgnore(['id' => 1, 'last_seq' => 0]);
            $last = (int) DB::table('platform_live_sequence')->where('id', 1)->lockForUpdate()->value('last_seq');
            $pending = DB::table('platform_live_events')->whereNull('seq')->orderBy('id')->limit($limit)->pluck('id');
            foreach ($pending as $id) {
                DB::table('platform_live_events')->where('id', $id)->whereNull('seq')->update(['seq' => ++$last, 'sequenced_at' => now()->format('Y-m-d H:i:s.v')]);
            }
            DB::table('platform_live_sequence')->where('id', 1)->update(['last_seq' => $last]);

            return $pending->count();
        });
    }

    /** Dispatch the numbered, not yet dispatched facts in order. */
    public static function dispatchPending(int $limit = 500): int
    {
        $events = PlatformLiveEvent::query()->whereNotNull('seq')->whereNull('dispatched_at')->orderBy('seq')->limit($limit)->get();
        foreach ($events as $event) {
            $ok = true;
            foreach (self::$consumers as $consumer) {
                try {
                    $consumer($event);
                } catch (\Throwable $e) {
                    $ok = false;
                    report($e);
                }
            }
            if ($ok) {
                PlatformLiveEvent::query()->whereKey($event->id)->whereNull('dispatched_at')->update(['dispatched_at' => now()->format('Y-m-d H:i:s.v')]);
            }
        }

        return $events->count();
    }

    /** Last number given (0 when nothing happened yet). */
    public static function head(): int
    {
        return (int) (DB::table('platform_live_sequence')->where('id', 1)->value('last_seq') ?? 0);
    }

    /** Opaque cursor : the reader never builds or compares it (DM-0 §10). */
    public static function cursor(int $seq): string
    {
        return rtrim(strtr(base64_encode('plv1:'.$seq), '+/', '-_'), '=');
    }

    public static function seqFromCursor(?string $cursor): ?int
    {
        if ($cursor === null || $cursor === '') {
            return null;
        }
        $raw = base64_decode(strtr($cursor, '-_', '+/'), true);

        return ($raw !== false && preg_match('/^plv1:(\d{1,18})$/', $raw, $m)) ? (int) $m[1] : -1; // -1 : unreadable → resync
    }
}
