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
    private function amendmentToSign(?EmploymentContract $contract = null): array
    {
        $contract ??= $this->contract();
        if ($contract->status === EmploymentContract::STATUS_DRAFT) {
            $this->as($this->owner)->postJson("/api/workforce/employees/{$this->linked->id}/contracts/{$contract->id}/activate")->assertSuccessful();
        }
        $a = $this->as($this->owner)->postJson("/api/workforce/employees/{$this->linked->id}/contracts/{$contract->id}/amendments", [
            'type' => 'working_time', 'effective_date' => now()->addDays(10)->toDateString(), 'changes' => ['weekly_hours' => 28],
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
}
