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
        // C2.3 — individual tracking modes (declared hours, regime-level policies, days on timesheets, workload reviews)
        'tracking_modes' => ['workforce_time_policy_assignments' => ['scope_key'], 'workforce_day_declarations' => ['worked_minutes', 'declared_by'],
            'workforce_timesheet_lines' => ['day_fraction'], 'workforce_timesheet_periods' => ['total_worked_days'], 'workforce_workload_reviews' => []],
        // Workforce finalisation Lot 1 — worker status, acts tracking, acts catalogue / rates / records
        // Lot 2 — complementary functions, function exercised on a shift
        'functions' => ['workforce_employee_functions' => [], 'workforce_shifts' => ['job_role_id']],
        // Lot 4 — contractual reference period / volume of a package
        'forfaits' => ['workforce_employment_contracts' => ['forfait_reference_start', 'forfait_hours_volume', 'forfait_hours_period']],
        // Finalisation 2 — absence type policies, the three dimensions of an absence, documents and history
        'absences' => ['workforce_leave_types' => ['justification_policy', 'archived_at'], 'workforce_leave_requests' => ['justification_status', 'stoppage'], 'workforce_absence_documents' => [], 'workforce_absence_events' => []],
        'acts' => ['workforce_employees' => ['worker_status'], 'workforce_time_policies' => ['acts_tracking'], 'workforce_act_types' => [], 'workforce_act_rates' => [], 'workforce_act_records' => []],
    ];

    /** @var array<string, bool> */
    private static array $memo = [];

    public static function ready(string $feature): bool
    {
        if (array_key_exists($feature, self::$memo)) {
            return self::$memo[$feature];
        }
        $key = self::key($feature);
        $cached = Cache::get($key);
        if ($cached !== null) {
            return $cached ? (self::$memo[$feature] = true) : false; // only READY is memoised (long-lived workers)
        }
        $missing = self::missing($feature);
        $ready = $missing === [];
        Cache::put($key, $ready, $ready ? 600 : 30);
        if (! $ready && Cache::add(self::key($feature, 'logged'), 1, 600)) {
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

    /**
     * C2.3 — the cache entry belongs to ONE database : two databases served from the same machine (an isolated recipe
     * clone and the local site) share the cache store, and a migrated clone must never tell a non-migrated site that its
     * schema is ready (that made every request touching the feature fail).
     */
    private static function key(string $feature, string $kind = 'ready'): string
    {
        $db = (string) \Illuminate\Support\Facades\DB::connection()->getDatabaseName();

        return 'schema_gate:'.($kind === 'logged' ? 'logged:' : '').md5($db).':'.$feature;
    }

    /** Tests only: forget the per-process memo and the cache entries. */
    public static function flush(): void
    {
        foreach (array_keys(self::FEATURES) as $feature) {
            Cache::forget(self::key($feature));
            Cache::forget(self::key($feature, 'logged'));
        }
        self::$memo = [];
    }
}
