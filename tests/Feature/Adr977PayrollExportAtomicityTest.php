<?php

namespace Tests\Feature;

use App\Core\Markets\Market;
use App\Core\Models\Company;
use App\Core\Models\User;
use App\Core\Modules\PlatformModule;
use App\Core\Workforce\CompensationPlan;
use App\Core\Workforce\Employee;
use App\Core\Workforce\EmploymentContract;
use App\Core\Workforce\PayrollLine;
use App\Core\Workforce\PayrollRun;
use App\Core\Workforce\TimesheetPeriod;
use App\Modules\Workforce\UseCases\ExportPayrollUseCase;
use Database\Seeders\WorkforcePayrollRuleSeeder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * ADR-977 — a payroll export is one transaction, its format is checked before any write, and what it recorded is frozen
 * once the run is exported (model guard AND database triggers, so a query-builder write is refused too).
 */
class Adr977PayrollExportAtomicityTest extends TestCase
{
    use RefreshDatabase;

    private const CONN = 'race977';

    private Company $company;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Model::unguard();
        Market::create(['key' => 'FR', 'name' => 'France', 'currency' => 'EUR', 'locale' => 'fr-FR', 'timezone' => 'Europe/Paris',
            'vat_rate_bps' => 2000, 'dial_code' => '+33', 'flag_code' => 'fr', 'flag_svg' => '']);
        $this->seed(WorkforcePayrollRuleSeeder::class);
        PlatformModule::create(['key' => 'workforce_payroll', 'name' => 'Payroll', 'is_enabled_globally' => true]);
        $this->company = Company::create(['name' => 'Export 977', 'slug' => 'export-977', 'jobdomain_key' => 'logistique']);
        $this->user = User::factory()->create();
        app()->instance('company.context', $this->company);
    }

    protected function tearDown(): void
    {
        app()->forgetInstance('company.context');
        Model::reguard();
        parent::tearDown();
    }

    public function test_a_failure_anywhere_in_the_export_leaves_nothing_written_and_a_new_attempt_succeeds(): void
    {
        // where it fails : on the 2nd line payload (others already written), on the final transition of the run (every payload written)
        foreach (['second line payload' => '/^update [`"]workforce_payroll_lines[`"]/i', 'final transition' => '/^update [`"]workforce_payroll_runs[`"]/i'] as $where => $pattern) {
            [$run, $lines] = $this->validatedRun(3, $where);
            $state = new \ArrayObject(['seen' => 0, 'armed' => true]); // one per case : a listener stays registered
            DB::listen(function ($q) use ($pattern, $state, $where) {
                if ($state['armed'] && preg_match($pattern, $q->sql) && ++$state['seen'] === ($where === 'second line payload' ? 2 : 1)) {
                    $state['armed'] = false;
                    throw new \RuntimeException("injected failure : $where");
                }
            });
            try {
                app(ExportPayrollUseCase::class)->execute($run, $this->user->id);
                $this->fail("$where : the injected failure did not surface");
            } catch (\RuntimeException $e) {
                $this->assertSame("injected failure : $where", $e->getMessage());
            }
            $fresh = $run->fresh();
            $this->assertSame(PayrollRun::STATUS_VALIDATED, $fresh->status, "$where : still validated");
            $this->assertNull($fresh->exported_snapshot, "$where : no snapshot");
            $this->assertNull($fresh->exported_at);
            $this->assertSame(0, PayrollLine::withoutGlobalScopes()->whereIn('id', $lines)->whereNotNull('export_payload')->count(), "$where : not one payload left behind");
            $this->assertSame(0, DB::table('company_audit_logs')->where('action', 'payroll_run.exported')->where('target_id', (string) $run->id)->count());

            $done = app(ExportPayrollUseCase::class)->execute($run->fresh(), $this->user->id); // the new attempt, from the same state
            $this->assertSame(PayrollRun::STATUS_EXPORTED, $done->fresh()->status, "$where : exported on the new attempt");
            $this->assertSame(3, PayrollLine::withoutGlobalScopes()->whereIn('id', $lines)->whereNotNull('export_payload')->count());
            $this->assertCount(3, $done->fresh()->exported_snapshot['lines']);
        }
    }

    public function test_an_unsupported_format_is_refused_before_anything_is_read_or_written(): void
    {
        [$run, $lines] = $this->validatedRun(1, 'format');
        foreach (['csv', str_repeat('x', 300), ''] as $format) {
            $queries = 0;
            DB::listen(function () use (&$queries) {
                $queries++;
            });
            try {
                app(ExportPayrollUseCase::class)->execute($run, $this->user->id, $format);
                $this->fail("format « $format » accepted");
            } catch (\DomainException $e) {
                $this->assertStringContainsString(mb_substr($format, 0, 20), $e->getMessage());
            }
            $this->assertSame(0, $queries, 'refused before the first query');
        }
        $this->assertSame(PayrollRun::STATUS_VALIDATED, $run->fresh()->status);
        $this->assertNull(PayrollLine::withoutGlobalScopes()->find($lines[0])->export_payload);

    }

    public function test_an_exported_run_is_frozen_for_the_model_and_for_the_database_and_nothing_legitimate_is_blocked(): void
    {
        [$run, $lines] = $this->validatedRun(2, 'frozen');
        // before export : a recompute path rewrites the policy snapshot (the model and the triggers let it through)
        $run->forceFill(['policy_snapshot' => ['snapshot_version' => 'policy-snapshot-v1', 'v' => 1]])->save();
        DB::table('workforce_payroll_runs')->where('id', $run->id)->update(['policy_snapshot' => json_encode(['snapshot_version' => 'policy-snapshot-v1', 'v' => 2])]);
        $this->assertSame(2, $run->fresh()->policy_snapshot['v']);

        $run = app(ExportPayrollUseCase::class)->execute($run, $this->user->id);
        $proof = DB::table('workforce_payroll_runs')->where('id', $run->id)->first();
        $payloads = DB::table('workforce_payroll_lines')->whereIn('id', $lines)->orderBy('id')->pluck('export_payload')->all();

        // the model : a clear refusal, naming what cannot change
        foreach (['status' => PayrollRun::STATUS_VALIDATED, 'exported_snapshot' => ['lines' => []], 'policy_snapshot' => ['v' => 3], 'export_format' => 'csv', 'exported_at' => now()->addDay(), 'exported_by' => $this->user->id + 1, 'export_path' => 'x'] as $field => $value) {
            try {
                $run->fresh()->forceFill([$field => $value])->save();
                $this->fail("model : $field changed on an exported run");
            } catch (\DomainException $e) {
                $this->assertStringContainsString($field, $e->getMessage());
            }
        }
        // the database : a query-builder write is refused too, on the run and on its lines
        foreach (['status' => 'validated', 'exported_snapshot' => '{}', 'policy_snapshot' => null, 'export_format' => 'csv', 'exported_at' => now()->addDay(), 'exported_by' => $this->user->id + 1, 'export_path' => 'x'] as $field => $value) {
            $this->assertRefusedByTheDatabase(fn () => DB::table('workforce_payroll_runs')->where('id', $run->id)->update([$field => $value]), "run.$field");
        }
        foreach (['export_payload' => '{}', 'compensation_snapshot' => '{"x":1}', 'timesheet_snapshot' => '{"x":1}'] as $field => $value) {
            $this->assertRefusedByTheDatabase(fn () => DB::table('workforce_payroll_lines')->where('id', $lines[0])->update([$field => $value]), "line.$field");
        }
        $this->assertEquals($proof, DB::table('workforce_payroll_runs')->where('id', $run->id)->first(), 'the run is exactly as exported');
        $this->assertSame($payloads, DB::table('workforce_payroll_lines')->whereIn('id', $lines)->orderBy('id')->pluck('export_payload')->all());

        // what stays legitimate : the run's own metadata, rewriting a value with itself, another (not exported) run
        $run->fresh()->forceFill(['metadata' => ['note' => 'after export']])->save();
        DB::table('workforce_payroll_runs')->where('id', $run->id)->update(['status' => PayrollRun::STATUS_EXPORTED, 'export_format' => 'json']);
        [$other, $otherLines] = $this->validatedRun(1, 'other');
        DB::table('workforce_payroll_lines')->where('id', $otherLines[0])->update(['export_payload' => '{"draft":true}']);
        $this->assertSame(['note' => 'after export'], $run->fresh()->metadata);
        $this->assertSame(['draft' => true], PayrollLine::withoutGlobalScopes()->find($otherLines[0])->export_payload);
    }

    public function test_two_exports_at_the_same_instant_transition_once_and_overwrite_nothing(): void
    {
        // sequential : the second finds the run exported under the lock
        [$run] = $this->validatedRun(2, 'seq');
        app(ExportPayrollUseCase::class)->execute($run, $this->user->id);
        try {
            app(ExportPayrollUseCase::class)->execute($run, $this->user->id); // the caller's copy still says « validated »
            $this->fail('a second export passed');
        } catch (\DomainException $e) {
            $this->assertStringContainsString(PayrollRun::STATUS_EXPORTED, $e->getMessage());
        }

        if (DB::getDriverName() !== 'mysql' || ! function_exists('pcntl_fork')) {
            return; // sqlite : one writer at a time by construction — the sequential proof above is the guarantee
        }

        config(['database.connections.'.self::CONN => config('database.connections.'.DB::getDefaultConnection())]);
        $default = DB::getDefaultConnection();
        $f = $this->raceFixture(self::CONN);
        $dir = sys_get_temp_dir().'/adr977-race-'.Str::random(6);
        mkdir($dir);
        try {
            $startAt = microtime(true) + 1.0;
            DB::disconnect(self::CONN);
            $pids = [];
            foreach (['a', 'b'] as $who) {
                $pid = pcntl_fork();
                if ($pid === 0) {
                    DB::purge(self::CONN);
                    DB::setDefaultConnection(self::CONN);
                    usleep((int) max(0, ($startAt - microtime(true)) * 1_000_000));
                    try {
                        app()->instance('company.context', Company::findOrFail($f['company']));
                        app(ExportPayrollUseCase::class)->execute(PayrollRun::withoutGlobalScopes()->findOrFail($f['run']), $f['user']);
                        $r = 'ok';
                    } catch (\DomainException $e) {
                        $r = 'refused: '.$e->getMessage();
                    } catch (\Throwable $e) {
                        $r = 'error: '.class_basename($e).' '.Str::limit($e->getMessage(), 200);
                    }
                    file_put_contents("$dir/$who", $r);
                    posix_kill(getmypid(), SIGKILL); // never run the parent's shutdown handlers
                }
                $pids[] = $pid;
            }
            foreach ($pids as $pid) {
                pcntl_waitpid($pid, $status);
            }
            DB::purge(self::CONN);
            DB::setDefaultConnection($default);
            $results = ['a' => @file_get_contents("$dir/a"), 'b' => @file_get_contents("$dir/b")];
            $this->assertSame([], array_filter($results, fn ($r) => $r === false || str_starts_with($r, 'error')), json_encode($results));
            $this->assertSame(1, count(array_filter($results, fn ($r) => $r === 'ok')), 'exactly one export : '.json_encode($results));
            $db = DB::connection(self::CONN);
            $this->assertSame(PayrollRun::STATUS_EXPORTED, $db->table('workforce_payroll_runs')->where('id', $f['run'])->value('status'));
            $this->assertSame(1, $db->table('company_audit_logs')->where('action', 'payroll_run.exported')->where('target_id', (string) $f['run'])->count(), 'one transition recorded');
            $exportedAt = json_decode($db->table('workforce_payroll_runs')->where('id', $f['run'])->value('exported_snapshot'), true)['exported_at'];
            foreach ($db->table('workforce_payroll_lines')->where('payroll_run_id', $f['run'])->pluck('export_payload') as $p) {
                $this->assertNotNull($p, 'every payload written by the one export');
            }
            $this->assertNotNull($exportedAt);
        } finally {
            array_map('unlink', glob("$dir/*") ?: []);
            @rmdir($dir);
            DB::setDefaultConnection($default);
            $this->cleanup($f, self::CONN);
        }
    }

    // ── fixtures ────────────────────────────────────────────────────

    /** @return array{0: PayrollRun, 1: list<int>} a run with $n employees, each with a locked timesheet and a line */
    private function validatedRun(int $n, string $tag, string $status = PayrollRun::STATUS_VALIDATED): array
    {
        // its own company : the export checks the WHOLE population of the company for the period
        $company = Company::create(['name' => 'Export 977 '.$tag, 'slug' => 'export-977-'.Str::slug($tag).'-'.Str::lower(Str::random(4)), 'jobdomain_key' => 'logistique']);
        app()->instance('company.context', $company);
        $start = now()->startOfMonth()->subMonths(2);
        $run = PayrollRun::withoutGlobalScopes()->create(['company_id' => $company->id, 'period_start' => $start->toDateString(),
            'period_end' => $start->copy()->endOfMonth()->toDateString(), 'status' => $status, 'currency' => 'EUR', 'employee_count' => $n,
            'total_worked_minutes' => 9100 * $n, 'total_gross_cents' => 350000 * $n, 'total_overtime_minutes' => 0, 'total_leave_days_hundredths' => 0,
            'idempotency_key' => 'payroll:977:'.$tag.':'.Str::random(6)]);
        $lines = [];
        foreach (range(1, $n) as $i) {
            $lines[] = $this->line($company->id, $run, $start, $this->user->id, "$tag-$i")->id;
        }

        return [$run, $lines];
    }

    private function line(int $companyId, PayrollRun $run, \Carbon\Carbon $start, int $userId, string $tag): PayrollLine
    {
        $employee = Employee::withoutGlobalScopes()->create(['company_id' => $companyId, 'first_name' => 'Salarié', 'last_name' => 'Fictif '.$tag,
            'email' => "fictif-$tag-".Str::random(4).'@example.test', 'employee_number' => 'F977-'.Str::upper(Str::random(6)), 'hire_date' => '2024-01-01', 'status' => 'active']);
        $contract = EmploymentContract::withoutGlobalScopes()->create(['company_id' => $companyId, 'employee_id' => $employee->id, 'contract_type' => 'cdi',
            'work_model_key' => 'horaire', 'weekly_hours' => 35, 'status' => EmploymentContract::STATUS_ACTIVE, 'start_date' => '2024-01-01', 'is_current' => true]);
        CompensationPlan::withoutGlobalScopes()->create(['company_id' => $companyId, 'contract_id' => $contract->id, 'base_salary_cents' => 350000,
            'currency' => 'EUR', 'pay_frequency' => 'monthly', 'overtime_rate_bps' => 2500, 'effective_from' => '2024-01-01']);
        $sheet = TimesheetPeriod::withoutGlobalScopes()->create(['company_id' => $companyId, 'employee_id' => $employee->id,
            'period_start' => $start->toDateString(), 'period_end' => $start->copy()->endOfMonth()->toDateString(), 'status' => TimesheetPeriod::STATUS_LOCKED,
            'total_worked_minutes' => 9100, 'total_break_minutes' => 0, 'total_overtime_minutes' => 0, 'total_planned_minutes' => 9100,
            'total_leave_days_hundredths' => 0, 'anomaly_count' => 0, 'locked_at' => now(), 'locked_by' => $userId]);

        return PayrollLine::withoutGlobalScopes()->create(['company_id' => $companyId, 'payroll_run_id' => $run->id, 'employee_id' => $employee->id,
            'timesheet_period_id' => $sheet->id, 'worked_minutes' => 9100, 'break_minutes' => 0, 'daily_overtime_minutes' => 0, 'weekly_overtime_minutes' => 0,
            'total_overtime_minutes' => 0, 'planned_minutes' => 9100, 'leave_days_hundredths' => 0, 'paid_leave_days_hundredths' => 0,
            'unpaid_leave_days_hundredths' => 0, 'leave_minutes' => 0, 'base_salary_cents' => 350000, 'overtime_rate_bps' => 2500, 'gross_basis_cents' => 350000,
            'gross_breakdown' => ['base_salary_cents' => 350000, 'overtime_cents' => 0, 'unpaid_leave_deduction_cents' => 0, 'gross_basis_cents' => 350000],
            'compensation_snapshot' => ['base_salary_cents' => 350000, 'currency' => 'EUR', 'contract_id' => $contract->id, 'weekly_hours' => 35],
            'timesheet_snapshot' => ['timesheet_period_id' => $sheet->id, 'timesheet_period_ids' => [$sheet->id], 'status' => 'locked'],
            'anomalies' => [], 'export_payload' => null]);
    }

    private function assertRefusedByTheDatabase(\Closure $write, string $what): void
    {
        try {
            $write();
            $this->fail("database : $what changed on an exported run");
        } catch (QueryException $e) {
            $this->assertStringContainsString('ADR-977', $e->getMessage(), $what);
        }
    }

    /** @return array{company: int, user: int, run: int} committed on a second connection, so both processes see it */
    private function raceFixture(string $conn): array
    {
        $previous = DB::getDefaultConnection();
        DB::setDefaultConnection($conn);
        try {
            $tag = Str::lower(Str::random(6));
            $company = Company::create(['name' => 'Race 977 '.$tag, 'slug' => 'race-977-'.$tag, 'jobdomain_key' => 'logistique']);
            $user = User::factory()->create();
            $start = now()->startOfMonth()->subYear();
            $run = PayrollRun::withoutGlobalScopes()->create(['company_id' => $company->id, 'period_start' => $start->toDateString(),
                'period_end' => $start->copy()->endOfMonth()->toDateString(), 'status' => PayrollRun::STATUS_VALIDATED, 'currency' => 'EUR', 'employee_count' => 3,
                'total_worked_minutes' => 27300, 'total_gross_cents' => 1050000, 'total_overtime_minutes' => 0, 'total_leave_days_hundredths' => 0,
                'idempotency_key' => 'payroll:977:race:'.$tag]);
            foreach (range(1, 3) as $i) {
                $this->line($company->id, $run, $start, $user->id, "race-$tag-$i");
            }

            return ['company' => $company->id, 'user' => $user->id, 'run' => $run->id];
        } finally {
            DB::setDefaultConnection($previous);
        }
    }

    private function cleanup(array $f, string $conn): void
    {
        $db = DB::connection($conn);
        $lines = $db->table('workforce_payroll_lines')->where('payroll_run_id', $f['run'])->get(['id', 'employee_id', 'timesheet_period_id']);
        $db->table('workforce_payroll_lines')->where('payroll_run_id', $f['run'])->delete();
        $db->table('workforce_payroll_runs')->where('id', $f['run'])->delete();
        $db->table('company_audit_logs')->where('company_id', $f['company'])->delete();
        $db->table('workforce_timesheet_periods')->whereIn('id', $lines->pluck('timesheet_period_id'))->delete();
        $contracts = $db->table('workforce_employment_contracts')->whereIn('employee_id', $lines->pluck('employee_id'))->pluck('id');
        $db->table('workforce_compensation_plans')->whereIn('contract_id', $contracts)->delete();
        $db->table('workforce_employment_contracts')->whereIn('id', $contracts)->delete();
        $db->table('workforce_employees')->whereIn('id', $lines->pluck('employee_id'))->delete();
        $db->table('companies')->where('id', $f['company'])->delete();
        $db->table('users')->where('id', $f['user'])->delete();
    }
}
