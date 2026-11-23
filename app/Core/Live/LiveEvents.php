<?php

namespace App\Core\Live;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * ADR-868 — records domain events into the outbox. Call it INSIDE the business transaction: the event exists only
 * if the change is committed. The per-company sequence is incremented under a row lock (total order per company);
 * after commit the dispatcher fans the event out to every registered consumer (realtime, notifications, webhooks…).
 *
 * Audience (who may learn that something changed):
 *   ['all' => true]                       every active member of the company
 *   ['permission' => 'workforce.view']    members holding that company permission
 *   ['users' => [ids]]                    explicit users
 *   ['scope' => 'employee', 'id' => 12, 'permission' => 'workforce.view', 'self' => true]
 *                                         resolved by the module registered for that scope (data perimeter)
 */
final class LiveEvents
{
    /** @var array<int, true> companies with events to dispatch after commit */
    private static array $pending = [];

    private static ?string $originOverride = null;

    public static function record(int $companyId, string $type, ?string $resourceType, string|int|null $resourceId, ?int $version, array $audience, array $payload = [], ?string $origin = null): DomainEvent
    {
        $write = function () use ($companyId, $type, $resourceType, $resourceId, $version, $audience, $payload, $origin) {
            DB::table('company_event_sequences')->insertOrIgnore(['company_id' => $companyId, 'last_seq' => 0]);
            $row = DB::table('company_event_sequences')->where('company_id', $companyId)->lockForUpdate()->first();
            $seq = (int) $row->last_seq + 1;
            DB::table('company_event_sequences')->where('company_id', $companyId)->update(['last_seq' => $seq]);

            return DomainEvent::create([
                'uuid' => (string) Str::uuid(), 'company_id' => $companyId, 'seq' => $seq, 'type' => $type,
                'resource_type' => $resourceType, 'resource_id' => $resourceId !== null ? (string) $resourceId : null,
                'version' => $version, 'origin' => $origin ?? self::currentOrigin(), 'audience' => $audience,
                'payload' => $payload ?: null, 'occurred_at' => now(),
            ]);
        };
        $event = DB::transactionLevel() > 0 ? $write() : DB::transaction($write);

        self::$pending[$companyId] = true;
        DB::afterCommit(fn () => self::flushPending());

        return $event;
    }

    /** Run $fn with a given origin (connector, AI, API client, system task). */
    public static function as(string $origin, callable $fn): mixed
    {
        $previous = self::$originOverride;
        self::$originOverride = $origin;
        try {
            return $fn();
        } finally {
            self::$originOverride = $previous;
        }
    }

    public static function currentOrigin(): string
    {
        if (self::$originOverride) {
            return self::$originOverride;
        }
        $id = auth()->id();

        return $id ? 'user:'.$id : 'system';
    }

    /** Last sequence of a company (0 when nothing happened yet). */
    public static function head(int $companyId): int
    {
        return (int) (DB::table('company_event_sequences')->where('company_id', $companyId)->value('last_seq') ?? 0);
    }

    public static function flushPending(): void
    {
        $companies = array_keys(self::$pending);
        self::$pending = [];
        foreach ($companies as $companyId) {
            try {
                app(LiveDispatcher::class)->dispatchCompany($companyId);
            } catch (\Throwable $e) {
                // never break the request: the outbox sweeper (live:dispatch-pending) retries
                report($e);
            }
        }
    }
}
