<?php

namespace Tests\Feature;

use App\Core\Fields\FieldActivation;
use App\Core\Fields\FieldDefinition;
use App\Core\Fields\FieldDefinitionCatalog;
use App\Core\Fields\FieldValue;
use App\Core\Models\Company;
use App\Core\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\ActivatesCompanyModules;
use Tests\Support\SetsUpCompanyRbac;
use Tests\TestCase;

/**
 * MF-2 (M-E J-02) — a field the employer keeps (vehicle type, hire date…) that is required and still empty used to make
 * the person's own profile impossible to save : the self validation demanded it while the writer refuses it
 * (fields.hr_only). « Required » now only applies, on the person's own profile, to the fields the person owns.
 */
class MF2SelfProfileRequiredOwnershipTest extends TestCase
{
    use ActivatesCompanyModules, RefreshDatabase, SetsUpCompanyRbac;

    private Company $company;

    private User $member;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        FieldDefinitionCatalog::sync();

        $this->company = Company::create(['name' => 'Self Co', 'slug' => 'self-co', 'jobdomain_key' => 'logistique']);
        $this->activateCompanyModules($this->company);
        $this->setUpCompanyRbac($this->company);
        $role = \App\Company\RBAC\CompanyRole::create(['company_id' => $this->company->id, 'key' => 'employee', 'name' => 'Employee']);
        $this->member = User::factory()->create();
        $this->company->memberships()->create(['user_id' => $this->member->id, 'role' => 'user', 'company_role_id' => $role->id]);

        foreach (['phone', 'vehicle_type', 'license_number'] as $i => $code) {
            $def = FieldDefinition::whereNull('company_id')->where('scope', FieldDefinition::SCOPE_COMPANY_USER)->where('code', $code)->firstOrFail();
            FieldActivation::updateOrCreate(['company_id' => $this->company->id, 'field_definition_id' => $def->id],
                ['enabled' => true, 'required_override' => $code !== 'phone', 'order' => $i * 10]);
        }
    }

    private function asMember()
    {
        return $this->actingAs($this->member)->withHeaders(['X-Company-Id' => $this->company->id]);
    }

    private function save(array $dynamic)
    {
        return $this->asMember()->putJson('/api/profile', [
            'first_name' => 'Sam', 'last_name' => 'Driver', 'dynamic_fields' => $dynamic,
        ]);
    }

    private function phoneValue(): ?string
    {
        $def = FieldDefinition::whereNull('company_id')->where('code', 'phone')->first();

        return FieldValue::where('field_definition_id', $def->id)->where('model_type', 'user')->where('model_id', $this->member->id)->value('value');
    }

    public function test_an_empty_required_field_kept_by_the_employer_no_longer_blocks_the_personal_save(): void
    {
        // the form no longer sends the employer's field ; a client that still does with its displayed (empty) value
        // is not refused either
        $this->save(['phone' => '0612345678', 'license_number' => 'B-123456'])->assertOk();
        $this->assertNotNull($this->phoneValue());

        $this->save(['phone' => '0698765432', 'license_number' => 'B-123456', 'vehicle_type' => null])->assertOk();
    }

    public function test_a_required_field_the_person_owns_is_still_required(): void
    {
        $this->save(['phone' => '0612345678', 'license_number' => null])
            ->assertStatus(422)->assertJsonValidationErrors(['dynamic_fields.license_number']);
    }

    public function test_the_employer_field_still_cannot_be_written_from_the_personal_profile(): void
    {
        $this->save(['phone' => '0612345678', 'license_number' => 'B-123456', 'vehicle_type' => 'Poids lourd'])
            ->assertStatus(422)->assertJsonValidationErrors(['dynamic_fields.vehicle_type']);
        $this->assertNull($this->phoneValue(), 'a refusal applies nothing');
    }

    public function test_the_profile_counts_only_personal_fields_and_lists_what_the_employer_must_complete(): void
    {
        $data = $this->asMember()->getJson('/api/profile')->assertOk()->json();

        $this->assertSame(['filled' => 0, 'total' => 1, 'complete' => false], $data['profile_completeness'], 'license number only');
        $this->assertSame(['vehicle_type'], array_column($data['employer_missing'], 'code'));
        $owners = array_column($data['dynamic_fields'], 'owner', 'code');
        $this->assertSame('employment', $owners['vehicle_type']);
        $this->assertSame('person', $owners['license_number']);
    }

    public function test_the_hr_rules_are_unchanged(): void
    {
        $rules = \App\Core\Fields\FieldValidationService::rules(FieldDefinition::SCOPE_COMPANY_USER, $this->company->id, marketKey: $this->company->market_key);

        $this->assertContains('required', $rules['dynamic_fields.vehicle_type'], 'HR screens keep demanding it');
        $this->assertContains('required', $rules['dynamic_fields.license_number']);
    }

    public function test_a_field_the_contract_locks_never_blocks_the_save_and_is_left_to_the_company(): void
    {
        // an established contract (ADR-787) : the licence number is locked for the person — empty, she cannot fill it
        $employee = \App\Core\Workforce\Employee::withoutGlobalScopes()->create(['company_id' => $this->company->id, 'user_id' => $this->member->id,
            'first_name' => 'Sam', 'last_name' => 'Driver', 'status' => 'active', 'hire_date' => '2026-01-01', 'employee_number' => 'EMP-000001']);
        \App\Core\Workforce\EmploymentContract::withoutGlobalScopes()->create(['company_id' => $this->company->id, 'employee_id' => $employee->id,
            'contract_type' => 'cdi', 'work_model_key' => 'horaire', 'status' => 'active', 'is_current' => true, 'start_date' => '2026-01-01', 'weekly_hours' => 35]);
        $this->assertTrue(\App\Core\Workforce\ContractualIdentityLock::isLocked($this->member));

        $this->member->update(['first_name' => 'Sam', 'last_name' => 'Driver']); // the name is locked too : re-sent unchanged
        $this->save(['phone' => '0611223344', 'license_number' => null])->assertOk();
        // a change of the locked field stays refused
        $this->save(['phone' => '0611223344', 'license_number' => 'B-999'])->assertStatus(422)->assertJsonValidationErrors(['dynamic_fields.license_number']);

        $data = $this->asMember()->getJson('/api/profile')->assertOk()->json();
        $this->assertSame('+33611223344', collect($data['dynamic_fields'])->firstWhere('code', 'phone')['value'], 'the personal save went through');
        $this->assertContains('license_number', array_column($data['employer_missing'], 'code'), 'completed by the company');
        $this->assertTrue($data['profile_completeness']['complete'], 'nothing left that the person can fill');
    }
}
