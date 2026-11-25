<?php

namespace Tests\Feature;

use App\Company\RBAC\CompanyPermission;
use App\Company\RBAC\CompanyRole;
use App\Core\Documents\DocumentTemplate;
use App\Core\Documents\GeneratedDocument;
use App\Core\Models\Company;
use App\Core\Models\User;
use App\Core\Workforce\Employee;
use App\Core\Workforce\EmploymentContract;
use App\Modules\Workforce\Signature\Models\SignatureRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ActivatesCompanyModules;
use Tests\Support\SetsUpCompanyRbac;
use Tests\TestCase;

/**
 * ADR-885 — an amendment gets its document from the EXISTING generation engine (subject `contract_amendment`) and its
 * electronic signature from the EXISTING signature module; the document stays in the person's file and within the
 * reader's perimeter like a contract.
 */
class Adr885AmendmentDocumentSignatureTest extends TestCase
{
    use \Tests\Support\EnsuresDefaultMarket;

    use RefreshDatabase, SetsUpCompanyRbac, ActivatesCompanyModules;

    private const MODULES = ['workforce', 'workforce_documents', 'workforce_contract', 'workforce_signature'];

    private Company $company;
    private Company $other;
    private User $owner;
    private User $otherOwner;
    private User $hrNoPay;        // HR : contracts + documents + signature, WITHOUT compensation_read
    private User $teamManager;    // workforce.view + documents, team scope
    private User $docViewer;      // documents.view only (Core DMS), no HR permission
    private User $person;         // account linked to $linked
    private Employee $managerEmp;
    private Employee $linked;     // HR record WITH account, report of the manager
    private Employee $accountless; // HR record WITHOUT account
    private Employee $outsider;   // not in the manager's team

    protected function setUp(): void
    {
        parent::setUp();
        $this->ensureDefaultMarket(); // CU (ADR-907) : the declared default Market (no silent French fallback any more)
        Storage::fake('local');
        Notification::fake();
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        \App\Core\Jobdomains\Jobdomain::where('key', 'logistique')->update(['default_modules' => self::MODULES]);

        [$this->company, $this->owner] = $this->makeCompany('adr885-a');
        [$this->other, $this->otherOwner] = $this->makeCompany('adr885-b');

        $hrPerms = ['workforce.view', 'workforce.manage', 'workforce.contracts', 'workforce_documents.view', 'workforce_documents.generate',
            'workforce_contract.view', 'workforce_contract.generate', 'workforce_signature.view', 'workforce_signature.request'];
        $this->hrNoPay = $this->memberWith($hrPerms, 'hr-nopay', true);
        $this->teamManager = $this->memberWith(['workforce.view', 'workforce_documents.view', 'workforce_signature.view'], 'manager');
        $this->docViewer = $this->memberWith(['documents.view', 'members.view'], 'docviewer');
        $this->person = $this->memberWith([], 'person');

        $this->managerEmp = $this->employee('MGR', $this->teamManager->id);
        $this->linked = $this->employee('LINK', $this->person->id, ['manager_id' => $this->managerEmp->id]);
        $this->accountless = $this->employee('NOACC', null, ['manager_id' => $this->managerEmp->id]);
        $this->outsider = $this->employee('OUT');

        DocumentTemplate::create([
            'company_id' => $this->company->id, 'code' => 'contrat-cdi', 'name' => 'Contrat CDI', 'subject_type' => 'contract',
            'body_html' => '<h1>Contrat de travail</h1><p>{{ employee.full_name }} — {{ contract.contract_type_label }} — {{ compensation.base_salary_formatted }}</p>',
            'variables_schema' => [], 'version' => 1, 'is_active' => true,
        ]);
    }

    /** @return array{0: Company, 1: User} */
    private function makeCompany(string $slug): array
    {
        // ADR-783 : un contrat exige l'adresse employeur ; ici données HISTORIQUES (colonnes), lues en repli.
        $company = Company::create(['name' => $slug, 'slug' => $slug, 'jobdomain_key' => 'logistique', 'plan_key' => 'pro', 'address_street' => '1 rue Test', 'address_postal_code' => '75001', 'address_city' => 'Paris']);
        $this->activateCompanyModules($company);
        foreach (self::MODULES as $m) {
            \App\Core\Modules\CompanyModuleActivationReason::firstOrCreate(['company_id' => $company->id, 'module_key' => $m], ['reason' => \App\Core\Modules\CompanyModuleActivationReason::REASON_DIRECT]);
        }
        $adminRole = $this->setUpCompanyRbac($company);
        $owner = User::factory()->create();
        $company->memberships()->create(['user_id' => $owner->id, 'role' => 'owner', 'company_role_id' => $adminRole->id]);

        return [$company, $owner];
    }

    private function memberWith(array $permissions, string $key, bool $administrative = false): User
    {
        $role = CompanyRole::create(['company_id' => $this->company->id, 'key' => $key.'-'.uniqid(), 'name' => $key, 'is_administrative' => $administrative]);
        $role->permissions()->sync(CompanyPermission::whereIn('key', $permissions)->pluck('id')->all());
        $user = User::factory()->create(['first_name' => ucfirst($key), 'last_name' => 'Test']);
        $this->company->memberships()->create(['user_id' => $user->id, 'role' => 'user', 'company_role_id' => $role->id]);

        return $user;
    }

    private function employee(string $matricule, ?int $userId = null, array $over = [], ?Company $company = null): Employee
    {
        return Employee::withoutGlobalScopes()->create(array_merge([
            'company_id' => ($company ?? $this->company)->id, 'user_id' => $userId, 'first_name' => 'Emp', 'last_name' => $matricule,
            'status' => 'active', 'hire_date' => '2026-01-01', 'employee_number' => $matricule, 'email' => strtolower($matricule).'@adr885.test',
        ], $over));
    }

    private function as(User $user, ?Company $company = null): static
    {
        return $this->actingAs($user)->withHeaders(['X-Company-Id' => ($company ?? $this->company)->id]);
    }

    /** HR contract through the real endpoint (owner : may set the salary). */
    private function hrContract(Employee $employee, array $over = []): EmploymentContract
    {
        $id = $this->as($this->owner)->postJson("/api/workforce/employees/{$employee->id}/contracts", array_merge([
            'contract_type' => 'cdi', 'work_model_key' => 'horaire', 'start_date' => '2026-02-01', 'weekly_hours' => 35, 'base_salary_cents' => 271828,
        ], $over))->assertCreated()->json('id');

        return EmploymentContract::withoutGlobalScopes()->findOrFail($id);
    }

    /** Document generation through the real endpoint (real PDF). */
    private function generate(Employee $employee, ?User $actor = null): GeneratedDocument
    {
        $id = $this->as($actor ?? $this->owner)->postJson('/api/workforce/contract/generate', ['template_code' => 'contrat-cdi', 'employee_id' => $employee->id])
            ->assertCreated()->json('id');

        return GeneratedDocument::withoutGlobalScopes()->findOrFail($id);
    }

    private function requestSignature(GeneratedDocument $doc, Employee $employee, ?User $actor = null): SignatureRequest
    {
        $id = $this->as($actor ?? $this->owner)->postJson('/api/workforce/signature', [
            'generated_document_id' => $doc->id,
            'signers' => [['role' => 'employee', 'name' => 'Emp '.$employee->last_name, 'email' => $employee->email, 'order' => 1, 'party_type' => 'employee', 'party_id' => $employee->id]],
        ])->assertCreated()->json('id');

        return SignatureRequest::withoutGlobalScopes()->findOrFail($id);
    }

    /** The linked person runs the EXISTING ceremony from « Mes signatures ». */
    private function sign(SignatureRequest $req): string
    {
        $row = collect($this->as($this->person)->getJson('/api/workforce/signature/me')->assertOk()->json('signatures'))->firstWhere('request_id', $req->id);
        $token = basename($this->as($this->person)->postJson("/api/workforce/signature/me/{$row['id']}/open")->assertOk()->json('url'));
        $this->postJson("/api/public/signature/{$token}/sign")->assertOk();

        return $token;
    }

    private function fileRows(User $actor, Employee $employee): \Illuminate\Support\Collection
    {
        return collect($this->as($actor)->getJson("/api/workforce/documents/by-employee/{$employee->id}")->assertOk()->json('documents'));
    }

    private function amendmentFor(Employee $employee): array
    {
        $contract = $this->hrContract($employee);
        $this->as($this->owner)->postJson("/api/workforce/employees/{$employee->id}/contracts/{$contract->id}/activate")->assertSuccessful();
        DocumentTemplate::create([
            'company_id' => null, 'code' => 'avenant-test', 'name' => 'Avenant', 'subject_type' => 'contract_amendment', 'is_system' => true,
            'body_html' => '<h1>Avenant {{ amendment.number }}</h1><p>{{ employee.full_name }} — {{ amendment.changes_text }} — {{ amendment.effective_date_formatted }}</p>',
            'variables_schema' => [], 'version' => 1, 'is_active' => true,
        ]);

        return $this->as($this->owner)->postJson("/api/workforce/employees/{$employee->id}/contracts/{$contract->id}/amendments", [
            'type' => 'working_time', 'effective_date' => now()->addDays(10)->toDateString(), 'changes' => ['weekly_hours' => 28],
        ])->assertCreated()->json('amendment');
    }

    // ADR-894 — the whole chain : contract → amendment → document → electronic signature by the person → the amendment is
    // SIGNED by itself (no second HR click), the document is the signed one, history keeps the contract untouched
    public function test_a_completed_electronic_signature_signs_the_amendment_by_itself(): void
    {
        $a = $this->amendmentFor($this->linked);
        $url = "/api/workforce/employees/{$this->linked->id}/amendments/{$a['id']}";
        $a = $this->as($this->owner)->postJson("{$url}/document", ['expected_version' => $a['version']])->assertOk()->json('amendment');
        $a = $this->as($this->owner)->postJson("{$url}/request-signature", ['expected_version' => $a['version']])->assertOk()->json('amendment');
        $this->assertSame('to_sign', $a['status']);

        // the person signs through the existing ceremony (« Mes signatures » → public page)
        $row = collect($this->as($this->person)->getJson('/api/workforce/signature/me')->assertOk()->json('signatures'))->firstWhere('request_id', $a['signature_request_id']);
        $token = basename($this->as($this->person)->postJson("/api/workforce/signature/me/{$row['id']}/open")->assertOk()->json('url'));
        $this->postJson("/api/public/signature/{$token}/sign")->assertOk();

        // the employee signed : the amendment says the employer is now expected
        $mid = collect($this->as($this->owner)->getJson("/api/workforce/employees/{$this->linked->id}/amendments")->assertOk()->json('amendments'))->firstWhere('id', $a['id']);
        $this->assertSame('to_sign', $mid['status']);
        $this->assertSame(['employee' => 'signed', 'company_representative' => 'invited'], collect($mid['signature']['signers'])->pluck('status', 'role')->all());
        // the company representative (the requester) signs from his own « Mes signatures »
        $own = collect($this->as($this->owner)->getJson('/api/workforce/signature/me')->assertOk()->json('signatures'))->firstWhere('request_id', $a['signature_request_id']);
        $ownToken = basename($this->as($this->owner)->postJson("/api/workforce/signature/me/{$own['id']}/open")->assertOk()->json('url'));
        $this->postJson("/api/public/signature/{$ownToken}/sign")->assertOk();
        $after = collect($this->as($this->owner)->getJson("/api/workforce/employees/{$this->linked->id}/amendments")->assertOk()->json('amendments'))->firstWhere('id', $a['id']);
        $this->assertContains($after['status'], ['signed', 'effective'], 'the amendment follows its completed signature');
        $this->assertNotNull($after['signed_at']);
        $this->assertSame($a['document_id'], $after['document_id']);
        $contract = \App\Core\Workforce\EmploymentContract::withoutGlobalScopes()->where('employee_id', $this->linked->id)->where('is_current', true)->first();
        $this->assertNotSame(28.0, (float) $contract->weekly_hours, 'the contract row is never rewritten by an amendment');
        // signed → no more transitions back
        $this->as($this->owner)->postJson("{$url}/submit", ['expected_version' => $after['version']])->assertStatus(422);
    }

    public function test_document_then_electronic_signature_through_the_existing_engines(): void
    {
        $a = $this->amendmentFor($this->linked);
        $url = "/api/workforce/employees/{$this->linked->id}/amendments/{$a['id']}";

        // signature without a document is refused
        $this->as($this->owner)->postJson("{$url}/request-signature", ['expected_version' => $a['version']])->assertStatus(422);

        $a = $this->as($this->owner)->postJson("{$url}/document", ['expected_version' => $a['version']])->assertOk()->json('amendment');
        $doc = GeneratedDocument::withoutGlobalScopes()->findOrFail($a['document_id']);
        $this->assertSame(['contract_amendment', $a['id']], [$doc->subject_type, (int) $doc->subject_id]);
        $this->assertStringStartsWith('%PDF', Storage::disk('local')->get($doc->file_path));
        $this->assertStringContainsString('28 h', json_encode($doc->generation_snapshot), 'the document says what changes');

        // filed in the person's file
        $this->assertTrue($this->fileRows($this->owner, $this->linked)->pluck('id')->contains($doc->id));

        $a = $this->as($this->owner)->postJson("{$url}/request-signature", ['expected_version' => $a['version']])->assertOk()->json('amendment');
        $this->assertSame('to_sign', $a['status']);
        $req = SignatureRequest::withoutGlobalScopes()->findOrFail($a['signature_request_id']);
        $this->assertSame(['contract_amendment', $a['id'], $doc->id], [$req->subject_type, (int) $req->subject_id, (int) $req->generated_document_id]);

        // the signature is only recorded once the signature engine completed it
        $this->as($this->owner)->postJson("{$url}/sign", ['expected_version' => $a['version']])->assertStatus(422);

        // the person's signatures list shows it
        $this->assertContains($req->id, collect($this->as($this->owner)->getJson("/api/workforce/signature/by-employee/{$this->linked->id}")->assertOk()->json())->flatten(1)->pluck('id')->all() ?: collect($this->as($this->owner)->getJson("/api/workforce/signature/by-employee/{$this->linked->id}")->json('requests'))->pluck('id')->all());
    }

    public function test_the_amendment_document_stays_within_the_readers_perimeter(): void
    {
        $a = $this->amendmentFor($this->outsider);
        $a = $this->as($this->owner)->postJson("/api/workforce/employees/{$this->outsider->id}/amendments/{$a['id']}/document", ['expected_version' => $a['version']])->assertOk()->json('amendment');

        $this->assertContains($a['document_id'], collect($this->as($this->owner)->getJson('/api/workforce/documents')->assertOk()->json('data'))->pluck('id')->all(), 'the owner lists it');
        $this->flushHeaders();
        $ids = collect($this->as($this->teamManager)->getJson('/api/workforce/documents')->assertOk()->json('data'))->pluck('id');
        $this->assertNotContains($a['document_id'], $ids->all(), 'a manager never lists the amendment of someone outside his team');
        $this->as($this->teamManager)->get("/api/workforce/documents/{$a['document_id']}/download")->assertForbidden();
    }

    public function test_generation_needs_the_generation_right(): void
    {
        $a = $this->amendmentFor($this->linked);
        $this->as($this->teamManager)->postJson("/api/workforce/employees/{$this->linked->id}/amendments/{$a['id']}/document", ['expected_version' => $a['version']])->assertForbidden();
    }
}
