<?php

namespace Tests\Feature;

use App\Core\Storage\StoredFileReferences;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * ADR-966.8 — the file reference registry names real tables and columns. A wrong name is skipped SILENTLY by
 * StoredFileReferences::count (it guards with hasTable) : the files of that table then look unreferenced to
 * storage:reconcile (orphans) and to release/retain. Found : « dsn_declarations » instead of workforce_dsn_declarations.
 */
class StoredFileReferencesSchemaTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_declared_source_exists(): void
    {
        foreach (StoredFileReferences::SOURCES as $source) {
            [$table, $column] = explode('.', $source);
            $this->assertTrue(Schema::hasTable($table) && Schema::hasColumn($table, $column), "$source : no such table or column");
        }
        foreach (StoredFileReferences::JSON_SOURCES as $table => $column) {
            $this->assertTrue(Schema::hasTable($table) && Schema::hasColumn($table, $column), "$table.$column : no such table or column");
        }
    }

    public function test_a_dsn_file_is_referenced(): void
    {
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        \App\Core\Modules\ModuleRegistry::sync();
        \App\Core\Markets\MarketRegistry::sync();
        \App\Core\Plans\PlanRegistry::sync();
        $company = \App\Core\Models\Company::forceCreate(['name' => 'DSN', 'slug' => 'dsn', 'plan_key' => 'pro', 'jobdomain_key' => 'logistique', 'market_key' => 'FR']);
        $run = DB::table('workforce_payroll_runs')->insertGetId(['company_id' => $company->id, 'period_start' => '2026-02-01', 'period_end' => '2026-02-28', 'currency' => 'EUR', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('workforce_dsn_declarations')->insert(['company_id' => $company->id, 'payroll_run_id' => $run, 'period_month' => '2026-02',
            'file_path' => "workforce/dsn/{$company->id}/dsn-2026-02.txt", 'technical_receipt_path' => "workforce/dsn/{$company->id}/receipts/technical-1.json", 'created_at' => now(), 'updated_at' => now()]);
        $this->assertSame(1, StoredFileReferences::count("workforce/dsn/{$company->id}/dsn-2026-02.txt"));
        $this->assertSame(1, StoredFileReferences::count("workforce/dsn/{$company->id}/receipts/technical-1.json"));
    }
}
