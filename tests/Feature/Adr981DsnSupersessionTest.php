<?php

namespace Tests\Feature;

use App\Core\Audit\CompanyAuditLog;
use App\Core\Models\Company;
use App\Core\Models\User;
use App\Core\Storage\StoredFileReferences;
use App\Core\Storage\TenantStorage;
use App\Core\Workforce\Dsn\DsnAlreadySupersededException;
use App\Core\Workforce\Dsn\DsnSupersession;
use App\Core\Workforce\Dsn\Gateway\NullDsnGateway;
use App\Core\Workforce\DsnDeclaration;
use App\Core\Workforce\PayrollCalculation;
use App\Core\Workforce\PayrollLine;
use App\Core\Workforce\PayrollRun;
use App\Modules\Workforce\ReadModels\DsnDeclarationReadModel;
use App\Modules\Workforce\UseCases\ExportPayrollDsnUseCase;
use App\Modules\Workforce\UseCases\PollDsnDeclarationUseCase;
use App\Modules\Workforce\UseCases\RetryRejectedDsnUseCase;
use App\Modules\Workforce\UseCases\SubmitDsnDeclarationUseCase;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\DsnFullPayrollFixture;
use Tests\TestCase;

/**
 * ADR-981 (lot E) — a rejected DSN declaration is never deleted nor erased : regenerating it (corrected data) or retrying
 * it (same content) creates a NEW declaration linked to it, in one transaction under the run's lock ; the old one keeps
 * its business status and every proof, frozen by the database ; one current declaration per run ; readers say which
 * declarations they mean ; the archive and the screen show the history.
 */
class Adr981DsnSupersessionTest extends TestCase
{
    use DsnFullPayrollFixture;
    use RefreshDatabase;

    private const CONN = 'race981';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->seedDsnCompany();
        $this->seedFullPayrollFixtures();
    }

    protected function tearDown(): void
    {
        DsnSupersession::$afterSupersede = null;
        app()->forgetInstance('company.context');
        parent::tearDown();
    }

    // ── regeneration and retry ──────────────────────────────────────

    public function test_regenerating_a_rejected_declaration_creates_a_linked_one_and_keeps_the_rejected_one_whole(): void
    {
        $rejected = $this->rejected();
        $before = $this->row($rejected->id);

        $new = app(ExportPayrollDsnUseCase::class)->execute($this->payrollRun, $this->user->id);

        $this->assertNotSame($rejected->id, $new->id);
        $this->assertSame($rejected->id, $new->supersedes_id);
        $this->assertSame(DsnDeclaration::STATUS_VALIDATED, $new->status);
        $this->assertNull($new->submission_reference);
        $this->assertNull($new->gateway_status);
        $after = $this->row($rejected->id);
        $this->assertNotNull($after['superseded_at']);
        unset($before['superseded_at'], $after['superseded_at'], $before['current_run_key'], $after['current_run_key']);
        $this->assertSame($before, $after, 'only superseded_at changed on the rejected declaration');
        $this->assertSame('rejected', $after['status'], 'its business status stays « rejected »');
        Storage::disk('local')->assertExists([$after['file_path'], $new->file_path]);
        $this->assertNotSame($after['file_path'], $new->file_path, 'a regeneration never overwrites the file of the rejected one');
        $this->assertSame(1, CompanyAuditLog::where('action', 'dsn_declaration.superseded')->where('target_id', (string) $rejected->id)->count());
        $this->assertSame(1, CompanyAuditLog::where('action', 'dsn_declaration.supersedes')->where('target_id', (string) $new->id)->count());
    }

    public function test_regeneration_from_corrected_data_carries_a_new_snapshot_and_the_old_one_stays(): void
    {
        $rejected = $this->rejected();
        $oldSnapshot = $rejected->payload_snapshot;
        // the correction : the validated calculation is replaced by a corrected one (net and contributions differ)
        $line = PayrollLine::withoutGlobalScopes()->where('payroll_run_id', $this->payrollRun->id)->firstOrFail();
        $calc = PayrollCalculation::withoutGlobalScopes()->where('payroll_line_id', $line->id)->firstOrFail();
        $copy = collect($calc->getAttributes())->except(['id', 'created_at', 'updated_at'])->all();
        $calc->forceDelete();
        Model::unguard();
        PayrollCalculation::withoutGlobalScopes()->create(array_merge($copy, ['gross_total_cents' => 310000, 'net_payable_cents' => 212000,
            'contribution_lines' => json_decode($copy['contribution_lines'], true), 'tax_breakdown' => json_decode($copy['tax_breakdown'], true),
            'relief_lines' => json_decode($copy['relief_lines'], true), 'blocking_anomalies' => [], 'calculation_snapshot' => ['snapshot_version' => 'calc-snapshot-v3']]));
        Model::reguard();

        $new = app(ExportPayrollDsnUseCase::class)->execute($this->payrollRun, $this->user->id);

        $this->assertNotSame($rejected->payload_hash, $new->payload_hash, 'the corrected content');
        $kept = DsnDeclaration::withoutGlobalScopes()->findOrFail($rejected->id);
        $this->assertSame($oldSnapshot, $kept->payload_snapshot, 'the rejected snapshot is never rewritten');
        $this->assertSame($rejected->payload_hash, $kept->payload_hash);
        $this->assertNotSame($oldSnapshot, $new->payload_snapshot);
    }

    public function test_an_identical_retry_reuses_the_verified_content_copies_nothing_of_the_submission_and_goes_through_preflight(): void
    {
        $rejected = $this->rejected('BAN_S21', 'Bloc S21 invalide');
        $retry = app(RetryRejectedDsnUseCase::class)->execute($rejected, null);

        $this->assertSame($rejected->id, $retry->supersedes_id);
        $this->assertSame(DsnDeclaration::STATUS_EXPORTED, $retry->status);
        $this->assertSame($rejected->payload_hash, $retry->payload_hash);
        $this->assertSame($rejected->file_path, $retry->file_path, 'the same file, referenced');
        $this->assertSame($rejected->payload_snapshot, $retry->fresh()->payload_snapshot);
        foreach (['submission_reference', 'submitted_at', 'submitted_by', 'gateway_status', 'gateway_error_code', 'gateway_error_message',
            'technical_receipt_path', 'business_report_path', 'gateway_metadata'] as $column) {
            $this->assertNull($retry->fresh()->{$column}, "$column belongs to the rejected declaration");
        }
        $this->assertSame(0, (int) $retry->fresh()->attempt_count);
        $kept = DsnDeclaration::withoutGlobalScopes()->findOrFail($rejected->id);
        $this->assertSame(['rejected', 'BAN_S21', 'Bloc S21 invalide'], [$kept->status, $kept->gateway_error_code, $kept->gateway_error_message]);
        $this->assertNotNull($kept->submission_reference);

        // submitted through the normal flow : pre-flight checks and hash verification run on the new declaration
        $keptRow = $this->row($rejected->id);
        $submitted = (new SubmitDsnDeclarationUseCase(new NullDsnGateway))->execute($retry->fresh(), $this->user->id);
        $this->assertSame(DsnDeclaration::STATUS_SUBMITTED, $submitted->status);
        $this->assertNotNull($submitted->submission_reference);
        $this->assertSame($keptRow, $this->row($rejected->id), 'the rejected one untouched by the new submission');
    }

    public function test_an_identical_retry_is_refused_when_the_file_no_longer_matches_and_nothing_is_written(): void
    {
        $rejected = $this->rejected();
        Storage::disk('local')->put($rejected->file_path, 'S10.G00.00.001,\'altered\'');
        try {
            app(RetryRejectedDsnUseCase::class)->execute($rejected, null);
            $this->fail('an altered file was retried');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('hash_mismatch', $e->getMessage());
        }
        $this->assertNull(DsnDeclaration::withoutGlobalScopes()->find($rejected->id)->superseded_at);
        $this->assertSame(1, DsnDeclaration::withoutGlobalScopes()->where('payroll_run_id', $this->payrollRun->id)->count());
    }

    public function test_a_replayed_retry_command_creates_nothing_more_and_names_the_successor(): void
    {
        $rejected = $this->rejected();
        $this->artisan('dsn:retry-rejected', ['declaration' => $rejected->id, '--force' => true])->assertSuccessful();
        $successor = DsnDeclaration::withoutGlobalScopes()->where('supersedes_id', $rejected->id)->value('id');
        $this->artisan('dsn:retry-rejected', ['declaration' => $rejected->id, '--force' => true])
            ->expectsOutputToContain("already replaced by #{$successor}")->assertSuccessful();
        $this->assertSame(2, DsnDeclaration::withoutGlobalScopes()->where('payroll_run_id', $this->payrollRun->id)->count());
        $this->expectException(DsnAlreadySupersededException::class);
        app(RetryRejectedDsnUseCase::class)->execute(DsnDeclaration::withoutGlobalScopes()->find($rejected->id), null);
    }

    public function test_a_failure_while_creating_the_successor_rolls_everything_back_and_a_new_attempt_succeeds(): void
    {
        $rejected = $this->rejected();
        $before = $this->row($rejected->id);
        $logs = CompanyAuditLog::count();
        $files = Storage::disk('local')->allFiles();
        DsnSupersession::$afterSupersede = fn () => throw new \RuntimeException('injected failure');
        foreach (['retry' => fn () => app(RetryRejectedDsnUseCase::class)->execute($rejected, null),
            'regeneration' => fn () => app(ExportPayrollDsnUseCase::class)->execute($this->payrollRun, $this->user->id)] as $what => $attempt) {
            try {
                $attempt();
                $this->fail("$what passed");
            } catch (\RuntimeException $e) {
                $this->assertSame('injected failure', $e->getMessage(), $what);
            }
            $this->assertSame($before, $this->row($rejected->id), "$what : the rejected declaration is still the current one, unchanged");
            $this->assertSame(1, DsnDeclaration::withoutGlobalScopes()->where('payroll_run_id', $this->payrollRun->id)->count(), "$what : no successor");
            $this->assertSame($logs, CompanyAuditLog::count(), "$what : nothing audited");
            $this->assertEqualsCanonicalizing($files, Storage::disk('local')->allFiles(), "$what : the file written for it is released");
        }
        DsnSupersession::$afterSupersede = null;
        $new = app(ExportPayrollDsnUseCase::class)->execute($this->payrollRun, $this->user->id);
        $this->assertSame($rejected->id, $new->supersedes_id);
    }

    public function test_a_chain_of_three_declarations_has_one_current_and_reads_in_order(): void
    {
        $first = $this->rejected();
        $second = app(RetryRejectedDsnUseCase::class)->execute($first, null);
        $this->reject((new SubmitDsnDeclarationUseCase(new NullDsnGateway))->execute($second->fresh(), $this->user->id), 'BAN_2', 'second rejection');
        $third = app(ExportPayrollDsnUseCase::class)->execute($this->payrollRun, $this->user->id);

        $chain = DsnDeclarationReadModel::chain($third);
        $this->assertSame([$first->id, $second->id, $third->id], array_column($chain, 'id'));
        $this->assertSame([null, $first->id, $second->id], array_column($chain, 'supersedes_id'));
        $this->assertSame([$second->id, $third->id, null], array_column($chain, 'superseded_by'));
        $this->assertSame([false, false, true], array_column($chain, 'is_current'));
        $this->assertSame(['rejected', 'rejected', 'validated'], array_column($chain, 'status'));
        $this->assertSame(['Rejet fictif', 'second rejection', null], array_column($chain, 'gateway_error_message'), 'each rejection reason stays its own');
        foreach ($chain as $entry) {
            $this->assertArrayNotHasKey('payload_snapshot', $entry);
            $this->assertArrayNotHasKey('current_run_key', $entry);
            $this->assertArrayNotHasKey('validation_errors', $entry);
        }
    }

    // ── what the database guarantees, whatever the write path ──────

    public function test_one_current_declaration_per_run_and_one_successor_are_enforced_by_the_database(): void
    {
        $rejected = $this->rejected();
        $this->assertRefused(fn () => DB::table('workforce_dsn_declarations')->insert($this->bare(['status' => 'validated'])), 'UNIQUE|Duplicate|unique', 'a second current declaration');
        $successor = app(RetryRejectedDsnUseCase::class)->execute($rejected, null);
        $this->assertRefused(fn () => DB::table('workforce_dsn_declarations')->insert($this->bare(['status' => 'validated', 'supersedes_id' => $rejected->id])),
            'UNIQUE|Duplicate|unique', 'a second successor');
        $this->assertSame(1, DsnDeclaration::withoutGlobalScopes()->where('payroll_run_id', $this->payrollRun->id)->current()->count());
        $this->assertSame($successor->id, DsnDeclaration::withoutGlobalScopes()->where('payroll_run_id', $this->payrollRun->id)->current()->value('id'));
    }

    public function test_a_link_to_a_foreign_current_or_own_declaration_is_refused_and_a_link_never_changes(): void
    {
        $rejected = $this->rejected();
        DB::table('workforce_dsn_declarations')->where('id', $rejected->id)->update(['superseded_at' => now()]); // replaced, successor about to be inserted
        // another company
        $other = Company::withoutGlobalScopes()->create(['name' => 'Autre', 'slug' => 'autre-981', 'jobdomain_key' => 'tech', 'market_key' => 'FR']);
        $this->assertRefused(fn () => DB::table('workforce_dsn_declarations')->insert($this->bare(['company_id' => $other->id, 'supersedes_id' => $rejected->id])), 'ADR-981', 'another company');
        // another run of the same company
        $run = PayrollRun::withoutGlobalScopes()->create(['company_id' => $this->company->id, 'period_start' => '2026-02-01', 'period_end' => '2026-02-28',
            'status' => 'validated', 'currency' => 'EUR', 'employee_count' => 0, 'total_worked_minutes' => 0, 'total_gross_cents' => 0, 'total_overtime_minutes' => 0,
            'total_leave_days_hundredths' => 0, 'idempotency_key' => 'payroll:981:'.Str::random(6)]);
        $this->assertRefused(fn () => DB::table('workforce_dsn_declarations')->insert($this->bare(['payroll_run_id' => $run->id, 'supersedes_id' => $rejected->id])), 'ADR-981', 'another run');
        // a declaration that does not exist yet (its own id), born already replaced
        $next = (int) DB::table('workforce_dsn_declarations')->max('id') + 1;
        $this->assertRefused(fn () => DB::table('workforce_dsn_declarations')->insert($this->bare(['id' => $next, 'supersedes_id' => $next])), 'ADR-981', 'itself');
        $this->assertRefused(fn () => DB::table('workforce_dsn_declarations')->insert($this->bare(['superseded_at' => now()])), 'ADR-981', 'born replaced');

        // a valid link, then never changed : no cycle can be built
        $successor = DB::table('workforce_dsn_declarations')->insertGetId($this->bare(['supersedes_id' => $rejected->id]));
        $this->assertRefused(fn () => DB::table('workforce_dsn_declarations')->where('id', $successor)->update(['supersedes_id' => null]), 'ADR-981', 'link removed');
        // a current declaration is refused as a predecessor : the successor of the successor first needs it replaced
        $this->assertRefused(fn () => DB::table('workforce_dsn_declarations')->insert($this->bare(['supersedes_id' => $successor])), 'ADR-981', 'a current predecessor');
    }

    public function test_the_proof_is_frozen_by_the_database_and_nothing_transmitted_or_linked_is_deleted(): void
    {
        $rejected = $this->rejected();
        // the former resetForRetry, as a raw write : refused
        $this->assertRefused(fn () => DB::table('workforce_dsn_declarations')->where('id', $rejected->id)->update(['status' => 'exported', 'gateway_status' => null,
            'gateway_error_code' => null, 'gateway_error_message' => null, 'submission_reference' => null, 'attempt_count' => 0]), 'ADR-981', 'reset of a rejected one');
        $this->assertRefused(fn () => DB::table('workforce_dsn_declarations')->where('id', $rejected->id)->update(['superseded_at' => now(), 'gateway_error_message' => 'x']),
            'ADR-981', 'replacing while changing anything else');
        $this->assertRefused(fn () => DB::table('workforce_dsn_declarations')->where('id', $rejected->id)->delete(), 'ADR-981', 'deleting a rejected one');

        $successor = app(RetryRejectedDsnUseCase::class)->execute($rejected, null);
        foreach (['updated_at' => now()->addDay(), 'superseded_at' => null, 'payload_snapshot' => '{}', 'file_path' => 'x.dsn'] as $column => $value) {
            $this->assertRefused(fn () => DB::table('workforce_dsn_declarations')->where('id', $rejected->id)->update([$column => $value]), 'ADR-981', "replaced : $column");
        }
        $this->assertRefused(fn () => DsnDeclaration::withoutGlobalScopes()->find($rejected->id)->forceFill(['period_month' => '2026-02'])->saveQuietly(), 'ADR-981|immutable', 'replaced, Eloquent');
        $this->assertRefused(fn () => DB::table('workforce_dsn_declarations')->where('id', $successor->id)->delete(), 'ADR-981', 'deleting a successor');

        // a declaration never transmitted, never linked : deletable as before
        $plain = DB::table('workforce_dsn_declarations')->insertGetId($this->bare(['status' => 'validated', 'payroll_run_id' => $this->otherRun()]));
        $this->assertSame(1, DB::table('workforce_dsn_declarations')->where('id', $plain)->delete());
    }

    public function test_a_submitted_or_accepted_declaration_is_never_replaced(): void
    {
        $submitted = (new SubmitDsnDeclarationUseCase(new NullDsnGateway))->execute($this->exported(), $this->user->id);
        foreach ([fn () => DsnSupersession::replace($submitted, [], null, 'regeneration'), fn () => app(ExportPayrollDsnUseCase::class)->execute($this->payrollRun, $this->user->id)] as $attempt) {
            try {
                $attempt();
                $this->fail('a submitted declaration was replaced');
            } catch (\DomainException $e) {
                $this->assertStringContainsString('submitted', $e->getMessage());
            }
        }
        $this->assertRefused(fn () => DB::table('workforce_dsn_declarations')->where('id', $submitted->id)->update(['superseded_at' => now()]), 'ADR-981', 'raw replacement of a submitted one');
        (new SubmitDsnDeclarationUseCase(new NullDsnGateway))->markAccepted($submitted->fresh(), $this->user->id);
        $this->assertRefused(fn () => DB::table('workforce_dsn_declarations')->where('id', $submitted->id)->update(['superseded_at' => now()]), 'ADR-981', 'raw replacement of an accepted one');
    }

    public function test_no_gateway_answer_ever_reaches_a_replaced_declaration(): void
    {
        $rejected = $this->rejected();
        app(RetryRejectedDsnUseCase::class)->execute($rejected, null);
        $before = $this->row($rejected->id);
        $result = app(PollDsnDeclarationUseCase::class)->execute(DsnDeclaration::withoutGlobalScopes()->find($rejected->id), $this->user->id);
        $this->assertSame('skipped', $result['result']);
        $this->artisan('dsn:poll-pending')->assertSuccessful();
        $this->assertSame($before, $this->row($rejected->id));
        foreach (['markAccepted', 'markRejected'] as $answer) {
            try {
                (new SubmitDsnDeclarationUseCase(new NullDsnGateway))->{$answer}(DsnDeclaration::withoutGlobalScopes()->find($rejected->id), $this->user->id);
            } catch (\Throwable) {
                // refused : what matters is below
            }
            $this->assertSame($before, $this->row($rejected->id), "$answer never lands on the replaced declaration");
        }
    }

    public function test_deleting_the_run_or_the_company_of_a_kept_declaration_is_refused_whatever_the_engine(): void
    {
        $rejected = $this->rejected();
        // a cascade fires no trigger on MySQL : the parents guard themselves
        $this->assertRefused(fn () => DB::table('workforce_payroll_runs')->where('id', $this->payrollRun->id)->delete(), 'ADR-981', 'deleting the run');
        $this->assertRefused(fn () => DB::table('companies')->where('id', $this->company->id)->delete(), 'ADR-981', 'deleting the company');
        $this->assertNotNull(DsnDeclaration::withoutGlobalScopes()->find($rejected->id));

        // a run whose declarations were never transmitted is still deleted, its declaration with it (as before)
        $run = $this->otherRun();
        $plain = DB::table('workforce_dsn_declarations')->insertGetId($this->bare(['payroll_run_id' => $run, 'period_month' => '2026-03']));
        $this->assertSame(1, DB::table('workforce_payroll_runs')->where('id', $run)->delete());
        $this->assertNull(DB::table('workforce_dsn_declarations')->find($plain));
    }

    public function test_an_uncertain_outcome_blocks_any_successor_and_any_new_submission_of_the_run(): void
    {
        // submitted, then the polling gives up after 72 h : « rejected », poll_timeout — Net-Entreprises may have accepted it
        $submitted = (new SubmitDsnDeclarationUseCase(new NullDsnGateway))->execute($this->exported(), $this->user->id);
        // M-D.2 : filed with Net-Entreprises (a simulation reached no organisation and is never timed out)
        DB::table('workforce_dsn_declarations')->where('id', $submitted->id)->update(['submitted_at' => now()->subHours(80),
            'gateway_driver' => 'net-entreprises', 'gateway_environment' => 'sandbox']);
        $result = app(PollDsnDeclarationUseCase::class)->execute(DsnDeclaration::withoutGlobalScopes()->find($submitted->id), $this->user->id);
        $timedOut = DsnDeclaration::withoutGlobalScopes()->find($submitted->id);
        $this->assertSame(['rejected', 'poll_timeout'], [$timedOut->status, $timedOut->gateway_status], json_encode($result['result']));
        $this->assertTrue($timedOut->hasUncertainOutcome());

        foreach (['retry' => fn () => app(RetryRejectedDsnUseCase::class)->execute($timedOut, null),
            'regeneration' => fn () => app(ExportPayrollDsnUseCase::class)->execute($this->payrollRun, $this->user->id),
            'primitive' => fn () => DsnSupersession::replace($timedOut, [], null, 'regeneration')] as $what => $attempt) {
            try {
                $attempt();
                $this->fail("$what passed on an uncertain outcome");
            } catch (\DomainException $e) {
                $this->assertStringContainsString((string) $timedOut->id, $e->getMessage(), $what);
            }
        }
        $this->artisan('dsn:retry-rejected', ['declaration' => $timedOut->id, '--force' => true])->assertFailed();
        $this->assertSame(1, DsnDeclaration::withoutGlobalScopes()->where('payroll_run_id', $this->payrollRun->id)->count(), 'no successor, whatever the path');
        $this->assertNull($timedOut->fresh()->superseded_at);
    }

    public function test_a_run_reset_after_a_timeout_before_adr981_cannot_be_submitted_again(): void
    {
        // the former dsn:retry-rejected erased poll_timeout from the row ; only its audit kept it
        $legacy = $this->exported();
        CompanyAuditLog::create(['company_id' => $legacy->company_id, 'actor_id' => null, 'actor_type' => 'system', 'action' => 'dsn_declaration.retry_rejected',
            'target_type' => 'dsn_declaration', 'target_id' => (string) $legacy->id, 'created_at' => now(),
            'metadata' => ['category' => 'workforce.dsn.ops', 'previous_gateway_status' => 'poll_timeout', 'previous_error_code' => 'polling_timeout']]);
        $this->assertTrue($legacy->fresh()->hasUncertainOutcome());
        try {
            (new SubmitDsnDeclarationUseCase(new NullDsnGateway))->execute($legacy->fresh(), $this->user->id);
            $this->fail('a run of unknown outcome was submitted again');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('2026-01', $e->getMessage());
        }
        $this->assertSame('exported', $legacy->fresh()->status);
    }

    // ── what « never transmitted » means ───────────────────────────

    public function test_in_place_regeneration_only_when_no_transmission_is_recorded(): void
    {
        $exported = $this->exported();
        $again = app(ExportPayrollDsnUseCase::class)->execute($this->payrollRun, $this->user->id);
        $this->assertSame($exported->id, $again->id, 'exported, never transmitted : idempotent, as before');

        // a refused pre-flight sent nothing : still regenerated in place
        $this->audit($exported, 'preflight_failed');
        $this->assertFalse($exported->fresh()->hasTransmissionTrace());
        // an attempt that reached the gateway is a transmission attempt : a new declaration, the attempted one kept
        $this->audit($exported, 'gateway_failure');
        $this->assertTrue($exported->fresh()->hasTransmissionTrace());
        $new = app(ExportPayrollDsnUseCase::class)->execute($this->payrollRun, $this->user->id);
        $this->assertSame($exported->id, $new->supersedes_id);
        $this->assertSame('exported', DsnDeclaration::withoutGlobalScopes()->find($exported->id)->status);
    }

    public function test_a_declaration_reset_by_the_former_command_keeps_its_submission_and_is_regenerated_not_resubmitted(): void
    {
        // what dsn:retry-rejected left before ADR-981 : « exported », gateway columns erased, submitted_at kept
        $legacy = $this->exported();
        DB::table('workforce_dsn_declarations')->where('id', $legacy->id)->update(['submitted_at' => now()->subDays(3), 'submitted_by' => $this->user->id]);
        try {
            (new SubmitDsnDeclarationUseCase(new NullDsnGateway))->execute($legacy->fresh(), $this->user->id);
            $this->fail('a once transmitted declaration was submitted again');
        } catch (\DomainException $e) {
            $this->assertStringContainsString((string) $legacy->id, $e->getMessage());
        }
        $new = app(ExportPayrollDsnUseCase::class)->execute($this->payrollRun, $this->user->id);
        $this->assertSame($legacy->id, $new->supersedes_id);
        $this->assertNotNull(DsnDeclaration::withoutGlobalScopes()->find($legacy->id)->submitted_at);
    }

    // ── readers, tenant, files ──────────────────────────────────────

    public function test_each_reader_reads_what_it_means_and_another_company_reads_nothing(): void
    {
        $rejected = $this->rejected();
        $current = app(RetryRejectedDsnUseCase::class)->execute($rejected, null);
        $cid = $this->company->id;

        $this->assertSame($current->id, DsnDeclarationReadModel::forPayrollRun($cid, $this->payrollRun->id)->id);
        $this->assertNull(DsnDeclarationReadModel::forPayrollRun($cid + 1000, $this->payrollRun->id), 'never another company');
        $this->assertSame($current->id, DsnDeclarationReadModel::latestForPeriod($cid, '2026-01')->id);
        $this->assertSame([$current->id], DsnDeclarationReadModel::latestByCompanyPeriod($cid)->pluck('id')->all());
        $this->assertSame([], collect(DsnDeclarationReadModel::failedAndRejected($cid)->items())->pluck('id')->all(), 'a replaced rejection needs no attention');
        $stats = DsnDeclarationReadModel::statistics($cid);
        $this->assertSame([1, ['exported' => 1], 1], [$stats['total'], $stats['by_status'], $stats['superseded']]);
        $this->assertEqualsCanonicalizing([$rejected->id, $current->id], collect(DsnDeclarationReadModel::forCompany($cid)->items())->pluck('id')->all(), 'the list is the history');
        $this->assertSame($rejected->id, DsnDeclarationReadModel::detail($rejected->id)->id, 'a replaced declaration stays readable by its id');

        // HTTP : the detail serves the chain, never the technical key ; another company gets nothing
        $this->company->memberships()->create(['user_id' => $this->user->id, 'role' => 'owner']);
        $this->enableModules();
        $res = $this->actingAs($this->user)->getJson("/api/workforce/dsn/{$rejected->id}", ['X-Company-Id' => (string) $cid])->assertOk();
        $this->assertSame([$rejected->id, $current->id], array_column($res->json('chain'), 'id'));
        $this->assertSame($current->id, $res->json('declaration.successor.id'));
        $this->assertStringNotContainsString('current_run_key', $res->getContent());
        $this->assertStringNotContainsString('payload_snapshot', $res->getContent());
        $list = $this->actingAs($this->user)->getJson('/api/workforce/dsn', ['X-Company-Id' => (string) $cid])->assertOk();
        $this->assertStringNotContainsString('current_run_key', $list->getContent());

        $stranger = User::factory()->create();
        $other = Company::withoutGlobalScopes()->create(['name' => 'Autre', 'slug' => 'autre-981b', 'jobdomain_key' => 'tech', 'market_key' => 'FR']);
        $other->memberships()->create(['user_id' => $stranger->id, 'role' => 'owner']);
        foreach (['workforce', 'workforce_payroll'] as $key) { // same modules : the refusal below is the company filter, not a module gate
            \App\Core\Modules\CompanyModuleActivationReason::create(['company_id' => $other->id, 'module_key' => $key,
                'reason' => \App\Core\Modules\CompanyModuleActivationReason::REASON_DIRECT]);
        }
        \App\Core\Modules\ModuleRegistry::clearCache();
        $this->actingAs($stranger)->getJson('/api/workforce/dsn', ['X-Company-Id' => (string) $other->id])->assertOk()->assertJsonPath('total', 0);
        $this->actingAs($stranger)->getJson("/api/workforce/dsn/{$rejected->id}", ['X-Company-Id' => (string) $other->id])->assertNotFound();
    }

    public function test_the_shared_file_of_a_retry_is_counted_once_and_never_released_while_either_points_to_it(): void
    {
        $rejected = $this->rejected();
        $retry = app(RetryRejectedDsnUseCase::class)->execute($rejected, null);
        $this->assertSame(2, StoredFileReferences::count($rejected->file_path));
        $this->assertFalse(app(TenantStorage::class)->release('local', $rejected->file_path), 'still referenced');
        Storage::disk('local')->assertExists($rejected->file_path);
        $this->assertSame(1, DB::table('stored_files')->where('path_hash', \App\Core\Storage\StoredFile::hashOf('local', $rejected->file_path))->count(), 'one stored file');
        $this->assertSame($rejected->file_path, $retry->file_path);
    }

    public function test_rolling_back_the_migration_is_refused_while_a_history_exists(): void
    {
        app(RetryRejectedDsnUseCase::class)->execute($this->rejected(), null);
        $migration = require database_path('migrations/2027_01_16_000100_adr981_dsn_declaration_supersession.php');
        $this->expectExceptionMessage('ADR-981 rollback refused');
        $migration->down();
    }

    // ── a real race (MySQL, two processes) ──────────────────────────

    public function test_two_concurrent_retries_create_exactly_one_successor(): void
    {
        if (DB::getDriverName() !== 'mysql' || ! function_exists('pcntl_fork')) {
            $this->markTestSkipped('MySQL and pcntl : SQLite has one writer at a time by construction (the sequential tests above)');
        }
        $default = DB::getDefaultConnection();
        $this->useRaceDatabase($default);
        $disk = Storage::disk('local');
        $f = $this->raceFixture();
        $dir = sys_get_temp_dir().'/adr981-race-'.Str::random(6);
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
                    Storage::set('local', $disk);
                    usleep((int) max(0, ($startAt - microtime(true)) * 1_000_000));
                    try {
                        $s = app(RetryRejectedDsnUseCase::class)->execute(DsnDeclaration::withoutGlobalScopes()->findOrFail($f['declaration']), null);
                        $r = 'ok '.$s->id;
                    } catch (DsnAlreadySupersededException $e) {
                        $r = 'refused '.$e->successorId;
                    } catch (\Throwable $e) {
                        $r = 'error: '.class_basename($e).' '.Str::limit($e->getMessage(), 200);
                    }
                    file_put_contents("$dir/$who", $r);
                    posix_kill(getmypid(), SIGKILL);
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
            $ok = array_values(array_filter($results, fn ($r) => str_starts_with($r, 'ok ')));
            $refused = array_values(array_filter($results, fn ($r) => str_starts_with($r, 'refused ')));
            $this->assertCount(1, $ok, json_encode($results));
            $this->assertCount(1, $refused, json_encode($results));
            $this->assertSame(substr($ok[0], 3), substr($refused[0], 8), 'the refused one names the successor');
            $db = DB::connection(self::CONN);
            $this->assertSame(1, $db->table('workforce_dsn_declarations')->where('supersedes_id', $f['declaration'])->count());
            $this->assertSame(1, $db->table('workforce_dsn_declarations')->where('payroll_run_id', $f['run'])->whereNull('superseded_at')->count());
            $this->assertSame('rejected', $db->table('workforce_dsn_declarations')->where('id', $f['declaration'])->value('status'));
        } finally {
            array_map('unlink', glob("$dir/*") ?: []);
            @rmdir($dir);
            DB::setDefaultConnection($default);
            // the run, its company and its declarations are KEPT (the guarantee : the delete triggers refuse them). They were
            // committed by two processes, so they live in the race's own base, never in the suite's (where they would count).
            DB::purge(self::CONN);
        }
    }

    /**
     * The race needs rows COMMITTED (two processes) that ADR-981 then forbids deleting : they go to a base of their own,
     * « <test base>_race », migrated here (nothing to do once up to date), so the suite's base never holds them.
     */
    private function useRaceDatabase(string $default): void
    {
        $main = config("database.connections.$default");
        $race = $main['database'].'_race';
        $this->assertMatchesRegularExpression('/^leezr_test_[A-Za-z0-9_]+$/', $race, 'the race base is a test base');
        config(['database.connections.'.self::CONN => $main]);
        DB::connection(self::CONN)->statement("CREATE DATABASE IF NOT EXISTS `$race`"); // its own session : the suite's transaction is untouched
        DB::purge(self::CONN);
        $migrate = new \Symfony\Component\Process\Process([PHP_BINARY, base_path('artisan'), 'migrate', '--force', '--no-interaction'], base_path(), [
            'DB_CONNECTION' => 'mysql', 'DB_HOST' => $main['host'], 'DB_PORT' => (string) $main['port'], 'DB_DATABASE' => $race,
            'DB_USERNAME' => $main['username'], 'DB_PASSWORD' => (string) $main['password'], 'APP_ENV' => 'testing'], null, 600);
        $migrate->run();
        $this->assertTrue($migrate->isSuccessful(), 'race base migration : '.Str::limit($migrate->getErrorOutput().$migrate->getOutput(), 800));
        config(['database.connections.'.self::CONN.'.database' => $race]);
    }

    // ── fixtures ────────────────────────────────────────────────────

    private function exported(): DsnDeclaration
    {
        $declaration = app(ExportPayrollDsnUseCase::class)->execute($this->payrollRun, $this->user->id);
        $declaration->transitionTo(DsnDeclaration::STATUS_EXPORTED);
        $declaration->exported_by = $this->user->id;
        $declaration->exported_at = now();
        $declaration->save();

        return $declaration->fresh();
    }

    /** a real declaration : generated, exported, submitted (null gateway), rejected by the administration */
    private function rejected(string $code = 'BAN_FORMAT', string $message = 'Rejet fictif'): DsnDeclaration
    {
        $submitted = (new SubmitDsnDeclarationUseCase(new NullDsnGateway))->execute($this->exported(), $this->user->id);

        return $this->reject($submitted, $code, $message);
    }

    private function reject(DsnDeclaration $submitted, string $code, string $message): DsnDeclaration
    {
        $submitted->gateway_error_code = $code;
        (new SubmitDsnDeclarationUseCase(new NullDsnGateway))->markRejected($submitted, $this->user->id, $message);

        return DsnDeclaration::withoutGlobalScopes()->findOrFail($submitted->id);
    }

    /** @return array<string, mixed> the row as stored */
    private function row(int $id): array
    {
        return (array) DB::table('workforce_dsn_declarations')->where('id', $id)->first();
    }

    /** a minimal row of this company and run, for the raw-write checks */
    private function bare(array $overrides = []): array
    {
        return array_merge(['company_id' => $this->company->id, 'payroll_run_id' => $this->payrollRun->id, 'declaration_type' => 'monthly',
            'period_month' => '2026-01', 'status' => 'validated', 'created_at' => now(), 'updated_at' => now()], $overrides);
    }

    private function otherRun(): int
    {
        return PayrollRun::withoutGlobalScopes()->create(['company_id' => $this->company->id, 'period_start' => '2026-03-01', 'period_end' => '2026-03-31',
            'status' => 'validated', 'currency' => 'EUR', 'employee_count' => 0, 'total_worked_minutes' => 0, 'total_gross_cents' => 0, 'total_overtime_minutes' => 0,
            'total_leave_days_hundredths' => 0, 'idempotency_key' => 'payroll:981:other:'.Str::random(6)])->id;
    }

    private function audit(DsnDeclaration $declaration, string $result): void
    {
        CompanyAuditLog::create(['company_id' => $declaration->company_id, 'actor_id' => $this->user->id, 'actor_type' => 'user',
            'action' => 'dsn_declaration.submit_attempt', 'target_type' => 'dsn_declaration', 'target_id' => (string) $declaration->id,
            'metadata' => ['category' => 'workforce.dsn.submit', 'result' => $result], 'created_at' => now()]);
    }

    private function assertRefused(\Closure $write, string $pattern, string $what): void
    {
        try {
            DB::transaction(fn () => $write());
            $this->fail("not refused : $what");
        } catch (QueryException|\RuntimeException $e) {
            $this->assertMatchesRegularExpression("/{$pattern}/", $e->getMessage(), $what);
        }
    }

    /** what an HTTP call needs (the Adr978 precedent) : the job domain, the modules active for the company, the permission catalog */
    private function enableModules(): void
    {
        Model::unguard();
        \App\Core\Jobdomains\Jobdomain::create(['key' => 'tech', 'label' => 'Tech', 'default_modules' => ['workforce', 'workforce_payroll']]);
        foreach (['workforce' => 'Workforce', 'workforce_payroll' => 'Payroll'] as $key => $name) {
            \App\Core\Modules\PlatformModule::create(['key' => $key, 'name' => $name, 'is_enabled_globally' => true]);
            \App\Core\Modules\CompanyModuleActivationReason::create(['company_id' => $this->company->id, 'module_key' => $key,
                'reason' => \App\Core\Modules\CompanyModuleActivationReason::REASON_DIRECT]);
        }
        \App\Company\RBAC\CompanyPermissionCatalog::sync();
        \App\Core\Modules\ModuleRegistry::clearCache();
        Model::reguard();
    }

    /** @return array{company: int, run: int, declaration: int} committed on a second connection, so both processes see it */
    private function raceFixture(): array
    {
        $db = DB::connection(self::CONN);
        $tag = Str::lower(Str::random(6));
        $at = ['created_at' => now(), 'updated_at' => now()];
        $company = $db->table('companies')->insertGetId(['name' => 'Race 981 '.$tag, 'slug' => 'race-981-'.$tag, 'jobdomain_key' => 'tech'] + $at); // no market : its row is not committed (the test's own transaction)
        $run = $db->table('workforce_payroll_runs')->insertGetId(['company_id' => $company, 'period_start' => '2025-01-01', 'period_end' => '2025-01-31',
            'status' => 'validated', 'currency' => 'EUR', 'employee_count' => 0, 'total_worked_minutes' => 0, 'total_gross_cents' => 0, 'total_overtime_minutes' => 0,
            'total_leave_days_hundredths' => 0, 'idempotency_key' => 'payroll:981:race:'.$tag] + $at);
        $path = "workforce/dsn/{$company}/race_{$tag}.dsn";
        Storage::disk('local')->put($path, 'S10.G00.00.001,\'race\'');
        $declaration = $db->table('workforce_dsn_declarations')->insertGetId(['company_id' => $company, 'payroll_run_id' => $run, 'declaration_type' => 'monthly',
            'period_month' => '2025-01', 'status' => 'rejected', 'file_path' => $path, 'payload_hash' => hash('sha256', 'S10.G00.00.001,\'race\''),
            'payload_snapshot' => json_encode(['company' => ['siret' => '73282932000074']]), 'submitted_at' => now(), 'submission_reference' => 'NE-RACE-'.$tag,
            'gateway_status' => 'ban_rejected'] + $at);

        return ['company' => $company, 'run' => $run, 'declaration' => $declaration];
    }
}
