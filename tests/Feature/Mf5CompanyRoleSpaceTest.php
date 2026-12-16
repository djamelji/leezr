<?php

namespace Tests\Feature;

use App\Company\RBAC\CompanyPermission;
use App\Company\RBAC\CompanyRole;
use App\Core\Models\Company;
use App\Core\Models\Membership;
use App\Core\Models\User;
use App\Core\Workforce\Employee;
use App\Core\Workforce\JobRole;
use App\Core\Workforce\JobRoleAccess;
use App\Modules\Workforce\Employees\Services\EmployeeAccessService;
use App\Modules\Workforce\Roles\CompanyRoleSpace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\ActivatesCompanyModules;
use Tests\Support\SetsUpCompanyRbac;
use Tests\TestCase;

/**
 * MF-5 — the company's ONE « Rôles » space : a job and its MAIN access. Linking never changes anyone's access ;
 * customising an access shared by several jobs works on a copy for this job, the other jobs keep theirs ; a new
 * account gets its job's main access by default (never an administrative one without an explicit choice).
 */
class Mf5CompanyRoleSpaceTest extends TestCase
{
    use ActivatesCompanyModules, RefreshDatabase, SetsUpCompanyRbac;

    private Company $company;

    private User $owner;

    private CompanyRole $driver;

    private CompanyRole $office;

    private JobRole $livreur;

    private JobRole $chauffeur;

    private JobRole $accueil;

    /** @var array<int, User> */
    private array $drivers = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        $this->company = Company::create(['name' => 'MF5 roles', 'slug' => 'mf5-roles-'.uniqid(), 'jobdomain_key' => 'logistique']);
        $this->activateCompanyModules($this->company);
        $this->setUpCompanyRbac($this->company);
        $this->owner = User::factory()->create();
        $this->company->memberships()->create(['user_id' => $this->owner->id, 'role' => 'owner']);

        $this->driver = CompanyRole::create(['company_id' => $this->company->id, 'key' => 'driver_x', 'name' => 'Chauffeur', 'is_administrative' => false]);
        $this->driver->syncPermissionsSafe(CompanyPermission::whereIn('key', ['members.view', 'documents.view'])->pluck('id')->all());
        $this->office = CompanyRole::create(['company_id' => $this->company->id, 'key' => 'office_x', 'name' => 'Bureau', 'is_administrative' => true]);
        $this->office->syncPermissionsSafe(CompanyPermission::whereIn('key', ['members.view', 'roles.view'])->pluck('id')->all());

        $this->livreur = JobRole::create(['company_id' => $this->company->id, 'title' => 'Livreur', 'metadata' => ['access_role' => 'driver_x']]);
        $this->chauffeur = JobRole::create(['company_id' => $this->company->id, 'title' => 'Chauffeur PL']);
        $this->accueil = JobRole::create(['company_id' => $this->company->id, 'title' => 'Accueil']);

        foreach ([[$this->livreur, $this->driver], [$this->chauffeur, $this->driver], [$this->chauffeur, $this->driver], [$this->chauffeur, $this->office]] as $i => [$job, $role]) {
            $u = User::factory()->create();
            $this->company->memberships()->create(['user_id' => $u->id, 'role' => 'user', 'company_role_id' => $role->id]);
            Employee::create(['company_id' => $this->company->id, 'user_id' => $u->id, 'first_name' => 'P'.$i, 'last_name' => 'Test', 'status' => 'active', 'hire_date' => now(), 'job_role_id' => $job->id]);
            $this->drivers[] = $u;
        }
    }

    private function as(User $u)
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($u)->withHeaders(['X-Company-Id' => $this->company->id]);
    }

    /** @return array<int, list<string>> user id → sorted effective permissions */
    private function effective(): array
    {
        return Membership::where('company_id', $this->company->id)->get()
            ->mapWithKeys(fn ($m) => [$m->user_id => collect($m->fresh()->effectivePermissionKeys())->sort()->values()->all()])->all();
    }

    public function test_linking_proposes_the_trade_access_then_the_majority_and_changes_nobody(): void
    {
        $before = $this->effective();
        $links = CompanyRoleSpace::linkMissing($this->company);

        $this->assertEqualsCanonicalizing([
            ['job_role_id' => $this->livreur->id, 'company_role_id' => $this->driver->id, 'source' => 'recommended'],
        ], $links, 'only the trade recommendation is linked automatically');
        $this->assertSame([], CompanyRoleSpace::linkMissing($this->company), 'idempotent');
        $this->assertSame($before, $this->effective(), 'effective permissions identical for every user');

        // what most of its people hold (2 of 3) is PROPOSED on the sheet, then confirmed by a person
        $this->assertSame($this->driver->id, $this->as($this->owner)->getJson("/api/company/role-space/jobs/{$this->chauffeur->id}")->json('proposal.id'));
        $this->as($this->owner)->putJson("/api/company/role-space/jobs/{$this->chauffeur->id}/access", ['company_role_id' => $this->driver->id])->assertOk();
        $this->assertSame($before, $this->effective());

        $list = $this->as($this->owner)->getJson('/api/company/role-space')->assertOk()->json();
        $row = collect($list['professional'])->firstWhere('id', $this->chauffeur->id);
        $this->assertSame('Chauffeur', $row['access']['name']);
        $this->assertTrue($row['access']['shared']);
        $this->assertSame(1, $row['different_access'], 'the one with another access is shown, not changed');
        $this->assertContains('Bureau', collect($list['access_only'])->pluck('title')->all(), 'an access held without a job');

        $sheet = $this->as($this->owner)->getJson("/api/company/role-space/jobs/{$this->chauffeur->id}")->assertOk()->json();
        $this->assertSame(['Livreur'], $sheet['access']['shared_with']);
        $this->assertCount(3, $sheet['people']);
        $this->assertSame(1, collect($sheet['people'])->where('differs', true)->count());
    }

    public function test_a_new_company_gets_its_jobs_linked_to_the_recommended_access_at_provisioning(): void
    {
        \App\Core\Presets\JobdomainPresetLink::where('jobdomain_key', 'logistique')->where('kind', 'organization')->delete();
        \App\Modules\Workforce\Organization\OrganizationPreset::create(['key' => 'mf5_org_v1', 'family_key' => 'mf5_org', 'label' => 'Organisation MF5',
            'jobdomain_key' => 'logistique', 'version' => 1, 'status' => 'published',
            'structure' => ['departments' => [], 'job_roles' => [
                ['key' => 'livreur_mf5', 'title' => 'Livreur MF5', 'access_role' => 'driver_y'],
                ['key' => 'quai_mf5', 'title' => 'Agent de quai MF5'],
            ]]]);
        \App\Core\Presets\JobdomainPresetLink::create(['jobdomain_key' => 'logistique', 'kind' => 'organization', 'family_key' => 'mf5_org', 'sort_order' => 1]);

        $new = Company::create(['name' => 'MF5 new', 'slug' => 'mf5-new-'.uniqid(), 'jobdomain_key' => 'logistique']);
        $driver = CompanyRole::create(['company_id' => $new->id, 'key' => 'driver_y', 'name' => 'Chauffeur', 'is_administrative' => false]);
        \App\Modules\Workforce\Organization\OrganizationPresetService::apply($new);

        $livreur = JobRole::withoutGlobalScopes()->where('company_id', $new->id)->where('preset_item_key', 'livreur_mf5')->firstOrFail();
        $quai = JobRole::withoutGlobalScopes()->where('company_id', $new->id)->where('preset_item_key', 'quai_mf5')->firstOrFail();
        $this->assertSame($driver->id, JobRoleAccess::withoutGlobalScopes()->where('job_role_id', $livreur->id)->value('company_role_id'), 'usable at once');
        $this->assertSame('recommended', JobRoleAccess::withoutGlobalScopes()->where('job_role_id', $livreur->id)->value('source'));
        $this->assertFalse(JobRoleAccess::withoutGlobalScopes()->where('job_role_id', $quai->id)->exists(), 'no recommendation : chosen later by a person');
    }

    public function test_a_company_chooses_its_cloned_contract_for_a_job_role_and_the_hiring_uses_it(): void
    {
        $tpl = fn (array $over) => \App\Core\Documents\DocumentTemplate::create(array_merge(['subject_type' => \App\Modules\Workforce\Contract\Services\ContractTemplateService::SUBJECT,
            'body_html' => '<p>x</p>', 'variables_schema' => [], 'is_system' => false], $over));
        $platform = $tpl(['company_id' => null, 'code' => 'mf5_cdi', 'name' => 'CDI Leezr', 'version' => 1, 'is_active' => true,
            'metadata' => ['status' => 'published', 'contract_types' => ['cdi']]]);
        $copy = \App\Modules\Workforce\Contract\Services\ContractTemplateService::duplicateFromPlatform($this->company, $platform->id, $this->owner->id);
        $draftOnly = $tpl(['company_id' => $this->company->id, 'code' => 'mf5_draft', 'name' => 'Brouillon', 'version' => 1, 'is_active' => false, 'metadata' => ['status' => 'draft']]);
        $other = Company::create(['name' => 'Other', 'slug' => 'other-'.uniqid(), 'jobdomain_key' => 'logistique']);
        $tpl(['company_id' => $other->id, 'code' => 'other_cdi', 'name' => 'Autre', 'version' => 1, 'is_active' => true, 'metadata' => ['status' => 'published']]);

        $codes = collect($this->as($this->owner)->getJson('/api/company/role-space/contract-options')->assertOk()->json('templates'))->pluck('code');
        $this->assertTrue($codes->contains('mf5_cdi'));
        $this->assertFalse($codes->contains('mf5_draft'), 'only a published template can be chosen');
        $this->assertFalse($codes->contains('other_cdi'), 'never another company\'s template');
        $this->as($this->owner)->putJson("/api/company/role-space/jobs/{$this->accueil->id}/contract", ['code' => 'mf5_draft'])->assertStatus(422);
        $this->as($this->owner)->putJson("/api/company/role-space/jobs/{$this->accueil->id}/contract", ['code' => 'other_cdi'])->assertStatus(422);

        // the job (created by the company, no trade key) uses the Platform template, then the company's published copy
        $sheet = $this->as($this->owner)->putJson("/api/company/role-space/jobs/{$this->accueil->id}/contract", ['code' => 'mf5_cdi'])->assertOk();
        $this->assertSame($platform->id, $sheet->json('contract.id'));
        $this->assertSame('mf5_cdi', $sheet->json('contract_choice'));
        \App\Modules\Workforce\Contract\Services\ContractTemplateService::publish($this->company, $copy->id, $this->owner->id);
        $found = \App\Modules\Workforce\Contract\SmartContract::forFunction($this->company, $this->accueil->fresh());
        $this->assertSame($copy->id, $found['template']['id'], 'the hiring uses the company\'s copy');
        $this->assertTrue($found['template']['personalised']);
        $this->assertTrue(collect($found['options'])->firstWhere('type', 'cdi')['available']);

        // reverting to the trade's association
        $this->as($this->owner)->putJson("/api/company/role-space/jobs/{$this->accueil->id}/contract", ['code' => null])->assertOk()->assertJsonPath('contract_choice', null);
        $this->assertDatabaseHas('company_audit_logs', ['action' => 'job_role.contract_template_chosen']);
        unset($draftOnly);
    }

    public function test_separating_a_shared_access_customises_this_job_only(): void
    {
        CompanyRoleSpace::linkMissing($this->company);
        $this->as($this->owner)->putJson("/api/company/role-space/jobs/{$this->chauffeur->id}/access", ['company_role_id' => $this->driver->id])->assertOk();
        $before = $this->effective();

        $r = $this->as($this->owner)->postJson("/api/company/role-space/jobs/{$this->chauffeur->id}/separate")->assertOk()->json();
        $this->assertSame(2, $r['moved']);
        $copyId = $r['access']['id'];
        $this->assertNotSame($this->driver->id, $copyId);
        $this->assertSame([], $r['access']['shared_with']);
        $this->assertSame($before, $this->effective(), 'same rights at the moment of the copy');

        // editing the copy changes the chauffeurs, never the livreur
        CompanyRole::find($copyId)->syncPermissionsSafe(CompanyPermission::whereIn('key', ['members.view'])->pluck('id')->all());
        $this->assertTrue($this->drivers[0]->fresh()->hasCompanyPermission($this->company, 'documents.view'), 'livreur unchanged');
        $this->assertFalse($this->drivers[1]->fresh()->hasCompanyPermission($this->company, 'documents.view'), 'chauffeur customised');
        $this->assertSame($this->driver->id, JobRoleAccess::where('job_role_id', $this->livreur->id)->value('company_role_id'));
    }

    public function test_choosing_a_main_access_is_reserved_and_drives_only_new_accounts(): void
    {
        CompanyRoleSpace::linkMissing($this->company);
        $before = $this->effective();

        $plain = $this->drivers[0];
        $this->as($plain)->putJson("/api/company/role-space/jobs/{$this->accueil->id}/access", ['company_role_id' => $this->driver->id])->assertForbidden();
        $this->as($this->owner)->putJson("/api/company/role-space/jobs/{$this->accueil->id}/access", ['company_role_id' => $this->driver->id])->assertOk()
            ->assertJsonPath('access.source', 'chosen');
        $this->assertSame($before, $this->effective());

        $svc = app(EmployeeAccessService::class);
        $new = Employee::create(['company_id' => $this->company->id, 'first_name' => 'New', 'last_name' => 'Hire', 'status' => 'active', 'hire_date' => now(), 'job_role_id' => $this->accueil->id]);
        $this->assertSame($this->driver->id, $svc->defaultAccessFor($this->company, $new)?->id, 'the job\'s main access');

        // an administrative main access is never given by default
        $this->as($this->owner)->putJson("/api/company/role-space/jobs/{$this->accueil->id}/access", ['company_role_id' => $this->office->id])->assertOk();
        $this->assertNotSame($this->office->id, $svc->defaultAccessFor($this->company, $new)?->id);

        // a team manager (workforce.view, no roles.view) sees the jobs, never the accesses
        $mgrRole = CompanyRole::create(['company_id' => $this->company->id, 'key' => 'mgr_x', 'name' => 'Chef', 'is_administrative' => false]);
        $mgrRole->syncPermissionsSafe(CompanyPermission::whereIn('key', ['workforce.view'])->pluck('id')->all());
        $mgr = User::factory()->create();
        $this->company->memberships()->create(['user_id' => $mgr->id, 'role' => 'user', 'company_role_id' => $mgrRole->id]);
        $seen = $this->as($mgr)->getJson('/api/company/role-space')->assertOk()->json();
        $this->assertFalse($seen['can_see_access']);
        $this->assertSame([], $seen['access_only']);
        $this->assertNull(collect($seen['professional'])->firstWhere('id', $this->accueil->id)['access']);
        $this->as($mgr)->getJson("/api/company/role-space/jobs/{$this->accueil->id}")->assertForbidden();

        // another tenant's job or role : not found
        $other = Company::create(['name' => 'Other', 'slug' => 'other-'.uniqid(), 'jobdomain_key' => 'logistique']);
        $foreignJob = JobRole::withoutCompanyScope()->create(['company_id' => $other->id, 'title' => 'X']);
        $this->as($this->owner)->getJson("/api/company/role-space/jobs/{$foreignJob->id}")->assertNotFound();
    }

    public function test_an_access_sheet_is_read_in_its_own_company_only(): void
    {
        $this->as($this->owner)->getJson("/api/company/role-space/accesses/{$this->driver->id}")->assertOk()
            ->assertJsonPath('access.id', $this->driver->id)->assertJsonCount(3, 'people');

        // another company's owner names this company's access id from their own company : not found, nothing listed
        $other = Company::create(['name' => 'Other', 'slug' => 'mf5-other-'.uniqid(), 'jobdomain_key' => 'logistique']);
        $this->activateCompanyModules($other);
        $this->setUpCompanyRbac($other);
        $intruder = User::factory()->create();
        $other->memberships()->create(['user_id' => $intruder->id, 'role' => 'owner']);
        $this->app['auth']->forgetGuards();
        $this->actingAs($intruder)->withHeaders(['X-Company-Id' => $other->id])
            ->getJson("/api/company/role-space/accesses/{$this->driver->id}")->assertNotFound();

        // … nor by naming this company in the header
        $this->app['auth']->forgetGuards();
        $this->actingAs($intruder)->withHeaders(['X-Company-Id' => $this->company->id])
            ->getJson("/api/company/role-space/accesses/{$this->driver->id}")->assertForbidden();
    }
}
