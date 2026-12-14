<?php

namespace Tests\Feature;

use App\Company\RBAC\CompanyPermission;
use App\Company\RBAC\CompanyRole;
use App\Core\Documents\DocumentRequest;
use App\Core\Documents\DocumentResolverService;
use App\Core\Documents\DocumentType;
use App\Core\Documents\DocumentTypeActivation;
use App\Core\Documents\DocumentTypeCatalog;
use App\Core\Fields\FieldActivation;
use App\Core\Fields\FieldDefinition;
use App\Core\Fields\FieldDefinitionCatalog;
use App\Core\Markets\MarketRegistry;
use App\Core\Models\Company;
use App\Core\Models\Membership;
use App\Core\Models\User;
use App\Core\Modules\CompanyModuleActivationReason;
use App\Core\Requirements\RequirementAuthority;
use App\Core\Workforce\Employee;
use App\Core\Workforce\JobRole;
use App\Modules\Workforce\Onboarding\Http\OnboardingPortalController;
use App\Modules\Workforce\Onboarding\Models\OnboardingInvitation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ActivatesCompanyModules;
use Tests\Support\SetsUpCompanyRbac;
use Tests\TestCase;

/**
 * M-D.2 — the DPAE, a MANUAL formality of the hiring file : the Company declares on the organisation's service and records
 * here the day, the reference and the proof (required). Leezr transmits nothing ; append-only ; corrections explained.
 */
class MD2DpaeFormalityTest extends TestCase
{
    use RefreshDatabase, SetsUpCompanyRbac, ActivatesCompanyModules;

    private Company $a;
    private Company $b;
    private User $hr;
    private User $owner;
    private JobRole $driver;
    private CompanyRole $driverRole;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Storage::fake('quarantine');
        Mail::fake();
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        config(['documents.scanner.driver' => 'simulated']);
        MarketRegistry::sync();
        FieldDefinitionCatalog::sync();
        DocumentTypeCatalog::sync();
        \App\Core\Jobdomains\Jobdomain::where('key', 'logistique')->update(['default_modules' => ['workforce']]);
        $this->a = $this->company('A');
        $this->b = $this->company('B');
        $admin = $this->setUpCompanyRbac($this->a);
        $this->owner = User::factory()->create();
        Membership::create(['user_id' => $this->owner->id, 'company_id' => $this->a->id, 'role' => 'owner', 'company_role_id' => $admin->id]);
        $this->hr = $this->member($this->a, ['workforce.view', 'workforce.manage', 'workforce.sensitive_read', 'documents.view', 'documents.manage']);
        $this->driver = JobRole::withoutGlobalScopes()->create(['company_id' => $this->a->id, 'title' => 'Livreur', 'level' => 'agent', 'source' => 'company']);
        // Historical rule : the driver ACCESS ROLE requires the driving licence.
        $this->driverRole = CompanyRole::create(['company_id' => $this->a->id, 'key' => 'drv', 'name' => 'Chauffeur', 'is_administrative' => false,
            'doc_config' => [['code' => 'driving_license', 'visible' => true, 'required' => true, 'order' => 1]]]);
    }

    private function company(string $n): Company
    {
        $c = Company::create(['name' => "Société {$n}", 'slug' => 'c-'.uniqid(), 'jobdomain_key' => 'logistique', 'market_key' => 'FR', 'plan_key' => 'pro']);
        $this->activateCompanyModules($c);
        CompanyModuleActivationReason::firstOrCreate(['company_id' => $c->id, 'module_key' => 'workforce'], ['reason' => CompanyModuleActivationReason::REASON_DIRECT]);
        foreach (FieldDefinition::whereNull('company_id')->whereIn('code', ['birth_date', 'phone'])->get() as $i => $d) {
            FieldActivation::create(['company_id' => $c->id, 'field_definition_id' => $d->id, 'enabled' => true, 'required_override' => false, 'order' => $i]);
        }
        foreach (DocumentType::where('is_system', true)->get() as $i => $t) {
            DocumentTypeActivation::create(['company_id' => $c->id, 'document_type_id' => $t->id, 'enabled' => true, 'order' => $i, 'required_override' => $t->code === 'id_card']);
        }

        return $c;
    }

    private function member(Company $c, array $perms, ?CompanyRole $role = null): User
    {
        if (! $role) {
            $role = CompanyRole::create(['company_id' => $c->id, 'key' => 'r-'.uniqid(), 'name' => 'R', 'is_administrative' => true]);
            $role->permissions()->sync(CompanyPermission::whereIn('key', $perms)->pluck('id')->all());
        }
        $u = User::factory()->create();
        Membership::create(['user_id' => $u->id, 'company_id' => $c->id, 'role' => 'user', 'company_role_id' => $role->id]);

        return $u;
    }

    private function api(User $u, string $method, string $uri, array $body = [], ?Company $c = null)
    {
        return $this->actingAs($u)->withHeaders(['X-Company-Id' => ($c ?? $this->a)->id])->json($method, '/api'.$uri, $body);
    }

    private function portal(string $method, string $uri, array $body = [], ?string $cookie = null)
    {
        $this->app['auth']->forgetGuards();
        $req = $this->withHeaders(['Accept' => 'application/json'])->withCredentials();
        $req->defaultCookies = [];
        $req->unencryptedCookies = [];
        if ($cookie) {
            $req = $req->withUnencryptedCookie(OnboardingPortalController::COOKIE, $cookie);
        }

        return $req->json($method, '/api/public/onboarding'.$uri, $body);
    }

    private function cookieOf($res): string
    {
        return collect($res->headers->getCookies())->firstWhere(fn ($c) => $c->getName() === OnboardingPortalController::COOKIE)->getValue();
    }

    private function file(array $extra = []): int
    {
        return $this->api($this->hr, 'POST', '/workforce/onboarding-files', $extra + ['first_name' => 'Nadia', 'last_name' => 'Recrue', 'hire_date' => '2026-12-15',
            'job_role_id' => $this->driver->id, 'items' => [['kind' => 'field', 'code' => 'birth_date', 'required' => false], ['kind' => 'document', 'code' => 'id_card', 'required' => true]],
            'purpose' => 'hiring_onboarding', 'legal_basis' => 'contract_preparation', 'notice_text' => 'Vos informations servent à préparer votre embauche.'])->assertCreated()->json('id');
    }

    public function test_the_dpae_is_stated_with_its_proof_corrected_with_a_reason_and_never_rewritten(): void
    {
        $id = $this->file(); // hire date 2026-12-15
        \Carbon\Carbon::setTestNow('2026-12-20 10:00:00');
        $file = $this->api($this->hr, 'GET', "/workforce/onboarding-files/{$id}/file")->assertOk();
        $this->assertSame(['to_do', '2026-12-15', null], [$file->json('dpae.status'), $file->json('dpae.hire_date'), $file->json('dpae.current')]);

        $post = fn (array $body, ?User $u = null, ?Company $c = null) => $this->actingAs($u ?? $this->hr)->withHeaders(['X-Company-Id' => ($c ?? $this->a)->id, 'Accept' => 'application/json'])
            ->post("/api/workforce/onboarding-files/{$id}/dpae", $body);
        $proof = fn () => UploadedFile::fake()->create('accuse-dpae.pdf', 40, 'application/pdf');

        $post(['declared_on' => '2026-12-14', 'reference' => 'DPAE-FICTIVE-001'])->assertUnprocessable()->assertJsonValidationErrors('proof'); // no proof, nothing recorded
        $post(['declared_on' => '2026-12-21', 'proof' => $proof()])->assertUnprocessable(); // a future day
        $this->assertSame(0, \App\Modules\Workforce\Onboarding\Dpae\DpaeRecord::count());

        $res = $post(['declared_on' => '2026-12-14', 'reference' => 'DPAE-FICTIVE-001', 'proof' => $proof()])->assertOk();
        $this->assertSame(['recorded', '2026-12-14', 'DPAE-FICTIVE-001', false], [$res->json('dpae.status'), $res->json('dpae.current.declared_on'),
            $res->json('dpae.current.reference'), $res->json('dpae.current.after_hire_date')]);
        $first = \App\Modules\Workforce\Onboarding\Dpae\DpaeRecord::firstOrFail();
        Storage::disk('local')->assertExists($first->proof_path);
        $this->assertSame(1, \App\Core\Audit\CompanyAuditLog::query()->withoutGlobalScopes()->where('action', 'hiring.dpae_recorded')->count());

        // a correction : the reason is required ; the former statement stays as it was
        $post(['declared_on' => '2026-12-16', 'proof' => $proof()])->assertUnprocessable();
        $res = $post(['declared_on' => '2026-12-16', 'reference' => 'DPAE-FICTIVE-002', 'note' => 'Erreur de saisie de la date sur la première déclaration', 'proof' => $proof()])->assertOk();
        $this->assertSame([2, $first->id, true], [count($res->json('dpae.history')), $res->json('dpae.current.corrects_id'), $res->json('dpae.current.after_hire_date')]);
        $this->assertSame('2026-12-14', $first->fresh()->declared_on->toDateString());
        $this->assertSame(1, \App\Core\Audit\CompanyAuditLog::query()->withoutGlobalScopes()->where('action', 'hiring.dpae_corrected')->count());

        // append-only, whatever the write path
        try {
            \Illuminate\Support\Facades\DB::table('workforce_dpae_records')->where('id', $first->id)->update(['declared_on' => '2026-12-01']);
            $this->fail('a DPAE statement was rewritten');
        } catch (\Illuminate\Database\QueryException) {
        }
        try {
            \Illuminate\Support\Facades\DB::table('workforce_dpae_records')->where('id', $first->id)->delete();
            $this->fail('a DPAE statement was deleted');
        } catch (\Illuminate\Database\QueryException) {
        }

        // the proof : the hiring team only, its own company only
        $this->actingAs($this->hr)->withHeaders(['X-Company-Id' => $this->a->id])->get("/api/workforce/onboarding-files/{$id}/dpae/{$first->id}/proof")->assertOk();
        $viewer = $this->member($this->a, ['workforce.view']);
        $this->actingAs($viewer)->withHeaders(['X-Company-Id' => $this->a->id, 'Accept' => 'application/json'])->get("/api/workforce/onboarding-files/{$id}/dpae/{$first->id}/proof")->assertForbidden();
        $post(['declared_on' => '2026-12-14', 'proof' => $proof()], $viewer)->assertForbidden();
        $hrB = $this->member($this->b, ['workforce.view', 'workforce.manage']);
        $post(['declared_on' => '2026-12-14', 'proof' => $proof()], $hrB, $this->b)->assertNotFound();
        $this->assertSame(2, \App\Modules\Workforce\Onboarding\Dpae\DpaeRecord::count());
        \Carbon\Carbon::setTestNow();
    }

    public function test_a_dpae_proof_goes_through_the_antivirus_and_an_unanalysed_one_is_kept_but_never_delivered(): void
    {
        $id = $this->file();
        \Carbon\Carbon::setTestNow('2026-12-20 10:00:00');
        $post = fn (array $body) => $this->actingAs($this->hr)->withHeaders(['X-Company-Id' => $this->a->id, 'Accept' => 'application/json'])
            ->post("/api/workforce/onboarding-files/{$id}/dpae", $body);
        foreach (['infected' => \App\Core\Documents\Scanning\SimulatedScanner::EICAR, 'scan_failed' => \App\Core\Documents\Scanning\SimulatedScanner::FAILURE_MARKER] as $key => $content) {
            $post(['declared_on' => '2026-12-14', 'proof' => UploadedFile::fake()->createWithContent('accuse.pdf', $content)])
                ->assertUnprocessable()->assertJsonPath('message', __("scanned_upload.$key"));
        }
        config(['documents.scanner.driver' => 'none']);
        $this->assertFalse($this->api($this->hr, 'GET', "/workforce/onboarding-files/{$id}/file")->json('dpae.proof_upload_available'));
        $post(['declared_on' => '2026-12-14', 'proof' => UploadedFile::fake()->create('accuse.pdf', 20, 'application/pdf')])
            ->assertUnprocessable()->assertJsonPath('message', __('scanned_upload.unavailable'));
        $this->assertSame(0, \App\Modules\Workforce\Onboarding\Dpae\DpaeRecord::count(), 'nothing recorded');
        $this->assertSame([], Storage::disk('local')->allFiles('workforce/dpae'));
        $this->assertSame([], Storage::disk('quarantine')->allFiles());

        // a statement recorded before the analysis : shown as such, its proof kept, never downloaded nor exported
        $inv = OnboardingInvitation::withoutGlobalScopes()->findOrFail($id);
        Storage::disk('local')->put("workforce/dpae/{$this->a->id}/{$inv->employee_id}/old.pdf", '%PDF-1.4 fictif');
        $old = \App\Modules\Workforce\Onboarding\Dpae\DpaeRecord::query()->create(['company_id' => $this->a->id, 'employee_id' => $inv->employee_id,
            'onboarding_invitation_id' => $id, 'declared_on' => '2026-12-14', 'proof_path' => "workforce/dpae/{$this->a->id}/{$inv->employee_id}/old.pdf", 'actor_id' => $this->hr->id]);
        $this->assertSame('not_scanned', $this->api($this->hr, 'GET', "/workforce/onboarding-files/{$id}/file")->json('dpae.current.proof_status'));
        $this->actingAs($this->hr)->withHeaders(['X-Company-Id' => $this->a->id, 'Accept' => 'application/json'])->get("/api/workforce/onboarding-files/{$id}/dpae/{$old->id}/proof")->assertNotFound();
        Storage::disk('local')->assertExists($old->proof_path);

        config(['documents.scanner.driver' => 'simulated']);
        $res = $post(['declared_on' => '2026-12-14', 'note' => 'Accusé analysé déposé à nouveau', 'proof' => UploadedFile::fake()->create('accuse.pdf', 20, 'application/pdf')])->assertOk();
        $this->assertSame(['clean', 'not_scanned'], array_column($res->json('dpae.history'), 'proof_status'));
        $new = \App\Modules\Workforce\Onboarding\Dpae\DpaeRecord::query()->latest('id')->firstOrFail();
        $this->assertSame('simulated', $new->proof_scan_engine);
        $this->actingAs($this->hr)->withHeaders(['X-Company-Id' => $this->a->id])->get("/api/workforce/onboarding-files/{$id}/dpae/{$new->id}/proof")->assertOk();
        \Carbon\Carbon::setTestNow();
    }
}
