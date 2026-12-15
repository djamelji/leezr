<?php

namespace Tests\Feature;

use App\Core\Documents\DocumentType;
use App\Core\Documents\DocumentTypeActivation;
use App\Core\Documents\MemberDocument;
use App\Core\Models\Company;
use App\Core\Models\Shipment;
use App\Core\Models\User;
use App\Core\Modules\CompanyModule;
use App\Core\Workforce\Conventions\ConventionPopulation;
use App\Core\Workforce\Conventions\PopulationInference;
use App\Core\Workforce\Employee;
use App\Core\Workforce\JobRole;
use App\Modules\Workforce\Contract\RegulatoryContext;
use App\Modules\Workforce\Requirements\RequirementConfigService;
use App\Modules\Workforce\UseCases\ActivateContractUseCase;
use App\Modules\Workforce\UseCases\CreateContractUseCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Support\BuildsPresenceCompany;
use Tests\TestCase;

/**
 * M-D.3 (K1–K4) — Leezr is universal : the same Workforce, Documents and Planning engines serve every JobDomain, and a
 * sector's specifics come only from what its JobDomain declares. Recipe over several fictitious companies : logistics,
 * a restaurant with a « Chauffeur », a beauty salon, a company with no sector capability, logistics without Shipments.
 * Checked through the APIs, not only the screens.
 */
class MD3UniversalityTest extends TestCase
{
    use BuildsPresenceCompany, RefreshDatabase;

    private const TRANSPORT_DOCS = ['fimo', 'fco', 'driver_card', 'adr_certificate'];

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-01 09:00:00');
        $this->presenceCompany(); // the logistics company ($this->co, $this->owner)
        PopulationInference::flush();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @return array{0: Company, 1: User} */
    private function company(string $jobdomain): array
    {
        $co = Company::create(['name' => ucfirst($jobdomain).' '.uniqid(), 'slug' => $jobdomain.'-'.uniqid(), 'jobdomain_key' => $jobdomain, 'plan_key' => 'business', 'market_key' => 'FR']);
        $this->activateCompanyModules($co);
        $this->setUpCompanyRbac($co);
        $owner = User::factory()->create();
        $co->memberships()->create(['user_id' => $owner->id, 'role' => 'owner']);

        return [$co, $owner];
    }

    private function employee(Company $co, string $title, ?User $user = null): Employee
    {
        $e = Employee::create(['company_id' => $co->id, 'first_name' => 'Sam', 'last_name' => 'U', 'email' => uniqid().'@co.test', 'status' => 'active', 'hire_date' => '2026-01-01', 'user_id' => $user?->id,
            'job_role_id' => JobRole::create(['company_id' => $co->id, 'title' => $title])->id]);
        app(ActivateContractUseCase::class)->execute(app(CreateContractUseCase::class)->execute(employee: $e, contractType: 'cdi', workModelKey: 'horaire', startDate: '2026-01-01', weeklyHours: 35.0));

        return $e->fresh();
    }

    private function offered(Company $co, User $owner): array
    {
        $res = $this->actingAs($owner)->withHeaders(['X-Company-Id' => $co->id])->getJson('/api/company/document-activations')->assertOk()->json();

        return array_column($res['company_user_documents'], 'code');
    }

    private function population(Company $co, Employee $e): \Illuminate\Support\Collection
    {
        PopulationInference::flush();

        return collect(app(RegulatoryContext::class)->at($e->fresh(), '2026-12-01')['population'])->keyBy('key');
    }

    public function test_logistics_gets_its_transport_population_and_documents(): void
    {
        $driver = $this->employee($this->co, 'Chauffeur');
        $this->assertEmpty(array_diff(self::TRANSPORT_DOCS, $this->offered($this->co, $this->owner)));
        $rows = $this->population($this->co, $driver);
        $this->assertSame(['to_confirm', 'roulant'], [$rows['staff_group']['status'], $rows['staff_group']['proposal']]);
        $this->assertSame('to_confirm', $rows['vehicle_class']['status']);
    }

    public function test_logistics_db_preset_with_its_earlier_list_gets_the_qualifications_back(): void
    {
        // DEV state found by the M-E audit (U-28): the administered DB copy kept the five pre-TRM-0 codes.
        $earlier = [['code' => 'id_card', 'order' => 0, 'required' => true], ['code' => 'driving_license', 'order' => 10, 'required' => false],
            ['code' => 'medical_certificate', 'order' => 20, 'required' => false, 'recommended' => true],
            ['code' => 'kbis', 'order' => 30, 'required' => true], ['code' => 'insurance_certificate', 'order' => 40, 'required' => true]];
        \App\Core\Jobdomains\Jobdomain::where('key', 'logistique')->update(['default_documents' => $earlier]);
        $this->assertEmpty(array_intersect(self::TRANSPORT_DOCS, $this->offered($this->co, $this->owner))); // the defect: hidden from logistics

        $migration = require database_path('migrations/2027_01_22_000500_md3_logistique_sector_documents.php');
        $migration->up();
        $migration->up(); // idempotent

        $this->assertEmpty(array_diff(self::TRANSPORT_DOCS, $this->offered($this->co, $this->owner)));
        $docs = collect(\App\Core\Jobdomains\Jobdomain::where('key', 'logistique')->value('default_documents'));
        $this->assertCount(9, $docs);
        $this->assertSame(['fimo' => false, 'kbis' => true], $docs->whereIn('code', ['kbis', 'fimo'])->pluck('required', 'code')->sortKeys()->all()); // administered entries kept, qualifications never required
        $this->assertSame($earlier, $docs->reject(fn ($e) => isset($e['added_by']))->values()->all()); // the rest of the list untouched

        $migration->down(); // rollback removes only what it added
        $this->assertSame($earlier, \App\Core\Jobdomains\Jobdomain::where('key', 'logistique')->value('default_documents'));
    }

    public function test_an_administered_choice_on_these_qualifications_is_preserved(): void
    {
        // Platform kept FCO only (customised order, required): the list is administered for these qualifications.
        $administered = [['code' => 'id_card', 'order' => 0, 'required' => true], ['code' => 'fco', 'order' => 5, 'required' => true]];
        \App\Core\Jobdomains\Jobdomain::where('key', 'logistique')->update(['default_documents' => $administered]);

        $migration = require database_path('migrations/2027_01_22_000500_md3_logistique_sector_documents.php');
        $migration->up();
        $this->assertSame($administered, \App\Core\Jobdomains\Jobdomain::where('key', 'logistique')->value('default_documents'));

        $migration->down(); // nothing it did not add is removed, even an administered FCO
        $this->assertSame($administered, \App\Core\Jobdomains\Jobdomain::where('key', 'logistique')->value('default_documents'));
    }

    public function test_a_restaurant_salon_or_plain_company_receives_nothing_from_transport(): void
    {
        foreach (['restauration', 'coiffure', 'services'] as $jd) {
            [$co, $owner] = $this->company($jd);
            $chauffeur = $this->employee($co, 'Chauffeur');

            // documents : no transport qualification offered (API and requirements catalogue) ; universal ones stay
            $codes = $this->offered($co, $owner);
            $this->assertSame([], array_values(array_intersect(self::TRANSPORT_DOCS, $codes)), $jd);
            $this->assertContains('driving_license', $codes, $jd);
            $this->assertContains('medical_certificate', $codes, $jd);
            $catalog = (new RequirementConfigService($co, $owner))->catalog();
            $this->assertSame([], array_values(array_intersect(self::TRANSPORT_DOCS, array_column($catalog['documents'], 'code'))), $jd);
            $this->actingAs($owner)->withHeaders(['X-Company-Id' => $co->id])
                ->putJson('/api/company/document-activations/fimo', ['enabled' => true, 'required_override' => false, 'order' => 0])
                ->assertStatus(422)->assertJsonValidationErrors('document_code');

            // population : a « Chauffeur » is not a road crew member outside a JobDomain that declares it
            $rows = $this->population($co, $chauffeur);
            foreach (['staff_group', 'driving_job', 'vehicle_class'] as $k) {
                $this->assertSame('not_needed', $rows[$k]['status'] ?? 'not_needed', "$jd $k"); // MF-4 : a dimension the trade does not declare is not even listed
            }
            $this->assertNull(PopulationInference::for($chauffeur->currentContract, $co)['staff_group']['value'], "$jd : no road crew (planning notice)");
            $this->assertNull(ConventionPopulation::profile($chauffeur->currentContract, $co)['staff_group'], $jd);
        }
    }

    public function test_what_a_company_already_uses_is_never_hidden(): void
    {
        [$co, $owner] = $this->company('restauration');
        $fimo = DocumentType::where('code', 'fimo')->firstOrFail();
        DocumentTypeActivation::create(['company_id' => $co->id, 'document_type_id' => $fimo->id, 'enabled' => true, 'order' => 0]);
        $card = DocumentType::where('code', 'driver_card')->firstOrFail();
        MemberDocument::create(['company_id' => $co->id, 'user_id' => $owner->id, 'document_type_id' => $card->id, 'document_subject_type' => 'user', 'document_subject_id' => $owner->id,
            'file_path' => 'x/card.pdf', 'file_name' => 'card.pdf', 'file_size_bytes' => 10, 'mime_type' => 'application/pdf', 'uploaded_by' => $owner->id]);

        $codes = $this->offered($co, $owner);
        $this->assertContains('fimo', $codes, 'an explicit activation stays');
        $this->assertContains('driver_card', $codes, 'a document held stays');
        $this->assertNotContains('fco', $codes);
        $this->actingAs($owner)->withHeaders(['X-Company-Id' => $co->id])
            ->putJson('/api/company/document-activations/fimo', ['enabled' => false, 'required_override' => false, 'order' => 0])->assertOk();
    }

    public function test_logistics_without_shipments_gets_no_activity_proposal(): void
    {
        \App\Core\Jobdomains\Jobdomain::where('key', 'logistique')->update(['default_modules' => ['workforce', 'workforce_planning', 'logistics_shipments']]); // a real logistics offer includes Shipments
        \App\Core\Modules\CompanyModuleActivationReason::firstOrCreate(['company_id' => $this->co->id, 'module_key' => 'logistics_shipments'], ['reason' => \App\Core\Modules\CompanyModuleActivationReason::REASON_DIRECT]);
        $user = User::factory()->create();
        $e = $this->presenceEmployee('Yan', null, true, $user);
        Shipment::create(['company_id' => $this->co->id, 'created_by_user_id' => $this->owner->id, 'reference' => 'SHP-U-1', 'status' => 'planned',
            'origin_address' => 'A', 'destination_address' => 'B', 'scheduled_at' => now(), 'assigned_employee_id' => $e->id, 'assigned_to_user_id' => $user->id]);
        $this->assertSame('roulant', $this->population($this->co, $e)['staff_group']['proposal']);

        // the module switched off for the company (no activation reason left) : its evidence says nothing
        \App\Core\Modules\CompanyModuleActivationReason::where('company_id', $this->co->id)->where('module_key', 'logistics_shipments')->delete();
        CompanyModule::where('company_id', $this->co->id)->where('module_key', 'logistics_shipments')->update(['is_enabled_for_company' => false]);
        $rows = $this->population($this->co->fresh(), $e);
        $this->assertSame(['to_confirm', null], [$rows['staff_group']['status'], $rows['staff_group']['proposal']], 'Workforce works without Shipments ; the company still confirms');
    }

    public function test_the_driver_preset_recommends_licence_and_medical_notice(): void
    {
        $roles = \App\Core\Jobdomains\JobdomainRegistry::get('logistique')['default_roles'];
        $docs = collect($roles['driver']['doc_config'])->keyBy('code');
        $this->assertTrue($docs['driving_license']['visible']);
        $this->assertArrayNotHasKey('required', $docs['driving_license']);
        $this->assertArrayNotHasKey('required', $docs['medical_certificate']);
    }
}
