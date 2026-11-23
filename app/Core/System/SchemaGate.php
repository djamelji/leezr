<?php

namespace App\Core\System;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-889 (Lot 0) — progressive upgrades: an EXISTING endpoint that reads a table introduced by a later migration must
 * not turn into a 500 while that migration is pending. It asks the gate, and when the schema is not ready it answers an
 * explicit, honest state (« mise à niveau en attente », HTTP 503 or a documented degraded field) — never invented data.
 * The pending state is logged once per feature and per 10 minutes so the operator knows exactly what to migrate.
 *
 * Readiness is cached 10 minutes once READY (a migrated schema does not go back); a NOT ready answer is cached
 * 30 seconds only, so `php artisan migrate` is picked up almost immediately.
 */
final class SchemaGate
{
    /** feature => [tables] or [table => [columns]] */
    public const FEATURES = [
        'live' => ['company_event_sequences' => [], 'domain_events' => [], 'workforce_shifts' => ['lock_version'], 'workforce_employees' => ['lock_version'], 'workforce_leave_requests' => ['lock_version']],
        'time_policies' => ['workforce_time_policies' => [], 'workforce_time_policy_assignments' => [], 'workforce_day_declarations' => []],
        'workforce_requests' => ['workforce_day_declarations' => [], 'workforce_expenses' => [], 'workforce_shift_swaps' => [], 'workforce_contract_amendments' => [], 'workforce_request_escalations' => []],
        'amendments' => ['workforce_contract_amendments' => []],
        'assistant' => ['ai_assistant_settings' => [], 'ai_tool_calls' => []],
    ];

    /** @var array<string, bool> */
    private static array $memo = [];

    public static function ready(string $feature): bool
    {
        if (array_key_exists($feature, self::$memo)) {
            return self::$memo[$feature];
        }
        $key = 'schema_gate:'.$feature;
        $cached = Cache::get($key);
        if ($cached !== null) {
            return $cached ? (self::$memo[$feature] = true) : false; // only READY is memoised (long-lived workers)
        }
        $missing = self::missing($feature);
        $ready = $missing === [];
        Cache::put($key, $ready, $ready ? 600 : 30);
        if (! $ready && Cache::add('schema_gate:logged:'.$feature, 1, 600)) {
            Log::warning('[schema] feature unavailable until pending migrations are applied', ['feature' => $feature, 'missing' => $missing]);
        }

        return $ready ? (self::$memo[$feature] = true) : false;
    }

    /** @return list<string> missing tables / table.column of a feature */
    public static function missing(string $feature): array
    {
        $out = [];
        foreach (self::FEATURES[$feature] ?? [] as $table => $columns) {
            if (! Schema::hasTable($table)) {
                $out[] = $table;

                continue;
            }
            foreach ($columns as $column) {
                if (! Schema::hasColumn($table, $column)) {
                    $out[] = $table.'.'.$column;
                }
            }
        }

        return $out;
    }

    /** The explicit 503 answered by an endpoint whose feature is not migrated yet. */
    public static function pendingResponse(string $feature): \Illuminate\Http\JsonResponse
    {
        return response()->json(['message' => __('system.schema_pending'), 'code' => 'schema_pending', 'feature' => $feature], 503);
    }

    /** Tests only: forget the per-process memo and the cache entries. */
    public static function flush(): void
    {
        foreach (array_keys(self::FEATURES) as $feature) {
            Cache::forget('schema_gate:'.$feature);
            Cache::forget('schema_gate:logged:'.$feature);
        }
        self::$memo = [];
    }
}
