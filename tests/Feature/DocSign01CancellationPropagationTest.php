<?php

namespace Tests\Feature;

use App\Company\RBAC\CompanyPermission;
use App\Company\RBAC\CompanyRole;
use App\Core\Audit\CompanyAuditLog;
use App\Core\Documents\DocumentTemplate;
use App\Core\Documents\GeneratedDocument;
use App\Core\Live\DomainEvent;
use App\Core\Models\Company;
use App\Core\Models\User;
use App\Core\Workforce\Employee;
use App\Core\Workforce\EmploymentContract;
use App\Core\Workforce\EmploymentContractAmendment;
use App\Modules\Workforce\Contract\Amendments\AmendmentService;
use App\Modules\Workforce\Signature\Models\SignatureEvent;
use App\Modules\Workforce\Signature\Models\SignatureRequest;
use App\Modules\Workforce\Signature\Models\SignatureSigner;
use App\Modules\Workforce\UseCases\CancelDraftContractUseCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ActivatesCompanyModules;
use Tests\Support\SetsUpCompanyRbac;
use Tests\TestCase;

/**
 * DOC-SIGN-01 — owner's bug : « when a document or a signature is cancelled on the employee record, the signature request
 * stays ». Journey reproduced through the real endpoints : employee record → amendment (avenant) → document → electronic
 * signature → cancel the amendment. The signature request must follow its source everywhere (request, employee space,
 * counters, priorities, file, journal, live event) ; a signature already completed is never erased.
 */
class DocSign01CancellationPropagationTest extends TestCase
{
    use \Tests\Support\EnsuresDefaultMarket;

    use RefreshDatabase, SetsUpCompanyRbac, ActivatesCompanyModules;

    private const MODULES = ['workforce', 'workforce_documents', 'workforce_contract', 'workforce_signature'];

    private Company $company;
    private User $owner;
    private User $person;
    private Employee $linked;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ensureDefaultMarket();
        Storage::fake('local');
        Notification::fake();
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        \App\Core\Jobdomains\Jobdomain::where('key', 'logistique')->update(['default_modules' => self::MODULES]);

        $this->company = Company::create(['name' => 'docsign01', 'slug' => 'docsign01', 'jobdomain_key' => 'logistique', 'plan_key' => 'pro', 'address_street' => '1 rue Test', 'address_postal_code' => '75001', 'address_city' => 'Paris']);
        $this->activateCompanyModules($this->company);
        foreach (self::MODULES as $m) {
            \App\Core\Modules\CompanyModuleActivationReason::firstOrCreate(['company_id' => $this->company->id, 'module_key' => $m], ['reason' => \App\Core\Modules\CompanyModuleActivationReason::REASON_DIRECT]);
        }
        $adminRole = $this->setUpCompanyRbac($this->company);
        $this->owner = User::factory()->create();
        $this->company->memberships()->create(['user_id' => $this->owner->id, 'role' => 'owner', 'company_role_id' => $adminRole->id]);

        $role = CompanyRole::create(['company_id' => $this->company->id, 'key' => 'person-'.uniqid(), 'name' => 'person', 'is_administrative' => false]);
        $role->permissions()->sync(CompanyPermission::whereIn('key', [])->pluck('id')->all());
        $this->person = User::factory()->create(['first_name' => 'Person', 'last_name' => 'Test']);
        $this->company->memberships()->create(['user_id' => $this->person->id, 'role' => 'user', 'company_role_id' => $role->id]);

        $this->linked = Employee::withoutGlobalScopes()->create([
            'company_id' => $this->company->id, 'user_id' => $this->person->id, 'first_name' => 'Emp', 'last_name' => 'LINK',
            'status' => 'active', 'hire_date' => '2026-01-01', 'employee_number' => 'LINK', 'email' => 'link@docsign01.test',
        ]);

        DocumentTemplate::create([
            'company_id' => $this->company->id, 'code' => 'contrat-cdi', 'name' => 'Contrat CDI', 'subject_type' => 'contract',
            'body_html' => '<h1>Contrat de travail</h1><p>{{ employee.full_name }} — {{ contract.contract_type_label }}</p>',
            'variables_schema' => [], 'version' => 1, 'is_active' => true,
        ]);
        DocumentTemplate::create([
            'company_id' => null, 'code' => 'avenant-test', 'name' => 'Avenant', 'subject_type' => 'contract_amendment', 'is_system' => true,
            'body_html' => '<h1>Avenant {{ amendment.number }}</h1><p>{{ employee.full_name }} — {{ amendment.changes_text }}</p>',
            'variables_schema' => [], 'version' => 1, 'is_active' => true,
        ]);
    }

    // ── helpers (real endpoints) ────────────────────────────────────────────────

    private function as(User $user): static
    {
        return $this->actingAs($user)->withHeaders(['X-Company-Id' => $this->company->id]);
    }

    private function contract(string $start = '2026-02-01'): EmploymentContract
    {
        $id = $this->as($this->owner)->postJson("/api/workforce/employees/{$this->linked->id}/contracts", [
            'contract_type' => 'cdi', 'work_model_key' => 'horaire', 'start_date' => $start, 'weekly_hours' => 35, 'base_salary_cents' => 271828,
        ])->assertCreated()->json('id');

        return EmploymentContract::withoutGlobalScopes()->findOrFail($id);
    }

    private function url(array $a): string
    {
        return "/api/workforce/employees/{$this->linked->id}/amendments/{$a['id']}";
    }

    /** Amendment with its document sent for electronic signature (employee + company representative). */
    private function amendmentToSign(?EmploymentContract $contract = null, array $changes = ['weekly_hours' => 28]): array
    {
        $contract ??= $this->contract();
        if ($contract->status === EmploymentContract::STATUS_DRAFT) {
            $this->as($this->owner)->postJson("/api/workforce/employees/{$this->linked->id}/contracts/{$contract->id}/activate")->assertSuccessful();
        }
        $a = $this->as($this->owner)->postJson("/api/workforce/employees/{$this->linked->id}/contracts/{$contract->id}/amendments", [
            'type' => 'working_time', 'effective_date' => now()->addDays(10)->toDateString(), 'changes' => $changes,
        ])->assertCreated()->json('amendment');
        $a = $this->as($this->owner)->postJson($this->url($a).'/document', ['expected_version' => $a['version']])->assertOk()->json('amendment');
        $a = $this->as($this->owner)->postJson($this->url($a).'/request-signature', ['expected_version' => $a['version']])->assertOk()->json('amendment');
        $this->assertSame('to_sign', $a['status']);

        return $a;
    }

    private function cancelAmendment(array $a, string $reason = 'Erreur de saisie'): array
    {
        $fresh = EmploymentContractAmendment::withoutGlobalScopes()->findOrFail($a['id']);

        return $this->as($this->owner)->postJson($this->url($a).'/cancel', ['expected_version' => $fresh->lock_version, 'reason' => $reason])
            ->assertOk()->json('amendment');
    }

    /** The person's row in « Mes signatures » for this request. */
    private function myRow(int $requestId): ?array
    {
        return collect($this->as($this->person)->getJson('/api/workforce/signature/me')->assertOk()->json('signatures'))->firstWhere('request_id', $requestId);
    }

    private function signingToken(int $requestId): string
    {
        return basename($this->as($this->person)->postJson('/api/workforce/signature/me/'.$this->myRow($requestId)['id'].'/open')->assertOk()->json('url'));
    }

    private function pendingPriority(): int
    {
        return (int) (collect($this->as($this->owner)->getJson('/api/workforce/dashboard/priorities')->assertOk()->json('priorities'))
            ->firstWhere('key', 'signatures_pending')['count'] ?? 0);
    }

    private function fileState(int $documentId): ?string
    {
        return collect($this->as($this->owner)->getJson("/api/workforce/documents/by-employee/{$this->linked->id}")->assertOk()->json('documents'))
            ->firstWhere('id', $documentId)['signature_status'] ?? null;
    }

    // ── 1. the owner's journey ─────────────────────────────────────────────────

    public function test_cancelling_an_amendment_cancels_its_pending_signature_on_every_surface(): void
    {
        $a = $this->amendmentToSign();
        $requestId = (int) $a['signature_request_id'];
        $token = $this->signingToken($requestId); // the employee already opened the ceremony

        // before : actionable everywhere
        $this->assertSame('to_sign', $this->myRow($requestId)['state']);
        $this->assertSame(1, $this->as($this->person)->getJson('/api/profile/space')->assertOk()->json('counts.signatures_to_sign'));
        $this->assertSame(1, $this->pendingPriority());
        $this->assertSame('pending', $this->fileState((int) $a['document_id']));

        $cancelled = $this->cancelAmendment($a);
        $this->assertSame('cancelled', $cancelled['status']);

        // the request : cancelled, every remaining link revoked
        $req = SignatureRequest::withoutGlobalScopes()->findOrFail($requestId);
        $this->assertSame(SignatureRequest::STATUS_CANCELLED, $req->status, 'the signature request follows its cancelled amendment');
        $this->assertNotNull($req->cancelled_at);
        $this->assertStringContainsString('Erreur de saisie', (string) $req->cancelled_reason);
        $this->assertSame(0, $req->signers()->whereNull('token_revoked_at')->where('status', '!=', SignatureSigner::STATUS_SIGNED)->count());

        // employee space : nothing left to sign, the ceremony refuses
        $row = $this->myRow($requestId);
        $this->assertSame('cancelled', $row['state']);
        $this->assertFalse($row['can_sign']);
        $this->assertSame(0, $this->as($this->person)->getJson('/api/profile/space')->assertOk()->json('counts.signatures_to_sign'));
        $this->assertFalse($this->postJson("/api/public/signature/{$token}/sign")->isSuccessful(), 'a cancelled request can no longer be signed');
        $this->assertSame(SignatureRequest::STATUS_CANCELLED, $req->fresh()->status);

        // dashboard / priorities
        $this->assertSame(0, $this->pendingPriority());

        // employee record : the document stays (history), its signature state says cancelled
        $this->assertSame('cancelled', $this->fileState((int) $a['document_id']));
        $doc = GeneratedDocument::withoutGlobalScopes()->findOrFail($a['document_id']);
        $this->assertTrue(Storage::disk('local')->exists($doc->file_path), 'the document and its file are preserved');

        // journal : one cancellation event + one audit line, linked to the amendment
        $this->assertSame(1, SignatureEvent::withoutGlobalScopes()->where('signature_request_id', $requestId)->where('type', SignatureEvent::TYPE_CANCELLED)->count());
        $this->assertSame(1, CompanyAuditLog::withoutGlobalScopes()->where('company_id', $this->company->id)->where('action', 'signature.cancelled')->where('target_id', (string) $requestId)->count());

        // live : a domain event reaches the open screens of HR AND of the employee
        $event = DomainEvent::query()->where('company_id', $this->company->id)->where('type', 'signature.cancelled')->where('resource_id', (string) $requestId)->first();
        $this->assertNotNull($event, 'a live domain event signature.cancelled is recorded');
        $users = app(\App\Core\Live\LiveAudience::class)->users($event);
        $this->assertContains($this->person->id, $users);
        $this->assertContains($this->owner->id, $users);
    }

    // ── 2. idempotence / double cancellation / request alone ─────────────────────

    public function test_double_cancellation_is_idempotent(): void
    {
        $a = $this->amendmentToSign();
        $requestId = (int) $a['signature_request_id'];

        // the request alone, twice (two HR tabs) : same answer, one event, one audit line
        $this->as($this->owner)->postJson("/api/workforce/signature/{$requestId}/cancel", ['reason' => 'doublon'])->assertOk()->assertJsonPath('status', 'cancelled');
        $this->as($this->owner)->postJson("/api/workforce/signature/{$requestId}/cancel", ['reason' => 'doublon'])->assertOk()->assertJsonPath('status', 'cancelled');
        // then the amendment itself : still accepted, nothing cancelled twice
        $this->cancelAmendment($a);

        $this->assertSame(1, SignatureEvent::withoutGlobalScopes()->where('signature_request_id', $requestId)->where('type', SignatureEvent::TYPE_CANCELLED)->count());
        $this->assertSame(1, CompanyAuditLog::withoutGlobalScopes()->where('company_id', $this->company->id)->where('action', 'signature.cancelled')->where('target_id', (string) $requestId)->count());
        $this->assertSame('doublon', SignatureRequest::withoutGlobalScopes()->findOrFail($requestId)->cancelled_reason, 'the first cancellation keeps its reason');
    }

    // ── 3. a completed signature is evidence : never erased ──────────────────────

    public function test_a_signed_amendment_cancelled_before_its_date_keeps_its_signature_and_evidence(): void
    {
        $a = $this->amendmentToSign();
        $requestId = (int) $a['signature_request_id'];
        $this->postJson('/api/public/signature/'.$this->signingToken($requestId).'/sign')->assertOk();
        $own = collect($this->as($this->owner)->getJson('/api/workforce/signature/me')->assertOk()->json('signatures'))->firstWhere('request_id', $requestId);
        $this->postJson('/api/public/signature/'.basename($this->as($this->owner)->postJson("/api/workforce/signature/me/{$own['id']}/open")->assertOk()->json('url')).'/sign')->assertOk();
        $req = SignatureRequest::withoutGlobalScopes()->findOrFail($requestId);
        $this->assertSame(SignatureRequest::STATUS_COMPLETED, $req->status);

        $this->cancelAmendment($a, 'Renoncement avant prise d\'effet');

        $req->refresh();
        $this->assertSame(SignatureRequest::STATUS_COMPLETED, $req->status, 'a completed signature is never turned into a cancellation');
        $this->assertNotNull($req->signed_document_path);
        $this->assertTrue(Storage::disk('local')->exists($req->signed_document_path));
        $this->assertSame(GeneratedDocument::SIGNATURE_SIGNED, GeneratedDocument::withoutGlobalScopes()->findOrFail($a['document_id'])->signature_status);
        $this->assertSame(0, SignatureEvent::withoutGlobalScopes()->where('signature_request_id', $requestId)->where('type', SignatureEvent::TYPE_CANCELLED)->count());
        // the signed request alone can't be cancelled either
        $this->as($this->owner)->postJson("/api/workforce/signature/{$requestId}/cancel")->assertStatus(422);
    }

    // ── 4. the other cancellation paths of the employee record ──────────────────

    public function test_open_amendments_cancelled_with_their_contract_cancel_their_signatures(): void
    {
        $contract = $this->contract();
        $a = $this->amendmentToSign($contract);
        $requestId = (int) $a['signature_request_id'];

        app(AmendmentService::class)->cancelOpenForContract($contract->fresh(), 'Fin de collaboration : départ');

        $this->assertSame('cancelled', EmploymentContractAmendment::withoutGlobalScopes()->findOrFail($a['id'])->status);
        $this->assertSame(SignatureRequest::STATUS_CANCELLED, SignatureRequest::withoutGlobalScopes()->findOrFail($requestId)->status);
        $this->assertSame('cancelled', $this->myRow($requestId)['state']);
        // the bulk path used to bypass the model : the live event of the amendment is now emitted too
        $this->assertTrue(DomainEvent::query()->where('company_id', $this->company->id)->where('type', 'contract.amendment_cancelled')->where('resource_id', (string) $a['id'])->exists());
    }

    public function test_a_draft_contract_abandoned_by_the_system_cancels_its_signature(): void
    {
        $contract = $this->contract();
        $docId = $this->as($this->owner)->postJson('/api/workforce/contract/generate', ['template_code' => 'contrat-cdi', 'employee_id' => $this->linked->id])->assertCreated()->json('id');
        $doc = GeneratedDocument::withoutGlobalScopes()->findOrFail($docId);
        $this->assertSame(['contract', $contract->id], [$doc->subject_type, (int) $doc->subject_id]);
        $requestId = $this->as($this->owner)->postJson('/api/workforce/signature', [
            'generated_document_id' => $docId,
            'signers' => [['role' => 'employee', 'name' => 'Emp LINK', 'email' => 'link@docsign01.test', 'order' => 1, 'party_type' => 'employee', 'party_id' => $this->linked->id]],
        ])->assertCreated()->json('id');

        // departure / termination : no human actor (system)
        app(CancelDraftContractUseCase::class)->execute($contract->fresh(), null, 'Départ avant prise de poste');

        $req = SignatureRequest::withoutGlobalScopes()->findOrFail($requestId);
        $this->assertSame(SignatureRequest::STATUS_CANCELLED, $req->status, 'a system cancellation of the contract cancels its signature too');
        $event = SignatureEvent::withoutGlobalScopes()->where('signature_request_id', $requestId)->where('type', SignatureEvent::TYPE_CANCELLED)->firstOrFail();
        $this->assertSame(SignatureEvent::ACTOR_SYSTEM, $event->actor_type);
    }

    // ── 5. notifications / reminders : nothing more is sent for a cancelled request ─────────────

    public function test_reminders_stop_once_the_source_is_cancelled(): void
    {
        $a = $this->amendmentToSign();
        $requestId = (int) $a['signature_request_id'];
        $this->as($this->owner)->postJson("/api/workforce/signature/{$requestId}/remind")->assertOk();
        $this->cancelAmendment($a);
        Notification::fake(); // count only what happens after the cancellation

        $this->as($this->owner)->postJson("/api/workforce/signature/{$requestId}/remind")->assertStatus(422);
        Notification::assertNothingSent();
        $this->assertSame(0, \Illuminate\Support\Facades\Artisan::call('workforce:signature-expire'));
        Notification::assertNothingSent();
        $this->assertSame(SignatureRequest::STATUS_CANCELLED, SignatureRequest::withoutGlobalScopes()->findOrFail($requestId)->status, 'the scheduler never revives nor re-expires it');
    }

    // ── 6. real time : two sessions (HR + employee) learn it through the live feed ─────────────

    public function test_two_open_sessions_receive_the_cancellation_and_an_outsider_does_not(): void
    {
        $a = $this->amendmentToSign();
        $requestId = (int) $a['signature_request_id'];
        $outsider = User::factory()->create();
        $role = CompanyRole::create(['company_id' => $this->company->id, 'key' => 'outsider-'.uniqid(), 'name' => 'outsider', 'is_administrative' => false]);
        $this->company->memberships()->create(['user_id' => $outsider->id, 'role' => 'user', 'company_role_id' => $role->id]);
        $since = \App\Core\Live\LiveEvents::head($this->company->id);

        $this->cancelAmendment($a);

        $types = fn (User $u) => collect($this->as($u)->getJson('/api/live/events?since='.$since)->assertOk()->json('events'))
            ->filter(fn ($e) => ($e['resource_id'] ?? null) === (string) $requestId || ($e['resource']['id'] ?? null) === (string) $requestId)->pluck('type')->all();
        $this->assertContains('signature.cancelled', $types($this->owner), 'HR session (employee record, documents registry, counters) refreshes');
        $this->assertContains('signature.cancelled', $types($this->person), 'employee session (« Mes signatures », home counter) refreshes');
        $this->assertNotContains('signature.cancelled', $types($outsider), 'tenant guardian : a member outside the perimeter learns nothing');
    }

    // ── 7. provider : propagated, honest when it fails, recoverable ─────────────────────────────

    private function externalProvider(): void
    {
        config(['signature.external.api_base' => 'https://provider.test/v1', 'signature.external.api_key' => 'test-key-only', 'signature.external.webhook_secret' => 'whsec_docsign01']);
    }

    private function externalRequestOnAmendment(): array
    {
        $a = $this->amendmentToSign();
        // the e-signature module's own request (internal engine) is replaced by one at the external provider, on the same document
        $this->as($this->owner)->postJson('/api/workforce/signature/'.$a['signature_request_id'].'/cancel', ['reason' => 'changement de prestataire'])->assertOk();
        $id = $this->as($this->owner)->postJson('/api/workforce/signature', [
            'generated_document_id' => $a['document_id'], 'provider' => 'external',
            'signers' => [['role' => 'employee', 'name' => 'Emp LINK', 'email' => 'link@docsign01.test', 'order' => 1, 'party_type' => 'employee', 'party_id' => $this->linked->id]],
        ])->assertCreated()->json('id');
        $req = SignatureRequest::withoutGlobalScopes()->findOrFail($id);
        $this->assertSame(['external', 'env-42'], [$req->provider, $req->provider_reference]);

        return [$a, $req];
    }

    public function test_the_cancellation_is_propagated_to_the_provider_and_confirmed(): void
    {
        $this->externalProvider();
        \Illuminate\Support\Facades\Http::fake([
            'provider.test/v1/envelopes/env-42/cancel' => \Illuminate\Support\Facades\Http::response(['status' => 'cancelled'], 200),
            'provider.test/v1/envelopes' => \Illuminate\Support\Facades\Http::response(['id' => 'env-42'], 201),
        ]);
        [$a, $req] = $this->externalRequestOnAmendment();

        $this->cancelAmendment($a);

        \Illuminate\Support\Facades\Http::assertSent(fn ($r) => $r->method() === 'POST' && str_ends_with($r->url(), '/envelopes/env-42/cancel'));
        $req->refresh();
        $this->assertSame(SignatureRequest::STATUS_CANCELLED, $req->status);
        $this->assertSame('confirmed', $req->metadata['provider_cancellation']['state']);
        $this->assertSame(1, SignatureEvent::withoutGlobalScopes()->where('signature_request_id', $req->id)->where('type', SignatureEvent::TYPE_PROVIDER_CANCEL_CONFIRMED)->count());
        $this->as($this->owner)->getJson("/api/workforce/signature/{$req->id}")->assertOk()->assertJsonPath('provider_cancellation', 'confirmed');
    }

    public function test_a_provider_failure_is_never_shown_as_done_and_is_recoverable(): void
    {
        $this->externalProvider();
        $providerUp = false;
        \Illuminate\Support\Facades\Http::fake([
            'provider.test/v1/envelopes/env-42/cancel' => function () use (&$providerUp) {
                return $providerUp ? \Illuminate\Support\Facades\Http::response(['status' => 'cancelled'], 200) : \Illuminate\Support\Facades\Http::response(['error' => 'down'], 503);
            },
            'provider.test/v1/envelopes' => \Illuminate\Support\Facades\Http::response(['id' => 'env-42'], 201),
        ]);
        [$a, $req] = $this->externalRequestOnAmendment();

        $this->cancelAmendment($a);

        // locally cancelled at once (links revoked), provider state honestly « pending » with the error
        $req->refresh();
        $this->assertSame(SignatureRequest::STATUS_CANCELLED, $req->status);
        $this->assertSame(['pending', 1], [$req->metadata['provider_cancellation']['state'], $req->metadata['provider_cancellation']['attempts']]);
        $this->assertStringContainsString('503', $req->metadata['provider_cancellation']['last_error']);
        $this->as($this->owner)->getJson("/api/workforce/signature/{$req->id}")->assertOk()->assertJsonPath('provider_cancellation', 'pending');

        // the scheduler retries only when due, then gives up honestly after MAX_ATTEMPTS
        $svc = app(\App\Modules\Workforce\Signature\Services\SignatureProviderCancellation::class);
        $this->assertSame([0, 0], $svc->retryDue(), 'not before the next attempt is due');
        for ($i = 0; $i < 5; $i++) {
            $this->travel(13)->hours();
            $svc->retryDue();
        }
        $req->refresh();
        $this->assertSame('failed', $req->metadata['provider_cancellation']['state']);
        $this->assertSame(\App\Modules\Workforce\Signature\Services\SignatureProviderCancellation::MAX_ATTEMPTS, $req->metadata['provider_cancellation']['attempts']);
        $this->assertSame(1, SignatureEvent::withoutGlobalScopes()->where('signature_request_id', $req->id)->where('type', SignatureEvent::TYPE_PROVIDER_CANCEL_FAILED)->count());
        $this->assertTrue(CompanyAuditLog::withoutGlobalScopes()->where('company_id', $this->company->id)->where('action', 'signature.provider_cancel_failed')->where('target_id', (string) $req->id)->exists());
        $this->assertSame(0, SignatureEvent::withoutGlobalScopes()->where('signature_request_id', $req->id)->where('type', SignatureEvent::TYPE_PROVIDER_CANCEL_CONFIRMED)->count());
        $this->as($this->owner)->getJson("/api/workforce/signature/{$req->id}")->assertOk()->assertJsonPath('provider_cancellation', 'failed');

        // recovery by HR once the provider is back
        $providerUp = true;
        $this->as($this->owner)->postJson("/api/workforce/signature/{$req->id}/provider-cancellation/retry")->assertOk()->assertJsonPath('provider_cancellation', 'confirmed');
        $this->as($this->owner)->postJson("/api/workforce/signature/{$req->id}/provider-cancellation/retry")->assertStatus(422);
        $this->as($this->person)->postJson("/api/workforce/signature/{$req->id}/provider-cancellation/retry")->assertForbidden();
    }

    public function test_a_late_provider_signature_after_the_cancellation_is_journalled_never_applied(): void
    {
        $this->externalProvider();
        \Illuminate\Support\Facades\Http::fake([
            'provider.test/v1/envelopes/env-42/cancel' => \Illuminate\Support\Facades\Http::response(['status' => 'cancelled'], 200),
            'provider.test/v1/envelopes' => \Illuminate\Support\Facades\Http::response(['id' => 'env-42'], 201),
        ]);
        [$a, $req] = $this->externalRequestOnAmendment();
        $this->cancelAmendment($a);
        $signer = $req->signers()->first();

        $raw = json_encode(['id' => 'late-1', 'type' => 'signer.signed', 'envelope_id' => 'env-42', 'signer_reference' => $signer->evidence_reference]);
        $ts = (string) now()->getTimestamp();
        $this->call('POST', '/api/webhooks/signatures/external', [], [], [], [
            'HTTP_X-Signature-Timestamp' => $ts, 'HTTP_X-Signature' => hash_hmac('sha256', $ts.'.'.$raw, 'whsec_docsign01'), 'CONTENT_TYPE' => 'application/json',
        ], $raw)->assertOk();

        $this->assertSame(SignatureRequest::STATUS_CANCELLED, $req->fresh()->status);
        $this->assertNotSame(SignatureSigner::STATUS_SIGNED, $signer->fresh()->status);
        $this->assertSame(1, SignatureEvent::withoutGlobalScopes()->where('signature_request_id', $req->id)->where('type', SignatureEvent::TYPE_LATE_EVENT_IGNORED)->count());
        $this->assertSame('cancelled', EmploymentContractAmendment::withoutGlobalScopes()->findOrFail($a['id'])->status);
    }

    // ── 8. repair of the data left by the bug (requests still active on a cancelled source) ─────

    public function test_the_repair_command_cancels_orphan_requests_left_by_the_bug_and_only_them(): void
    {
        $contract = $this->contract();
        $orphan = $this->amendmentToSign($contract);
        $kept = $this->amendmentToSign($contract->fresh(), ['conditions' => 'Travail du samedi matin']);
        // state left by the old code : the amendment cancelled WITHOUT its request
        EmploymentContractAmendment::withoutGlobalScopes()->where('id', $orphan['id'])->update(['status' => 'cancelled', 'cancelled_at' => now(), 'cancel_reason' => 'avant correctif']);

        $this->artisan('workforce:signature-cancel-orphans')->expectsOutputToContain('"found":1')->assertSuccessful();
        $this->assertSame(SignatureRequest::STATUS_PENDING, SignatureRequest::withoutGlobalScopes()->findOrFail($orphan['signature_request_id'])->status, 'dry run by default');

        $this->artisan('workforce:signature-cancel-orphans --apply')->expectsOutputToContain('"cancelled":1')->assertSuccessful();
        $req = SignatureRequest::withoutGlobalScopes()->findOrFail($orphan['signature_request_id']);
        $this->assertSame(SignatureRequest::STATUS_CANCELLED, $req->status);
        $this->assertStringContainsString('réparation DOC-SIGN-01', $req->cancelled_reason);
        $this->assertSame(SignatureEvent::ACTOR_SYSTEM, SignatureEvent::withoutGlobalScopes()->where('signature_request_id', $req->id)->where('type', 'cancelled')->value('actor_type'));
        $this->assertSame(SignatureRequest::STATUS_PENDING, SignatureRequest::withoutGlobalScopes()->findOrFail($kept['signature_request_id'])->status, 'an active source keeps its request');

        $this->artisan('workforce:signature-cancel-orphans --apply')->expectsOutputToContain('"found":0')->assertSuccessful();
    }

    // ══ Round 2 (independent review) ══════════════════════════════════════════════════════════

    /**
     * Runs $fn and returns, in execution order, a tag per statement that matters for the lock order :
     *   R    a LOCKING read of signature requests (SELECT … FOR UPDATE)
     *   C    a locking read of employment contracts
     *   CW   an UPDATE of employment contracts (row lock too)
     *   SEQ  any statement on company_event_sequences (the per-company live-event sequence row lock)
     * SQLite ignores FOR UPDATE : the connection's grammar is swapped for one that marks the lock in a SQL comment, so the
     * trace shows exactly which reads the code asks to lock and in which order. It proves the ORDER in which the code path
     * acquires its locks (the MySQL lock order), not a MySQL deadlock itself.
     *
     * @return list<string>
     */
    private function lockTrace(callable $fn): array
    {
        $conn = \Illuminate\Support\Facades\DB::connection();
        // MySQL / MariaDB compile FOR UPDATE natively ; only SQLite (which ignores locks) gets a grammar that MARKS the lock
        // in a trailing SQL comment. Same SQL otherwise : the trace reads both forms.
        $grammar = $conn->getQueryGrammar();
        if ($conn->getDriverName() === 'sqlite') {
            $conn->setQueryGrammar(new class($conn) extends \Illuminate\Database\Query\Grammars\SQLiteGrammar
            {
                protected function compileLock(\Illuminate\Database\Query\Builder $query, $value)
                {
                    return $value === true ? '/* FOR UPDATE */' : '';
                }
            });
        }
        $trace = [];
        $this->lockedIds = [];
        $on = true;
        $locking = fn (string $sql) => (bool) preg_match('/(\/\* FOR UPDATE \*\/|\bfor update)\s*$/i', $sql);
        $from = fn (string $sql, string $table) => (bool) preg_match('/^select\s.*?\sfrom\s+["`]'.$table.'["`]/is', $sql);
        $writes = fn (string $sql, string $verbs, string $table) => (bool) preg_match('/^('.$verbs.')\s+["`]'.$table.'["`]/i', $sql);
        $conn->listen(function ($q) use (&$trace, &$on, $locking, $from, $writes) {
            if (! $on) {
                return;
            }
            $sql = trim($q->sql);
            if (str_contains($sql, 'company_event_sequences')) {
                $trace[] = 'SEQ';
            } elseif ($locking($sql) && $from($sql, 'workforce_signature_requests')) {
                // which rows this statement locks : the same statement replayed (listener off) — kept for assertNoLateRequestLock
                $on = false;
                $ids = array_map(fn ($r) => (int) $r->id, \Illuminate\Support\Facades\DB::select($sql, $q->bindings));
                $on = true;
                $trace[] = 'R';
                $this->lockedIds[] = [count($trace) - 1, $ids];
            } elseif ($locking($sql) && $from($sql, 'workforce_employment_contracts')) {
                $trace[] = 'C';
            } elseif ($writes($sql, 'update', 'workforce_employment_contracts')) {
                $trace[] = 'CW'; // an UPDATE takes the contract row lock as well
            } elseif ($locking($sql) && $from($sql, 'workforce_employees')) {
                $trace[] = 'E';
            } elseif ($writes($sql, 'update', 'workforce_employees')) {
                $trace[] = 'EW';
            } elseif ($locking($sql) && $from($sql, 'workforce_signature_signers')) {
                $trace[] = 'S';
            } elseif (($locking($sql) && $from($sql, 'workforce_contract_amendments')) || $writes($sql, 'insert into|update', 'workforce_contract_amendments')) {
                $trace[] = 'A';
            }
        });
        try {
            $fn();
        } finally {
            $on = false;
            $conn->setQueryGrammar($grammar);
        }

        return $trace;
    }

    /** @var list<array{0: int, 1: int[]}> position in the last trace => request ids locked by that statement */
    private array $lockedIds = [];

    /** No signature request is locked for the FIRST time after the live sequence was locked (re-locking a held row is harmless). */
    private function assertNoLateRequestLock(array $trace, string $message): void
    {
        $seq = array_search('SEQ', $trace, true);
        $held = $late = [];
        foreach ($this->lockedIds as [$pos, $ids]) {
            if ($seq === false || $pos < $seq) {
                $held = array_merge($held, $ids);
            } else {
                $late = array_merge($late, array_diff($ids, $held));
            }
        }
        $this->assertSame([], array_values(array_unique($late)), $message.' — trace : '.implode(',', $trace));
    }

    /**
     * Round 3 — the canonical order employee → requests → (signers) → contracts → amendments → live sequence : the FIRST
     * occurrence of each expected tag appears in that order (a contract update counts as a contract lock), and no request
     * is locked for the first time after the sequence.
     */
    private function assertCanonicalOrder(array $trace, array $expected, string $path): void
    {
        $first = function (array $tags) use ($trace) {
            $pos = array_filter(array_map(fn ($t) => array_search($t, $trace, true), $tags), fn ($p) => $p !== false);

            return $pos === [] ? false : min($pos);
        };
        $groups = ['E' => ['E', 'EW'], 'R' => ['R'], 'S' => ['S'], 'C' => ['C', 'CW'], 'A' => ['A'], 'SEQ' => ['SEQ']];
        $prev = -1;
        $prevTag = null;
        foreach ($expected as $tag) {
            $p = $first($groups[$tag]);
            $this->assertNotFalse($p, "{$path} : no {$tag} in the trace ".implode(',', $trace));
            $this->assertGreaterThan($prev, $p, "{$path} : {$tag} must come after {$prevTag} — trace ".implode(',', $trace));
            [$prev, $prevTag] = [$p, $tag];
        }
        if (in_array('R', $expected, true)) {
            $this->assertNoLateRequestLock($trace, $path);
        }
    }

    private function assertLockedBefore(string $first, string $then, array $trace, string $message): void
    {
        $a = array_search($first, $trace, true);
        $b = array_search($then, $trace, true);
        $this->assertNotFalse($a, "no {$first} lock in the trace : ".implode(',', $trace));
        $this->assertTrue($b === false || $a < $b, $message.' — trace : '.implode(',', $trace));
    }

    private function auditActor(string $action, string $targetId): ?int
    {
        $log = CompanyAuditLog::withoutGlobalScopes()->where('company_id', $this->company->id)->where('action', $action)->where('target_id', $targetId)->latest('id')->first();
        $this->assertNotNull($log, "audit {$action} #{$targetId} missing");

        return $log->actor_id !== null ? (int) $log->actor_id : null;
    }

    // ── R2-1 lock order : signature requests are always locked BEFORE the live-event sequence ────────────

    public function test_r2_amendment_cancel_locks_its_requests_before_the_contract_and_the_event_sequence(): void
    {
        $a = $this->amendmentToSign();
        $fresh = EmploymentContractAmendment::withoutGlobalScopes()->findOrFail($a['id']);

        $trace = $this->lockTrace(fn () => app(AmendmentService::class)->cancel($fresh, (int) $fresh->lock_version, $this->owner, 'ordre des verrous'));

        $this->assertLockedBefore('R', 'C', $trace, 'request → contract (the signature completion order)');
        $this->assertLockedBefore('R', 'SEQ', $trace, 'request → live sequence');
        $this->assertNoLateRequestLock($trace, 'request → live sequence');
    }

    public function test_r2_termination_locks_the_signature_requests_before_the_live_event_sequence_and_audits_the_actor(): void
    {
        $a = $this->amendmentToSign();
        $this->actingAs($this->owner);

        $trace = $this->lockTrace(fn () => app(\App\Modules\Workforce\UseCases\TerminateEmployeeUseCase::class)->execute($this->linked->fresh(), 'Démission'));

        $this->assertLockedBefore('R', 'SEQ', $trace, 'the employee save records a live event (sequence lock) : the requests must be locked before it');
        $this->assertNoLateRequestLock($trace, 'the employee save records a live event (sequence lock) : the requests must be locked before it');
        $this->assertSame(SignatureRequest::STATUS_CANCELLED, SignatureRequest::withoutGlobalScopes()->findOrFail($a['signature_request_id'])->status);
        // R2-4 : an HR termination is audited as that person, not « system »
        $this->assertSame($this->owner->id, $this->auditActor('workforce.contract_amendment.cancelled', (string) $a['id']));
        $this->assertSame($this->owner->id, $this->auditActor('signature.cancelled', (string) $a['signature_request_id']));
    }

    public function test_r2_departure_applied_at_once_locks_requests_first_and_audits_the_hr_actor(): void
    {
        $a = $this->amendmentToSign();

        $trace = $this->lockTrace(fn () => app(\App\Modules\Workforce\Departures\DepartureService::class)->schedule($this->linked->fresh(),
            ['termination_date' => now()->subDay()->toDateString(), 'reason' => 'Départ', 'end_kind' => 'other'], $this->owner));

        $this->assertSame('terminated', $this->linked->fresh()->status);
        $this->assertSame(SignatureRequest::STATUS_CANCELLED, SignatureRequest::withoutGlobalScopes()->findOrFail($a['signature_request_id'])->status);
        $this->assertLockedBefore('R', 'SEQ', $trace, 'departure : requests locked before the employee save records its live event');
        $this->assertNoLateRequestLock($trace, 'departure : requests locked before the employee save records its live event');
        $this->assertSame($this->owner->id, $this->auditActor('workforce.contract_amendment.cancelled', (string) $a['id']));
        $this->assertSame($this->owner->id, $this->auditActor('signature.cancelled', (string) $a['signature_request_id']));
    }

    public function test_r2_departure_applied_by_the_daily_run_with_two_contracts_locks_requests_first(): void
    {
        $cddId = $this->as($this->owner)->postJson("/api/workforce/employees/{$this->linked->id}/contracts", [
            'contract_type' => 'cdd', 'work_model_key' => 'horaire', 'start_date' => '2026-02-01', 'end_date' => now()->addMonths(2)->toDateString(), 'weekly_hours' => 35, 'base_salary_cents' => 271828,
        ])->assertCreated()->json('id');
        $a = $this->amendmentToSign(EmploymentContract::withoutGlobalScopes()->findOrFail($cddId));
        // a second, draft contract with its own signature in progress (closed after the first one by closeContracts)
        $draftId = $this->as($this->owner)->postJson("/api/workforce/employees/{$this->linked->id}/contracts", [
            'contract_type' => 'cdi', 'work_model_key' => 'horaire', 'start_date' => now()->addMonths(3)->toDateString(), 'weekly_hours' => 35, 'base_salary_cents' => 271828,
        ])->assertCreated()->json('id');
        $doc = GeneratedDocument::withoutGlobalScopes()->findOrFail($a['document_id']);
        $draftDoc = $doc->replicate();
        $draftDoc->forceFill(['subject_type' => 'contract', 'subject_id' => $draftId, 'idempotency_key' => 'docsign01-r2-draft'])->saveQuietly();
        $draftReq = SignatureRequest::withoutGlobalScopes()->findOrFail($a['signature_request_id'])->replicate();
        $draftReq->forceFill(['generated_document_id' => $draftDoc->id, 'subject_type' => 'contract', 'subject_id' => $draftId, 'status' => SignatureRequest::STATUS_PENDING])->saveQuietly();
        // a departure scheduled earlier, whose date has now passed
        $date = now()->subDay()->toDateString();
        $e = $this->linked->fresh();
        $e->forceFill(['termination_date' => $date, 'metadata' => array_merge((array) $e->metadata, ['departure' => ['termination_date' => $date, 'reason' => 'Départ', 'end_kind' => 'other', 'status' => 'scheduled']])])->saveQuietly();

        $trace = $this->lockTrace(fn () => app(\App\Modules\Workforce\Departures\DepartureService::class)->applyDue((int) $this->company->id));

        $this->assertSame(SignatureRequest::STATUS_CANCELLED, SignatureRequest::withoutGlobalScopes()->findOrFail($a['signature_request_id'])->status);
        $this->assertSame(SignatureRequest::STATUS_CANCELLED, $draftReq->fresh()->status);
        $this->assertLockedBefore('R', 'SEQ', $trace, 'two contracts : requests locked first');
        $this->assertNoLateRequestLock($trace, 'two contracts : the second one\'s requests must not be locked after the first one\'s live events');
    }

    public function test_r2_a_superseded_contract_cancels_its_amendment_signature_as_the_hr_actor(): void
    {
        $cdd = $this->as($this->owner)->postJson("/api/workforce/employees/{$this->linked->id}/contracts", [
            'contract_type' => 'cdd', 'work_model_key' => 'horaire', 'start_date' => '2026-02-01', 'end_date' => now()->addMonths(2)->toDateString(), 'weekly_hours' => 35, 'base_salary_cents' => 271828,
        ])->assertCreated()->json('id');
        $a = $this->amendmentToSign(EmploymentContract::withoutGlobalScopes()->findOrFail($cdd));
        $cdi = $this->as($this->owner)->postJson("/api/workforce/employees/{$this->linked->id}/contracts", [
            'contract_type' => 'cdi', 'work_model_key' => 'horaire', 'start_date' => now()->addMonths(2)->addDays(2)->toDateString(), 'weekly_hours' => 35, 'base_salary_cents' => 271828,
        ])->assertCreated()->json('id');

        $trace = $this->lockTrace(fn () => $this->as($this->owner)->postJson("/api/workforce/employees/{$this->linked->id}/contracts/{$cdi}/activate")->assertSuccessful());

        $this->assertSame(SignatureRequest::STATUS_CANCELLED, SignatureRequest::withoutGlobalScopes()->findOrFail($a['signature_request_id'])->status);
        $this->assertSame($this->owner->id, $this->auditActor('workforce.contract_amendment.cancelled', (string) $a['id']));
        $this->assertSame($this->owner->id, $this->auditActor('signature.cancelled', (string) $a['signature_request_id']));
        // the signature completion locks request → contract (AmendmentService::recordSignature) : the replacement must not
        // write the superseded contract before locking the requests it is about to cancel
        $this->assertLockedBefore('R', 'CW', $trace, 'contract replaced : requests locked before the superseded contract is written');
        $this->assertLockedBefore('R', 'SEQ', $trace, 'contract replaced : requests locked first');
        $this->assertNoLateRequestLock($trace, 'contract replaced : requests locked first');
    }

    // ── R2-2 no « confirmed » without a provider 2xx ──────────────────────────────────────────────────

    public function test_r2_without_provider_configuration_a_real_envelope_is_never_reported_cancelled(): void
    {
        $this->externalProvider();
        \Illuminate\Support\Facades\Http::fake([
            'provider.test/v1/envelopes/env-42/cancel' => \Illuminate\Support\Facades\Http::response(['status' => 'cancelled'], 200),
            'provider.test/v1/envelopes' => \Illuminate\Support\Facades\Http::response(['id' => 'env-42'], 201),
        ]);
        [$a, $req] = $this->externalRequestOnAmendment();
        // the configuration disappears (rotated secret, wrong deploy) : the envelope still exists at the provider
        config(['signature.external.api_base' => '', 'signature.external.api_key' => null]);

        $this->cancelAmendment($a);

        $req->refresh();
        $this->assertSame(SignatureRequest::STATUS_CANCELLED, $req->status);
        $this->assertSame('pending', $req->metadata['provider_cancellation']['state'], 'a request with a real provider reference is never « not_required »');
        $this->assertStringContainsString('not configured', (string) ($req->metadata['provider_cancellation']['last_error'] ?? ''));
        $this->assertSame(0, SignatureEvent::withoutGlobalScopes()->where('signature_request_id', $req->id)->where('type', SignatureEvent::TYPE_PROVIDER_CANCEL_CONFIRMED)->count());
        \Illuminate\Support\Facades\Http::assertNotSent(fn ($r) => str_ends_with($r->url(), '/cancel'));

        $this->expectException(\RuntimeException::class);
        app(\App\Modules\Workforce\Signature\Providers\Adapters\ExternalSignatureAdapter::class)->cancelEnvelope($req, 'x');
    }

    public function test_r2_a_sandbox_envelope_needs_no_propagation(): void
    {
        $req = new SignatureRequest(['provider' => 'external', 'provider_reference' => 'ext-sandbox-1-abc']);
        $adapter = app(\App\Modules\Workforce\Signature\Providers\Adapters\ExternalSignatureAdapter::class);
        $this->assertFalse($adapter->hasRemoteEnvelope($req));
        $this->assertTrue($adapter->hasRemoteEnvelope(new SignatureRequest(['provider' => 'external', 'provider_reference' => 'env-42'])), 'derived from the reference alone, whatever the current configuration');
    }

    // ── R2-3 races on the provider state ─────────────────────────────────────────────────────────────────

    private function pendingExternalCancellation(callable $cancelEndpoint): SignatureRequest
    {
        $this->externalProvider();
        \Illuminate\Support\Facades\Http::fake([
            'provider.test/v1/envelopes/env-42/cancel' => $cancelEndpoint,
            'provider.test/v1/envelopes' => \Illuminate\Support\Facades\Http::response(['id' => 'env-42'], 201),
        ]);
        [$a, $req] = $this->externalRequestOnAmendment();
        \Illuminate\Support\Facades\Queue::fake([\App\Modules\Workforce\Signature\Jobs\PropagateSignatureCancellationJob::class]);
        $this->cancelAmendment($a);
        \Illuminate\Support\Facades\Queue::assertPushed(\App\Modules\Workforce\Signature\Jobs\PropagateSignatureCancellationJob::class);

        return $req->fresh();
    }

    public function test_r2_a_concurrent_failed_attempt_never_downgrades_a_confirmation(): void
    {
        $svc = app(\App\Modules\Workforce\Signature\Services\SignatureProviderCancellation::class);
        $calls = 0;
        $req = null;
        $req = $this->pendingExternalCancellation(function () use (&$calls, &$req, $svc) {
            $calls++;
            if ($calls === 1) {
                // while this (slow) attempt waits for the provider, another worker confirms the cancellation
                $this->assertSame('confirmed', $svc->attempt((int) $req->company_id, (int) $req->id));

                return \Illuminate\Support\Facades\Http::response(['error' => 'conflict'], 503);
            }

            return \Illuminate\Support\Facades\Http::response(['status' => 'cancelled'], 200);
        });

        $this->assertSame('confirmed', $svc->attempt((int) $req->company_id, (int) $req->id), 'the late failure does not overwrite the confirmation');

        $req->refresh();
        $this->assertSame('confirmed', $req->metadata['provider_cancellation']['state']);
        $this->assertSame(1, SignatureEvent::withoutGlobalScopes()->where('signature_request_id', $req->id)->where('type', SignatureEvent::TYPE_PROVIDER_CANCEL_CONFIRMED)->count());
    }

    public function test_r2_two_concurrent_confirmations_record_a_single_event(): void
    {
        $svc = app(\App\Modules\Workforce\Signature\Services\SignatureProviderCancellation::class);
        $calls = 0;
        $req = null;
        $req = $this->pendingExternalCancellation(function () use (&$calls, &$req, $svc) {
            if (++$calls === 1) {
                $svc->attempt((int) $req->company_id, (int) $req->id);
            }

            return \Illuminate\Support\Facades\Http::response(['status' => 'cancelled'], 200);
        });

        $svc->attempt((int) $req->company_id, (int) $req->id);

        $this->assertSame('confirmed', $req->fresh()->metadata['provider_cancellation']['state']);
        $this->assertSame(1, SignatureEvent::withoutGlobalScopes()->where('signature_request_id', $req->id)->where('type', SignatureEvent::TYPE_PROVIDER_CANCEL_CONFIRMED)->count(), 'no duplicate confirmation');
    }

    public function test_r2_the_scheduler_does_not_race_the_job_right_after_the_cancellation(): void
    {
        $req = $this->pendingExternalCancellation(fn () => \Illuminate\Support\Facades\Http::response(['status' => 'cancelled'], 200));
        $svc = app(\App\Modules\Workforce\Signature\Services\SignatureProviderCancellation::class);

        $this->assertSame(['pending', 0], [$req->metadata['provider_cancellation']['state'], $req->metadata['provider_cancellation']['attempts']]);
        $this->assertTrue(now()->lt(\Carbon\Carbon::parse($req->metadata['provider_cancellation']['next_attempt_at'])), 'the queued job owns the first attempt');
        $this->assertSame([0, 0], $svc->retryDue(), 'the scheduler leaves it to the job');
        $this->travel(10)->minutes();
        $this->assertSame([1, 1], $svc->retryDue(), 'lost job : the scheduler takes over once due');
    }

    // ── propagation strictly after commit ─────────────────────────────────────────────────────────────────

    public function test_r2_the_provider_is_called_after_the_commit_never_inside_the_transaction(): void
    {
        $this->externalProvider();
        $levels = [];
        $seen = [];
        $base = null;
        $reqId = null;
        \Illuminate\Support\Facades\Http::fake([
            'provider.test/v1/envelopes/env-42/cancel' => function () use (&$levels, &$seen, &$reqId) {
                $levels[] = \Illuminate\Support\Facades\DB::transactionLevel();
                $seen[] = SignatureRequest::withoutGlobalScopes()->whereKey($reqId)->value('status');

                return \Illuminate\Support\Facades\Http::response(['status' => 'cancelled'], 200);
            },
            'provider.test/v1/envelopes' => \Illuminate\Support\Facades\Http::response(['id' => 'env-42'], 201),
        ]);
        [$a, $req] = $this->externalRequestOnAmendment();
        $reqId = $req->id;
        $base = \Illuminate\Support\Facades\DB::transactionLevel(); // RefreshDatabase's wrapper

        $this->cancelAmendment($a);

        $this->assertNotEmpty($levels, 'the provider was called');
        $this->assertSame([$base], array_values(array_unique($levels)), 'the HTTP call happens once the business transaction is committed');
        $this->assertSame(['cancelled'], array_values(array_unique($seen)));
    }

    // ── R2-5 live audience : current members only ─────────────────────────────────────────────────────────

    public function test_r2_the_signature_live_audience_is_limited_to_current_members(): void
    {
        $a = $this->amendmentToSign();
        $requestId = (int) $a['signature_request_id'];
        $stranger = User::factory()->create(); // no membership in this company
        $suspended = User::factory()->create();
        $role = CompanyRole::create(['company_id' => $this->company->id, 'key' => 'gone-'.uniqid(), 'name' => 'gone', 'is_administrative' => false]);
        $this->company->memberships()->create(['user_id' => $suspended->id, 'role' => 'user', 'company_role_id' => $role->id, 'suspended_at' => now()]);
        $signer = SignatureSigner::withoutGlobalScopes()->where('signature_request_id', $requestId)->firstOrFail()->replicate();
        $signer->forceFill(['party_type' => 'user', 'party_id' => $stranger->id, 'email' => 'stranger@else.test', 'token_hash' => null])->saveQuietly();
        SignatureRequest::withoutGlobalScopes()->whereKey($requestId)->update(['initiator_id' => $suspended->id]);

        $this->cancelAmendment($a);

        $event = DomainEvent::query()->where('company_id', $this->company->id)->where('type', 'signature.cancelled')->where('resource_id', (string) $requestId)->firstOrFail();
        $audience = app(\App\Core\Live\LiveAudience::class);
        $users = $audience->users($event);
        $this->assertContains($this->person->id, $users);
        $this->assertContains($this->owner->id, $users);
        $this->assertNotContains($stranger->id, $users, 'a signer without membership is not on the company feed');
        $this->assertNotContains($suspended->id, $users, 'a suspended member is not on the company feed');
        $this->assertNotContains("user.{$stranger->id}", $audience->channels($event));
        $this->assertNotContains("user.{$suspended->id}", $audience->channels($event));
    }

    // ── R2-6 a replayed webhook on a request already in that state stays a no-op ───────────────────────────

    private function webhook(array $payload): void
    {
        $raw = json_encode($payload);
        $ts = (string) now()->getTimestamp();
        $this->call('POST', '/api/webhooks/signatures/external', [], [], [], [
            'HTTP_X-Signature-Timestamp' => $ts, 'HTTP_X-Signature' => hash_hmac('sha256', $ts.'.'.$raw, 'whsec_docsign01'), 'CONTENT_TYPE' => 'application/json',
        ], $raw)->assertOk();
    }

    public function test_r2_a_replayed_completion_webhook_writes_nothing(): void
    {
        $this->externalProvider();
        \Illuminate\Support\Facades\Http::fake(['provider.test/v1/envelopes' => \Illuminate\Support\Facades\Http::response(['id' => 'env-42'], 201)]);
        [, $req] = $this->externalRequestOnAmendment();
        $signer = $req->signers()->first();
        SignatureSigner::withoutGlobalScopes()->whereKey($signer->id)->update(['status' => SignatureSigner::STATUS_SIGNED, 'acted_at' => now()]);
        SignatureRequest::withoutGlobalScopes()->whereKey($req->id)->update(['status' => SignatureRequest::STATUS_COMPLETED, 'completed_at' => now()]);
        $before = SignatureEvent::withoutGlobalScopes()->where('signature_request_id', $req->id)->count();

        $this->webhook(['id' => 'replay-1', 'type' => 'envelope.completed', 'provider_reference' => 'env-42']);
        $this->webhook(['id' => 'replay-2', 'type' => 'signer.signed', 'provider_reference' => 'env-42', 'signer_reference' => $signer->evidence_reference]);

        $this->assertSame(SignatureRequest::STATUS_COMPLETED, $req->fresh()->status);
        $this->assertSame(0, SignatureEvent::withoutGlobalScopes()->where('signature_request_id', $req->id)->where('type', SignatureEvent::TYPE_LATE_EVENT_IGNORED)->count(), 'same-state replay : no-op');
        $this->assertSame($before, SignatureEvent::withoutGlobalScopes()->where('signature_request_id', $req->id)->count());
    }

    // ── R2-7 the scheduler's retry pass : bounded, one failure never stops the others ───────────────────────

    /** @return int[] ids of N cancelled requests whose provider propagation is due */
    private function duePropagations(int $n): array
    {
        $a = $this->amendmentToSign();
        $base = SignatureRequest::withoutGlobalScopes()->findOrFail($a['signature_request_id']);
        $ids = [];
        for ($i = 0; $i < $n; $i++) {
            $r = $base->replicate();
            $r->forceFill(['status' => SignatureRequest::STATUS_CANCELLED, 'cancelled_at' => now(), 'provider' => 'external', 'provider_reference' => 'env-'.$i,
                'metadata' => ['provider_cancellation' => ['state' => 'pending', 'attempts' => 0, 'next_attempt_at' => now()->subMinute()->toIso8601String()]]])->saveQuietly();
            $ids[] = (int) $r->id;
        }

        return $ids;
    }

    private function cancellationService(callable $attempt): \App\Modules\Workforce\Signature\Services\SignatureProviderCancellation
    {
        return new class(app(\App\Modules\Workforce\Signature\Services\SignatureEventRecorder::class), $attempt) extends \App\Modules\Workforce\Signature\Services\SignatureProviderCancellation
        {
            public function __construct(\App\Modules\Workforce\Signature\Services\SignatureEventRecorder $events, private $fn)
            {
                parent::__construct($events);
            }

            public function attempt(int $companyId, int $requestId, bool $force = false): ?string
            {
                return ($this->fn)($requestId);
            }
        };
    }

    public function test_r2_the_retry_pass_is_bounded_and_isolates_a_failing_request(): void
    {
        $ids = $this->duePropagations(3);
        $done = [];
        $svc = $this->cancellationService(function (int $id) use ($ids, &$done) {
            if ($id === $ids[0]) {
                throw new \RuntimeException('database hiccup on one request');
            }
            $done[] = $id;

            return 'confirmed';
        });

        $this->assertSame([3, 2], $svc->retryDue(), 'the failing request is logged and skipped, the others are attempted');
        $this->assertSame([$ids[1], $ids[2]], $done);

        $done = [];
        $this->assertSame([2, 1], $svc->retryDue(2), 'at most the batch size per run');
    }

    public function test_r2_the_retry_pass_never_swallows_a_lost_transaction(): void
    {
        $this->duePropagations(2);
        $svc = $this->cancellationService(function () {
            throw new \Illuminate\Database\QueryException('sqlite', 'update x', [], new \PDOException('Deadlock found when trying to get lock; try restarting transaction'));
        });

        // inside an outer transaction (RefreshDatabase's here), a deadlock means the outer work is lost : it must surface
        $this->expectException(\Illuminate\Database\QueryException::class);
        $svc->retryDue();
    }

    // ── repair command : several companies, terminal requests excluded ──────────────────────────────────────

    public function test_r2_the_repair_command_handles_several_companies_and_never_counts_a_terminal_request(): void
    {
        $contract = $this->contract();
        $orphanA = $this->amendmentToSign($contract);
        EmploymentContractAmendment::withoutGlobalScopes()->where('id', $orphanA['id'])->update(['status' => 'cancelled', 'cancelled_at' => now(), 'cancel_reason' => 'avant correctif']);
        $reqA = SignatureRequest::withoutGlobalScopes()->findOrFail($orphanA['signature_request_id']);
        // a COMPLETED request on the same cancelled source : evidence, never part of the repair
        $completed = $reqA->replicate();
        $completed->forceFill(['status' => SignatureRequest::STATUS_COMPLETED, 'completed_at' => now()])->saveQuietly();

        $other = Company::create(['name' => 'docsign01-b', 'slug' => 'docsign01-b', 'jobdomain_key' => 'logistique', 'plan_key' => 'pro', 'address_street' => '1 rue Test', 'address_postal_code' => '75001', 'address_city' => 'Paris']);
        $amB = EmploymentContractAmendment::withoutGlobalScopes()->findOrFail($orphanA['id'])->replicate();
        $amB->forceFill(['company_id' => $other->id])->saveQuietly();
        $reqB = $reqA->replicate();
        $reqB->forceFill(['company_id' => $other->id, 'subject_id' => $amB->id])->saveQuietly();
        // a request of company B pointing at company A's amendment id : never matched across tenants
        $cross = $reqA->replicate();
        $cross->forceFill(['company_id' => $other->id, 'subject_id' => $orphanA['id']])->saveQuietly();

        $expected = '"found":2,"by_company":{"'.$this->company->id.'":1,"'.$other->id.'":1}';
        $this->artisan('workforce:signature-cancel-orphans')->expectsOutputToContain($expected)->assertSuccessful();

        $this->artisan('workforce:signature-cancel-orphans --apply')->expectsOutputToContain('"cancelled":2')->assertSuccessful();
        $this->assertSame(SignatureRequest::STATUS_CANCELLED, $reqA->fresh()->status);
        $this->assertSame(SignatureRequest::STATUS_CANCELLED, $reqB->fresh()->status);
        $this->assertSame(SignatureRequest::STATUS_COMPLETED, $completed->fresh()->status);
        $this->assertSame(SignatureRequest::STATUS_PENDING, $cross->fresh()->status, 'no cross-tenant match');
        $this->assertSame((int) $other->id, (int) SignatureEvent::withoutGlobalScopes()->where('signature_request_id', $reqB->id)->where('type', 'cancelled')->value('company_id'));
    }

    // ── R2-5 (security) : a FORMER member / former initiator receives nothing ──────────────────────────────

    public function test_r2_security_a_former_member_and_former_initiator_receive_nothing_on_their_user_channel(): void
    {
        $a = $this->amendmentToSign();
        $requestId = (int) $a['signature_request_id'];
        $role = CompanyRole::create(['company_id' => $this->company->id, 'key' => 'former-'.uniqid(), 'name' => 'former', 'is_administrative' => false]);
        $formerInitiator = User::factory()->create();
        $formerSigner = User::factory()->create();
        foreach ([$formerInitiator, $formerSigner] as $u) {
            $this->company->memberships()->create(['user_id' => $u->id, 'role' => 'user', 'company_role_id' => $role->id]);
        }
        $signer = SignatureSigner::withoutGlobalScopes()->where('signature_request_id', $requestId)->firstOrFail()->replicate();
        $signer->forceFill(['party_type' => 'user', 'party_id' => $formerSigner->id, 'email' => 'former@docsign01.test', 'token_hash' => null])->saveQuietly();
        SignatureRequest::withoutGlobalScopes()->whereKey($requestId)->update(['initiator_id' => $formerInitiator->id]);
        // they leave the company (membership removed) before the cancellation
        \App\Core\Models\Membership::where('company_id', $this->company->id)->whereIn('user_id', [$formerInitiator->id, $formerSigner->id])->delete();

        $this->cancelAmendment($a);

        $audience = app(\App\Core\Live\LiveAudience::class);
        foreach (DomainEvent::query()->where('company_id', $this->company->id)->where('resource_type', 'signature_request')->where('resource_id', (string) $requestId)->get() as $event) {
            foreach ([$formerInitiator, $formerSigner] as $u) {
                $this->assertNotContains("user.{$u->id}", $audience->channels($event), "{$event->type} : nothing broadcast on a former member's channel");
                $this->assertFalse($audience->canSee($u, $this->company, $event));
            }
            $this->assertContains("user.{$this->person->id}", $audience->channels($event));
        }
    }

    // ── R2-2 (b) : « not needed » and « impossible right now » are two different, explicit states ──────────────

    public function test_r2_provider_state_distinguishes_not_needed_from_not_executable(): void
    {
        $this->externalProvider();
        \Illuminate\Support\Facades\Http::fake(['provider.test/v1/envelopes' => \Illuminate\Support\Facades\Http::response(['id' => 'env-42'], 201)]);
        [$a, $req] = $this->externalRequestOnAmendment();
        // the internal request replaced by the external one : nothing at any provider
        $internal = SignatureRequest::withoutGlobalScopes()->findOrFail($a['signature_request_id']);
        $this->assertSame(['state' => 'not_required', 'reason' => 'internal_engine'], $internal->metadata['provider_cancellation']);

        config(['signature.external.api_base' => '', 'signature.external.api_key' => null]);
        \Illuminate\Support\Facades\Queue::fake([\App\Modules\Workforce\Signature\Jobs\PropagateSignatureCancellationJob::class]);
        $this->cancelAmendment($a);
        $pc = $req->fresh()->metadata['provider_cancellation'];
        $this->assertSame(['pending', 'provider_not_configured'], [$pc['state'], $pc['reason']], 'impossible to execute : pending, with its reason');
        $this->as($this->owner)->getJson("/api/workforce/signature/{$req->id}")->assertOk()
            ->assertJsonPath('provider_cancellation', 'pending')->assertJsonPath('provider_cancellation_reason', 'provider_not_configured');

        // retried while still unconfigured : never confirmed, never not_required ; ends failed WITH the reason
        $svc = app(\App\Modules\Workforce\Signature\Services\SignatureProviderCancellation::class);
        for ($i = 0; $i < \App\Modules\Workforce\Signature\Services\SignatureProviderCancellation::MAX_ATTEMPTS; $i++) {
            $this->assertNotContains($svc->attempt((int) $req->company_id, (int) $req->id), ['confirmed', 'not_required']);
        }
        $pc = $req->fresh()->metadata['provider_cancellation'];
        $this->assertSame(['failed', 'provider_not_configured'], [$pc['state'], $pc['reason']]);
        // monotonic : an automatic attempt never resumes a failure, a late call changes nothing
        $this->assertSame('failed', $svc->attempt((int) $req->company_id, (int) $req->id));

        // sandbox reference : nothing remote, explicitly
        $sandbox = $req->replicate();
        $sandbox->forceFill(['provider_reference' => 'ext-sandbox-9-abc', 'status' => SignatureRequest::STATUS_PENDING, 'metadata' => []])->saveQuietly();
        app(\App\Modules\Workforce\Signature\Services\SignatureProviderCancellation::class)->markPending($sandbox);
        $this->assertSame(['state' => 'not_required', 'reason' => 'sandbox'], $sandbox->metadata['provider_cancellation']);
    }

    // ── security : a FORMER employee account receives nothing, for any Workforce live event (not only signature.*) ──

    public function test_r2_security_a_former_employee_account_receives_no_workforce_event(): void
    {
        $since = \App\Core\Live\LiveEvents::head($this->company->id);
        // the employee's account leaves the company (membership removed) ; the employee file itself stays
        \App\Core\Models\Membership::where('company_id', $this->company->id)->where('user_id', $this->person->id)->delete();

        $e = $this->linked->fresh();
        $e->first_name = 'Renamed'; // employee.updated : audience = perimeter + « the employee themself »
        $e->save();

        $events = DomainEvent::query()->where('company_id', $this->company->id)->where('seq', '>', $since)->get();
        $this->assertTrue($events->contains('type', 'employee.updated'));
        $audience = app(\App\Core\Live\LiveAudience::class);
        foreach ($events as $event) {
            $this->assertNotContains($this->person->id, $audience->users($event), "{$event->type} : not to a former member");
            $this->assertNotContains("user.{$this->person->id}", $audience->channels($event));
            $this->assertContains("user.{$this->owner->id}", $audience->channels($event), 'current HR still informed');
        }
    }

    // ══ Round 3 — canonical lock order on EVERY path (employee → requests → contracts → amendments → sequence) ══════

    public function test_r3_canonical_lock_order_on_termination_and_departure(): void
    {
        $a = $this->amendmentToSign();
        $this->actingAs($this->owner);
        $trace = $this->lockTrace(fn () => app(\App\Modules\Workforce\UseCases\TerminateEmployeeUseCase::class)->execute($this->linked->fresh(), 'Démission'));
        $this->assertCanonicalOrder($trace, ['E', 'R', 'C', 'A', 'SEQ'], 'termination');
        $this->assertSame(SignatureRequest::STATUS_CANCELLED, SignatureRequest::withoutGlobalScopes()->findOrFail($a['signature_request_id'])->status);
    }

    public function test_r3_canonical_lock_order_on_departure_schedule(): void
    {
        $this->amendmentToSign();
        $trace = $this->lockTrace(fn () => app(\App\Modules\Workforce\Departures\DepartureService::class)->schedule($this->linked->fresh(),
            ['termination_date' => now()->subDay()->toDateString(), 'reason' => 'Départ', 'end_kind' => 'other'], $this->owner));
        $this->assertCanonicalOrder($trace, ['E', 'R', 'C', 'A', 'SEQ'], 'departure schedule');
    }

    public function test_r3_canonical_lock_order_on_amendment_create_cancel_and_contract_replacement(): void
    {
        $cdd = $this->as($this->owner)->postJson("/api/workforce/employees/{$this->linked->id}/contracts", [
            'contract_type' => 'cdd', 'work_model_key' => 'horaire', 'start_date' => '2026-02-01', 'end_date' => now()->addMonths(2)->toDateString(), 'weekly_hours' => 35, 'base_salary_cents' => 271828,
        ])->assertCreated()->json('id');
        $contract = EmploymentContract::withoutGlobalScopes()->findOrFail($cdd);
        $this->as($this->owner)->postJson("/api/workforce/employees/{$this->linked->id}/contracts/{$cdd}/activate")->assertSuccessful();

        // create : the amendment insert takes a shared FK lock on the employee → employee locked first
        $trace = $this->lockTrace(fn () => app(AmendmentService::class)->create($contract->fresh(), 'working_time', now()->addDays(10)->toDateString(), ['weekly_hours' => 30], $this->owner));
        $this->assertCanonicalOrder($trace, ['E', 'C', 'A', 'SEQ'], 'amendment create');

        $a = $this->amendmentToSign($contract->fresh(), ['conditions' => 'Samedi matin']);
        $fresh = EmploymentContractAmendment::withoutGlobalScopes()->findOrFail($a['id']);
        $trace = $this->lockTrace(fn () => app(AmendmentService::class)->cancel($fresh, (int) $fresh->lock_version, $this->owner, 'ordre'));
        $this->assertCanonicalOrder($trace, ['E', 'R', 'C', 'A', 'SEQ'], 'amendment cancel');

        $b = $this->amendmentToSign($contract->fresh(), ['conditions' => 'Dimanche']);
        $cdi = $this->as($this->owner)->postJson("/api/workforce/employees/{$this->linked->id}/contracts", [
            'contract_type' => 'cdi', 'work_model_key' => 'horaire', 'start_date' => now()->addMonths(2)->addDays(2)->toDateString(), 'weekly_hours' => 35, 'base_salary_cents' => 271828,
        ])->assertCreated()->json('id');
        $trace = $this->lockTrace(fn () => $this->as($this->owner)->postJson("/api/workforce/employees/{$this->linked->id}/contracts/{$cdi}/activate")->assertSuccessful());
        $this->assertCanonicalOrder($trace, ['E', 'R', 'C', 'A', 'SEQ'], 'contract replacement');
        $this->assertSame(SignatureRequest::STATUS_CANCELLED, SignatureRequest::withoutGlobalScopes()->findOrFail($b['signature_request_id'])->status);
    }

    public function test_r3_canonical_lock_order_on_the_signature_ceremony_completion_and_self_service_open(): void
    {
        $a = $this->amendmentToSign();
        $requestId = (int) $a['signature_request_id'];
        $myRow = $this->myRow($requestId);

        // self-service open : request before signer (the evidence event inserted holds a FK lock on the request)
        $trace = $this->lockTrace(fn () => $this->as($this->person)->postJson("/api/workforce/signature/me/{$myRow['id']}/open")->assertOk());
        $this->assertCanonicalOrder($trace, ['R', 'S'], 'self-service open');

        $this->postJson('/api/public/signature/'.$this->signingToken($requestId).'/sign')->assertOk();
        $own = collect($this->as($this->owner)->getJson('/api/workforce/signature/me')->assertOk()->json('signatures'))->firstWhere('request_id', $requestId);
        $token = basename($this->as($this->owner)->postJson("/api/workforce/signature/me/{$own['id']}/open")->assertOk()->json('url'));

        // last signature : completion records the amendment as signed (contract → amendment) — all before the sequence
        $trace = $this->lockTrace(fn () => $this->postJson("/api/public/signature/{$token}/sign")->assertOk());
        $this->assertSame('signed', EmploymentContractAmendment::withoutGlobalScopes()->findOrFail($a['id'])->status);
        $this->assertCanonicalOrder($trace, ['E', 'R', 'S', 'C', 'A', 'SEQ'], 'ceremony completion');
    }

    public function test_r3_a_lost_transaction_in_the_live_layer_is_never_swallowed(): void
    {
        $e = $this->linked->fresh();
        \Illuminate\Support\Facades\DB::listen(function ($q) {
            if (str_contains($q->sql, 'company_event_sequences')) {
                throw new \Illuminate\Database\QueryException('sqlite', $q->sql, [], new \PDOException('Deadlock found when trying to get lock; try restarting transaction'));
            }
        });
        $this->expectExceptionMessage("Deadlock found"); // Laravel rethrows it as DeadlockException once the transaction is gone
        \Illuminate\Support\Facades\DB::transaction(function () use ($e) {
            $e->first_name = 'Lost';
            $e->save(); // Employee::updated → WorkforceLive::emit → LiveEvents::record fails : the transaction is gone
        });
    }
}

