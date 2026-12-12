<?php

namespace Tests\Feature;

use App\Company\Fields\ReadModels\CompanyUserProfileReadModel;
use App\Company\RBAC\CompanyPermission;
use App\Company\RBAC\CompanyRole;
use App\Core\Fields\FieldActivation;
use App\Core\Fields\FieldDefinition;
use App\Core\Fields\FieldValue;
use App\Core\Models\Company;
use App\Core\Models\Membership;
use App\Core\Models\User;
use App\Core\Modules\CompanyModule;
use App\Core\Workforce\CompensationPlan;
use App\Core\Workforce\Employee;
use App\Core\Workforce\EmploymentContract;
use App\Core\Workforce\EmploymentContractAmendment as Amendment;
use App\Core\Workforce\JobRole;
use App\Modules\Workforce\Contract\Amendments\ContractSituation;
use App\Modules\Workforce\UseCases\ActivateContractUseCase;
use App\Modules\Workforce\UseCases\CreateContractUseCase;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\Support\ActivatesCompanyModules;
use Tests\Support\SetsUpCompanyRbac;
use Tests\TestCase;

/**
 * ADR-867 (Workforce 6.0 phase 1) — one source of truth for position / hire date / contract type, and contract
 * amendments that never rewrite history (situation at a date, dated compensation, concurrency, rights, tenancy).
 */
class Adr867SingleSourceAndAmendmentsTest extends TestCase
{
    use ActivatesCompanyModules, RefreshDatabase, SetsUpCompanyRbac;

    private Company $company;

    private User $owner;

    private User $person;

    private Employee $employee;

    private EmploymentContract $contract;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        \App\Core\Fields\FieldDefinitionCatalog::sync();
        \App\Core\Markets\Market::firstOrCreate(['key' => 'FR'], ['name' => 'France', 'currency' => 'EUR', 'locale' => 'fr-FR', 'timezone' => 'Europe/Paris', 'vat_rate_bps' => 2000, 'dial_code' => '+33', 'flag_code' => 'fr', 'flag_svg' => '']);
        Notification::fake();
        Carbon::setTestNow('2026-06-15 10:00:00');

        $this->company = $this->makeCompany('a');
        $this->owner = User::factory()->create();
        $this->company->memberships()->create(['user_id' => $this->owner->id, 'role' => 'owner']);
        $this->person = User::factory()->create(['first_name' => 'Karim', 'last_name' => 'Mansour']);
        // RC : a non-owner member always has a role (the MySQL / MariaDB trigger refuses otherwise ; SQLite does not check)
        $none = \App\Company\RBAC\CompanyRole::create(['company_id' => $this->company->id, 'key' => 'none'.uniqid(), 'name' => 'Aucun droit']);
        $this->company->memberships()->create(['user_id' => $this->person->id, 'role' => 'user', 'company_role_id' => $none->id]);

        $role = JobRole::create(['company_id' => $this->company->id, 'title' => 'Livreur']);
        $this->employee = Employee::create(['company_id' => $this->company->id, 'user_id' => $this->person->id, 'first_name' => 'Karim', 'last_name' => 'Mansour',
            'email' => 'karim@co.test', 'status' => 'active', 'hire_date' => '2026-01-01', 'job_role_id' => $role->id]);
        $this->actingAs($this->owner);
        $this->contract = app(CreateContractUseCase::class)->execute(employee: $this->employee, contractType: 'cdi', workModelKey: 'horaire', startDate: '2026-01-01', weeklyHours: 35.0, baseSalaryCents: 380000);
        $this->contract = app(ActivateContractUseCase::class)->execute($this->contract);

        foreach (['job_title', 'hire_date', 'contract_type'] as $code) {
            $def = FieldDefinition::whereNull('company_id')->where('code', $code)->first();
            FieldActivation::updateOrCreate(['company_id' => $this->company->id, 'field_definition_id' => $def->id], ['enabled' => true, 'order' => 1]);
        }
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function makeCompany(string $tag): Company
    {
        \App\Core\Jobdomains\Jobdomain::where('key', 'logistique')->update(['default_modules' => ['workforce']]);
        $c = Company::create(['name' => strtoupper($tag), 'slug' => 'c-'.$tag.'-'.uniqid(), 'jobdomain_key' => 'logistique', 'plan_key' => 'business', 'market_key' => 'FR']);
        $this->activateCompanyModules($c);
        \App\Core\Modules\CompanyModuleActivationReason::firstOrCreate(['company_id' => $c->id, 'module_key' => 'workforce'], ['reason' => \App\Core\Modules\CompanyModuleActivationReason::REASON_DIRECT]);
        $this->setUpCompanyRbac($c);

        return $c;
    }

    private function api(?User $u = null, ?Company $c = null)
    {
        return $this->actingAs($u ?? $this->owner)->withHeaders(['X-Company-Id' => ($c ?? $this->company)->id]);
    }

    private function membershipId(): int
    {
        return Membership::where('company_id', $this->company->id)->where('user_id', $this->person->id)->value('id');
    }

    private function memberWith(array $perms): User
    {
        $role = CompanyRole::create(['company_id' => $this->company->id, 'key' => 'r'.uniqid(), 'name' => 'R', 'is_administrative' => true]);
        $role->syncPermissionsSafe(CompanyPermission::whereIn('key', $perms)->pluck('id')->all());
        $u = User::factory()->create();
        $this->company->memberships()->create(['user_id' => $u->id, 'role' => 'user', 'company_role_id' => $role->id]);

        return $u;
    }

    // ── Single source of truth ─────────────────────────────────────────

    public function test_catalogue_fields_become_read_only_projections_of_the_canonical_data(): void
    {
        $fields = collect($this->api()->getJson("/api/company/members/{$this->membershipId()}/fields")->assertOk()->json('dynamic_fields'))->keyBy('code');
        $this->assertSame('Livreur', $fields['job_title']['value']);
        $this->assertSame('2026-01-01', $fields['hire_date']['value']);
        $this->assertSame('CDI', $fields['contract_type']['value']);
        $this->assertSame('canonical', $fields['job_title']['source']);
        $this->assertSame('contract', $fields['contract_type']['canonical']);

        $hr = collect($this->api()->getJson("/api/workforce/employees/{$this->employee->id}/fields")->assertOk()->json('fields'))->keyBy('code');
        $this->assertFalse($hr['job_title']['editable']);
        $this->assertSame('employment', $hr['hire_date']['canonical']);
    }

    // ADR-894.1 — with Workforce and an HR file, an EMPTY canonical field is still a read-only projection (no second
    // entry while the position is not set) ; a value typed before is kept and shown as historical, never counted.
    public function test_an_empty_canonical_field_is_still_projected_and_history_is_kept(): void
    {
        $this->employee->forceFill(['job_role_id' => null])->save();
        $def = FieldDefinition::whereNull('company_id')->where('code', 'job_title')->firstOrFail();
        FieldValue::create(['field_definition_id' => $def->id, 'model_type' => 'employee', 'model_id' => $this->employee->id, 'value' => 'Ancien intitulé']);

        $hr = collect($this->api()->getJson("/api/workforce/employees/{$this->employee->id}/fields")->assertOk()->json('fields'))->keyBy('code');
        $this->assertSame('canonical', $hr['job_title']['source']);
        $this->assertFalse($hr['job_title']['editable']);
        $this->assertSame('missing', $hr['job_title']['status']);
        $this->assertNull($hr['job_title']['value']);
        $this->assertSame('employment', $hr['job_title']['canonical']);
        $this->assertSame('Ancien intitulé', $hr['job_title']['historical'], 'kept, shown as history');

        $this->api()->putJson("/api/workforce/employees/{$this->employee->id}/fields", ['fields' => ['job_title' => 'Chef']])->assertStatus(422);
        $this->assertSame('Ancien intitulé', FieldValue::where('field_definition_id', $def->id)->value('value'), 'never deleted, never overwritten');
    }

    public function test_a_canonical_field_cannot_be_stored_a_second_time(): void
    {
        $this->api()->putJson("/api/company/members/{$this->membershipId()}", ['dynamic_fields' => ['job_title' => 'Chauffeur PL']])
            ->assertStatus(422)->assertJsonValidationErrors('dynamic_fields.job_title');
        $this->api()->putJson("/api/workforce/employees/{$this->employee->id}/fields", ['fields' => ['contract_type' => 'CDD']])
            ->assertStatus(422);
        // resubmitting the projected value unchanged is harmless
        $this->api()->putJson("/api/company/members/{$this->membershipId()}", ['dynamic_fields' => ['job_title' => 'Livreur']])->assertOk();
        $defIds = FieldDefinition::whereNull('company_id')->whereIn('code', ['job_title', 'hire_date', 'contract_type'])->pluck('id');
        $this->assertSame(0, FieldValue::whereIn('field_definition_id', $defIds)->count(), 'no second storage');
    }

    public function test_completeness_is_satisfied_by_the_canonical_data(): void
    {
        $m = Membership::with('companyRole')->where('company_id', $this->company->id)->where('user_id', $this->person->id)->get();
        $with = CompanyUserProfileReadModel::bulkCompleteness($this->company, $m)[$m->first()->id];
        // same person, Workforce switched off: the canonical data no longer fills the linked fields
        CompanyModule::where('company_id', $this->company->id)->where('module_key', 'workforce')->update(['is_enabled_for_company' => false]);
        \App\Core\Modules\CompanyModuleActivationReason::where('company_id', $this->company->id)->where('module_key', 'workforce')->delete();
        \Illuminate\Support\Facades\Cache::flush();
        $without = CompanyUserProfileReadModel::bulkCompleteness($this->company, $m)[$m->first()->id];
        $this->assertGreaterThanOrEqual(1, $with['total'], 'hire_date is required for logistics');
        $this->assertGreaterThan($without['filled'], $with['filled'], 'the canonical hire date counts as filled');
    }

    public function test_without_workforce_the_field_stays_an_ordinary_free_field(): void
    {
        CompanyModule::where('company_id', $this->company->id)->where('module_key', 'workforce')->update(['is_enabled_for_company' => false]);
        \App\Core\Modules\CompanyModuleActivationReason::where('company_id', $this->company->id)->where('module_key', 'workforce')->delete();
        \Illuminate\Support\Facades\Cache::flush();
        // ordinary free field again (the existing contractual-identity lock of ADR-787 still asks for confirmation)
        $this->api()->putJson("/api/company/members/{$this->membershipId()}", ['dynamic_fields' => ['job_title' => 'Chauffeur PL'], 'confirm_contractual' => true])->assertOk();
        $fields = collect($this->api()->getJson("/api/company/members/{$this->membershipId()}/fields")->json('dynamic_fields'))->keyBy('code');
        $this->assertSame('Chauffeur PL', $fields['job_title']['value']);
        $this->assertNotSame('canonical', $fields['job_title']['source']);
    }

    // ── Amendments ──────────────────────────────────────────────────────

    private function createAmendment(array $changes, string $date = '2026-09-01', string $type = 'working_time', ?User $as = null)
    {
        return $this->api($as)->postJson("/api/workforce/employees/{$this->employee->id}/contracts/{$this->contract->id}/amendments", ['type' => $type, 'effective_date' => $date, 'changes' => $changes]);
    }

    public function test_a_working_time_amendment_applies_at_its_date_without_rewriting_history(): void
    {
        $a = $this->createAmendment(['weekly_hours' => 28, 'base_salary_cents' => 304000], type: 'mixed')->assertCreated()->json('amendment');
        $this->assertSame('draft', $a['status']);
        $this->assertEquals([['field' => 'weekly_hours', 'before' => 35, 'after' => 28], ['field' => 'base_salary_cents', 'before' => 380000, 'after' => 304000]], $a['changes']);

        $a = $this->api()->postJson("/api/workforce/employees/{$this->employee->id}/amendments/{$a['id']}/submit", ['expected_version' => $a['version']])->assertOk()->json('amendment');
        $a = $this->api()->postJson("/api/workforce/employees/{$this->employee->id}/amendments/{$a['id']}/sign", ['expected_version' => $a['version']])->assertOk()->json('amendment');
        $this->assertSame('signed', $a['status'], 'future effective date: signed, not yet applied');
        $this->assertSame('35.00', (string) $this->contract->fresh()->weekly_hours);

        Carbon::setTestNow('2026-09-01 08:00:00');
        $this->artisan('workforce:apply-amendments')->assertSuccessful();
        $this->assertSame('effective', Amendment::withoutGlobalScopes()->find($a['id'])->status);
        $this->artisan('workforce:apply-amendments')->assertSuccessful(); // idempotent

        $contract = $this->contract->fresh();
        $this->assertSame('28.00', (string) $contract->weekly_hours, 'live terms follow the amendment for existing consumers');
        $this->assertEquals(35, $contract->metadata['original_terms']['weekly_hours'], 'original terms frozen');

        $before = ContractSituation::at($this->employee, '2026-08-31');
        $this->assertEquals(35, $before['values']['weekly_hours']);
        $this->assertSame(380000, $before['values']['base_salary_cents']);
        $after = ContractSituation::at($this->employee, '2026-09-01');
        $this->assertSame(28, (int) $after['values']['weekly_hours']);
        $this->assertSame(304000, (int) $after['values']['base_salary_cents']);
        $this->assertSame('amendment:'.$a['id'], $after['origins']['weekly_hours']);

        $plans = CompensationPlan::withoutGlobalScopes()->where('contract_id', $this->contract->id)->orderBy('effective_from')->get();
        $this->assertCount(2, $plans);
        $this->assertSame('2026-08-31', $plans[0]->effective_until->toDateString(), 'previous plan closed the day before');
        $this->assertSame(304000, $plans[1]->base_salary_cents);
    }

    public function test_the_signed_document_recorded_is_one_generated_for_this_amendment_in_this_company(): void
    {
        $a = $this->createAmendment(['weekly_hours' => 28])->assertCreated()->json('amendment');
        $a = $this->api()->postJson("/api/workforce/employees/{$this->employee->id}/amendments/{$a['id']}/submit", ['expected_version' => $a['version']])->assertOk()->json('amendment');
        $other = $this->makeCompany('b');
        $doc = function (Company $c, string $type, int $subject) {
            $tpl = DB::table('document_templates')->insertGetId(['company_id' => $c->id, 'code' => 'avenant-'.uniqid(), 'name' => 'Avenant', 'subject_type' => $type,
                'body_html' => '<p>Avenant</p>', 'variables_schema' => json_encode([]), 'created_at' => now(), 'updated_at' => now()]);

            return DB::table('generated_documents')->insertGetId(['company_id' => $c->id, 'document_template_id' => $tpl, 'template_version' => 1, 'subject_type' => $type,
                'subject_id' => $subject, 'generated_by' => $this->owner->id, 'generated_at' => now(), 'file_path' => 'gen/'.uniqid().'.pdf', 'generation_snapshot' => json_encode([]), 'created_at' => now(), 'updated_at' => now()]);
        };
        $url = "/api/workforce/employees/{$this->employee->id}/amendments/{$a['id']}/sign";
        foreach (['another company' => $doc($other, 'contract_amendment', $a['id']), 'another subject' => $doc($this->company, 'contract', $a['id']),
            'another amendment' => $doc($this->company, 'contract_amendment', $a['id'] + 1000), 'nothing' => 999999] as $why => $foreign) {
            $this->api()->postJson($url, ['expected_version' => $a['version'], 'document_id' => $foreign])->assertStatus(422)->assertJsonValidationErrors('document_id');
            $this->assertSame('to_sign', Amendment::withoutGlobalScopes()->find($a['id'])->status, "$why : nothing recorded");
        }
        $own = $doc($this->company, 'contract_amendment', $a['id']);
        $a = $this->api()->postJson($url, ['expected_version' => $a['version'], 'document_id' => $own])->assertOk()->json('amendment');
        $this->assertSame(['signed', $own], [$a['status'], $a['document_id']]);
    }

    public function test_an_amendment_effective_today_applies_at_signature_and_the_position_moves(): void
    {
        $lead = JobRole::create(['company_id' => $this->company->id, 'title' => 'Chef d\'équipe']);
        $a = $this->createAmendment(['job_role_id' => $lead->id], '2026-06-15', 'position')->assertCreated()->json('amendment');
        $a = $this->api()->postJson("/api/workforce/employees/{$this->employee->id}/amendments/{$a['id']}/submit", ['expected_version' => $a['version']])->json('amendment');
        $a = $this->api()->postJson("/api/workforce/employees/{$this->employee->id}/amendments/{$a['id']}/sign", ['expected_version' => $a['version']])->assertOk()->json('amendment');
        $this->assertSame('effective', $a['status']);
        $this->assertSame($lead->id, $this->employee->fresh()->job_role_id);
        $fields = collect($this->api()->getJson("/api/company/members/{$this->membershipId()}/fields")->json('dynamic_fields'))->keyBy('code');
        $this->assertSame("Chef d'équipe", $fields['job_title']['value'], 'the projection follows the single source');
    }

    public function test_stale_versions_conflicting_amendments_and_retroactivity_are_refused(): void
    {
        $a = $this->createAmendment(['weekly_hours' => 30])->assertCreated()->json('amendment');
        // a second open amendment on the same field
        $this->createAmendment(['weekly_hours' => 32], '2026-10-01')->assertStatus(422)->assertJsonValidationErrors('changes');
        // stale version
        $this->api()->postJson("/api/workforce/employees/{$this->employee->id}/amendments/{$a['id']}/submit", ['expected_version' => $a['version'] + 5])
            ->assertStatus(409)->assertJsonPath('conflict', true);
        // past date without regularisation
        $this->createAmendment(['end_date' => '2027-12-31'], '2026-03-01', 'dates')->assertStatus(422)->assertJsonValidationErrors('effective_date');
        // date outside the contract
        $this->createAmendment(['end_date' => '2027-12-31'], '2025-03-01', 'dates')->assertStatus(422);
        // nothing changes
        $this->createAmendment(['work_model_key' => 'horaire'], '2026-11-01', 'working_time')->assertStatus(422);
        // unknown field
        $this->createAmendment(['status' => 'terminated'], '2026-11-01', 'conditions')->assertStatus(422);
    }

    public function test_before_is_rechecked_when_the_situation_changed_meanwhile(): void
    {
        $a = $this->createAmendment(['work_model_key' => 'forfait_heures'], '2026-09-01')->assertCreated()->json('amendment');
        // the contract terms change under it (another amendment applied directly through the service)
        $this->contract->forceFill(['work_model_key' => 'forfait_jours'])->save();
        $this->api()->postJson("/api/workforce/employees/{$this->employee->id}/amendments/{$a['id']}/submit", ['expected_version' => $a['version']])
            ->assertStatus(409);
    }

    public function test_compensation_rights_are_enforced_and_masked(): void
    {
        $contracts = $this->memberWith(['workforce.view', 'workforce.manage', 'workforce.contracts']);
        $this->createAmendment(['base_salary_cents' => 400000], type: 'compensation', as: $contracts)->assertForbidden();
        $ok = $this->createAmendment(['base_salary_cents' => 400000], type: 'compensation')->assertCreated()->json('amendment');
        $list = $this->api($contracts)->getJson("/api/workforce/employees/{$this->employee->id}/amendments")->assertOk()->json();
        $this->assertTrue($list['amendments'][0]['changes'][0]['masked']);
        $this->assertNull($list['situation']['values']['base_salary_cents']);
        $this->api($contracts)->postJson("/api/workforce/employees/{$this->employee->id}/amendments/{$ok['id']}/cancel", ['expected_version' => 0, 'reason' => 'test'])->assertForbidden();
    }

    public function test_another_company_cannot_reach_the_amendments(): void
    {
        $a = $this->createAmendment(['weekly_hours' => 30])->assertCreated()->json('amendment');
        $other = $this->makeCompany('b');
        $intruder = User::factory()->create();
        $other->memberships()->create(['user_id' => $intruder->id, 'role' => 'owner']);
        $this->api($intruder, $other)->getJson("/api/workforce/employees/{$this->employee->id}/amendments")->assertNotFound();
        $this->api($intruder, $other)->postJson("/api/workforce/employees/{$this->employee->id}/amendments/{$a['id']}/cancel", ['expected_version' => 0, 'reason' => 'x'])->assertNotFound();
        $this->api($intruder, $other)->postJson("/api/workforce/employees/{$this->employee->id}/contracts/{$this->contract->id}/amendments", ['type' => 'dates', 'effective_date' => '2026-09-01', 'changes' => ['end_date' => '2027-01-01']])->assertNotFound();
    }

    public function test_ending_the_contract_cancels_unsigned_amendments(): void
    {
        $a = $this->createAmendment(['weekly_hours' => 30])->assertCreated()->json('amendment');
        app(\App\Modules\Workforce\UseCases\TerminateEmployeeUseCase::class)->execute($this->employee->fresh(), 'Démission');
        $fresh = Amendment::withoutGlobalScopes()->find($a['id']);
        $this->assertSame('cancelled', $fresh->status);
        $this->assertStringContainsString('Démission', $fresh->cancel_reason);
    }

    public function test_the_database_refuses_two_current_contracts_for_one_employee(): void
    {
        $this->expectException(QueryException::class);
        EmploymentContract::withoutGlobalScopes()->create(['company_id' => $this->company->id, 'employee_id' => $this->employee->id, 'contract_type' => 'cdd',
            'work_model_key' => 'horaire', 'weekly_hours' => 35, 'start_date' => '2027-01-01', 'status' => 'draft', 'is_current' => true]);
    }
}
