<?php

namespace Tests\Feature;

use App\Core\Audit\CompanyAuditLog;
use App\Core\Workforce\Dsn\DsnGatewayReturn;
use App\Core\Workforce\Dsn\Gateway\DsnGatewayInterface;
use App\Core\Workforce\Dsn\Gateway\DsnPollingInterface;
use App\Core\Workforce\Dsn\Gateway\DsnPollingResult;
use App\Core\Workforce\Dsn\Gateway\DsnSubmissionResult;
use App\Core\Workforce\Dsn\Gateway\NullDsnGateway;
use App\Core\Workforce\DsnDeclaration;
use App\Modules\Workforce\UseCases\ExportPayrollDsnUseCase;
use App\Modules\Workforce\UseCases\PollDsnDeclarationUseCase;
use App\Modules\Workforce\UseCases\ResolveDsnOutcomeUseCase;
use App\Modules\Workforce\UseCases\SubmitDsnDeclarationUseCase;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\DsnFullPayrollFixture;
use Tests\TestCase;

/**
 * M-D.2 — late answers and uncertain transmissions : the history is append-only, a late explicit answer is recorded
 * without rewriting the declaration, an operator establishes the outcome only with a decision, a proof and an
 * explanation ; « received » never lets the run be filed again, « not received » does. Nothing is sent anywhere.
 */
class MD2DsnOutcomeTest extends TestCase
{
    use DsnFullPayrollFixture;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Storage::fake('quarantine');
        config(['documents.scanner.driver' => 'simulated']); // M-D.2 : proofs go through the antivirus pipeline
        $this->seedDsnCompany();
        $this->seedFullPayrollFixtures();
    }

    protected function tearDown(): void
    {
        app()->forgetInstance('company.context');
        parent::tearDown();
    }

    public function test_a_timeout_is_recorded_as_such_and_a_late_acceptance_is_appended_without_rewriting_the_declaration(): void
    {
        $timedOut = $this->timedOut(real: true);
        $this->assertSame(['aee', 'poll_timeout'], DsnGatewayReturn::historyOf($timedOut)->pluck('kind')->all());
        $before = (array) DB::table('workforce_dsn_declarations')->where('id', $timedOut->id)->first();

        config(['workforce.dsn.submit_enabled' => true]);
        $useCase = new ResolveDsnOutcomeUseCase($this->answering(new DsnPollingResult('cco_accepted', true, businessReportPath: 'workforce/dsn/returns/x/cco.xml')));
        $this->assertSame('recorded', $useCase->lateAnswer($timedOut, 0));

        $this->assertSame($before, (array) DB::table('workforce_dsn_declarations')->where('id', $timedOut->id)->first(), 'the declaration is never rewritten');
        $late = DsnGatewayReturn::historyOf($timedOut)->last();
        $this->assertSame(['cco', true, 'gateway'], [$late->kind, $late->late, $late->source]);
        $fresh = $timedOut->fresh();
        $this->assertSame('received', $fresh->establishedOutcome());
        $this->assertFalse($fresh->hasUncertainOutcome());
        $this->assertTrue(DsnDeclaration::runHasUncertainOutcome($fresh->company_id, $fresh->payroll_run_id), 'held by the organisation : never filed again');
        $this->expectExceptionMessageMatches('/#'.$fresh->id.'/');
        app(ExportPayrollDsnUseCase::class)->execute($this->payrollRun, $this->user->id);
    }

    public function test_a_late_rejection_lets_the_run_be_filed_again_and_a_pending_answer_records_nothing(): void
    {
        $timedOut = $this->timedOut(real: true);
        config(['workforce.dsn.submit_enabled' => true]);
        $this->assertSame('pending', (new ResolveDsnOutcomeUseCase($this->answering(DsnPollingResult::pending())))->lateAnswer($timedOut, 0));
        $this->assertSame(2, DsnGatewayReturn::historyOf($timedOut)->count(), 'nothing deduced from a pending answer');

        $ban = new DsnPollingResult('ban_rejected', true, errorCode: 'BAN_X', errorMessage: 'Rejet fictif');
        $this->assertSame('recorded', (new ResolveDsnOutcomeUseCase($this->answering($ban)))->lateAnswer($timedOut, 0));
        $this->assertSame('not_received', $timedOut->fresh()->establishedOutcome());
        $this->assertFalse(DsnDeclaration::runHasUncertainOutcome($timedOut->company_id, $timedOut->payroll_run_id));
        $new = app(ExportPayrollDsnUseCase::class)->execute($this->payrollRun, $this->user->id);
        $this->assertSame($timedOut->id, $new->supersedes_id, 'a new declaration, linked (ADR-981)');
    }

    public function test_no_late_answer_is_asked_with_sending_switched_off_nor_for_a_simulation(): void
    {
        $real = $this->timedOut(real: true);
        config(['workforce.dsn.submit_enabled' => false]);
        $this->assertSame('skipped', (new ResolveDsnOutcomeUseCase($this->answering(DsnPollingResult::pending())))->lateAnswer($real, 0));

        $this->assertFalse((new DsnDeclaration(['gateway_driver' => 'null', 'gateway_status' => 'poll_timeout']))->hasUncertainOutcome(), 'a simulation reached no organisation');
    }

    public function test_a_simulation_is_never_timed_out_it_is_accepted_as_a_simulation(): void
    {
        $submitted = (new SubmitDsnDeclarationUseCase(new NullDsnGateway))->execute($this->exported(), $this->user->id);
        DB::table('workforce_dsn_declarations')->where('id', $submitted->id)->update(['submitted_at' => now()->subHours(80)]);
        app(PollDsnDeclarationUseCase::class)->execute(DsnDeclaration::withoutGlobalScopes()->find($submitted->id), $this->user->id);
        $simulated = DsnDeclaration::withoutGlobalScopes()->find($submitted->id);
        $this->assertSame(['accepted', 'simulated_accepted', 'simulation'], [$simulated->status, $simulated->gateway_status, $simulated->transmission_kind]);
        $this->assertFalse($simulated->outcomeToEstablish());
    }

    public function test_an_operator_establishes_the_outcome_only_with_a_decision_a_proof_and_an_explanation_once(): void
    {
        $timedOut = $this->timedOut(real: true);
        $useCase = app(ResolveDsnOutcomeUseCase::class);
        foreach ([['maybe', 'Capture du portail Net-Entreprises'], ['received', 'court']] as [$decision, $note]) {
            try {
                $useCase->resolve($timedOut, $this->user->id, $decision, UploadedFile::fake()->create('preuve.pdf', 20, 'application/pdf'), $note);
                $this->fail("accepted : $decision / $note");
            } catch (\DomainException) {
            }
        }
        $this->assertSame(2, DsnGatewayReturn::historyOf($timedOut)->count());

        $row = $useCase->resolve($timedOut, $this->user->id, 'received', UploadedFile::fake()->create('preuve.pdf', 20, 'application/pdf'),
            'Le portail montre le dépôt avec un certificat de conformité.', 'NE-FICTIF-1');
        Storage::disk('local')->assertExists($row->proof_path);
        $this->assertSame(['resolution', 'operator', 'received', $this->user->id], [$row->kind, $row->source, $row->decision, $row->actor_id]);
        $this->assertSame(1, CompanyAuditLog::where('action', 'dsn_declaration.outcome_resolved')->where('target_id', (string) $timedOut->id)->count());
        $this->assertTrue($timedOut->fresh()->establishedReceived());

        $this->expectException(\DomainException::class); // a decision is final : nothing is reopened
        $useCase->resolve($timedOut->fresh(), $this->user->id, 'not_received', UploadedFile::fake()->create('autre.pdf', 20, 'application/pdf'), 'Changement d\'avis sans fondement');
    }

    public function test_an_uncertain_transmission_resolved_as_not_received_can_be_submitted_again(): void
    {
        $exported = $this->exported();
        config(['workforce.dsn.submit_enabled' => true]);
        try {
            (new SubmitDsnDeclarationUseCase($this->uncertainGateway()))->execute($exported, $this->user->id);
            $this->fail('an uncertain transmission must stop');
        } catch (\DomainException) {
        }
        // the fixture gateway stands for Net-Entreprises (a test double is recorded as a simulation, which has no organisation)
        DB::table('workforce_dsn_declarations')->where('id', $exported->id)->update(['gateway_driver' => 'net-entreprises', 'gateway_environment' => 'sandbox']);
        $uncertain = $exported->fresh();
        $this->assertSame(['transmission_uncertain'], DsnGatewayReturn::historyOf($uncertain)->pluck('kind')->all());
        $this->assertTrue($uncertain->outcomeToEstablish());

        app(ResolveDsnOutcomeUseCase::class)->resolve($uncertain, $this->user->id, 'not_received', UploadedFile::fake()->create('portail.png', 20, 'image/png'),
            'Aucun dépôt visible sur le portail pour cette période.');
        $this->assertFalse(DsnDeclaration::runHasUncertainOutcome($uncertain->company_id, $uncertain->payroll_run_id));
        config(['workforce.dsn.submit_enabled' => false]);
        $submitted = (new SubmitDsnDeclarationUseCase(new NullDsnGateway))->execute($uncertain->fresh(), $this->user->id);
        $this->assertSame(DsnDeclaration::STATUS_SUBMITTED, $submitted->status);
    }

    public function test_the_history_is_append_only_in_the_database_itself(): void
    {
        $timedOut = $this->timedOut(real: true);
        $id = DsnGatewayReturn::historyOf($timedOut)->first()->id;
        foreach (['update' => fn () => DB::table('workforce_dsn_gateway_returns')->where('id', $id)->update(['kind' => 'cco']),
            'delete' => fn () => DB::table('workforce_dsn_gateway_returns')->where('id', $id)->delete()] as $what => $write) {
            try {
                DB::transaction(fn () => $write());
                $this->fail("$what passed");
            } catch (\Illuminate\Database\QueryException $e) {
                $this->assertStringContainsString('append-only', $e->getMessage(), $what);
            }
        }
    }

    public function test_http_resolution_requires_the_proof_and_serves_the_history(): void
    {
        $timedOut = $this->timedOut(real: true);
        $this->company->memberships()->create(['user_id' => $this->user->id, 'role' => 'owner']);
        $this->enableModules();
        $h = ['X-Company-Id' => (string) $this->company->id];
        $url = "/api/workforce/dsn/{$timedOut->id}/resolve";

        $this->actingAs($this->user)->post($url, ['decision' => 'received', 'note' => 'Preuve manquante ici'], $h + ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonValidationErrors('proof');
        $this->actingAs($this->user)->post($url, ['decision' => 'received', 'note' => 'Certificat visible sur le portail',
            'proof' => UploadedFile::fake()->create('cert.pdf', 20, 'application/pdf')], $h + ['Accept' => 'application/json'])->assertOk()
            ->assertJsonPath('returns.established', 'received')->assertJsonPath('returns.resolvable', false);
        $show = $this->actingAs($this->user)->getJson("/api/workforce/dsn/{$timedOut->id}", $h)->assertOk();
        $this->assertSame(['aee', 'poll_timeout', 'resolution'], array_column($show->json('returns.rows'), 'kind'));
        $this->assertStringNotContainsString('resolutions/', (string) $show->getContent(), 'the proof path never leaves the server');
    }

    public function test_a_payroll_with_benefits_is_not_declared_without_their_detail(): void
    {
        // the DSN detail of benefits (S21.G00.54, per nature) is not mapped : refused, never a remuneration without it
        \App\Core\Workforce\PayrollCalculation::withoutGlobalScopes()->where('company_id', $this->company->id)->get()->each(fn ($c) => $c->forceFill([
            'benefit_lines' => ['lines' => [['code' => 'vehicule', 'label' => 'Véhicule (fictif)', 'amount_cents' => 15000, 'is_cash' => false,
                'subject_to_contributions' => true, 'taxable' => true]]]])->saveQuietly());
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage(__('workforce_errors.dsn_benefits_not_mapped'));
        app(ExportPayrollDsnUseCase::class)->execute($this->payrollRun, $this->user->id);
    }

    // ── helpers ─────────────────────────────────────────────────────

    public function test_a_proof_the_antivirus_refuses_or_cannot_analyse_decides_nothing(): void
    {
        $timedOut = $this->timedOut(real: true);
        $useCase = app(ResolveDsnOutcomeUseCase::class);
        $note = 'Le portail montre le dépôt avec un certificat de conformité.';
        $cases = [['infected', \App\Core\Documents\Scanning\SimulatedScanner::EICAR], ['scan_failed', \App\Core\Documents\Scanning\SimulatedScanner::FAILURE_MARKER]];
        foreach ($cases as [$key, $content]) {
            try {
                $useCase->resolve($timedOut, $this->user->id, 'received', UploadedFile::fake()->createWithContent('preuve.pdf', $content), $note);
                $this->fail("a proof was accepted : $key");
            } catch (\DomainException $e) {
                $this->assertSame(__("scanned_upload.$key"), $e->getMessage());
            }
        }
        config(['documents.scanner.driver' => 'none']);
        try {
            $useCase->resolve($timedOut, $this->user->id, 'received', UploadedFile::fake()->create('preuve.pdf', 20, 'application/pdf'), $note);
            $this->fail('a proof was accepted unanalysed');
        } catch (\DomainException $e) {
            $this->assertSame(__('scanned_upload.unavailable'), $e->getMessage());
        }
        $this->assertNotContains('resolution', DsnGatewayReturn::historyOf($timedOut)->pluck('kind')->all(), 'no decision recorded');
        $this->assertSame([], Storage::disk('local')->allFiles('workforce/dsn/resolutions'), 'no proof kept');
        $this->assertSame([], Storage::disk('quarantine')->allFiles(), 'quarantine emptied');
        $this->assertSame(2, CompanyAuditLog::where('action', 'proof.upload_refused')->count());
        $this->assertTrue($timedOut->fresh()->outcomeToEstablish());
    }

    public function test_a_resolution_recorded_before_the_analysis_establishes_nothing_and_its_proof_is_kept_not_delivered(): void
    {
        $timedOut = $this->timedOut(real: true);
        Storage::disk('local')->put('workforce/dsn/resolutions/'.$timedOut->company_id.'/'.$timedOut->id.'/old.pdf', '%PDF-1.4 fictif');
        DsnGatewayReturn::record($timedOut, 'resolution', ['source' => 'operator', 'decision' => 'received', 'actor_id' => $this->user->id,
            'proof_path' => 'workforce/dsn/resolutions/'.$timedOut->company_id.'/'.$timedOut->id.'/old.pdf', 'note' => 'Décision antérieure à l\'analyse']);
        $fresh = $timedOut->fresh();
        $this->assertNull($fresh->establishedOutcome(), 'an unanalysed proof is never the basis of a decision');
        $this->assertTrue($fresh->outcomeToEstablish(), 'it can be established again, with an analysed proof');
        $returns = \App\Modules\Workforce\ReadModels\DsnDeclarationReadModel::returns($fresh);
        $this->assertSame('not_scanned', collect($returns['rows'])->firstWhere('kind', 'resolution')['proof_status']);
        Storage::disk('local')->assertExists('workforce/dsn/resolutions/'.$timedOut->company_id.'/'.$timedOut->id.'/old.pdf'); // kept, never deleted

        $row = app(ResolveDsnOutcomeUseCase::class)->resolve($fresh, $this->user->id, 'received', UploadedFile::fake()->create('preuve.pdf', 20, 'application/pdf'),
            'Le portail montre le dépôt avec un certificat de conformité.');
        $this->assertSame('simulated', $row->proof_scan_engine);
        $this->assertSame('received', $timedOut->fresh()->establishedOutcome());
    }

    private function exported(): DsnDeclaration
    {
        $declaration = app(ExportPayrollDsnUseCase::class)->execute($this->payrollRun, $this->user->id);
        $declaration->transitionTo(DsnDeclaration::STATUS_EXPORTED);
        $declaration->exported_by = $this->user->id;
        $declaration->exported_at = now();
        $declaration->save();

        return $declaration->fresh();
    }

    /** submitted, then no conclusive answer for 80 h : the polling gives up (« real » = filed with Net-Entreprises, a fixture) */
    private function timedOut(bool $real): DsnDeclaration
    {
        $submitted = (new SubmitDsnDeclarationUseCase(new NullDsnGateway))->execute($this->exported(), $this->user->id);
        $patch = ['submitted_at' => now()->subHours(80)];
        if ($real) {
            $patch += ['gateway_driver' => 'net-entreprises', 'gateway_environment' => 'sandbox', 'submission_reference' => 'NE-FICTIF-'.$submitted->id];
        }
        DB::table('workforce_dsn_declarations')->where('id', $submitted->id)->update($patch);
        app(PollDsnDeclarationUseCase::class)->execute(DsnDeclaration::withoutGlobalScopes()->find($submitted->id), $this->user->id);
        $timedOut = DsnDeclaration::withoutGlobalScopes()->find($submitted->id);
        $this->assertSame(['rejected', 'poll_timeout'], [$timedOut->status, $timedOut->gateway_status]);

        return $timedOut;
    }

    private function answering(DsnPollingResult $answer): DsnGatewayInterface
    {
        return new class($answer) implements DsnGatewayInterface, DsnPollingInterface
        {
            public function __construct(private DsnPollingResult $answer) {}

            public function submit(string $filePath, array $metadata = []): DsnSubmissionResult
            {
                throw new \LogicException('nothing is sent in this test');
            }

            public function poll(string $submissionReference): DsnPollingResult
            {
                return $this->answer;
            }
        };
    }

    private function uncertainGateway(): DsnGatewayInterface
    {
        return new class implements DsnGatewayInterface
        {
            public function submit(string $filePath, array $metadata = []): DsnSubmissionResult
            {
                return DsnSubmissionResult::uncertain('fictitious timeout after sending');
            }
        };
    }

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
}
