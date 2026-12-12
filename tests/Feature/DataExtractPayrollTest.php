<?php

namespace Tests\Feature;

use App\Company\RBAC\CompanyPermission;
use App\Company\RBAC\CompanyPermissionCatalog;
use App\Company\RBAC\CompanyRole;
use App\Core\DataExport\CompanyDataExport;
use App\Core\Fields\FieldDefinitionCatalog;
use App\Core\Markets\MarketRegistry;
use App\Core\Models\Company;
use App\Core\Models\User;
use App\Core\Modules\ModuleRegistry;
use App\Core\Plans\PlanRegistry;
use App\Core\Workforce\Employee;
use App\Modules\Core\DataExport\CompanyDataExportBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;
use ZipArchive;

/**
 * P1b-7a (ADR-966.9) — payroll, DSN and payslip imports : CLOSED by default (nothing of them in the archive, declared
 * locked) ; once the owner's policy opens them, really exported for a recipient holding the permission — never a DSN
 * validation message (it copies the NIR), a calculation snapshot, a raw processing error, a foreign or altered file,
 * nor the twin's data ; a member lacking the permission gets them withheld, declared.
 */
class DataExtractPayrollTest extends TestCase
{
    use RefreshDatabase;

    private const OPEN = ['core.documents:documents' => ['decision' => 'historical'], 'workforce_payroll:payroll' => ['decision' => 'owner, test'],
        'workforce_payroll:dsn' => ['decision' => 'owner, test'], 'core.documents:payslip_imports' => ['decision' => 'owner, test']];

    private Company $company;

    private User $owner;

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
        Carbon::setTestNow(Carbon::parse('2026-03-16 10:00:00'));
        app()->setLocale('fr');
        [$this->company, $this->owner] = $this->seedCompany('Paie', 'EXP');
        $this->seedCompany('Jumelle', 'TWIN');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @return array{0: Company, 1: User} */
    private function seedCompany(string $name, string $m): array
    {
        $at = ['created_at' => now(), 'updated_at' => now()];
        $c = Company::create(['name' => $name, 'slug' => strtolower($m), 'plan_key' => 'pro', 'jobdomain_key' => 'logistique', 'market_key' => 'FR']);
        $owner = User::factory()->create(['first_name' => "Paula $m", 'last_name' => 'Paie']);
        $c->memberships()->create(['user_id' => $owner->id, 'role' => 'owner']);
        $e = Employee::create(['company_id' => $c->id, 'first_name' => 'Émile', 'last_name' => "Salarié $m", 'employee_number' => "MAT-$m", 'status' => 'active', 'hire_date' => '2025-01-01']);
        $period = DB::table('workforce_timesheet_periods')->insertGetId(['company_id' => $c->id, 'employee_id' => $e->id, 'period_start' => '2026-02-01', 'period_end' => '2026-02-28'] + $at);
        $run = DB::table('workforce_payroll_runs')->insertGetId(['company_id' => $c->id, 'period_start' => '2026-02-01', 'period_end' => '2026-02-28', 'currency' => 'EUR',
            'status' => 'validated', 'total_gross_cents' => 271828, 'exported_snapshot' => json_encode(['x' => "RUN-SNAPSHOT-$m"]), 'idempotency_key' => "IDEM-$m",
            'anomalies' => json_encode([['type' => 'missing_time', 'severity' => 'warning', 'employee_name' => "Émile $m", 'secret_new_key' => "UNCLASSIFIED-$m"]])] + $at);
        $line = DB::table('workforce_payroll_lines')->insertGetId(['company_id' => $c->id, 'payroll_run_id' => $run, 'employee_id' => $e->id, 'timesheet_period_id' => $period,
            'base_salary_cents' => 250000, 'gross_breakdown' => json_encode(['base' => 250000, 'overtime' => 21828]), 'compensation_snapshot' => json_encode(['s' => "COMP-SNAPSHOT-$m"]),
            'timesheet_snapshot' => json_encode([])] + $at);
        $calc = DB::table('workforce_payroll_calculations')->insertGetId(['company_id' => $c->id, 'payroll_line_id' => $line, 'rule_version' => 'FR-2026.1',
            'plafond_ss_monthly_cents' => 400500, 'gross_total_cents' => 271828, 'contributions_employee_cents' => 60001, 'contributions_employer_cents' => 110002,
            'total_cost_employer_cents' => 381830, 'taxable_income_cents' => 215000, 'tax_cents' => 12345, 'net_before_tax_cents' => 211827, 'net_payable_cents' => 199482,
            'contribution_lines' => json_encode(['lines' => [['code' => 'CSG', 'label' => 'CSG déductible', 'employee_cents' => 18000, 'employer_cents' => 0]], 'total_employee_cents' => 60001]),
            'tax_breakdown' => json_encode(['taxable_income_cents' => 215000, 'tax_rate_bps' => 574, 'tax_cents' => 12345]),
            'calculation_snapshot' => json_encode(['ctx' => "CALC-SNAPSHOT-$m"]), 'calculated_at' => now()] + $at);
        DB::table('workforce_payroll_ytd_snapshots')->insert(['company_id' => $c->id, 'employee_id' => $e->id, 'fiscal_year' => 2026, 'period_month' => 2, 'payroll_calculation_id' => $calc,
            'ytd_gross_total_cents' => 543656, 'ytd_gross_basis_cents' => 0, 'ytd_contributions_employee_cents' => 0, 'ytd_contributions_employer_cents' => 0,
            'ytd_total_cost_employer_cents' => 0, 'ytd_plafond_ss_cents' => 0, 'ytd_base_plafonnee_cents' => 0, 'ytd_base_tranche2_cents' => 0, 'ytd_taxable_income_cents' => 0,
            'ytd_tax_cents' => 0, 'ytd_net_before_tax_cents' => 0, 'ytd_net_payable_cents' => 0, 'ytd_contribution_lines' => json_encode([]), 'snapshot_version' => 1,
            'calc_rule_version' => 'FR-2026.1', 'months_included' => json_encode([1, 2]), 'rule_versions_used' => json_encode(['1' => 'FR-2026.1', '2' => 'FR-2026.1'])] + $at);
        DB::table('company_payroll_rule_overrides')->insert(['company_id' => $c->id, 'domain' => 'contributions', 'rule_type' => 'rate', 'rule_key' => "mutuelle_$m",
            'value' => json_encode(['code' => 'MUT', 'label' => "Mutuelle $m", 'employer_rate_bps' => 1550, 'internal' => "OVR-INTERNAL-$m"]), 'effective_from' => '2026-01-01', 'source' => 'accord', 'justification' => "Accord d'entreprise $m"] + $at);
        DB::table('company_payroll_rule_overrides')->insert(['company_id' => $c->id, 'domain' => 'contributions', 'rule_type' => 'contribution', 'rule_key' => "scalar_$m",
            'value' => json_encode(98765), 'effective_from' => '2026-01-01', 'source' => 'accord'] + $at);

        $disk = Storage::disk('local');
        $disk->put("workforce/dsn/{$c->id}/dsn-2026-02.txt", "S10.G00.00.001 DSN-$m");
        $disk->put("workforce/dsn/{$c->id}/receipts/technical-1.json", "{\"receipt\":\"OK-$m\"}");
        $disk->put('workforce/dsn/999/stolen.xml', 'FOREIGN-REPORT');
        DB::table('workforce_dsn_declarations')->insert(['company_id' => $c->id, 'payroll_run_id' => $run, 'period_month' => '2026-02', 'status' => 'submitted',
            'file_path' => "workforce/dsn/{$c->id}/dsn-2026-02.txt", 'technical_receipt_path' => "workforce/dsn/{$c->id}/receipts/technical-1.json",
            'business_report_path' => 'workforce/dsn/999/stolen.xml', // another company's path : never shipped
            'validation_errors' => json_encode([['severity' => 'error', 'category' => 'nir', 'rubrique' => 'S21.G00.30.001', 'field' => 'employee.nir',
                'message' => "NIR '1850775123456-$m' fails modulo-97 check", 'employee_id' => $e->id]]),
            'payload_snapshot' => json_encode(['p' => "DSN-SNAPSHOT-$m"]), 'gateway_metadata' => json_encode(['target_path' => "TRANSPORT-$m"]), 'submission_reference' => "REF-$m"] + $at);

        $disk->put("payslip-imports/{$c->id}/7/source-0.bin", "%PDF multi $m");
        $disk->put("payslip-imports/{$c->id}/7/segment-1.pdf", "%PDF one $m");
        $batch = DB::table('payslip_import_batches')->insertGetId(['company_id' => $c->id, 'created_by' => $owner->id, 'period' => '2026-02', 'status' => 'done',
            'source_files' => json_encode([['name' => "bulletins-$m.pdf", 'size' => 10]]), 'errors' => json_encode([['file' => 'x.pdf', 'error' => "SQLSTATE internal $m"]])] + $at);
        $item = DB::table('payslip_import_items')->insertGetId(['company_id' => $c->id, 'payslip_import_batch_id' => $batch, 'file_path' => "payslip-imports/{$c->id}/7/segment-1.pdf",
            'file_sha256' => hash('sha256', "%PDF one $m"), 'source_file_path' => "payslip-imports/{$c->id}/7/source-0.bin", 'extracted_name' => "SALARIÉ $m",
            'matched_employee_id' => $e->id, 'match_candidates' => json_encode([$e->id]), 'state' => 'published', 'error' => "Stack trace internal $m"] + $at);
        DB::table('payslip_import_pages')->insert(['company_id' => $c->id, 'payslip_import_batch_id' => $batch, 'payslip_import_item_id' => $item,
            'source_file_path' => "payslip-imports/{$c->id}/7/source-0.bin", 'source_page_no' => 1, 'created_at' => now()]);

        return [$c, $owner];
    }

    /** @return array<string, string> */
    private function archive(?User $recipient = null): array
    {
        $export = (new CompanyDataExport)->forceFill(['disk' => 'local', 'requested_by_user_id' => ($recipient ?? $this->owner)->id]);
        $result = (new CompanyDataExportBuilder($this->company))->build($export);
        $zip = new ZipArchive;
        $zip->open(Storage::disk('local')->path($result['path']));
        $out = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $out[$zip->getNameIndex($i)] = $zip->getFromIndex($i);
        }

        \Tests\Support\ExtractContract::assertConforms($out); // P1c-3 bis : the contract v2 on every archive built

        return $out;
    }

    /** @return list<array<string, string>> */
    private function rows(string $csv): array
    {
        $lines = array_map(fn ($l) => str_getcsv($l, ';'), array_filter(explode("\n", ltrim($csv, "\xEF\xBB\xBF"))));
        $head = array_shift($lines);

        return array_map(fn ($l) => array_combine($head, $l), $lines);
    }

    public function test_closed_by_default_nothing_of_payroll_in_the_archive(): void
    {
        $f = $this->archive();
        $this->assertSame([], array_values(array_filter(array_keys($f), fn ($n) => str_starts_with($n, 'workforce/payroll/') || str_starts_with($n, 'documents/payslip_imports/'))));
        $all = \Tests\Support\ArchiveText::of($f);
        foreach (['271828', '199482', 'DSN-EXP', 'REF-EXP', 'multi EXP', 'mutuelle_EXP'] as $never) {
            $this->assertStringNotContainsString($never, $all, "locked : $never");
        }
        $manifest = json_decode($f['manifest.json'], true);
        foreach (['workforce_payroll:payroll', 'workforce_payroll:dsn', 'core.documents:payslip_imports'] as $key) {
            \Tests\Support\ExtractContract::assertExcluded($manifest, 'dataset_locked_by_policy', $key, 'confidential', 'locked_by_policy');
        }
        $this->assertSame('complete', $manifest['outcome'], 'withheld by policy : declared, not a failure');
    }

    /**
     * P1c-3 ter — the year-to-date file reads the line of every calculation in ONE query for the company (was one per row) :
     * the count does not grow with the months, each row keeps its own line, and a calculation of another company never resolves.
     */
    public function test_year_to_date_lines_are_read_once_exactly_and_within_the_company(): void
    {
        config(['data_extract.exposure' => self::OPEN]);
        $c = $this->company->id;
        $e = Employee::withoutGlobalScopes()->where('company_id', $c)->value('id');
        $at = ['created_at' => now(), 'updated_at' => now()];
        $expected = [2 => DB::table('workforce_payroll_lines')->where('company_id', $c)->value('id')];
        foreach (range(3, 12) as $month) { // ten more closed months, each with its own run, line and calculation
            $start = sprintf('2025-%02d-01', $month);
            $run = DB::table('workforce_payroll_runs')->insertGetId(['company_id' => $c, 'period_start' => $start, 'period_end' => date('Y-m-t', strtotime($start)), 'currency' => 'EUR', 'status' => 'validated', 'total_gross_cents' => 1000 * $month, 'idempotency_key' => "IDEM-$month"] + $at);
            $period = DB::table('workforce_timesheet_periods')->insertGetId(['company_id' => $c, 'employee_id' => $e, 'period_start' => $start, 'period_end' => date('Y-m-t', strtotime($start))] + $at);
            $line = DB::table('workforce_payroll_lines')->insertGetId(['company_id' => $c, 'payroll_run_id' => $run, 'employee_id' => $e, 'timesheet_period_id' => $period, 'base_salary_cents' => 1000 * $month, 'gross_breakdown' => '{}', 'compensation_snapshot' => '{}', 'timesheet_snapshot' => '{}'] + $at);
            $calc = DB::table('workforce_payroll_calculations')->insertGetId(['company_id' => $c, 'payroll_line_id' => $line, 'rule_version' => 'FR-2025.1', 'plafond_ss_monthly_cents' => 0, 'gross_total_cents' => 1000 * $month,
                'contributions_employee_cents' => 0, 'contributions_employer_cents' => 0, 'total_cost_employer_cents' => 0, 'taxable_income_cents' => 0, 'tax_cents' => 0, 'net_before_tax_cents' => 0, 'net_payable_cents' => 0,
                'contribution_lines' => '{}', 'tax_breakdown' => '{}', 'calculation_snapshot' => '{}', 'calculated_at' => now()] + $at);
            DB::table('workforce_payroll_ytd_snapshots')->insert(['company_id' => $c, 'employee_id' => $e, 'fiscal_year' => 2025, 'period_month' => $month, 'payroll_calculation_id' => $calc,
                'ytd_gross_total_cents' => 1000 * $month, 'ytd_gross_basis_cents' => 0, 'ytd_contributions_employee_cents' => 0, 'ytd_contributions_employer_cents' => 0, 'ytd_total_cost_employer_cents' => 0, 'ytd_plafond_ss_cents' => 0,
                'ytd_base_plafonnee_cents' => 0, 'ytd_base_tranche2_cents' => 0, 'ytd_taxable_income_cents' => 0, 'ytd_tax_cents' => 0, 'ytd_net_before_tax_cents' => 0, 'ytd_net_payable_cents' => 0,
                'ytd_contribution_lines' => '[]', 'snapshot_version' => 1, 'calc_rule_version' => 'FR-2025.1', 'months_included' => '[]', 'rule_versions_used' => '{}'] + $at);
            $expected[$month] = $line;
        }
        $queries = 0;
        DB::listen(function ($q) use (&$queries) {
            // the line of a calculation : the per-row lookup (« where id = ? ») or the company map, never the calculations file itself
            $queries += (int) preg_match('/^select ["`]?payroll_line_id["`]?(, ["`]?id["`]?)? from ["`]?workforce_payroll_calculations/', $q->sql);
        });
        $f = $this->archive();
        $this->assertSame(1, $queries, 'the lines of the calculations are read once, whatever the number of months');

        $m = json_decode($f['manifest.json'], true);
        $keys = array_column(collect($m['datasets'])->flatMap(fn ($d) => $d['files'])->firstWhere('path', 'workforce/payroll/year_to_date.csv')['columns'], 'key');
        $rows = array_map(fn ($r) => array_combine($keys, $r), array_slice(\Tests\Support\ExtractContract::rows($f['workforce/payroll/year_to_date.csv']), 1));
        $this->assertSame($expected, collect($rows)->mapWithKeys(fn ($r) => [(int) $r['period_month'] => (int) $r['calculation_line_id']])->sortKeys()->all(), 'each month keeps its own line');

        // a year-to-date row forged onto a calculation of another company never resolves to that company's line
        $foreign = DB::table('workforce_payroll_calculations')->where('company_id', '!=', $c)->value('id');
        DB::table('workforce_payroll_ytd_snapshots')->where('payroll_calculation_id', $foreign)->delete(); // one snapshot per calculation
        DB::table('workforce_payroll_ytd_snapshots')->where('company_id', $c)->where('period_month', 12)->update(['payroll_calculation_id' => $foreign]);
        $rows = array_map(fn ($r) => array_combine($keys, $r), array_slice(\Tests\Support\ExtractContract::rows($this->archive()['workforce/payroll/year_to_date.csv']), 1));
        $this->assertSame('', collect($rows)->firstWhere('period_month', '12')['calculation_line_id'], 'tenant isolation');
    }

    public function test_opened_really_exported_and_never_a_secret(): void
    {
        config(['data_extract.exposure' => self::OPEN]);
        $f = $this->archive();
        $run = $this->rows($f['workforce/payroll/runs.csv'])[0];
        $this->assertSame(['validated', '271828'], [$run['Statut'], $run['Brut total (centimes)']]);
        $this->assertSame('[{"type":"missing_time","severity":"warning","employee_name":"Émile EXP"}]', $run['Anomalies (JSON)']);
        $line = $this->rows($f['workforce/payroll/lines.csv'])[0];
        $this->assertSame(['MAT-EXP', '250000', '{"base":250000,"overtime":21828}'], [$line['Salarié (matricule)'], $line['Salaire de base (centimes)'], $line['Détail du brut (JSON)']]);
        $calc = $this->rows($f['workforce/payroll/calculations.csv'])[0];
        $this->assertSame(['199482', '12345'], [$calc['Net à payer (centimes)'], $calc['Prélèvement à la source (centimes)']]);
        $this->assertStringContainsString('"label":"CSG déductible"', $calc['Cotisations (JSON)']);
        $ytd = $this->rows($f['workforce/payroll/year_to_date.csv'])[0];
        $this->assertSame(['543656', '[1,2]', '{"1":"FR-2026.1","2":"FR-2026.1"}'], [$ytd['Cumul brut (centimes)'], $ytd['Mois inclus (JSON)'], $ytd['Versions des règles par mois (JSON)']]);
        $overrides = collect($this->rows($f['workforce/payroll/rule_overrides.csv']))->keyBy('Règle');
        $this->assertSame('{"code":"MUT","label":"Mutuelle EXP","employer_rate_bps":1550}', $overrides['mutuelle_EXP']['Valeur'], 'a rule object, by classified keys');
        $this->assertSame('', $overrides['scalar_EXP']['Valeur'], 'a scalar is not classified : never exported (review of ADR-966.9)');

        $dsn = $this->rows($f['workforce/payroll/dsn_declarations.csv'])[0];
        $this->assertSame('S10.G00.00.001 DSN-EXP', $f[$dsn['Fichier de déclaration']]);
        $this->assertSame('{"receipt":"OK-EXP"}', $f[$dsn['Accusé technique']]);
        $this->assertSame(['', 'foreign_reference'], [$dsn['Compte rendu métier'], $dsn['État du compte rendu métier']]);
        $this->assertEquals([['severity' => 'error', 'category' => 'nir', 'rubrique' => 'S21.G00.30.001', 'field' => 'employee.nir']], json_decode($dsn['Contrôles (JSON, sans message)'], true), 'content, not key order (MySQL JSON)');

        $item = $this->rows($f['documents/payslip_imports/items.csv'])[0];
        $this->assertSame(['MAT-EXP', 'MAT-EXP', 'yes'], [$item['Salarié associé'], $item['Salariés candidats'], $item['En échec']]);
        $this->assertSame('%PDF one EXP', $f[$item['Fichier du bulletin']]);
        $this->assertSame('%PDF multi EXP', $f[$item['Fichier importé']]);
        $this->assertSame($item['Fichier importé'], $this->rows($f['documents/payslip_imports/pages.csv'])[0]['Fichier importé'], 'one source file, shipped once');
        $this->assertSame('[{"file":"x.pdf"}]', $this->rows($f['documents/payslip_imports/batches.csv'])[0]['Erreurs (JSON, sans détail technique)']);

        $manifest = json_decode($f['manifest.json'], true);
        \Tests\Support\ExtractContract::assertExcluded($manifest, 'unclassified_keys', 'payroll_runs.anomalies', '*.secret_new_key');
        \Tests\Support\ExtractContract::assertExcluded($manifest, 'unclassified_keys', 'payroll_rule_overrides.value', 'internal');
        \Tests\Support\ExtractContract::assertExcluded($manifest, 'payroll_override_scalars', '1 ');
        $this->assertContains(['part' => 'dsn', 'reason' => 'foreign_reference', 'count' => 1], $manifest['missing']);

        $all = \Tests\Support\ArchiveText::of($f);
        foreach (['1850775123456', 'RUN-SNAPSHOT', 'COMP-SNAPSHOT', 'CALC-SNAPSHOT', 'DSN-SNAPSHOT', 'TRANSPORT-', 'IDEM-', 'FOREIGN-REPORT', 'SQLSTATE', 'Stack trace', 'UNCLASSIFIED', 'OVR-INTERNAL', '98765', 'TWIN'] as $never) {
            $this->assertStringNotContainsString($never, $all, "never in the archive : $never");
        }
    }

    public function test_a_member_without_the_permission_gets_them_withheld(): void
    {
        config(['data_extract.exposure' => self::OPEN]);
        $exporter = User::factory()->create();
        $role = CompanyRole::create(['company_id' => $this->company->id, 'key' => 'dsn', 'name' => 'Déclarant']);
        $role->permissions()->sync(CompanyPermission::where('key', 'workforce.payroll_export')->pluck('id'));
        $this->company->memberships()->create(['user_id' => $exporter->id, 'role' => 'user', 'company_role_id' => $role->id]);

        $f = $this->archive($exporter);
        $this->assertArrayHasKey('workforce/payroll/dsn_declarations.csv', $f, 'DSN : the exporter holds payroll_export');
        $this->assertArrayNotHasKey('workforce/payroll/runs.csv', $f, 'payroll amounts : compensation_read missing');
        $this->assertStringNotContainsString('199482', \Tests\Support\ArchiveText::of($f));
        $exclusions = json_decode($f['manifest.json'], true)['exclusions'];
        foreach (['workforce_payroll:payroll', 'core.documents:payslip_imports'] as $key) {
            \Tests\Support\ExtractContract::assertExcluded(['exclusions' => $exclusions], 'dataset_permission_denied', $key, 'confidential', 'permission_denied');
        }
    }
}
