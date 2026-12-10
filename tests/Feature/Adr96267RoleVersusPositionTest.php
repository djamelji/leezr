<?php

namespace Tests\Feature;

use App\Company\RBAC\CompanyPermission;
use App\Company\RBAC\CompanyRole;
use App\Core\Audit\CompanyAuditLog;
use App\Core\Models\Company;
use App\Core\Models\Membership;
use App\Core\Models\User;
use App\Core\Workforce\Employee;
use App\Core\Workforce\EmploymentContract;
use App\Core\Workforce\JobRole;
use App\Modules\Workforce\Employees\Services\EmployeeAccessService;
use App\Modules\Workforce\UseCases\ActivateContractUseCase;
use App\Modules\Workforce\UseCases\CreateContractUseCase;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Tests\Support\ActivatesCompanyModules;
use Tests\Support\SetsUpCompanyRbac;
use Tests\TestCase;

/**
 * ADR-962.67 — the Leezr role (access) and the professional position (work) are two things :
 *  - giving access without choosing a role uses the explicit BASIC access role, never « the first non-admin role » ;
 *  - under an active contract the position changes through a dated amendment ; a direct edit is only a CORRECTION
 *    (contracts right, reason, audited before / after), and the bulk action skips these people ;
 *  - a signed and applied position amendment never touches the membership nor the Leezr role.
 */
class Adr96267RoleVersusPositionTest extends TestCase
{
    use RefreshDatabase, SetsUpCompanyRbac, ActivatesCompanyModules;

    private Company $company;
    private User $owner;
    private User $person;
    private Employee $employee;
    private EmploymentContract $contract;
    private JobRole $driver;
    private JobRole $lead;
    private CompanyRole $staffRole;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        \App\Core\Markets\Market::firstOrCreate(['key' => 'FR'], ['name' => 'France', 'currency' => 'EUR', 'locale' => 'fr-FR', 'timezone' => 'Europe/Paris', 'vat_rate_bps' => 2000, 'dial_code' => '+33', 'flag_code' => 'fr', 'flag_svg' => '']);
        Notification::fake();
        Carbon::setTestNow('2026-06-15 10:00:00');
        \App\Core\Jobdomains\Jobdomain::where('key', 'logistique')->update(['default_modules' => ['workforce']]);
        $this->company = Company::create(['name' => 'A', 'slug' => 'c-a-'.uniqid(), 'jobdomain_key' => 'logistique', 'plan_key' => 'business', 'market_key' => 'FR']);
        $this->activateCompanyModules($this->company);
        \App\Core\Modules\CompanyModuleActivationReason::firstOrCreate(['company_id' => $this->company->id, 'module_key' => 'workforce'], ['reason' => \App\Core\Modules\CompanyModuleActivationReason::REASON_DIRECT]);
        $this->setUpCompanyRbac($this->company);
        $this->owner = User::factory()->create();
        $this->company->memberships()->create(['user_id' => $this->owner->id, 'role' => 'owner']);

        $this->staffRole = CompanyRole::create(['company_id' => $this->company->id, 'key' => 'staff', 'name' => 'Collaborateur', 'is_administrative' => false]);
        $this->person = User::factory()->create();
        $this->company->memberships()->create(['user_id' => $this->person->id, 'role' => 'user', 'company_role_id' => $this->staffRole->id]);
        $this->driver = JobRole::create(['company_id' => $this->company->id, 'title' => 'Chauffeur']);
        $this->lead = JobRole::create(['company_id' => $this->company->id, 'title' => "Responsable d'exploitation"]);
        $this->employee = Employee::create(['company_id' => $this->company->id, 'user_id' => $this->person->id, 'first_name' => 'Karim', 'last_name' => 'Mansour',
            'email' => 'karim@co.test', 'status' => 'active', 'hire_date' => '2026-01-01', 'job_role_id' => $this->driver->id]);
        $this->actingAs($this->owner);
        $this->contract = app(CreateContractUseCase::class)->execute(employee: $this->employee, contractType: 'cdi', workModelKey: 'horaire', startDate: '2026-01-01', weeklyHours: 35.0, baseSalaryCents: 380000);
        $this->contract = app(ActivateContractUseCase::class)->execute($this->contract);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function api(?User $u = null)
    {
        return $this->actingAs($u ?? $this->owner)->withHeaders(['X-Company-Id' => $this->company->id]);
    }

    private function memberWith(array $perms): User
    {
        $role = CompanyRole::create(['company_id' => $this->company->id, 'key' => 'r'.uniqid(), 'name' => 'R', 'is_administrative' => true]);
        $role->syncPermissionsSafe(CompanyPermission::whereIn('key', $perms)->pluck('id')->all());
        $u = User::factory()->create();
        $this->company->memberships()->create(['user_id' => $u->id, 'role' => 'user', 'company_role_id' => $role->id]);

        return $u;
    }

    public function test_the_default_access_role_is_the_explicit_basic_role_never_the_first_non_admin_one(): void
    {
        // the first non-admin role (lowest id) is « staff » — not a basic access role : no default
        $newcomer = Employee::create(['company_id' => $this->company->id, 'first_name' => 'Léa', 'last_name' => 'Roux', 'status' => 'active', 'hire_date' => '2026-06-01']);
        try {
            app(EmployeeAccessService::class)->grant($this->company, $newcomer, 'lea@test.invalid', null, $this->owner->id);
            $this->fail('no basic access role → the role must be chosen');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('role', $e->errors());
        }
        $this->assertNull(CompanyRole::defaultAccess($this->company->id));

        // the basic access role is the non-administrative field worker one, a system one first
        $basic = CompanyRole::create(['company_id' => $this->company->id, 'key' => 'driver', 'name' => 'Conducteur', 'is_administrative' => false, 'is_system' => true, 'archetype' => 'field_worker']);
        CompanyRole::create(['company_id' => $this->company->id, 'key' => 'boss', 'name' => 'Chef', 'is_administrative' => true, 'archetype' => 'field_worker']);
        $this->assertSame($basic->id, CompanyRole::defaultAccess($this->company->id)->id);
        app(EmployeeAccessService::class)->grant($this->company, $newcomer, 'lea@test.invalid', null, $this->owner->id);
        $user = User::where('email', 'lea@test.invalid')->first();
        $this->assertSame($basic->id, Membership::where('company_id', $this->company->id)->where('user_id', $user->id)->value('company_role_id'));

        // the roles list says which one is preselected
        $roles = collect($this->api()->getJson('/api/company/roles')->assertOk()->json('roles'))->keyBy('id');
        $this->assertTrue($roles[$basic->id]['is_default_access']);
        $this->assertFalse($roles[$this->staffRole->id]['is_default_access']);
    }

    public function test_a_default_access_role_carries_only_personal_rights_and_stays_in_its_company(): void
    {
        $perm = fn (array $keys) => CompanyPermission::whereIn('key', $keys)->pluck('id')->all();
        // the system « Driver » preset as shipped : members.view and settings.view are not personal → never preselected
        $driver = CompanyRole::create(['company_id' => $this->company->id, 'key' => 'driver', 'name' => 'Driver', 'is_administrative' => false, 'is_system' => true, 'archetype' => 'field_worker']);
        $driver->syncPermissionsSafe($perm(['shipments.view_own', 'shipments.manage_status', 'members.view', 'settings.view', 'theme.view', 'theme.manage']));
        $this->assertNull(CompanyRole::defaultAccess($this->company->id), 'a role seeing the team or the settings is chosen, never given by default');

        // a field role with personal rights only is the default ; its rights are never changed
        $field = CompanyRole::create(['company_id' => $this->company->id, 'key' => 'field', 'name' => 'Terrain', 'is_administrative' => false, 'archetype' => 'field_worker']);
        $field->syncPermissionsSafe($perm(['shipments.view_own', 'theme.manage', 'workforce.leave_request']));
        $this->assertSame($field->id, CompanyRole::defaultAccess($this->company->id)->id);
        $this->assertSame(6, $driver->fresh()->permissions()->count(), 'existing roles keep their rights');

        // tenancy : another company's safe role is never this company's default
        $other = Company::create(['name' => 'B', 'slug' => 'c-b-'.uniqid(), 'jobdomain_key' => 'logistique', 'plan_key' => 'business', 'market_key' => 'FR']);
        $field->update(['company_id' => $other->id]);
        $this->assertNull(CompanyRole::defaultAccess($this->company->id));
        $this->assertSame($field->id, CompanyRole::defaultAccess($other->id)->id);
    }

    public function test_under_an_active_contract_the_position_is_only_corrected_with_the_contracts_right_and_a_reason(): void
    {
        $url = "/api/workforce/employees/{$this->employee->id}";

        // a manager without the contracts right : the change of position goes through an amendment
        $hr = $this->memberWith(['workforce.view', 'workforce.manage']);
        $this->api($hr)->putJson($url, ['job_role_id' => $this->lead->id])->assertStatus(403)->assertJsonPath('code', 'position_change_needs_amendment');

        // with the right but without a reason : refused, nothing changed
        $this->api()->putJson($url, ['job_role_id' => $this->lead->id])->assertStatus(422)->assertJsonValidationErrors('correction_reason');
        $this->assertSame($this->driver->id, $this->employee->fresh()->job_role_id);

        // other fields still save, the same position is not a change
        $this->api($hr)->putJson($url, ['phone' => '0600000000', 'job_role_id' => $this->driver->id])->assertOk();

        // a correction : reason, before / after audited, contract and access untouched, the contract document to review
        $before = $this->contract->fresh()->toArray();
        $this->api()->putJson($url, ['job_role_id' => $this->lead->id, 'correction_reason' => 'Erreur de saisie à la création'])
            ->assertOk()->assertJsonPath('position_correction.contract_document_to_review', true);
        $this->assertSame($this->lead->id, $this->employee->fresh()->job_role_id);
        $log = CompanyAuditLog::where('company_id', $this->company->id)->where('action', 'employee.position_corrected')->first();
        $this->assertNotNull($log);
        $this->assertSame($this->driver->id, $log->metadata['before']);
        $this->assertSame($this->lead->id, $log->metadata['after']);
        $this->assertSame('Erreur de saisie à la création', $log->metadata['reason']);
        $this->assertEquals(collect($before)->except('updated_at')->all(), collect($this->contract->fresh()->toArray())->except('updated_at')->all());
        $this->assertSame($this->staffRole->id, Membership::where('company_id', $this->company->id)->where('user_id', $this->person->id)->value('company_role_id'));

        // without an active contract nothing is asked
        $free = Employee::create(['company_id' => $this->company->id, 'first_name' => 'Paul', 'last_name' => 'Petit', 'status' => 'active', 'hire_date' => '2026-06-01']);
        $this->api($hr)->putJson("/api/workforce/employees/{$free->id}", ['job_role_id' => $this->lead->id])->assertOk();
        $this->assertSame($this->lead->id, $free->fresh()->job_role_id);
    }

    public function test_the_bulk_position_change_skips_people_under_an_active_contract(): void
    {
        $free = Employee::create(['company_id' => $this->company->id, 'first_name' => 'Paul', 'last_name' => 'Petit', 'status' => 'active', 'hire_date' => '2026-06-01']);
        $res = $this->api()->postJson('/api/workforce/employees/bulk', ['action' => 'set_job_role', 'employee_ids' => [$this->employee->id, $free->id], 'target_id' => $this->lead->id])->assertOk();
        $this->assertSame(1, $res->json('updated'));
        $this->assertSame($this->driver->id, $this->employee->fresh()->job_role_id);
        $this->assertSame($this->lead->id, $free->fresh()->job_role_id);
        $skipped = collect($res->json('rows'))->firstWhere('id', $this->employee->id);
        $this->assertSame('skipped', $skipped['status']);
        $this->assertStringContainsString('avenant', $skipped['reason']);
    }

    public function test_a_signed_position_amendment_moves_the_position_and_never_the_leezr_access(): void
    {
        $membership = Membership::where('company_id', $this->company->id)->where('user_id', $this->person->id)->first()->toArray();
        $base = "/api/workforce/employees/{$this->employee->id}";
        $a = $this->api()->postJson("{$base}/contracts/{$this->contract->id}/amendments", ['type' => 'position', 'effective_date' => '2026-06-15', 'changes' => ['job_role_id' => $this->lead->id]])->assertCreated()->json('amendment');
        $a = $this->api()->postJson("{$base}/amendments/{$a['id']}/submit", ['expected_version' => $a['version']])->json('amendment');
        $a = $this->api()->postJson("{$base}/amendments/{$a['id']}/sign", ['expected_version' => $a['version']])->assertOk()->json('amendment');

        $this->assertSame('effective', $a['status']);
        $this->assertSame($this->lead->id, $this->employee->fresh()->job_role_id);
        $after = Membership::where('company_id', $this->company->id)->where('user_id', $this->person->id)->first()->toArray();
        $this->assertSame(collect($membership)->except('updated_at')->all(), collect($after)->except('updated_at')->all(), 'the membership and the Leezr role are untouched');
    }
}
