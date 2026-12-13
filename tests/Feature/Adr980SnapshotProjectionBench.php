<?php

namespace Tests\Feature;

use App\Core\DataExtract\DataExtractRegistry;
use App\Core\DataExtract\ExtractSink;
use App\Core\Models\Company;
use App\Core\Workforce\Employee;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * P1c-6 (ADR-980) — cost of the eight classified snapshot projections at size L. NOT part of the suite (suffix Bench) :
 *
 *   BENCH_OUT=/path/980.json php -d memory_limit=-1 vendor/bin/phpunit tests/Feature/Adr980SnapshotProjectionBench.php
 *
 * Deterministic and fictive : 1 000 employees, 12 exported runs (12 000 lines and calculations with full snapshots), 12 DSN
 * of 1 000 employees each, 250 000 day lines with their inputs. Each dataset touching a snapshot is produced twice — with the
 * snapshots, then with them emptied — so the difference is the cost of P1c-6 alone (time, peak memory, archive bytes).
 */
class Adr980SnapshotProjectionBench extends TestCase
{
    use RefreshDatabase;

    private const DATASETS = ['workforce_payroll:payroll', 'workforce_payroll:calculation_snapshots', 'workforce_payroll:dsn_snapshots', 'workforce:time_details'];

    public function test_measure(): void
    {
        if (! getenv('BENCH_OUT')) {
            $this->markTestSkipped('Manual benchmark — set BENCH_OUT ; see ADR-980.');
        }
        mt_srand(980);
        Carbon::setTestNow(Carbon::parse('2026-12-31 12:00:00'));
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        \App\Core\Modules\ModuleRegistry::sync();
        \App\Core\Markets\MarketRegistry::sync();
        \App\Core\Plans\PlanRegistry::sync();
        $c = Company::create(['name' => 'Banc', 'slug' => 'banc980', 'plan_key' => 'pro', 'jobdomain_key' => 'logistique', 'market_key' => 'FR']);
        $t0 = microtime(true);
        $this->generate($c);
        $out = ['generation_s' => round(microtime(true) - $t0, 1), 'rows' => [
            'lines' => DB::table('workforce_payroll_lines')->count(), 'calculations' => DB::table('workforce_payroll_calculations')->count(),
            'dsn' => DB::table('workforce_dsn_declarations')->count(), 'day_lines' => DB::table('workforce_timesheet_lines')->count()]];
        $out['with'] = $this->measure($c);
        DB::table('workforce_payroll_runs')->update(['exported_snapshot' => null, 'policy_snapshot' => null]);
        DB::table('workforce_payroll_lines')->update(['compensation_snapshot' => '{}', 'timesheet_snapshot' => '{}', 'export_payload' => null]);
        DB::table('workforce_payroll_calculations')->update(['calculation_snapshot' => '{}']);
        DB::table('workforce_dsn_declarations')->update(['payload_snapshot' => '{}']);
        DB::table('workforce_timesheet_lines')->update(['source_snapshot' => '{}']);
        $out['without'] = $this->measure($c);
        file_put_contents(getenv('BENCH_OUT'), json_encode($out, JSON_PRETTY_PRINT));
        $this->assertGreaterThan(0, $out['with']['workforce_payroll:payroll']['bytes']);
    }

    /**
     * Stress before opening : ONE declaration of BENCH_DSN_EMPLOYEES employees (default 10 000) — the snapshot of a declaration
     * is decoded whole (the CSV rows stream, one JSON value does not) : its size, the incremental and the total process peak.
     */
    public function test_dsn_stress(): void
    {
        if (! getenv('BENCH_OUT')) {
            $this->markTestSkipped('Manual benchmark — set BENCH_OUT ; see ADR-980.');
        }
        $n = (int) (getenv('BENCH_DSN_EMPLOYEES') ?: 10_000);
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        \App\Core\Modules\ModuleRegistry::sync();
        \App\Core\Markets\MarketRegistry::sync();
        \App\Core\Plans\PlanRegistry::sync();
        $c = Company::create(['name' => 'Stress', 'slug' => 'stress980', 'plan_key' => 'pro', 'jobdomain_key' => 'logistique', 'market_key' => 'FR']);
        $employees = array_map(fn ($i) => ['employee_id' => $i, 'payroll_line_id' => $i, 'identity' => ['nir' => '185057800608491', 'last_name' => 'NOM', 'first_names' => 'PRENOM'],
            'contract' => ['start_date' => '2020-01-01', 'status_code' => '01', 'nature_code' => '01', 'idcc' => '0016'],
            'payment' => ['payment_date' => '2026-12-31', 'net_taxable_cents' => 200000, 'net_payable_cents' => 195000, 'tax_rate_bps' => 450, 'tax_cents' => 9000],
            'remuneration_lines' => [['period_start' => '2026-12-01', 'period_end' => '2026-12-31', 'type_code' => '001', 'hours' => 151.67, 'amount_cents' => 250000]],
            'contribution_lines' => array_map(fn ($k) => ['code' => (string) (100 + $k), 'base_cents' => 250000, 'employee_cents' => 1000, 'employer_cents' => 2000], range(1, 15))], range(1, $n));
        $payload = json_encode(['declaration_type' => 'monthly', 'nature' => '01', 'period_start' => '2026-12-01', 'employees_count' => $n, 'employees' => $employees]);
        unset($employees);
        $run = DB::table('workforce_payroll_runs')->insertGetId(['company_id' => $c->id, 'period_start' => '2026-12-01', 'period_end' => '2026-12-31', 'currency' => 'EUR',
            'status' => 'validated', 'total_gross_cents' => 0, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('workforce_dsn_declarations')->insert(['company_id' => $c->id, 'payroll_run_id' => $run, 'period_month' => '2026-12', 'status' => 'generated', 'payload_snapshot' => $payload,
            'created_at' => now(), 'updated_at' => now()]);
        $bytes = strlen($payload);
        unset($payload);
        $r = $this->measure($c, ['workforce_payroll:dsn_snapshots']);
        $out = ['employees' => $n, 'payload_mb' => round($bytes / 1048576, 1)] + $r['workforce_payroll:dsn_snapshots'] + ['process_peak_mb' => round(memory_get_peak_usage(true) / 1048576, 1)];
        file_put_contents(getenv('BENCH_OUT').'.stress.json', json_encode($out, JSON_PRETTY_PRINT));
        $this->assertGreaterThan(0, $out['bytes']);
    }

    /** @return array<string, array{seconds: float, peak_mb: float, bytes: int}> */
    private function measure(Company $c, array $only = self::DATASETS): array
    {
        $res = [];
        foreach (DataExtractRegistry::datasets() as $d) {
            if (! in_array($d->key, $only, true)) {
                continue;
            }
            gc_collect_cycles();
            memory_reset_peak_usage();
            $base = memory_get_usage();
            $file = tempnam(sys_get_temp_dir(), 'b980');
            $zip = new \ZipArchive;
            $zip->open($file, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
            $t = microtime(true);
            ($d->produce)($c, $sink = new ExtractSink($zip));
            $zip->close();
            $res[$d->key] = ['seconds' => round(microtime(true) - $t, 2), 'peak_mb' => round((memory_get_peak_usage() - $base) / 1048576, 1), 'bytes' => array_sum(array_column($sink->entries, 'bytes'))];
            @unlink($file);
        }

        return $res;
    }

    private function generate(Company $c): void
    {
        $at = ['created_at' => now(), 'updated_at' => now()];
        $employees = [];
        for ($i = 1; $i <= 1000; $i++) {
            $employees[] = Employee::create(['company_id' => $c->id, 'first_name' => "Prénom$i", 'last_name' => "Nom$i", 'employee_number' => sprintf('B%05d', $i), 'status' => 'active',
                'hire_date' => '2020-01-01'])->id;
        }
        $periods = [];
        foreach ($employees as $e) {
            $periods[$e] = DB::table('workforce_timesheet_periods')->insertGetId(['company_id' => $c->id, 'employee_id' => $e, 'period_start' => '2026-01-01', 'period_end' => '2026-12-31'] + $at);
        }
        // 250 000 day lines : 250 days per employee, each with its punches, shift and (one day in ten) an absence
        foreach ($employees as $e) {
            $rows = [];
            for ($d = 0; $d < 250; $d++) {
                $date = Carbon::parse('2026-01-01')->addDays($d)->toDateString();
                $rows[] = ['company_id' => $c->id, 'timesheet_period_id' => $periods[$e], 'employee_id' => $e, 'date' => $date, 'worked_minutes' => 420, 'planned_minutes' => 420,
                    'daily_overtime_minutes' => 0, 'tracking_mode' => 'clock', 'source_snapshot' => json_encode(['time_entries' => [['id' => $e * 1000 + $d, 'clock_in' => "{$date}T08:00:00+00:00",
                        'clock_out' => "{$date}T15:30:00+00:00", 'worked_minutes' => 420, 'break_minutes' => 30]], 'shifts' => [['id' => $e * 1000 + $d, 'start_at' => "{$date}T08:00:00+00:00",
                            'end_at' => "{$date}T15:30:00+00:00", 'planned_minutes' => 420, 'template_name' => 'Matin']],
                        'leave_requests' => $d % 10 === 0 ? [['id' => $e * 100 + $d, 'type_code' => 'CP', 'days_hundredths' => 100]] : []])] + $at;
            }
            DB::table('workforce_timesheet_lines')->insert($rows);
        }
        $calc = json_encode($this->calculationSnapshot());
        for ($m = 1; $m <= 12; $m++) {
            $start = sprintf('2026-%02d-01', $m);
            $end = Carbon::parse($start)->endOfMonth()->toDateString();
            $run = DB::table('workforce_payroll_runs')->insertGetId(['company_id' => $c->id, 'period_start' => $start, 'period_end' => $end, 'currency' => 'EUR', 'status' => 'validated', // not « exported » : ADR-977 freezes it, and the baseline empties the snapshots
                'total_gross_cents' => 1000 * 250000, 'exported_snapshot' => json_encode(['format' => 'json', 'exported_at' => "{$end}T18:00:00+00:00", 'employee_count' => 1000,
                    'total_gross_cents' => 1000 * 250000, 'lines' => array_map(fn ($e) => ['employee_id' => $e, 'gross_basis_cents' => 250000, 'amount_status' => 'valued',
                        'hours_not_valued_minutes' => 0], $employees), 'population' => ['counts' => ['included' => 1000, 'excluded' => 0], 'excluded' => []]]),
                'policy_snapshot' => json_encode(['snapshot_version' => 'policy-snapshot-v1', 'captured_at' => "{$end}T17:00:00+00:00", 'resolver_version' => 'CompanyPolicyResolver-v1',
                    'workforce_policies' => ['company_id' => $c->id, 'domain' => 'workforce', 'snapshot_at' => "{$end}T17:00:00+00:00", 'policies' => ['weekly_hours' => 35, 'overtime_rate_bps' => 2500]],
                    'compute_metadata' => ['employee_count_at_compute' => 1000, 'lines_created' => 1000, 'anomalies_at_run_level' => 0, 'formula_version' => 'payroll-prep-v1']])] + $at);
            $dsnEmployees = [];
            foreach (array_chunk($employees, 250) as $chunk) {
                $lineRows = [];
                foreach ($chunk as $e) {
                    $lineRows[] = ['company_id' => $c->id, 'payroll_run_id' => $run, 'employee_id' => $e, 'timesheet_period_id' => $periods[$e], 'base_salary_cents' => 250000,
                        'gross_breakdown' => '{"base":250000}', 'compensation_snapshot' => json_encode(['compensation_type' => 'monthly', 'base_salary_cents' => 250000, 'hourly_rate_cents' => null,
                            'compensation_plan_id' => 1, 'contract_id' => $e, 'effective_from' => '2020-01-01', 'currency' => 'EUR', 'weekly_hours' => 35, 'convention' => ['origin' => 'company', 'id' => 16],
                            'population_profile' => ['staff_group' => 'ouvrier', 'driving_job' => true, 'night_work' => false]]),
                        'timesheet_snapshot' => json_encode(['timesheet_period_id' => $periods[$e], 'period_start' => $start, 'period_end' => $end, 'status' => 'locked',
                            'total_worked_minutes' => 9100, 'total_overtime_minutes' => 0, 'locked_at' => "{$end}T12:00:00+00:00", 'locked_by' => null]),
                        'export_payload' => json_encode(['employee_id' => $e, 'employee_number' => 'x', 'period_start' => $start, 'period_end' => $end, 'worked_minutes' => 9100,
                            'base_salary_cents' => 250000, 'gross_basis_cents' => 250000, 'currency' => 'EUR', 'formula_version' => 'payroll-prep-v1'])] + $at;
                    $dsnEmployees[] = ['employee_id' => $e, 'payroll_line_id' => 0, 'identity' => ['nir' => '185057800608491', 'last_name' => 'NOM', 'first_names' => 'PRENOM'],
                        'contract' => ['start_date' => '2020-01-01', 'status_code' => '01', 'nature_code' => '01', 'idcc' => '0016'],
                        'payment' => ['payment_date' => $end, 'net_taxable_cents' => 200000, 'net_payable_cents' => 195000, 'tax_rate_bps' => 450, 'tax_cents' => 9000],
                        'remuneration_lines' => [['period_start' => $start, 'period_end' => $end, 'type_code' => '001', 'hours' => 151.67, 'amount_cents' => 250000]],
                        'contribution_lines' => array_map(fn ($k) => ['code' => (string) (100 + $k), 'base_cents' => 250000, 'employee_cents' => 1000, 'employer_cents' => 2000], range(1, 15))];
                }
                DB::table('workforce_payroll_lines')->insert($lineRows);
            }
            $lineIds = DB::table('workforce_payroll_lines')->where('payroll_run_id', $run)->pluck('id');
            foreach ($lineIds->chunk(250) as $chunk) {
                DB::table('workforce_payroll_calculations')->insert($chunk->map(fn ($l) => ['company_id' => $c->id, 'payroll_line_id' => $l, 'rule_version' => 'FR-2026.1',
                    'plafond_ss_monthly_cents' => 400500, 'gross_total_cents' => 250000, 'contributions_employee_cents' => 55000, 'contributions_employer_cents' => 100000,
                    'total_cost_employer_cents' => 350000, 'taxable_income_cents' => 200000, 'tax_cents' => 9000, 'net_before_tax_cents' => 195000, 'net_payable_cents' => 186000,
                    'contribution_lines' => '{"lines":[]}', 'tax_breakdown' => '{}', 'calculation_snapshot' => $calc, 'calculated_at' => now()] + $at)->all());
            }
            DB::table('workforce_dsn_declarations')->insert(['company_id' => $c->id, 'payroll_run_id' => $run, 'period_month' => substr($start, 0, 7), 'status' => 'generated',
                'payload_snapshot' => json_encode(['declaration_type' => 'monthly', 'nature' => '01', 'period_start' => $start, 'period_end' => $end, 'payroll_run_id' => $run,
                    'employees_count' => 1000, 'company' => ['company_id' => $c->id, 'name' => 'Banc', 'siret' => '12345678900011', 'naf_code' => '4941A'], 'employees' => $dsnEmployees,
                    'ctp_aggregates' => array_map(fn ($k) => ['ctp_code' => (string) (100 + $k), 'ctp_label' => "CTP $k", 'base_cents' => 250000000, 'employee_cents' => 1000000,
                        'employer_cents' => 2000000, 'employee_count' => 1000], range(1, 15))])] + $at);
        }
    }

    /** a calc-snapshot-v3 of realistic size : 20 contribution rules, a convention with applied and discarded rules, overrides */
    private function calculationSnapshot(): array
    {
        $rule = fn ($k) => ['code' => "C$k", 'rule_key' => "rule_$k", 'base_type' => 'plafonne', 'employee_rate_bps' => 690, 'employer_rate_bps' => 855, 'source_level' => 'market_law',
            'source_ref' => 'CSS L241-3', 'resolution_chain' => ['market_law']];

        return ['snapshot_version' => 'calc-snapshot-v3', 'calculated_at' => '2026-12-31T12:00:00+00:00', 'rule_version' => 'payroll-calc-v2', 'resolver_version' => 'payroll-resolver-v2',
            'input' => ['gross_total_cents' => 250000, 'plafond_ss_monthly_cents' => 400500, 'base_hours' => 151.67, 'overtime_cents' => 0],
            'rules_applied' => array_map($rule, range(1, 20)),
            'result' => ['contributions_employee_cents' => 55000, 'contributions_employer_cents' => 100000, 'net_payable_cents' => 186000],
            'convention_collective' => ['id' => 16, 'idcc' => '0016', 'name' => 'Transports routiers', 'brochure_number' => '3085', 'rules_applied_count' => 5,
                'rules_applied' => array_map(fn ($k) => ['rule_key' => "cc_$k", 'rule_type' => 'contribution', 'override_mode' => 'replace', 'effective_from' => '2026-01-01',
                    'effective_until' => null, 'source' => 'avenant', 'value' => ['code' => "CC$k", 'employer_rate_bps' => 100]], range(1, 5)),
                'rules_discarded' => array_map(fn ($k) => ['rule_key' => "nuit_$k", 'reason' => 'population_excluded', 'candidates' => [['rule_id' => $k, 'population' => ['staff_group' => ['cadre']],
                    'verdict' => 'excluded', 'reasons' => [['dimension' => 'staff_group', 'expected' => ['cadre'], 'employee' => 'ouvrier']]]]], range(1, 3))],
            'company_override' => ['company_id' => 1, 'rules_applied_count' => 1, 'rules_applied' => [['rule_key' => 'mutuelle', 'rule_type' => 'contribution', 'override_mode' => 'replace',
                'effective_from' => '2026-01-01', 'approved_by' => null, 'justification' => 'Accord', 'source' => 'accord', 'value' => ['code' => 'MUT', 'employer_rate_bps' => 1550]]]]];
    }
}
