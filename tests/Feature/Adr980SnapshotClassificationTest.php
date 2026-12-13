<?php

namespace Tests\Feature;

use App\Company\RBAC\CompanyPermission;
use App\Company\RBAC\CompanyPermissionCatalog;
use App\Company\RBAC\CompanyRole;
use App\Core\DataExport\CompanyDataExport;
use App\Core\DataExtract\CoverageInventory;
use App\Core\DataExtract\ExposurePolicy;
use App\Core\DataExtract\JsonProjection;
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
 * P1c-6 (ADR-980) — the historical calculation snapshots are exported KEY BY KEY, as written : never recomputed nor
 * completed from today's data (absent ≠ null ≠ 0), every unknown key counted and never exported, internal ids turned into
 * archive references, references into datasets with other rights and duplicated free text never kept, the calculation
 * context only for pay AND calculations, the declared DSN only for DSN export AND pay — and never an employee's identity.
 */
class Adr980SnapshotClassificationTest extends TestCase
{
    use RefreshDatabase;

    private const OPEN = ['workforce_payroll:payroll' => ['decision' => 'owner, test'], 'workforce_payroll:dsn' => ['decision' => 'owner, test'],
        'workforce_payroll:calculation_snapshots' => ['decision' => 'owner, test'], 'workforce_payroll:dsn_snapshots' => ['decision' => 'owner, test']];

    private Company $company;

    private User $owner;

    private int $employeeId;

    private int $runId;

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
        $at = ['created_at' => now(), 'updated_at' => now()];
        $c = $this->company = Company::create(['name' => 'Paie', 'slug' => 'p980', 'plan_key' => 'pro', 'jobdomain_key' => 'logistique', 'market_key' => 'FR']);
        $this->owner = User::factory()->create(['first_name' => 'Paula', 'last_name' => 'Gérante']);
        $c->memberships()->create(['user_id' => $this->owner->id, 'role' => 'owner']);
        $validator = User::factory()->create(['first_name' => 'Victor', 'last_name' => 'Valideur']);
        $c->memberships()->create(['user_id' => $validator->id, 'role' => 'user', 'company_role_id' => CompanyRole::create(['company_id' => $c->id, 'key' => 'v', 'name' => 'V'])->id]);
        $e = Employee::create(['company_id' => $c->id, 'first_name' => 'Émile', 'last_name' => 'Fictif', 'employee_number' => 'MAT-980', 'status' => 'active', 'hire_date' => '2025-01-01']);
        $this->employeeId = $e->id;
        $period = DB::table('workforce_timesheet_periods')->insertGetId(['company_id' => $c->id, 'employee_id' => $e->id, 'period_start' => '2026-02-01', 'period_end' => '2026-02-28'] + $at);

        // the three historical shapes of an export, plus a format no longer produced
        $this->runId = DB::table('workforce_payroll_runs')->insertGetId(['company_id' => $c->id, 'period_start' => '2026-02-01', 'period_end' => '2026-02-28', 'currency' => 'EUR',
            'status' => 'exported', 'total_gross_cents' => 271828,
            'exported_snapshot' => json_encode(['format' => 'json', 'exported_at' => '2026-03-01T09:00:00+00:00', 'employee_count' => 1, 'total_gross_cents' => 271828,
                'lines' => [['employee_id' => $e->id, 'gross_basis_cents' => 0, 'amount_status' => 'valued', 'hours_not_valued_minutes' => null]],
                'exit_settlement' => [['item_id' => 4242, 'employee_id' => $e->id, 'key' => 'indemnite_cp', 'gross_cents' => 1500, 'validated_at' => '2026-02-27T10:00:00+00:00',
                    'rule' => 'L3141-28', 'amount_type' => 'gross']],
                'population' => ['counts' => ['included' => 1, 'excluded' => 1], 'excluded' => [['employee_id' => $e->id, 'reason' => 'unpaid_leave_full_period',
                    'evidence' => ['approved_by' => $validator->id, 'approved_at' => '2026-02-26', 'leave_request_ids' => [777], 'reference' => 'FREE-TEXT-REFERENCE']]]],
                'future_key' => 'UNCLASSIFIED-EXPORT']),
            'policy_snapshot' => json_encode(['snapshot_version' => 'policy-snapshot-v1', 'captured_at' => '2026-02-28T18:00:00+00:00', 'resolver_version' => 'CompanyPolicyResolver-v1',
                'workforce_policies' => ['company_id' => $c->id, 'domain' => 'workforce', 'snapshot_at' => '2026-02-28T18:00:00+00:00', 'policies' => ['weekly_hours' => 35]],
                'compute_metadata' => ['employee_count_at_compute' => 1, 'lines_created' => 1, 'anomalies_at_run_level' => 0, 'formula_version' => 'payroll-prep-v1']])] + $at);
        DB::table('workforce_payroll_runs')->insert(['company_id' => $c->id, 'period_start' => '2026-01-01', 'period_end' => '2026-01-31', 'currency' => 'EUR', 'status' => 'exported',
            'total_gross_cents' => 1, 'exported_snapshot' => json_encode(['format' => 'silae-xml', 'employee_count' => 0])] + $at);

        $line = DB::table('workforce_payroll_lines')->insertGetId(['company_id' => $c->id, 'payroll_run_id' => $this->runId, 'employee_id' => $e->id, 'timesheet_period_id' => $period,
            'base_salary_cents' => 250000, 'gross_breakdown' => json_encode(['base' => 250000]), 'compensation_snapshot' => json_encode(['compensation_type' => 'monthly', 'base_salary_cents' => 250000, 'hourly_rate_cents' => null,
                'compensation_plan_id' => 55, 'contract_id' => 66, 'effective_from' => '2025-01-01',
                'convention' => ['origin' => 'establishment', 'id' => 16, 'establishment_id' => 3, 'reason' => 'FREE-TEXT-CONVENTION-REASON', 'activity' => 'FREE-TEXT-ACTIVITY'],
                'population_profile' => ['staff_group' => 'ouvrier', 'category' => 'FREE-TEXT-CATEGORY', 'driving_job' => true]]),
            'timesheet_snapshot' => json_encode(['timesheet_period_id' => $period, 'status' => 'locked', 'total_worked_minutes' => 9100, 'total_overtime_minutes' => 0,
                'locked_at' => '2026-02-28T17:00:00+00:00', 'locked_by' => $validator->id]),
            'export_payload' => json_encode(['employee_id' => $e->id, 'employee_number' => 'MAT-980', 'gross_basis_cents' => 271828, 'formula_version' => 'payroll-prep-v1',
                'partial_export' => ['ref' => 'P-1', 'at' => '2026-03-01', 'gross_basis_cents' => 1, 'changed_since' => false]])] + $at);
        DB::table('workforce_payroll_calculations')->insert(['company_id' => $c->id, 'payroll_line_id' => $line, 'rule_version' => 'FR-2026.1', 'plafond_ss_monthly_cents' => 400500,
            'gross_total_cents' => 271828, 'contributions_employee_cents' => 60001, 'contributions_employer_cents' => 110002, 'total_cost_employer_cents' => 381830,
            'taxable_income_cents' => 215000, 'tax_cents' => 12345, 'net_before_tax_cents' => 211827, 'net_payable_cents' => 199482, 'calculated_at' => now(), 'contribution_lines' => json_encode(['lines' => []]), 'tax_breakdown' => json_encode([]),
            'calculation_snapshot' => json_encode(['snapshot_version' => 'calc-snapshot-v3', 'rule_version' => 'payroll-calc-v2', 'resolver_version' => 'payroll-resolver-v2',
                'input' => ['gross_total_cents' => 271828, 'overtime_cents' => 0, 'base_hours' => null],
                'rules_applied' => [['code' => 'CSG', 'rule_key' => 'csg', 'employee_rate_bps' => 680, 'source_level' => 'market_law', 'resolution_chain' => ['market_law']]],
                'result' => ['net_payable_cents' => 199482],
                'convention_collective' => ['id' => 16, 'idcc' => '0016', 'name' => 'Transports routiers', 'rules_applied' => [['rule_key' => 'prime', 'value' => ['code' => 'PR', 'amount_cents' => 5000, 'internal' => 'X']]],
                    'rules_discarded' => [['rule_key' => 'nuit', 'reason' => 'population_excluded', 'candidates' => [['rule_id' => 91, 'verdict' => 'excluded',
                        'reasons' => [['dimension' => 'staff_group', 'expected' => ['cadre'], 'employee' => 'FREE-TEXT-EMPLOYEE-VALUE']]]]]]],
                'company_override' => ['company_id' => $c->id, 'rules_applied_count' => 1, 'rules_applied' => [['rule_key' => 'mutuelle', 'approved_by' => $validator->id,
                    'justification' => 'FREE-TEXT-JUSTIFICATION', 'source' => 'FREE-TEXT-SOURCE', 'value' => ['code' => 'MUT', 'employer_rate_bps' => 1550]]]],
                'net_social_cents' => 1, 'relief_summary' => ['total' => 1], 'blocking_anomalies' => []])] + $at);
        DB::table('workforce_dsn_declarations')->insert(['company_id' => $c->id, 'payroll_run_id' => $this->runId, 'period_month' => '2026-02', 'status' => 'generated',
            'payload_snapshot' => json_encode(['declaration_type' => 'monthly', 'nature' => '01', 'period_start' => '2026-02-01', 'payroll_run_id' => $this->runId, 'employees_count' => 1,
                'company' => ['company_id' => $c->id, 'name' => 'Paie', 'siret' => '12345678900011', 'naf_code' => '4941A'],
                'employees' => [['employee_id' => $e->id, 'payroll_line_id' => $line,
                    'identity' => ['nir' => '185057800608491', 'last_name' => 'FICTIF-NOM', 'first_names' => 'FICTIF-PRENOM', 'birth_date' => '1985-05-01'],
                    'contract' => ['start_date' => '2025-01-01', 'nature_code' => '01'], 'payment' => ['net_payable_cents' => 199482],
                    'contribution_lines' => [['code' => '100', 'base_cents' => 271828, 'employee_cents' => 0, 'employer_cents' => 0]]]],
                'ctp_aggregates' => [['ctp_code' => '100', 'base_cents' => 271828, 'employee_count' => 1]]])] + $at);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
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
        \Tests\Support\ExtractContract::assertConforms($out);

        return $out;
    }

    /** @return list<array<string, string>> the rows of an archive file, keyed by the column keys its manifest describes */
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
        $rows = \Tests\Support\ExtractContract::rows($f[$path]);
        array_shift($rows);

        return array_map(fn ($r) => array_combine($keys, $r), $rows);
    }

    /** same content, whatever the key order (MySQL JSON stores keys in its own order) ; types strict */
    private function same(array $expected, mixed $actual, string $message = ''): void
    {
        $sort = function ($v) use (&$sort) {
            if (! is_array($v)) {
                return $v;
            }
            $v = array_map($sort, $v);
            array_is_list($v) || ksort($v);

            return $v;
        };
        $this->assertIsArray($actual, $message);
        $this->assertSame($sort($expected), $sort($actual), $message);
    }

    /** @return list<string> the « keys not yet classified » the manifest declares for these JSON labels */
    private function unclassified(array $manifest, array $labels): array
    {
        return array_values(array_map(fn ($e) => $e['what'], array_filter($manifest['exclusions'], fn ($e) => ($e['code'] ?? '') === 'unclassified_keys'
            && array_filter($labels, fn ($l) => str_starts_with($e['what'], $l)) !== [])));
    }

    private function member(array $permissions): User
    {
        $u = User::factory()->create();
        $role = CompanyRole::create(['company_id' => $this->company->id, 'key' => 'r'.count($permissions).uniqid(), 'name' => 'Rôle']);
        $role->permissions()->sync(CompanyPermission::whereIn('key', $permissions)->pluck('id'));
        $this->company->memberships()->create(['user_id' => $u->id, 'role' => 'user', 'company_role_id' => $role->id]);

        return $u;
    }

    public function test_runs_and_lines_snapshots_by_classified_keys_as_written(): void
    {
        config(['data_extract.exposure' => self::OPEN]);
        $f = $this->archive();
        $runs = collect($this->keyed($f, 'workforce/payroll/runs.csv'))->keyBy('run_id');
        $exported = json_decode($runs[$this->runId]['exported_snapshot'], true);
        $this->assertSame('MAT-980', $exported['lines'][0]['employee'], 'an internal id becomes the archive reference');
        $this->assertArrayNotHasKey('employee_id', $exported['lines'][0]);
        $this->assertSame(0, $exported['lines'][0]['gross_basis_cents'], 'zero stays zero');
        $this->assertArrayHasKey('hours_not_valued_minutes', $exported['lines'][0], 'null stays present');
        $this->assertNull($exported['lines'][0]['hours_not_valued_minutes']);
        $this->same(['key' => 'indemnite_cp', 'gross_cents' => 1500, 'validated_at' => '2026-02-27T10:00:00+00:00', 'rule' => 'L3141-28', 'amount_type' => 'gross', 'employee' => 'MAT-980'],
            $exported['exit_settlement'][0], 'technical item id dropped');
        $this->same(['approved_by' => 'Victor Valideur', 'approved_at' => '2026-02-26'], $exported['population']['excluded'][0]['evidence'], 'leave ids and free text never');
        $other = $runs->first(fn ($r) => $r['run_id'] != $this->runId);
        $this->same(['format' => 'other', 'employee_count' => 0], json_decode($other['exported_snapshot'], true), 'unknown format said other ; absent keys stay absent');
        $this->assertSame('silae-xml', json_decode(DB::table('workforce_payroll_runs')->where('id', $other['run_id'])->value('exported_snapshot'), true)['format'], 'the source is never rewritten');

        $policy = json_decode($runs[$this->runId]['policy_snapshot'], true);
        $this->same(['domain' => 'workforce', 'snapshot_at' => '2026-02-28T18:00:00+00:00', 'policies' => ['weekly_hours' => 35]], $policy['workforce_policies'], 'never the company id');
        $this->assertSame(0, $policy['compute_metadata']['anomalies_at_run_level']);

        $line = $this->keyed($f, 'workforce/payroll/lines.csv')[0];
        $comp = json_decode($line['compensation_snapshot'], true);
        $this->same(['compensation_type' => 'monthly', 'base_salary_cents' => 250000, 'hourly_rate_cents' => null, 'effective_from' => '2025-01-01',
            'convention' => ['origin' => 'establishment'], 'population_profile' => ['staff_group' => 'ouvrier', 'driving_job' => true]], $comp);
        $ts = json_decode($line['timesheet_snapshot'], true);
        $this->assertSame('Victor Valideur', $ts['locked_by']);
        $this->assertSame(0, $ts['total_overtime_minutes']);
        $payload = json_decode($line['export_payload'], true);
        $this->same(['gross_basis_cents' => 271828, 'formula_version' => 'payroll-prep-v1', 'partial_export' => ['ref' => 'P-1', 'at' => '2026-03-01', 'gross_basis_cents' => 1,
            'changed_since' => false], 'employee' => 'MAT-980'], $payload);

        $manifest = json_decode($f['manifest.json'], true);
        \Tests\Support\ExtractContract::assertUnclassified($manifest, 'payroll_runs.exported_snapshot', 'future_key');
        $this->assertSame(['payroll_runs.exported_snapshot : 1 clé(s) pas encore classée(s)'], $this->unclassified($manifest, ['payroll_runs.', 'payroll_lines.']),
            'every key the application writes is classified — exported or excluded with a reason — only the planted one is unknown');
        $all = \Tests\Support\ArchiveText::of($f);
        foreach (['UNCLASSIFIED-EXPORT', 'FREE-TEXT', '4242'] as $never) {
            $this->assertStringNotContainsString($never, $all, "never in the archive : $never");
        }
        $payroll = $f['workforce/payroll/runs.csv'].$f['workforce/payroll/lines.csv'];
        foreach (['compensation_plan_id', 'contract_id', 'employee_number', 'employee_id', 'leave_request_ids', 'item_id'] as $never) {
            $this->assertStringNotContainsString('""'.$never.'""', $payroll, "never a technical key in a snapshot : $never");
        }
    }

    public function test_never_completed_from_current_data(): void
    {
        config(['data_extract.exposure' => self::OPEN]);
        DB::table('workforce_employees')->where('id', $this->employeeId)->update(['first_name' => 'Renommé']);
        DB::table('workforce_payroll_lines')->update(['base_salary_cents' => 999999]); // the current column moved : the snapshot is what was computed
        $line = $this->keyed($this->archive(), 'workforce/payroll/lines.csv')[0];
        $this->assertSame(250000, json_decode($line['compensation_snapshot'], true)['base_salary_cents']);
        $this->assertArrayNotHasKey('contract_type', json_decode($line['compensation_snapshot'], true), 'an absent key is never filled from the contract');
    }

    public function test_calculation_context_requires_pay_and_calculations(): void
    {
        config(['data_extract.exposure' => self::OPEN]);
        foreach ([['workforce.compensation_read'], ['workforce.payroll_prepare']] as $partial) {
            $f = $this->archive($this->member($partial));
            $this->assertArrayNotHasKey('workforce/payroll/calculation_snapshots.csv', $f, implode('+', $partial).' alone');
            \Tests\Support\ExtractContract::assertExcluded(json_decode($f['manifest.json'], true), 'dataset_permission_denied', 'workforce_payroll:calculation_snapshots');
        }
        $f = $this->archive($this->member(['workforce.compensation_read', 'workforce.payroll_prepare']));
        $snap = json_decode($this->keyed($f, 'workforce/payroll/calculation_snapshots.csv')[0]['calculation_snapshot'], true);
        $this->same(['gross_total_cents' => 271828, 'overtime_cents' => 0, 'base_hours' => null], $snap['input']);
        $this->same(['code' => 'PR', 'amount_cents' => 5000], $snap['convention_collective']['rules_applied'][0]['value'], 'a rule value by classified keys');
        $this->same([['dimension' => 'staff_group', 'expected' => ['cadre']]], $snap['convention_collective']['rules_discarded'][0]['candidates'][0]['reasons']);
        $this->assertArrayNotHasKey('rule_id', $snap['convention_collective']['rules_discarded'][0]['candidates'][0]);
        $this->same([['rule_key' => 'mutuelle', 'approved_by' => 'Victor Valideur', 'value' => ['code' => 'MUT', 'employer_rate_bps' => 1550]]], $snap['company_override']['rules_applied']);
        $this->assertArrayNotHasKey('company_id', $snap['company_override']);
        $this->assertArrayNotHasKey('id', $snap['convention_collective']);
        $manifest = json_decode($f['manifest.json'], true);
        $this->assertSame(['payroll_calculations.calculation_snapshot : 1 clé(s) pas encore classée(s)'],
            $this->unclassified($manifest, ['payroll_calculations.']), 'only the planted key is unknown');
        $this->assertStringNotContainsString('FREE-TEXT', \Tests\Support\ArchiveText::of($f), 'never a duplicated free text');
        foreach (['relief_summary', 'net_social_cents', 'blocking_anomalies'] as $copy) {
            $this->assertArrayNotHasKey($copy, $snap, "a copy of the calculation's own column : $copy");
        }
    }

    public function test_the_declared_dsn_requires_export_and_pay_and_never_carries_an_identity(): void
    {
        config(['data_extract.exposure' => self::OPEN]);
        foreach ([['workforce.payroll_export'], ['workforce.compensation_read']] as $partial) {
            $f = $this->archive($this->member($partial));
            $this->assertArrayNotHasKey('workforce/payroll/dsn_snapshots.csv', $f, implode('+', $partial).' alone');
        }
        foreach ([null, $this->member(['workforce.payroll_export', 'workforce.compensation_read'])] as $who) {
            $f = $this->archive($who);
            $snap = json_decode($this->keyed($f, 'workforce/payroll/dsn_snapshots.csv')[0]['payload_snapshot'], true);
            $this->assertSame([], $this->unclassified(json_decode($f['manifest.json'], true), ['dsn_declarations.']), 'every declared key is classified');
            $this->assertSame('MAT-980', $snap['employees'][0]['employee']);
            $this->assertArrayNotHasKey('identity', $snap['employees'][0]);
            $this->same(['name' => 'Paie', 'siret' => '12345678900011', 'naf_code' => '4941A'], $snap['company']);
            $this->assertSame(0, $snap['employees'][0]['contribution_lines'][0]['employee_cents']);
            $all = \Tests\Support\ArchiveText::of($f);
            foreach (['185057800608491', 'FICTIF-NOM', 'FICTIF-PRENOM', '1985-05-01'] as $never) {
                $this->assertStringNotContainsString($never, $all, "never an identity : $never");
            }
        }
    }

    public function test_closed_by_default_and_coverage_has_nothing_left_for_p1c6(): void
    {
        $f = $this->archive();
        foreach (['calculation_snapshots', 'dsn_snapshots', 'runs', 'lines'] as $file) {
            $this->assertArrayNotHasKey("workforce/payroll/$file.csv", $f);
        }
        foreach (\App\Core\DataExtract\CoverageInventory::tenantTables() as $table => $_) {
            foreach (CoverageInventory::columns($table) as $col => $d) {
                $this->assertNotSame('p1c6', $d['decision'], "$table.$col still deferred to P1c-6");
            }
        }
    }

    public function test_the_inputs_of_a_day_line_without_references_into_other_rights(): void
    {
        $period = DB::table('workforce_timesheet_periods')->where('company_id', $this->company->id)->value('id');
        $entry = DB::table('workforce_time_entries')->insertGetId(['company_id' => $this->company->id, 'employee_id' => $this->employeeId, 'date' => '2026-02-02', 'clock_in' => '2026-02-02 08:00:00',
            'clock_out' => '2026-02-02 16:00:00', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('workforce_timesheet_lines')->insert(['company_id' => $this->company->id, 'timesheet_period_id' => $period, 'employee_id' => $this->employeeId, 'date' => '2026-02-02',
            'worked_minutes' => 420, 'planned_minutes' => 420, 'daily_overtime_minutes' => 0, 'tracking_mode' => 'clock', 'created_at' => now(), 'updated_at' => now(),
            'source_snapshot' => json_encode(['time_entries' => [['id' => $entry, 'clock_in' => '2026-02-02T08:00:00+00:00', 'clock_out' => null, 'worked_minutes' => 420, 'break_minutes' => 0]],
                'shifts' => [['id' => 31337, 'start_at' => '2026-02-02T08:00:00+00:00', 'end_at' => '2026-02-02T16:00:00+00:00', 'planned_minutes' => 420, 'template_name' => 'FREE-TEXT-TEMPLATE']],
                'leave_requests' => [['id' => 27182, 'type_code' => 'CP', 'days_hundredths' => 50]], 'later_key' => 'UNCLASSIFIED-DAY'])]);
        $f = $this->archive();
        $line = collect($this->keyed($f, 'workforce/time/details/day_lines.csv'))->firstWhere('date', '2026-02-02');
        $this->same(['time_entries' => [['id' => $entry, 'clock_in' => '2026-02-02T08:00:00+00:00', 'clock_out' => null, 'worked_minutes' => 420, 'break_minutes' => 0]],
            'shifts' => [['start_at' => '2026-02-02T08:00:00+00:00', 'end_at' => '2026-02-02T16:00:00+00:00', 'planned_minutes' => 420]],
            'leave_requests' => [['type_code' => 'CP', 'days_hundredths' => 50]]], json_decode($line['source_snapshot'], true));
        $this->assertContains((string) $entry, array_column($this->keyed($f, 'workforce/time/details/entries.csv'), 'time_entry_id'), 'the punch it names is in the archive');
        \Tests\Support\ExtractContract::assertUnclassified(json_decode($f['manifest.json'], true), 'workforce_timesheet_lines.source_snapshot', 'later_key');
        $all = \Tests\Support\ArchiveText::of($f);
        foreach (['31337', '27182', 'FREE-TEXT-TEMPLATE', 'UNCLASSIFIED-DAY'] as $never) {
            $this->assertStringNotContainsString($never, $all, "never in the archive : $never");
        }
    }

    public function test_opening_payroll_and_dsn_never_opens_the_snapshot_datasets(): void
    {
        config(['data_extract.exposure' => ['workforce_payroll:payroll' => ['decision' => 'owner, test'], 'workforce_payroll:dsn' => ['decision' => 'owner, test']]]);
        $f = $this->archive();
        $this->assertArrayHasKey('workforce/payroll/runs.csv', $f);
        foreach (['calculation_snapshots', 'dsn_snapshots'] as $file) {
            $this->assertArrayNotHasKey("workforce/payroll/$file.csv", $f, "$file : its own owner decision");
        }
        $this->assertStringNotContainsString('calc-snapshot-v3', \Tests\Support\ArchiveText::of($f));
        $this->assertStringNotContainsString('12345678900011', \Tests\Support\ArchiveText::of($f));
    }

    public function test_cumulative_permission_expressions_are_strict(): void
    {
        $a = 'workforce.payroll_export';
        $b = 'workforce.compensation_read';
        $both = "$a&$b";
        $cases = ['A alone' => [[$a], false], 'B alone' => [[$b], false], 'A and B' => [[$a, $b], true], 'no right' => [[], false]];
        foreach ($cases as $name => [$perms, $expected]) {
            $this->assertSame($expected, ExposurePolicy::holds($this->member($perms), $this->company, $both), $name);
        }
        $this->assertTrue(ExposurePolicy::holds($this->member([$a, $b]), $this->company, " $a & $b "), 'spaces are not an operand');
        // OR keeps its historical meaning
        $this->assertTrue(ExposurePolicy::holds($this->member([$a]), $this->company, "$b|$a"));
        $this->assertFalse(ExposurePolicy::holds($this->member([]), $this->company, "$b|$a"));
        // malformed or mixed : refused for every holder, the owner included (who holds every permission)
        foreach (['', '&', "$a&", "&$b", "$a&&$b", "$a&$b|workforce.view", "$a|$b&workforce.view", "$a,$b", 'Workforce.View'] as $bad) {
            $this->assertNull(ExposurePolicy::operands($bad), "malformed : « $bad »");
            $this->assertFalse(ExposurePolicy::holds($this->owner, $this->company, $bad), "never held, even by the owner : « $bad »");
        }
        // every expression a dataset declares is well formed and names permissions that exist
        $known = \App\Company\RBAC\CompanyPermission::pluck('key')->all();
        foreach (\App\Core\DataExtract\DataExtractRegistry::datasets() as $d) {
            if ($d->permission !== null) {
                $keys = ExposurePolicy::operands($d->permission);
                $this->assertNotNull($keys, "{$d->key} : « {$d->permission} »");
                $this->assertSame([], array_diff($keys, $known), "{$d->key} : unknown permission");
            }
        }
    }

    public function test_a_right_withdrawn_after_generation_closes_the_dataset_at_download(): void
    {
        config(['data_extract.exposure' => self::OPEN]);
        $dataset = collect(\App\Core\DataExtract\DataExtractRegistry::datasets())->firstWhere('key', 'workforce_payroll:dsn_snapshots');
        foreach (['workforce.payroll_export', 'workforce.compensation_read'] as $withdrawn) {
            $u = $this->member(['workforce.payroll_export', 'workforce.compensation_read']);
            $this->assertArrayHasKey('workforce/payroll/dsn_snapshots.csv', $this->archive($u));
            $this->assertNull(ExposurePolicy::refusal($dataset, $this->company, $u));
            $role = CompanyRole::find($u->membershipFor($this->company)->company_role_id);
            $role->permissions()->detach(CompanyPermission::where('key', $withdrawn)->value('id'));
            $u->refresh();
            // the very check DownloadAdmission runs on every dataset of the archive before serving it
            $this->assertNotNull(ExposurePolicy::refusal($dataset, $this->company, $u), "$withdrawn withdrawn");
        }
    }

    public function test_cumulative_permissions_and_mapping_rules(): void
    {
        $u = $this->member(['workforce.payroll_export']);
        $this->assertTrue(ExposurePolicy::holds($u, $this->company, 'workforce.payroll_export'));
        $this->assertFalse(ExposurePolicy::holds($u, $this->company, 'workforce.payroll_export&workforce.compensation_read'));

        $j = new JsonProjection;
        $map = ['a' => ['who', fn ($v) => [7 => 'MAT-7'][$v] ?? ''], 'list' => fn ($v) => $v === 2 ? null : "R$v"];
        $this->assertSame('{"who":"MAT-7"}', $j->keep('{"a":7}', ['a'], 't', [], $map), 'resolved');
        $this->assertSame('{"who":null,"who_unresolved":true}', $j->keep('{"a":8}', ['a'], 't', [], $map), 'unresolved : never the raw id, never a silent empty string');
        $this->assertSame('{"who":null}', $j->keep('{"a":null}', ['a'], 't', [], $map), 'written null stays null, not « unresolved »');
        $this->assertSame('{"b":0}', $j->keep('{"b":0}', ['a', 'b'], 't', [], $map), 'absent stays absent ; a value without a resolver is kept as written');
        $this->assertSame('{"list":["R1",null],"list_unresolved":true}', $j->keep('{"list":[1,2]}', ['list'], 'u', [], $map));
        $sink = new \App\Core\DataExtract\ExtractSink(new ZipArchive);
        $j->declareDropped($sink);
        $codes = array_column($sink->exclusions, 'what', 'code');
        $this->assertStringContainsString('t : 1 ', collect($sink->exclusions)->where('code', 'unresolved_references')->pluck('what')->first(fn ($w) => str_starts_with($w, 't : ')) ?? '');
        $this->assertArrayHasKey('unresolved_references', $codes);
    }

    public function test_unknown_key_names_reach_the_technical_log_only(): void
    {
        config(['data_extract.exposure' => self::OPEN]);
        \Illuminate\Support\Facades\Log::spy();
        $f = $this->archive();
        \Illuminate\Support\Facades\Log::shouldHaveReceived('notice')->with('data_extract.unclassified_keys', ['label' => 'payroll_runs.exported_snapshot', 'keys' => ['future_key']])->once();
        $this->assertStringNotContainsString('future_key', \Tests\Support\ArchiveText::of($f));
    }

    public function test_an_employee_reference_that_no_longer_resolves_is_said_so(): void
    {
        config(['data_extract.exposure' => self::OPEN]);
        $at = ['created_at' => now(), 'updated_at' => now()];
        $run = DB::table('workforce_payroll_runs')->insertGetId(['company_id' => $this->company->id, 'period_start' => '2026-03-01', 'period_end' => '2026-03-31', 'currency' => 'EUR',
            'status' => 'validated', 'total_gross_cents' => 1] + $at);
        $line = DB::table('workforce_payroll_lines')->insertGetId(['company_id' => $this->company->id, 'payroll_run_id' => $run, 'employee_id' => $this->employeeId, 'base_salary_cents' => 1, 'timesheet_period_id' => DB::table('workforce_timesheet_periods')->value('id'),
            'gross_breakdown' => '{}', 'compensation_snapshot' => '{}', 'timesheet_snapshot' => '{}', 'export_payload' => json_encode(['employee_id' => 999999, 'gross_basis_cents' => 1])] + $at);
        $f = $this->archive();
        $payload = json_decode(collect($this->keyed($f, 'workforce/payroll/lines.csv'))->firstWhere('line_id', (string) $line)['export_payload'], true);
        $this->same(['employee' => null, 'employee_unresolved' => true, 'gross_basis_cents' => 1], $payload);
        $this->assertStringNotContainsString('999999', \Tests\Support\ArchiveText::of($f));
        \Tests\Support\ExtractContract::assertExcluded(json_decode($f['manifest.json'], true), 'unresolved_references', 'payroll_lines.export_payload', '1 ');
    }
}
