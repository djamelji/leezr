<?php

namespace Tests\Feature;

use App\Company\RBAC\CompanyPermissionCatalog;
use App\Core\DataExport\CompanyDataExport;
use App\Core\Fields\FieldDefinitionCatalog;
use App\Core\Markets\MarketRegistry;
use App\Core\Models\Company;
use App\Core\Models\User;
use App\Core\Modules\ModuleRegistry;
use App\Core\Plans\PlanRegistry;
use App\Modules\Core\DataExport\CompanyDataExportBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ArchiveText;
use Tests\Support\ExtractContract;
use Tests\TestCase;
use ZipArchive;

/**
 * ADR-981 (lot E) — the company archive keeps the whole DSN history : every declaration of a run, replaced ones included,
 * with its own status, rejection, references and files, and the replacement link as an archive reference ; the technical
 * uniqueness key never leaves ; the declared content stays behind its own double right (dsn_snapshots). Fictive data.
 */
class Adr981DsnHistoryArchiveTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $owner;

    /** @var list<int> oldest first */
    private array $chain = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        ModuleRegistry::sync();
        MarketRegistry::sync();
        PlanRegistry::sync();
        FieldDefinitionCatalog::sync();
        CompanyPermissionCatalog::sync();
        Storage::fake('local');
        $at = ['created_at' => now(), 'updated_at' => now()];
        $c = $this->company = Company::create(['name' => 'Historique DSN', 'slug' => 'h981', 'plan_key' => 'pro', 'jobdomain_key' => 'logistique', 'market_key' => 'FR']);
        $this->owner = User::factory()->create(['first_name' => 'Paula', 'last_name' => 'Gérante']);
        $c->memberships()->create(['user_id' => $this->owner->id, 'role' => 'owner']);
        $run = DB::table('workforce_payroll_runs')->insertGetId(['company_id' => $c->id, 'period_start' => '2026-02-01', 'period_end' => '2026-02-28', 'currency' => 'EUR',
            'status' => 'validated', 'total_gross_cents' => 1] + $at);
        // a run declared three times : rejected, retried and rejected again, then regenerated (the current one)
        foreach ([['rejected', 'BAN_FORMAT', 'Bloc S21 invalide'], ['rejected', 'BAN_SIRET', 'SIRET inconnu'], ['validated', null, null]] as $i => [$status, $code, $message]) {
            $file = "workforce/dsn/{$c->id}/dsn_h981_{$i}.dsn";
            Storage::disk('local')->put($file, "S10.G00.00.001,'h981-{$i}'");
            $receipt = $status === 'rejected' ? "workforce/dsn/returns/{$c->id}/ban_{$i}.xml" : null;
            $receipt && Storage::disk('local')->put($receipt, "<ban>{$i}</ban>");
            $id = DB::table('workforce_dsn_declarations')->insertGetId(['company_id' => $c->id, 'payroll_run_id' => $run, 'declaration_type' => 'monthly',
                'period_month' => '2026-02', 'status' => $status, 'file_path' => $file, 'payload_hash' => hash('sha256', "S10.G00.00.001,'h981-{$i}'"),
                'payload_snapshot' => json_encode(['declaration_type' => 'monthly', 'nature' => '01', 'payroll_run_id' => $run, 'employees_count' => 0, 'employees' => []]),
                'submission_reference' => $status === 'rejected' ? "NE-H981-{$i}" : null, 'submitted_at' => $status === 'rejected' ? now() : null,
                'gateway_status' => $status === 'rejected' ? 'ban_rejected' : null, 'gateway_error_code' => $code, 'gateway_error_message' => $message,
                'business_report_path' => $receipt, 'supersedes_id' => $this->chain === [] ? null : end($this->chain)] + $at);
            if ($status === 'rejected') {
                DB::table('workforce_dsn_declarations')->where('id', $id)->update(['superseded_at' => now()->addMinutes($i + 1)]);
            }
            $this->chain[] = $id;
        }
    }

    public function test_the_archive_keeps_every_declaration_of_the_run_with_its_own_proof_and_the_replacement_link(): void
    {
        config(['data_extract.exposure' => ['workforce_payroll:payroll' => ['decision' => 'owner, test'], 'workforce_payroll:dsn' => ['decision' => 'owner, test']]]);
        $f = $this->archive();

        $manifest = json_decode($f['manifest.json'], true);
        $dataset = collect($manifest['datasets'])->firstWhere('key', 'workforce_payroll:dsn');
        $this->assertSame(2, $dataset['schema_version'], 'two columns added at the end');
        $header = ExtractContract::rows($f['workforce/payroll/dsn_declarations.csv'])[0];
        $columns = array_column(collect($dataset['files'])->firstWhere('path', 'workforce/payroll/dsn_declarations.csv')['columns'], 'key');
        $this->assertSame(['supersedes_declaration_id', 'superseded_at'], array_slice($columns, -2), 'at the end : a reader of schema 1 reads the same columns');
        $this->assertCount(count($columns), $header);

        $rows = collect($this->keyed($f, 'workforce/payroll/dsn_declarations.csv'))->keyBy('declaration_id');
        $this->assertSame(array_map('strval', $this->chain), $rows->keys()->map(fn ($k) => (string) $k)->all(), 'the three declarations, replaced ones included');
        [$a, $b, $c] = $this->chain;
        $this->assertSame(['', (string) $a, (string) $b], [$rows[$a]['supersedes_declaration_id'], $rows[$b]['supersedes_declaration_id'], $rows[$c]['supersedes_declaration_id']]);
        $this->assertNotSame('', $rows[$a]['superseded_at']);
        $this->assertNotSame('', $rows[$b]['superseded_at']);
        $this->assertSame('', $rows[$c]['superseded_at'], 'the current one');
        $this->assertSame(['rejected', 'rejected', 'validated'], [$rows[$a]['status'], $rows[$b]['status'], $rows[$c]['status']], 'each keeps its business status');
        $this->assertSame(['BAN_FORMAT', 'BAN_SIRET'], [$rows[$a]['gateway_error_code'], $rows[$b]['gateway_error_code']]);
        $this->assertSame(['NE-H981-0', 'NE-H981-1'], [$rows[$a]['submission_reference'], $rows[$b]['submission_reference']]);
        foreach ([$a, $b, $c] as $id) {
            $this->assertArrayHasKey($rows[$id]['declaration_file'], $f, "declaration #$id : its own file");
        }
        foreach ([$a, $b] as $id) {
            $this->assertArrayHasKey($rows[$id]['business_report_file'], $f, "declaration #$id : its rejection report");
        }

        $this->assertStringNotContainsString('current_run_key', $f['workforce/payroll/dsn_declarations.csv']);
        $this->assertArrayNotHasKey('workforce/payroll/dsn_snapshots.csv', $f, 'the declared content keeps its own double right');
    }

    public function test_with_both_rights_the_declared_content_of_every_declaration_follows(): void
    {
        config(['data_extract.exposure' => ['workforce_payroll:payroll' => ['decision' => 'owner, test'], 'workforce_payroll:dsn' => ['decision' => 'owner, test'],
            'workforce_payroll:dsn_snapshots' => ['decision' => 'owner, test']]]);
        $f = $this->archive();
        $ids = array_column($this->keyed($f, 'workforce/payroll/dsn_snapshots.csv'), 'declaration_id');
        $this->assertEqualsCanonicalizing(array_map('strval', $this->chain), array_map('strval', $ids));
        $this->assertStringNotContainsString('current_run_key', ArchiveText::of($f));
    }

    public function test_m_d2_a_resolution_proof_without_antivirus_verdict_is_never_delivered(): void
    {
        config(['data_extract.exposure' => ['workforce_payroll:payroll' => ['decision' => 'owner, test'], 'workforce_payroll:dsn' => ['decision' => 'owner, test'],
            'workforce_payroll:dsn_returns' => ['decision' => 'owner, test'], 'workforce:dpae' => ['decision' => 'owner, test']]]);
        $c = $this->company->id;
        $employee = DB::table('workforce_employees')->insertGetId(['company_id' => $c, 'first_name' => 'Nadia', 'last_name' => 'Fictive', 'employee_number' => 'E-981',
            'status' => 'active', 'hire_date' => '2026-02-01', 'created_at' => now(), 'updated_at' => now()]);
        foreach (['scanned' => now(), 'unscanned' => null] as $name => $at) {
            Storage::disk('local')->put("workforce/dpae/{$c}/{$employee}/{$name}.pdf", "%PDF-1.4 dpae {$name}");
            DB::table('workforce_dpae_records')->insert(['company_id' => $c, 'employee_id' => $employee, 'declared_on' => '2026-01-30', 'reference' => "DPAE-{$name}",
                'proof_path' => "workforce/dpae/{$c}/{$employee}/{$name}.pdf", 'proof_scanned_at' => $at, 'proof_scan_engine' => $at ? 'simulated' : null,
                'actor_id' => $this->owner->id, 'created_at' => now()]);
        }
        foreach (['scanned' => now(), 'unscanned' => null] as $name => $at) {
            Storage::disk('local')->put("workforce/dsn/resolutions/{$c}/{$this->chain[2]}/{$name}.pdf", "%PDF-1.4 {$name}");
            DB::table('workforce_dsn_gateway_returns')->insert(['company_id' => $c, 'dsn_declaration_id' => $this->chain[2], 'kind' => 'resolution', 'source' => 'operator',
                'decision' => 'received', 'proof_path' => "workforce/dsn/resolutions/{$c}/{$this->chain[2]}/{$name}.pdf", 'proof_scanned_at' => $at,
                'proof_scan_engine' => $at ? 'simulated' : null, 'note' => "Résolution fictive {$name}", 'actor_id' => $this->owner->id, 'received_at' => now(), 'created_at' => now()]);
        }
        $f = $this->archive();
        $rows = collect($this->keyed($f, 'workforce/payroll/dsn_returns.csv'))->keyBy('note');
        $this->assertSame('included', $rows['Résolution fictive scanned']['proof_file_status']);
        $this->assertArrayHasKey($rows['Résolution fictive scanned']['proof_file'], $f);
        $this->assertSame(['excluded_by_policy', ''], [$rows['Résolution fictive unscanned']['proof_file_status'], $rows['Résolution fictive unscanned']['proof_file']]);
        $this->assertStringNotContainsString('unscanned.pdf', implode("\n", array_keys($f)), 'never in the archive');
        $dpae = collect($this->keyed($f, 'workforce/hr/dpae.csv'))->keyBy('reference');
        $this->assertSame(['included', 'E-981'], [$dpae['DPAE-scanned']['proof_file_status'], $dpae['DPAE-scanned']['employee']]);
        $this->assertArrayHasKey($dpae['DPAE-scanned']['proof_file'], $f);
        $this->assertSame(['excluded_by_policy', ''], [$dpae['DPAE-unscanned']['proof_file_status'], $dpae['DPAE-unscanned']['proof_file']]);
    }

    /** @return array<string, string> */
    private function archive(): array
    {
        $export = (new CompanyDataExport)->forceFill(['disk' => 'local', 'requested_by_user_id' => $this->owner->id]);
        $result = (new CompanyDataExportBuilder($this->company))->build($export);
        $zip = new ZipArchive;
        $zip->open(Storage::disk('local')->path($result['path']));
        $out = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $out[$zip->getNameIndex($i)] = $zip->getFromIndex($i);
        }
        ExtractContract::assertConforms($out);

        return $out;
    }

    /** @return list<array<string, string>> */
    private function keyed(array $f, string $path): array
    {
        $keys = [];
        foreach (json_decode($f['manifest.json'], true)['datasets'] as $d) {
            foreach ($d['files'] as $file) {
                if ($file['path'] === $path) {
                    $keys = array_column($file['columns'] ?? [], 'key');
                }
            }
        }
        $rows = ExtractContract::rows($f[$path]);
        array_shift($rows);

        return array_map(fn ($r) => array_combine($keys, $r), $rows);
    }
}
