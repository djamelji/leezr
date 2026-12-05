<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * ADR-934.10 — the preset bootstraps of 2026-12-10 → 12 run the CURRENT preset code, which needs the final
 * `jobdomain_preset_links` schema (`condition_key`, 2026_12_31_000013). On a database that receives the whole chain in
 * one run (PROD), they defer themselves ; they are replayed HERE, once the schema is complete — but only when they were
 * applied in THIS run (same batch), so a database that ran them before (DEV) is never touched again (administered
 * configurations preserved). Each bootstrap is idempotent.
 */
return new class extends Migration
{
    private const DEFERRED = [
        '2026_12_10_000001_bootstrap_jobdomain_catalog_presets',
        '2026_12_10_000004_library_structured_address',
        '2026_12_11_000001_bootstrap_planning_presets',
        '2026_12_12_000001_logistics_rbac_preset_least_privilege',
    ];

    public function up(): void
    {
        $batch = DB::table('migrations')->max('batch');
        foreach (self::DEFERRED as $name) {
            if ((int) DB::table('migrations')->where('migration', $name)->value('batch') !== (int) $batch) {
                continue;
            }
            (require database_path("migrations/{$name}.php"))->up();
        }
    }

    public function down(): void {}
};
