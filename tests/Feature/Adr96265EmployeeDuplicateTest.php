<?php

namespace Tests\Feature;

use App\Core\Models\Company;
use App\Core\Models\User;
use App\Core\Modules\CompanyModuleActivationReason;
use App\Core\Workforce\Employee;
use App\Modules\Workforce\Data\CreateEmployeeData;
use App\Modules\Workforce\Employees\Services\EmployeeDuplicateGuard;
use App\Modules\Workforce\UseCases\CreateEmployeeUseCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\ActivatesCompanyModules;
use Tests\Support\SetsUpCompanyRbac;
use Tests\TestCase;

/**
 * ADR-962.65 — one HR record per person and Company : in post, former, member without a record, e-mail change, import,
 * record from a member (still allowed), another Company (allowed, nothing exposed).
 */
class Adr96265EmployeeDuplicateTest extends TestCase
{
    use ActivatesCompanyModules, RefreshDatabase, SetsUpCompanyRbac;

    private Company $company;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        \App\Core\Jobdomains\Jobdomain::where('key', 'logistique')->update(['default_modules' => ['workforce']]);
        $this->company = $this->makeCompany('Dup Co');
        $this->owner = User::factory()->create();
        $this->company->memberships()->create(['user_id' => $this->owner->id, 'role' => 'owner']);
    }

    private function makeCompany(string $name): Company
    {
        $c = Company::create(['name' => $name, 'slug' => 'dup-'.uniqid(), 'jobdomain_key' => 'logistique']);
        $this->activateCompanyModules($c);
        CompanyModuleActivationReason::firstOrCreate(['company_id' => $c->id, 'module_key' => 'workforce'], ['reason' => CompanyModuleActivationReason::REASON_DIRECT]);
        $this->setUpCompanyRbac($c);

        return $c;
    }

    private function as(User $u, ?Company $c = null)
    {
        return $this->actingAs($u)->withHeaders(['X-Company-Id' => ($c ?? $this->company)->id]);
    }

    private function employee(array $attrs = [], ?Company $c = null): Employee
    {
        return Employee::create(array_merge(['company_id' => ($c ?? $this->company)->id, 'employee_number' => 'E'.uniqid(), 'first_name' => 'Ana',
            'last_name' => 'Martin', 'email' => 'ana.martin@co.test', 'status' => 'active', 'hire_date' => '2026-01-01'], $attrs));
    }

    private function create(array $body = [])
    {
        return $this->as($this->owner)->postJson('/api/workforce/employees', array_merge(['first_name' => 'Ana', 'last_name' => 'Martin', 'hire_date' => '2026-03-01'], $body));
    }

    public function test_an_in_post_employee_cannot_get_a_second_record_and_the_client_is_offered_the_file(): void
    {
        $ana = $this->employee();

        $this->create(['email' => '  Ana.Martin@CO.test '])->assertStatus(422)
            ->assertJsonPath('duplicate.kind', 'active')
            ->assertJsonPath('duplicate.person_ref', "employee-{$ana->id}")
            ->assertJsonValidationErrors('email');
        $this->assertSame(1, Employee::where('company_id', $this->company->id)->count());
    }

    public function test_a_former_employee_is_sent_to_the_rehire_of_their_file_history_kept(): void
    {
        $former = $this->employee(['status' => Employee::STATUS_TERMINATED]);

        $this->create(['email' => 'ana.martin@co.test'])->assertStatus(422)
            ->assertJsonPath('duplicate.kind', 'former')
            ->assertJsonPath('duplicate.person_ref', "employee-{$former->id}");
        $this->assertSame(1, Employee::where('company_id', $this->company->id)->count());
    }

    public function test_a_member_without_record_is_sent_to_their_file_and_the_record_from_the_member_still_works(): void
    {
        $member = User::factory()->create(['email' => 'paul@co.test', 'first_name' => 'Paul', 'last_name' => 'Durand']);
        $this->company->memberships()->create(['user_id' => $member->id, 'role' => 'user', 'company_role_id' => \Tests\Support\TestRoles::withoutPermissions($this->company)]);

        $this->create(['first_name' => 'Paul', 'last_name' => 'Durand', 'email' => 'paul@co.test'])->assertStatus(422)
            ->assertJsonPath('duplicate.kind', 'member')
            ->assertJsonPath('duplicate.person_ref', "user-{$member->id}");

        // the controlled path : the record created FROM the account (linked, no second person)
        $this->as($this->owner)->postJson('/api/workforce/employees/from-member', ['user_id' => $member->id, 'hire_date' => '2026-03-01'])->assertCreated();
        $this->assertSame(1, Employee::where('company_id', $this->company->id)->where('user_id', $member->id)->count());
        // and only once
        $this->as($this->owner)->postJson('/api/workforce/employees/from-member', ['user_id' => $member->id, 'hire_date' => '2026-03-01'])->assertStatus(422);
        $this->assertSame(1, Employee::where('company_id', $this->company->id)->where('user_id', $member->id)->count());
    }

    public function test_the_same_address_in_another_company_is_allowed_and_nothing_of_the_first_is_exposed(): void
    {
        $this->employee();
        $other = $this->makeCompany('Other Co');
        $otherOwner = User::factory()->create();
        $other->memberships()->create(['user_id' => $otherOwner->id, 'role' => 'owner']);

        $r = $this->as($otherOwner, $other)->postJson('/api/workforce/employees', ['first_name' => 'Ana', 'last_name' => 'Martin', 'email' => 'ana.martin@co.test', 'hire_date' => '2026-03-01'])
            ->assertCreated();
        $this->assertStringNotContainsString('duplicate', $r->getContent());
    }

    public function test_an_email_change_cannot_turn_a_record_into_another_persons_second_file(): void
    {
        $this->employee();
        $bob = $this->employee(['first_name' => 'Bob', 'email' => 'bob@co.test']);

        $this->as($this->owner)->putJson("/api/workforce/employees/{$bob->id}", ['email' => 'ana.martin@co.test'])->assertStatus(422)->assertJsonPath('duplicate.kind', 'active');
        $this->assertSame('bob@co.test', $bob->fresh()->email);
        // its own address (case changed) stays editable
        $this->as($this->owner)->putJson("/api/workforce/employees/{$bob->id}", ['email' => 'BOB@co.test'])->assertOk();
    }

    public function test_no_email_no_block_and_the_name_alone_never_blocks(): void
    {
        $this->employee();
        $this->create(['email' => null])->assertCreated();
        $this->create(['email' => 'autre.ana@co.test'])->assertCreated();
    }

    public function test_every_path_through_the_use_case_is_guarded_including_simultaneous_ones(): void
    {
        $data = fn () => new CreateEmployeeData(companyId: $this->company->id, firstName: 'Zoé', lastName: 'Petit', hireDate: '2026-03-01', email: 'zoe@co.test');
        app(CreateEmployeeUseCase::class)->execute($data());

        // a second request that reaches the use case after the first one committed (the Company lock serialises them)
        $this->expectException(EmployeeDuplicateGuard::class);
        app(CreateEmployeeUseCase::class)->execute($data());
    }

    public function test_the_import_skips_an_existing_address_and_flags_one_repeated_in_the_file(): void
    {
        $this->employee();
        $svc = app(\App\Modules\Workforce\Employees\Services\EmployeeImportService::class);
        $rows = [
            ['_line' => 2, 'data' => ['employee_number' => 'N1', 'first_name' => 'Ana', 'last_name' => 'Martin', 'email' => 'ana.martin@co.test', 'hire_date' => '2026-03-01']],
            ['_line' => 3, 'data' => ['employee_number' => 'N2', 'first_name' => 'Léa', 'last_name' => 'Roux', 'email' => 'lea@co.test', 'hire_date' => '2026-03-01']],
            ['_line' => 4, 'data' => ['employee_number' => 'N3', 'first_name' => 'Léa', 'last_name' => 'Roux', 'email' => 'LEA@co.test', 'hire_date' => '2026-03-01']],
        ];
        $mapping = array_combine(['employee_number', 'first_name', 'last_name', 'email', 'hire_date'], ['employee_number', 'first_name', 'last_name', 'email', 'hire_date']);
        $actions = collect($svc->preview($this->company->id, $rows, $mapping)['rows'])->pluck('action', 'line')->all();

        $this->assertSame([2 => 'skip_duplicate', 3 => 'create', 4 => 'conflict'], $actions);
    }
}
