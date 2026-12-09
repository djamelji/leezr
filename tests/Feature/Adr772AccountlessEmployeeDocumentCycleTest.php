<?php

namespace Tests\Feature;

use App\Company\RBAC\CompanyPermission;
use App\Company\RBAC\CompanyRole;
use App\Core\Documents\CompanyDocumentSetting;
use App\Core\Documents\DocumentRequest;
use App\Core\Documents\DocumentRequestEvent;
use App\Core\Documents\DocumentType;
use App\Core\Documents\DocumentTypeActivation;
use App\Core\Documents\DocumentTypeCatalog;
use App\Core\Documents\MemberDocument;
use App\Core\Fields\FieldDefinitionCatalog;
use App\Core\Markets\MarketRegistry;
use App\Core\Models\Company;
use App\Core\Models\User;
use App\Core\Workforce\Employee;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ActivatesCompanyModules;
use Tests\Support\SetsUpCompanyRbac;
use Tests\TestCase;

/**
 * ADR-772 (P0) — an employee WITHOUT account has a fully operational document file : request,
 * administrative deposit, review (approve / reject) by an authorised person, replacement, expiry,
 * scheduled renewal, history, compliance. Same engine as for members (DocumentRequestService) —
 * no artificial account, no second validation logic.
 */
class Adr772AccountlessEmployeeDocumentCycleTest extends TestCase
{
    use RefreshDatabase, SetsUpCompanyRbac, ActivatesCompanyModules;

    private Company $a;
    private Company $b;
    private User $owner;
    private User $ownerB;
    private User $viewer;   // documents.view only
    private Employee $employee;
    private Employee $employeeB;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Notification::fake();
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        MarketRegistry::sync();
        FieldDefinitionCatalog::sync();
        DocumentTypeCatalog::sync();
        \App\Core\Jobdomains\Jobdomain::where('key', 'logistique')->update(['default_modules' => ['workforce']]);

        [$this->a, $this->owner, $this->employee] = $this->tenant('A');
        [$this->b, $this->ownerB, $this->employeeB] = $this->tenant('B');

        $role = CompanyRole::create(['company_id' => $this->a->id, 'key' => 'viewer', 'name' => 'Viewer', 'is_administrative' => false]);
        $role->syncPermissionsSafe(CompanyPermission::whereIn('key', ['documents.view'])->pluck('id')->all());
        $this->viewer = User::factory()->create();
        $this->a->memberships()->create(['user_id' => $this->viewer->id, 'role' => 'user', 'company_role_id' => $role->id]);
    }

    private function tenant(string $key): array
    {
        $company = Company::create(['name' => "Co {$key}", 'slug' => 'co-'.strtolower($key).'-'.uniqid(), 'jobdomain_key' => 'logistique', 'market_key' => 'FR', 'plan_key' => 'pro']);
        $this->activateCompanyModules($company);
        \App\Core\Modules\CompanyModuleActivationReason::firstOrCreate(['company_id' => $company->id, 'module_key' => 'workforce'], ['reason' => \App\Core\Modules\CompanyModuleActivationReason::REASON_DIRECT]);
        $admin = $this->setUpCompanyRbac($company);
        $owner = User::factory()->create();
        $company->memberships()->create(['user_id' => $owner->id, 'role' => 'owner', 'company_role_id' => $admin->id]);
        foreach (DocumentType::where('is_system', true)->get() as $i => $type) {
            DocumentTypeActivation::create(['company_id' => $company->id, 'document_type_id' => $type->id, 'enabled' => true, 'required_override' => $type->code === 'id_card', 'order' => $i * 10]);
        }
        $employee = Employee::create(['company_id' => $company->id, 'user_id' => null, 'employee_number' => 'E'.uniqid(), 'first_name' => 'Sans', 'last_name' => 'Compte',
            'status' => 'active', 'hire_date' => '2026-01-01']);

        return [$company, $owner, $employee];
    }

    private function as(User $u, Company $c)
    {
        return $this->actingAs($u)->withHeaders(['X-Company-Id' => $c->id]);
    }

    private function pdf(string $marker): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('id.pdf', "%PDF-1.4\nCYCLE[{$marker}]\n".str_repeat('x', 64)."\n%%EOF");
    }

    private function entry(User $actor, Company $c, Employee $e): array
    {
        return collect($this->as($actor, $c)->getJson("/api/company/people/employee-{$e->id}/documents")->assertOk()->json('documents'))->firstWhere('code', 'id_card');
    }

    private function request(Company $c, Employee $e): ?DocumentRequest
    {
        return DocumentRequest::where('company_id', $c->id)->where('document_subject_type', 'employee')->where('document_subject_id', $e->id)->first();
    }

    public function test_full_cycle_request_deposit_reject_replace_approve_expire_renew(): void
    {
        $users = User::count();
        $ref = "employee-{$this->employee->id}";
        $base = "/api/company/people/{$ref}/documents/id_card";

        // 1. Request addressed to the HR record itself.
        $this->as($this->owner, $this->a)->postJson('/api/company/document-requests', ['person_ref' => $ref, 'document_type_code' => 'id_card', 'message' => 'Merci'])->assertCreated();
        $this->assertSame(['requested', false], [$this->entry($this->owner, $this->a, $this->employee)['request_status'], $this->entry($this->owner, $this->a, $this->employee)['can_review']]);

        // 2. Administrative deposit = submission. It can now be reviewed.
        $this->as($this->owner, $this->a)->postJson($base, ['file' => $this->pdf('V1'), 'expires_at' => now()->addYear()->toDateString()])->assertOk();
        $entry = $this->entry($this->owner, $this->a, $this->employee);
        $this->assertSame(['submitted', true], [$entry['request_status'], $entry['can_review']]);

        // 3. Refusal by an authorised person, with its reason.
        $this->as($this->viewer, $this->a)->putJson("{$base}/review", ['status' => 'rejected', 'review_note' => 'Illisible'])->assertStatus(403);
        $this->as($this->ownerB, $this->b)->putJson("{$base}/review", ['status' => 'approved'])->assertStatus(404);
        $this->as($this->owner, $this->a)->putJson("{$base}/review", ['status' => 'rejected', 'review_note' => 'Illisible'])->assertOk()->assertJsonPath('review.status', 'rejected');
        $entry = $this->entry($this->owner, $this->a, $this->employee);
        $this->assertSame(['rejected', 'Illisible', false], [$entry['request_status'], $entry['request_review_note'], $entry['can_review']]);

        // 4. Replacement : the previous file becomes history, the request is submitted again.
        $v1 = MemberDocument::where('company_id', $this->a->id)->where('document_subject_id', $this->employee->id)->value('file_path');
        $this->as($this->owner, $this->a)->postJson($base, ['file' => $this->pdf('V2'), 'expires_at' => now()->addDays(10)->toDateString()])->assertOk();
        Storage::disk('local')->assertExists($v1);
        $this->assertCount(1, $this->as($this->owner, $this->a)->getJson("{$base}/versions")->assertOk()->json('versions'));
        $this->assertSame('submitted', $this->request($this->a, $this->employee)->status);

        // 5. Approval : compliant.
        $this->as($this->owner, $this->a)->putJson("{$base}/review", ['status' => 'approved'])->assertOk()->assertJsonPath('review.status', 'approved');
        $entry = $this->entry($this->owner, $this->a, $this->employee);
        $this->assertSame(['approved', true], [$entry['request_status'], $entry['satisfies_obligation']]);
        $this->as($this->owner, $this->a)->putJson("{$base}/review", ['status' => 'approved'])->assertStatus(422); // nothing left to review

        // 6. Expiry approaching : the scheduled renewal re-opens the request ONCE, for the HR record.
        CompanyDocumentSetting::updateOrCreate(['company_id' => $this->a->id], ['auto_renew_enabled' => true, 'renew_days_before' => 30, 'auto_remind_enabled' => true, 'remind_after_days' => 7]);
        foreach (['documents:auto-renew', 'documents:auto-renew', 'documents:check-expiration'] as $command) {
            $this->artisan($command)->assertSuccessful();
        }
        $request = $this->request($this->a, $this->employee);
        $this->assertSame('requested', $request->status);
        $this->assertSame(1, DocumentRequestEvent::where('document_request_id', $request->id)->where('event', DocumentRequestEvent::E_RENEWED)->count());

        // 7. Renewal deposited and approved : compliant again, the whole history is kept.
        $this->as($this->owner, $this->a)->postJson($base, ['file' => $this->pdf('V3'), 'expires_at' => now()->addYears(2)->toDateString()])->assertOk();
        $this->as($this->owner, $this->a)->putJson("{$base}/review", ['status' => 'approved'])->assertOk();
        $this->assertCount(2, $this->as($this->owner, $this->a)->getJson("{$base}/versions")->json('versions'));
        $this->assertTrue($this->entry($this->owner, $this->a, $this->employee)['satisfies_obligation']);
        $events = DocumentRequestEvent::where('document_request_id', $request->id)->pluck('event')->all();
        foreach (['requested', 'submitted', 'rejected', 'approved', 'renewed'] as $expected) {
            $this->assertContains($expected, $events, "history keeps « {$expected} »");
        }

        // No artificial account, one document, one request, subject unchanged.
        $this->assertSame($users, User::count());
        $this->assertNull($this->employee->fresh()->user_id);
        $this->assertSame(1, MemberDocument::where('company_id', $this->a->id)->count());
        $this->assertSame(1, DocumentRequest::where('company_id', $this->a->id)->count());
        $this->assertNull(MemberDocument::where('company_id', $this->a->id)->value('user_id'));
    }

    public function test_review_queue_and_isolation(): void
    {
        // Same shape in B : must never be touched from A.
        $this->as($this->ownerB, $this->b)->postJson("/api/company/people/employee-{$this->employeeB->id}/documents/id_card", ['file' => $this->pdf('B'), 'expires_at' => now()->addYear()->toDateString()])->assertOk();
        $this->as($this->owner, $this->a)->postJson("/api/company/people/employee-{$this->employee->id}/documents/id_card", ['file' => $this->pdf('A'), 'expires_at' => now()->addYear()->toDateString()])->assertOk();
        $reqA = $this->request($this->a, $this->employee);
        $reqB = $this->request($this->b, $this->employeeB);

        // A cannot review B's record by reference, nor through the bulk queue with B's request id.
        $this->as($this->owner, $this->a)->putJson("/api/company/people/employee-{$this->employeeB->id}/documents/id_card/review", ['status' => 'approved'])->assertStatus(404);
        $this->as($this->owner, $this->a)->postJson('/api/company/document-requests/bulk-action', ['ids' => [$reqB->id], 'action' => 'approved'])->assertOk();
        $this->assertSame('submitted', $reqB->fresh()->status);

        // The validation queue handles the account-less request like any other.
        $this->as($this->viewer, $this->a)->postJson('/api/company/document-requests/bulk-action', ['ids' => [$reqA->id], 'action' => 'approved'])->assertStatus(403);
        $this->as($this->owner, $this->a)->postJson('/api/company/document-requests/bulk-action', ['ids' => [$reqA->id], 'action' => 'approved'])->assertOk()->assertJsonPath('processed', 1);
        $this->assertSame('approved', $reqA->fresh()->status);
        $this->assertSame('submitted', $reqB->fresh()->status);
    }

    // ═══ ADR-773 — a renewal is proven by a NEW version, or by an explicit extension ═══

    public function test_adr773_renewal_needs_a_new_version_or_an_explicit_extension_and_never_loops(): void
    {
        $ref = "employee-{$this->employee->id}";
        $base = "/api/company/people/{$ref}/documents/id_card";
        $renewals = fn () => DocumentRequestEvent::where('company_id', $this->a->id)->where('event', DocumentRequestEvent::E_RENEWED)->count();
        $run = function () {
            foreach (['documents:auto-renew', 'documents:check-expiration'] as $command) {
                $this->artisan($command)->assertSuccessful();
            }
        };
        $doc = fn () => MemberDocument::where('company_id', $this->a->id)->where('document_subject_id', $this->employee->id)->first();
        CompanyDocumentSetting::updateOrCreate(['company_id' => $this->a->id], ['auto_renew_enabled' => true, 'renew_days_before' => 30, 'auto_remind_enabled' => false, 'remind_after_days' => 7]);

        // A validated document, later close to its expiry : the renewal is requested once.
        $v1 = $this->pdf('V1');
        $this->as($this->owner, $this->a)->postJson($base, ['file' => $v1, 'expires_at' => now()->addYear()->toDateString()])->assertOk();
        $this->as($this->owner, $this->a)->putJson("{$base}/review", ['status' => 'approved'])->assertOk();
        MemberDocument::where('company_id', $this->a->id)->update(['expires_at' => now()->addDays(10)]);
        $run();
        $this->assertSame(['requested', 1], [$this->request($this->a, $this->employee)->status, $renewals()]);

        // Approving WITHOUT a new version is refused : no proof of renewal.
        $this->as($this->owner, $this->a)->putJson("{$base}/review", ['status' => 'approved'])->assertStatus(422)->assertJsonValidationErrors(['status']);
        // Re-sending the SAME bytes is not a new version either.
        $this->as($this->owner, $this->a)->postJson($base, ['file' => $this->pdf('V1'), 'expires_at' => now()->addDays(10)->toDateString()])->assertOk();
        $this->as($this->owner, $this->a)->putJson("{$base}/review", ['status' => 'approved'])->assertStatus(422);
        $run();
        $run();
        $this->assertSame(1, $renewals(), 'the orchestrator stays idempotent while the renewal is pending');
        $this->assertNotSame('approved', $this->request($this->a, $this->employee)->status);

        // Explicit business decision : extension of the SAME document, by an authorised person, audited.
        $until = now()->addYear()->toDateString();
        $this->as($this->viewer, $this->a)->putJson("{$base}/review", ['status' => 'approved', 'extend_until' => $until])->assertStatus(403);
        $this->as($this->owner, $this->a)->putJson("{$base}/review", ['status' => 'approved', 'extend_until' => now()->subDay()->toDateString()])->assertStatus(422);
        $this->as($this->owner, $this->a)->putJson("{$base}/review", ['status' => 'approved', 'extend_until' => $until])->assertOk()->assertJsonPath('review.status', 'approved');
        $this->assertSame($until, $doc()->expires_at->toDateString());
        $this->assertDatabaseHas('company_audit_logs', ['company_id' => $this->a->id, 'action' => 'document.expiry_extended']);
        $run();
        $this->assertSame(1, $renewals(), 'extended : nothing to renew');

        // Next cycle : a NEW version is deposited — the validation bears on that identifiable version.
        MemberDocument::where('company_id', $this->a->id)->update(['expires_at' => now()->addDays(10)]);
        $run();
        $this->assertSame(2, $renewals());
        $this->as($this->owner, $this->a)->postJson($base, ['file' => $this->pdf('V2'), 'expires_at' => now()->addYears(2)->toDateString()])->assertOk();
        $this->as($this->owner, $this->a)->putJson("{$base}/review", ['status' => 'approved'])->assertOk();
        $approved = DocumentRequestEvent::where('company_id', $this->a->id)->where('event', 'approved')->latest('id')->first();
        $this->assertSame($doc()->file_sha256, $approved->metadata['validated_sha256']);
        $this->assertNotNull($doc()->file_sha256);
        $run();
        $this->assertSame(2, $renewals());

        // A refused renewal is not re-opened at every run either (same version, same expiry).
        MemberDocument::where('company_id', $this->a->id)->update(['expires_at' => now()->addDays(10)]);
        $run();
        $this->as($this->owner, $this->a)->postJson($base, ['file' => $this->pdf('V3'), 'expires_at' => now()->addDays(10)->toDateString()])->assertOk();
        $this->as($this->owner, $this->a)->putJson("{$base}/review", ['status' => 'rejected', 'review_note' => 'Mauvais document'])->assertOk();
        $count = $renewals();
        $run();
        $run();
        $this->assertSame($count, $renewals(), 'no endless cycle of requests after a refusal');

        // An EXPIRED document does not become compliant by approving the request.
        $this->as($this->owner, $this->a)->postJson($base, ['file' => $this->pdf('V4'), 'expires_at' => now()->addDays(3)->toDateString()])->assertOk();
        MemberDocument::where('company_id', $this->a->id)->update(['expires_at' => now()->subDay()]);
        $this->as($this->owner, $this->a)->putJson("{$base}/review", ['status' => 'approved'])->assertStatus(422);
        $this->assertFalse($this->entry($this->owner, $this->a, $this->employee)['satisfies_obligation']);

        // Company B never involved.
        $this->assertSame(0, DocumentRequestEvent::where('company_id', $this->b->id)->count());
        $this->as($this->ownerB, $this->b)->putJson("{$base}/review", ['status' => 'approved', 'extend_until' => $until])->assertStatus(404);
    }

    // ═══ ADR-777 (UX2) — the person file sends `files[]` ; existing callers send `file` ═══

    public function test_adr777_person_document_upload_accepts_both_field_forms(): void
    {
        $base = "/api/company/people/employee-{$this->employee->id}/documents/id_card";
        $expires = now()->addYear()->toDateString();

        $this->as($this->owner, $this->a)->post($base, ['files' => [$this->pdf('PANEL')], 'expires_at' => $expires], ['Accept' => 'application/json'])->assertOk();
        $this->assertSame(1, MemberDocument::where('company_id', $this->a->id)->where('document_subject_id', $this->employee->id)->count());
        $this->as($this->owner, $this->a)->postJson($base, ['file' => $this->pdf('API'), 'expires_at' => $expires])->assertOk();

        // Same rules for each file, same permission, same tenant boundary — nothing widened.
        $this->as($this->owner, $this->a)->postJson($base, ['expires_at' => $expires])->assertStatus(422)->assertJsonValidationErrors(['file']);
        $this->as($this->owner, $this->a)->post($base, ['files' => [UploadedFile::fake()->create('x.exe', 10)], 'expires_at' => $expires], ['Accept' => 'application/json'])->assertStatus(422);
        $this->as($this->viewer, $this->a)->post($base, ['files' => [$this->pdf('NO')], 'expires_at' => $expires], ['Accept' => 'application/json'])->assertStatus(403);
        $this->as($this->ownerB, $this->b)->post($base, ['files' => [$this->pdf('B')], 'expires_at' => $expires], ['Accept' => 'application/json'])->assertStatus(404);
    }

    // ═══ ADR-778 (UX3) — transversal document search : server-side, authorised, tenant-scoped ═══

    public function test_adr778_search_returns_only_what_the_viewer_may_see(): void
    {
        $people = "/api/company/people/employee-{$this->employee->id}/documents";
        $next = now()->addYear()->toDateString();
        $this->as($this->owner, $this->a)->postJson("{$people}/id_card", ['file' => $this->pdf('ID'), 'expires_at' => $next])->assertOk();
        $this->as($this->owner, $this->a)->postJson("{$people}/diploma", ['file' => $this->pdf('DIPLOMA')])->assertOk();
        $this->as($this->owner, $this->a)->postJson('/api/company/documents/kbis', ['file' => $this->pdf('KBIS'), 'expires_at' => $next])->assertOk();
        $search = fn (User $u, Company $c, array $q = []) => $this->as($u, $c)->getJson('/api/company/documents/search?'.http_build_query($q));

        // Owner : the three documents ; the person is named ; only list-level metadata is returned.
        $all = $search($this->owner, $this->a)->assertOk()->json();
        $this->assertSame(3, $all['meta']['total']);
        $this->assertEqualsCanonicalizing(['company', 'person', 'person'], array_column($all['data'], 'source'));
        foreach ($all['data'] as $row) {
            $this->assertEqualsCanonicalizing(['key', 'source', 'name', 'type_code', 'type_label', 'person', 'status', 'expires_at', 'date', 'open', 'download'], array_keys($row));
            $this->assertStringNotContainsString('documents/', json_encode($row['name']), 'no storage path');
        }
        $byName = $search($this->owner, $this->a, ['q' => 'Sans Compte'])->json();
        $this->assertSame(2, $byName['meta']['total']);
        $this->assertSame('Sans Compte', $byName['data'][0]['person']['name']);
        $this->assertSame("employee-{$this->employee->id}", $byName['data'][0]['person']['ref'], 'an employee WITHOUT account is searchable');

        // Criteria are applied on the server.
        $this->assertSame(1, $search($this->owner, $this->a, ['source' => 'company'])->json('meta.total'));
        $this->assertSame(1, $search($this->owner, $this->a, ['type' => 'diploma'])->json('meta.total'));
        $this->assertSame(0, $search($this->owner, $this->a, ['status' => 'expired'])->json('meta.total'));
        $this->assertSame(2, $search($this->owner, $this->a, ['expires_before' => now()->addYears(2)->toDateString()])->json('meta.total'));
        $this->assertSame(2, $search($this->owner, $this->a, ['person' => "employee-{$this->employee->id}"])->json('meta.total'));
        $page = $search($this->owner, $this->a, ['per_page' => 1, 'page' => 2])->json();
        $this->assertCount(1, $page['data']);
        $this->assertSame(3, $page['meta']['total']);

        // `documents.view` only : the standard piece and the company document, NEVER the identity
        // document — even when the term matches it exactly.
        $viewer = $search($this->viewer, $this->a)->json();
        $this->assertEqualsCanonicalizing(['diploma', 'kbis'], array_column($viewer['data'], 'type_code'));
        $this->assertSame(0, $search($this->viewer, $this->a, ['type' => 'id_card'])->json('meta.total'));
        $this->assertNotContains('id_card', array_column($search($this->viewer, $this->a, ['q' => 'Sans Compte'])->json('data'), 'type_code'));

        // Tenant : B sees nothing of A ; a member of A cannot search B ; no document right → refused.
        $this->assertSame(0, $search($this->ownerB, $this->b, ['q' => 'Sans'])->json('meta.total'));
        $search($this->owner, $this->b)->assertStatus(403);
        $nobody = User::factory()->create();
        $role = CompanyRole::create(['company_id' => $this->a->id, 'key' => 'nodoc', 'name' => 'No doc', 'is_administrative' => false]);
        $this->a->memberships()->create(['user_id' => $nobody->id, 'role' => 'user', 'company_role_id' => $role->id]);
        $search($nobody, $this->a)->assertStatus(403);
        $search($this->owner, $this->a, ['status' => 'anything'])->assertStatus(422);
    }

    public function test_adr778_search_download_links_are_the_guarded_routes(): void
    {
        $this->as($this->owner, $this->a)->postJson("/api/company/people/employee-{$this->employee->id}/documents/diploma", ['file' => $this->pdf('DL')])->assertOk();
        $row = $this->as($this->owner, $this->a)->getJson('/api/company/documents/search?q=diploma')->json('data.0');

        // The link is the existing download route : real bytes for who may, refused across tenants.
        $bytes = $this->as($this->owner, $this->a)->get('/api'.$row['download'])->assertOk()->streamedContent();
        $this->assertStringContainsString('CYCLE[DL]', $bytes);
        $this->as($this->ownerB, $this->b)->get('/api'.$row['download'])->assertStatus(404);
    }

    /** ADR-962.22 (C-024 P6-B, G-1/G-2) — the person file's « Supprimer » / suggestions / retry answer by personRef. */
    public function test_a_person_document_is_deleted_by_person_ref_with_the_request_back_to_requested(): void
    {
        $ref = 'employee-'.$this->employee->id;
        $base = "/api/company/people/{$ref}/documents/id_card";
        $this->as($this->owner, $this->a)->postJson('/api/company/document-requests', ['person_ref' => $ref, 'document_type_code' => 'id_card', 'message' => 'Merci'])->assertCreated();
        $this->as($this->owner, $this->a)->postJson($base, ['file' => $this->pdf('DEL'), 'expires_at' => now()->addYear()->toDateString()])->assertOk();
        $doc = MemberDocument::where('company_id', $this->a->id)->where('document_subject_type', 'employee')->where('document_subject_id', $this->employee->id)->firstOrFail();

        // read-only, another company : refused, nothing removed
        $this->as($this->viewer, $this->a)->deleteJson($base)->assertForbidden();
        $this->as($this->ownerB, $this->b)->deleteJson($base)->assertNotFound();
        $this->assertDatabaseHas('member_documents', ['id' => $doc->id]);

        $this->as($this->owner, $this->a)->postJson("{$base}/apply-suggestions", ['fields' => ['x']])->assertStatus(422); // no suggestion : said, nothing written
        $this->as($this->owner, $this->a)->deleteJson($base)->assertOk();
        $this->assertDatabaseMissing('member_documents', ['id' => $doc->id]);
        Storage::disk('local')->assertMissing($doc->file_path);
        $this->assertSame(DocumentRequest::STATUS_REQUESTED, DocumentRequest::where('company_id', $this->a->id)->where('document_subject_type', 'employee')->where('document_subject_id', $this->employee->id)->value('status'));
    }
    public function test_adr962_25_person_file_upload_is_analysed_once_per_content_and_old_suggestions_never_survive(): void
    {
        \Illuminate\Support\Facades\Queue::fake();
        $base = '/api/company/people/employee-'.$this->employee->id.'/documents/id_card';
        $this->as($this->owner, $this->a)->postJson($base, ['file' => $this->pdf('AI-1'), 'expires_at' => now()->addYear()->toDateString()])->assertOk();
        \Illuminate\Support\Facades\Queue::assertPushed(\App\Jobs\Documents\ProcessDocumentAiJob::class, 1);
        $doc = MemberDocument::where('company_id', $this->a->id)->where('document_subject_type', 'employee')->where('document_subject_id', $this->employee->id)->firstOrFail();
        $doc->update(['ai_status' => 'completed', 'ai_suggestions' => [['field' => 'address', 'value' => '1 rue Ancienne', 'confidence' => 0.9]]]);

        // the same file again : no new analysis, nothing reset
        $this->as($this->owner, $this->a)->postJson($base, ['file' => $this->pdf('AI-1'), 'expires_at' => now()->addYear()->toDateString()])->assertOk();
        \Illuminate\Support\Facades\Queue::assertPushed(\App\Jobs\Documents\ProcessDocumentAiJob::class, 1);
        $this->assertNotEmpty($doc->fresh()->ai_suggestions);

        // a new file : analysed, and the previous file's suggestions are gone
        $this->as($this->owner, $this->a)->postJson($base, ['file' => $this->pdf('AI-2'), 'expires_at' => now()->addYear()->toDateString()])->assertOk();
        \Illuminate\Support\Facades\Queue::assertPushed(\App\Jobs\Documents\ProcessDocumentAiJob::class, 2);
        $this->assertNull($doc->fresh()->ai_suggestions);
        $this->assertSame('pending', $doc->fresh()->ai_status);
    }

    public function test_adr962_25_applied_suggestions_report_only_what_was_written(): void
    {
        \Illuminate\Support\Facades\Queue::fake();
        $def = \App\Core\Fields\FieldDefinition::where('code', 'address')->firstOrFail();
        \App\Core\Fields\FieldActivation::firstOrCreate(['company_id' => $this->a->id, 'field_definition_id' => $def->id], ['enabled' => true, 'required_override' => false, 'order' => 900]);
        \App\Core\Fields\FieldActivation::where('company_id', $this->a->id)->where('field_definition_id', $def->id)->update(['enabled' => true]);
        $base = '/api/company/people/employee-'.$this->employee->id.'/documents/id_card';
        $this->as($this->owner, $this->a)->postJson($base, ['file' => $this->pdf('SUG'), 'expires_at' => now()->addYear()->toDateString()])->assertOk();
        $doc = MemberDocument::where('company_id', $this->a->id)->where('document_subject_type', 'employee')->where('document_subject_id', $this->employee->id)->firstOrFail();
        $doc->update(['ai_status' => 'completed', 'ai_suggestions' => [
            ['field' => 'address', 'value' => '12 rue des Lilas, 75011 Paris', 'confidence' => 0.92],
            ['field' => 'document_number', 'value' => 'X123', 'confidence' => 0.88], // not a field of this file
        ]]);

        // the file's read gives the viewer the analysis state and the suggestions (before : never sent for an HR record)
        $read = collect($this->as($this->owner, $this->a)->getJson('/api/company/people/employee-'.$this->employee->id.'/documents')->assertOk()->json('documents'))->firstWhere('code', 'id_card');
        $this->assertSame('completed', $read['upload']['ai_status']);
        $this->assertCount(2, $read['upload']['ai_suggestions']);

        // read-only : refused
        $this->as($this->viewer, $this->a)->postJson("{$base}/apply-suggestions", ['fields' => ['address']])->assertForbidden();

        $res = $this->as($this->owner, $this->a)->postJson("{$base}/apply-suggestions", ['fields' => ['address', 'document_number']])->assertOk();
        $this->assertSame(['address'], collect($res->json('applied'))->pluck('field')->all()); // the dropped code is not claimed
        $value = \Illuminate\Support\Facades\DB::table('field_values')->where('model_type', 'employee')->where('model_id', $this->employee->id)->where('field_definition_id', $def->id)->value('value');
        $this->assertSame('12 rue des Lilas, 75011 Paris', json_decode($value, true));

        // only a code that is not a field : nothing claimed
        $this->as($this->owner, $this->a)->postJson("{$base}/apply-suggestions", ['fields' => ['document_number']])->assertOk()->assertJsonPath('applied', []);
    }
}
