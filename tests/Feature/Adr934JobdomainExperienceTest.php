<?php

namespace Tests\Feature;

use App\Company\RBAC\CompanyPermission;
use App\Company\RBAC\CompanyRole;
use App\Core\Documents\DocumentTemplate;
use App\Core\Documents\GeneratedDocument;
use App\Core\Documents\Services\ConditionalClauses;
use App\Core\Jobdomains\Jobdomain;
use App\Core\Models\Company;
use App\Core\Models\User;
use App\Core\Presets\JobdomainPresetLink;
use App\Core\Presets\Preset;
use App\Core\Workforce\Employee;
use App\Core\Workforce\EmploymentContract;
use App\Core\Workforce\JobRole;
use App\Modules\Workforce\Contract\Services\ContractTemplateService;
use App\Modules\Workforce\Organization\OrganizationPreset;
use App\Modules\Workforce\Organization\OrganizationPresetService;
use App\Platform\Models\PlatformPermission;
use App\Platform\Models\PlatformRole;
use App\Platform\Models\PlatformUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ActivatesCompanyModules;
use Tests\Support\SetsUpCompanyRbac;
use Tests\TestCase;

/**
 * ADR-934 — the JobDomain configures the company experience end to end : Platform defines a job function (profile,
 * requirements on canonical definitions) and its ONE smart contract (common base + conditional clauses per contract type),
 * publishes them ; a company of the trade receives the function, chooses CDI or CDD freely among the types the template
 * covers, gets the document composed for its situation, is stopped while mandatory information is missing, keeps its own
 * personalisation when Platform publishes a new version, and never sees another company's template. Temporary work is
 * never composed (the agency is the employer).
 */
class Adr934JobdomainExperienceTest extends TestCase
{
    use \Tests\Support\EnsuresDefaultMarket;
    use ActivatesCompanyModules, RefreshDatabase, SetsUpCompanyRbac;

    private const MODULES = ['workforce', 'workforce_documents', 'workforce_contract'];

    private Jobdomain $jd;

    private PlatformUser $manager;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ensureDefaultMarket();
        Storage::fake('local');
        Notification::fake();
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        $this->jd = Jobdomain::where('key', 'logistique')->firstOrFail();
        $this->jd->update(['default_modules' => self::MODULES]);
        // the trade's organization and requirements presets (published), as Platform links them
        JobdomainPresetLink::where('jobdomain_key', 'logistique')->whereIn('kind', ['organization', 'requirements'])->delete();
        OrganizationPreset::create(['key' => 'logi934_v1', 'family_key' => 'logi934', 'label' => 'Organisation logistique', 'jobdomain_key' => 'logistique', 'version' => 1, 'status' => 'published',
            'structure' => ['departments' => [['key' => 'exploitation', 'name' => 'Exploitation', 'parent_key' => null]],
                'job_roles' => [['key' => 'ops_manager', 'title' => 'Responsable d\'exploitation', 'department_key' => 'exploitation']]]]);
        Preset::create(['key' => 'req934_v1', 'family_key' => 'req934', 'kind' => 'requirements', 'label' => 'Exigences', 'jobdomain_key' => 'logistique', 'version' => 1, 'status' => 'published', 'revision' => 0,
            'content' => ['items' => [['kind' => 'document', 'code' => 'id_card', 'level' => 'configurable_required', 'subject' => 'person', 'order' => 0]]]]);
        JobdomainPresetLink::create(['jobdomain_key' => 'logistique', 'kind' => 'organization', 'family_key' => 'logi934', 'sort_order' => 3]);
        JobdomainPresetLink::create(['jobdomain_key' => 'logistique', 'kind' => 'requirements', 'family_key' => 'req934', 'sort_order' => 2]);
        $this->manager = $this->operator(['manage_jobdomains', 'view_jobdomains'], 'trade');
    }

    private function operator(array $perms, string $key): PlatformUser
    {
        $role = PlatformRole::create(['key' => $key, 'name' => ucfirst($key)]);
        $role->permissions()->sync(PlatformPermission::whereIn('key', $perms)->pluck('id')->all());
        $u = PlatformUser::create(['first_name' => $key, 'last_name' => 'Op', 'email' => $key.'@test.com', 'password' => 'P@ssw0rd!Strong']);
        $u->roles()->attach($role->id);

        return $u;
    }

    private ?PlatformUser $reviewerUser = null;

    private function reviewer(): PlatformUser
    {
        return $this->reviewerUser ??= $this->operator(['view_jobdomains', 'review_market_rules_legal'], 'legalrev');
    }

    private function platform(): static
    {
        return $this->actingAs($this->manager, 'platform');
    }

    /** Platform : the « Chauffeur-livreur » function, its requirement, its smart contract published (CDI + CDD) */
    private function configureTrade(): DocumentTemplate
    {
        $this->platform()->putJson("/api/platform/jobdomains/{$this->jd->id}/functions", ['departments' => [['key' => 'exploitation', 'name' => 'Exploitation']],
            'functions' => [
                ['key' => 'ops_manager', 'title' => 'Responsable d\'exploitation', 'department_key' => 'exploitation', 'category' => 'agent_maitrise'],
                ['key' => 'chauffeur_livreur', 'title' => 'Chauffeur-livreur', 'department_key' => 'exploitation', 'category' => 'ouvrier', 'coefficient' => '138M', 'staff_group' => 'roulant',
                    'activities' => ['driving'], 'access_role' => 'driver', 'requirements' => [['kind' => 'document', 'code' => 'driving_license']]],
            ]])->assertOk()->assertJsonPath('draft', true);
        $this->platform()->postJson("/api/platform/jobdomains/{$this->jd->id}/functions/publish")->assertOk()->assertJsonPath('draft', false);
        $tpl = $this->platform()->postJson("/api/platform/jobdomains/{$this->jd->id}/functions/chauffeur_livreur/contract")->assertOk()->json();
        $this->assertSame(['chauffeur_livreur'], $tpl['function_keys']);
        // ADR-934.2 — review circuit : submitted, validated by a designated reviewer, then published
        $this->platform()->postJson("/api/platform/contract-templates/{$tpl['id']}/legal-status", ['legal_status' => 'in_review'])->assertOk();
        $this->actingAs($this->reviewer(), 'platform')->postJson("/api/platform/contract-templates/{$tpl['id']}/legal-review", ['decision' => 'validated', 'note' => 'Clauses relues (test)', 'source_checked' => true])->assertOk();
        $this->platform()->postJson("/api/platform/contract-templates/{$tpl['id']}/publish")->assertOk();

        return DocumentTemplate::findOrFail($tpl['id']);
    }

    private function company(string $slug): array
    {
        $company = Company::create(['name' => $slug, 'slug' => $slug, 'jobdomain_key' => 'logistique', 'plan_key' => 'pro', 'address_street' => '1 rue Test', 'address_postal_code' => '75001', 'address_city' => 'Paris']);
        $this->activateCompanyModules($company);
        foreach (self::MODULES as $m) {
            \App\Core\Modules\CompanyModuleActivationReason::firstOrCreate(['company_id' => $company->id, 'module_key' => $m], ['reason' => \App\Core\Modules\CompanyModuleActivationReason::REASON_DIRECT]);
        }
        $admin = $this->setUpCompanyRbac($company);
        $owner = User::factory()->create();
        $company->memberships()->create(['user_id' => $owner->id, 'role' => 'owner', 'company_role_id' => $admin->id]);
        OrganizationPresetService::apply($company); // what the trade gives at creation

        return [$company, $owner];
    }

    private function hire(Company $company, string $type, array $over = []): Employee
    {
        $role = JobRole::withoutGlobalScopes()->where('company_id', $company->id)->where('preset_item_key', 'chauffeur_livreur')->firstOrFail();
        $e = Employee::withoutGlobalScopes()->create(['company_id' => $company->id, 'first_name' => 'Léa', 'last_name' => 'Martin', 'status' => 'active', 'hire_date' => '2027-01-04',
            'employee_number' => 'E'.uniqid(), 'job_role_id' => $role->id]);
        EmploymentContract::withoutGlobalScopes()->create(array_merge(['company_id' => $company->id, 'employee_id' => $e->id, 'contract_type' => $type, 'work_model_key' => 'horaire',
            'weekly_hours' => 35, 'time_basis' => 'full_time', 'start_date' => '2027-01-04', 'status' => 'draft', 'is_current' => true, 'professional_category' => 'ouvrier', 'classification_coefficient' => '138M'], $over));

        return $e;
    }

    private function as(User $u, Company $c): static
    {
        return $this->actingAs($u, 'web')->withHeaders(['X-Company-Id' => (string) $c->id]); // the Platform calls switched the default guard
    }

    /** ADR-934.5 — a fresh environment : the trade has no organization / requirements family yet ; the first save starts them as drafts, publication links them */
    public function test_a_trade_without_any_family_gets_its_own_on_first_save(): void
    {
        JobdomainPresetLink::where('jobdomain_key', 'logistique')->whereIn('kind', ['organization', 'requirements'])->delete();
        $other = JobdomainPresetLink::where('jobdomain_key', 'logistique')->pluck('family_key', 'kind')->all();
        $save = fn (array $req) => $this->platform()->putJson("/api/platform/jobdomains/{$this->jd->id}/functions", ['departments' => [['key' => 'exploitation', 'name' => 'Exploitation']],
            'functions' => [['key' => 'chauffeur_livreur', 'title' => 'Chauffeur-livreur', 'department_key' => 'exploitation', 'category' => 'ouvrier', 'requirements' => $req]]]);
        $save([])->assertOk()->assertJsonPath('draft', true);
        $this->assertSame(['draft'], OrganizationPreset::where('family_key', 'logistique_organization')->pluck('status')->all());
        $this->assertFalse(Preset::where('kind', 'requirements')->where('jobdomain_key', 'logistique')->where('family_key', 'like', 'logistique_requirements%')->exists()); // never an empty requirements preset
        $this->assertFalse(JobdomainPresetLink::where('jobdomain_key', 'logistique')->whereIn('kind', ['organization', 'requirements'])->exists()); // nothing received before publication
        // a second save with a requirement reuses the same draft and starts the requirements family
        $save([['kind' => 'document', 'code' => 'driving_license']])->assertOk()->assertJsonPath('functions.0.requirements.0.code', 'driving_license');
        $this->assertSame(1, OrganizationPreset::where('family_key', 'logistique_organization')->count());
        $this->platform()->postJson("/api/platform/jobdomains/{$this->jd->id}/functions/publish")->assertOk()->assertJsonPath('draft', false);
        $this->assertSame('published', OrganizationPreset::where('family_key', 'logistique_organization')->value('status'));
        $links = JobdomainPresetLink::where('jobdomain_key', 'logistique')->pluck('family_key', 'kind')->all();
        $this->assertSame('logistique_organization', $links['organization']);
        $this->assertStringStartsWith('logistique_requirements', $links['requirements']);
        $this->assertSame($other, array_diff_key($links, ['organization' => 1, 'requirements' => 1]));
        $this->platform()->getJson("/api/platform/jobdomains/{$this->jd->id}/functions")->assertOk()->assertJsonPath('functions.0.key', 'chauffeur_livreur');
    }

    public function test_conditional_clauses_compose_one_template_per_situation(): void
    {
        $tpl = '{{#if contract.contract_type == cdd}}CDD{{#if !contract.cdd_reason}}-sans-motif{{/if}}{{else}}CDI{{/if}}|{{#if contract.contract_type in stage,alternance}}formation{{/if}}';
        $this->assertSame('CDI|', ConditionalClauses::compose($tpl, ['contract.contract_type' => 'cdi']));
        $this->assertSame('CDD-sans-motif|', ConditionalClauses::compose($tpl, ['contract.contract_type' => 'cdd']));
        $this->assertSame('CDD|', ConditionalClauses::compose($tpl, ['contract.contract_type' => 'cdd', 'contract.cdd_reason' => 'remplacement']));
        $this->assertSame('CDI|formation', ConditionalClauses::compose($tpl, ['contract.contract_type' => 'stage']));
    }

    public function test_platform_configures_a_function_and_its_smart_contract_once(): void
    {
        $this->configureTrade();
        $f = collect($this->platform()->getJson("/api/platform/jobdomains/{$this->jd->id}/functions")->assertOk()->json('functions'))->keyBy('key');
        $this->assertSame(['ouvrier', '138M', 'roulant', 'driver'], [$f['chauffeur_livreur']['category'], $f['chauffeur_livreur']['coefficient'], $f['chauffeur_livreur']['staff_group'], $f['chauffeur_livreur']['access_role']]);
        $this->assertSame([['kind' => 'document', 'code' => 'driving_license', 'level' => 'default']], $f['chauffeur_livreur']['requirements'], 'requirement on the canonical document, scoped to the function');
        $this->assertSame(['cdi', 'cdd'], $f['chauffeur_livreur']['contract']['contract_types']);
        $this->assertNull($f['ops_manager']['contract'], 'a function without template is said');
        // one template only, whatever the number of contract types ; previewed per situation
        $id = $f['chauffeur_livreur']['contract']['id'];
        $cdi = $this->platform()->postJson('/api/platform/contract-templates/preview-pdf', ['template_id' => $id, 'format' => 'html', 'situation' => ['contract.contract_type' => 'cdi']])->json('html');
        $cdd = $this->platform()->postJson('/api/platform/contract-templates/preview-pdf', ['template_id' => $id, 'format' => 'html', 'situation' => ['contract.contract_type' => 'cdd', 'contract.cdd_reason' => 'Remplacement']])->json('html');
        $this->assertStringContainsString('durée indéterminée', $cdi);
        $this->assertStringNotContainsString('motif suivant', $cdi);
        $this->assertStringContainsString('durée déterminée', $cdd);
        $this->assertStringContainsString('Remplacement', $cdd);
        $this->assertSame(1, DocumentTemplate::whereNull('company_id')->where('code', 'contract_logistique_chauffeur_livreur')->count());
        // permissions : a trade reader reads, never writes
        $reader = $this->operator(['view_jobdomains'], 'reader');
        $this->actingAs($reader, 'platform')->getJson("/api/platform/jobdomains/{$this->jd->id}/functions")->assertOk();
        $this->actingAs($reader, 'platform')->putJson("/api/platform/jobdomains/{$this->jd->id}/functions", ['functions' => [], 'departments' => []])->assertForbidden();
        $this->actingAs($reader, 'platform')->postJson("/api/platform/jobdomains/{$this->jd->id}/functions/chauffeur_livreur/contract")->assertForbidden();
    }

    public function test_the_company_receives_the_function_chooses_its_contract_type_and_gets_the_composed_document(): void
    {
        $this->configureTrade();
        [$co, $owner] = $this->company('acme934');
        $role = JobRole::withoutGlobalScopes()->where('company_id', $co->id)->where('preset_item_key', 'chauffeur_livreur')->firstOrFail();
        $this->assertSame(['ouvrier', '138M', 'roulant', ['driving']], [$role->metadata['category'], $role->metadata['coefficient'], $role->metadata['staff_group'], $role->metadata['activities']], 'the function and its profile are received');

        $e = $this->hire($co, 'cdi');
        $s = $this->as($owner, $co)->getJson("/api/workforce/contract/smart?employee_id={$e->id}")->assertOk()->json();
        $this->assertSame(['Chauffeur-livreur', 'contract_logistique_chauffeur_livreur', false, true], [$s['function']['title'], $s['template']['code'], $s['template']['personalised'], $s['ready']]);
        $options = collect($s['options'])->keyBy('type');
        $this->assertSame([true, true, false, false], [$options['cdi']['available'], $options['cdd']['available'], $options['stage']['available'], $options['interim']['available']]);
        $this->assertSame('interim_agency_employer', $options['interim']['reason'], 'temporary work is never composed as the company\'s contract');
        $doc = $this->as($owner, $co)->postJson('/api/workforce/contract/generate', ['template_code' => 'contract_logistique_chauffeur_livreur', 'employee_id' => $e->id])->assertCreated()->json();
        $this->assertSame(1, GeneratedDocument::where('id', $doc['id'])->value('template_version'));

        // CDD : the same function's template, composed for a fixed term ; stopped while its mandatory information is missing
        $cdd = $this->hire($co, 'cdd', ['end_date' => '2027-06-30']);
        $s = $this->as($owner, $co)->getJson("/api/workforce/contract/smart?employee_id={$cdd->id}")->assertOk()->json();
        $this->assertSame(['contract.cdd_reason'], $s['missing']);
        $this->as($owner, $co)->postJson('/api/workforce/contract/generate', ['template_code' => 'contract_logistique_chauffeur_livreur', 'employee_id' => $cdd->id])->assertStatus(422);
        EmploymentContract::withoutGlobalScopes()->where('employee_id', $cdd->id)->update(['metadata' => ['cdd_reason' => 'Accroissement temporaire d\'activité']]);
        $html = $this->as($owner, $co)->postJson('/api/workforce/contract/smart/preview', ['employee_id' => $cdd->id, 'contract_type' => 'cdd'])->assertOk()->json('html');
        $this->assertStringContainsString('durée déterminée', $html);
        $this->assertStringContainsString('Accroissement temporaire', $html);
        $this->assertStringContainsString('Chauffeur-livreur', $html);
        $this->as($owner, $co)->postJson('/api/workforce/contract/generate', ['template_code' => 'contract_logistique_chauffeur_livreur', 'employee_id' => $cdd->id])->assertCreated();
    }

    /** ADR-934.1 — the hiring assistant : function → types → information → contract → document → generation (the endpoints its screen calls) */
    public function test_the_hiring_assistant_prepares_the_contract_of_the_function(): void
    {
        $this->configureTrade();
        [$co, $owner] = $this->company('hire9341');
        $role = JobRole::withoutGlobalScopes()->where('company_id', $co->id)->where('preset_item_key', 'chauffeur_livreur')->firstOrFail();
        $o = $this->as($owner, $co)->getJson("/api/workforce/contract/smart/options?job_role_id={$role->id}")->assertOk()->json();
        $this->assertSame(['ouvrier', '138M'], [$o['profile']['category'], $o['profile']['coefficient']], 'the function prefills the contract');
        $types = collect($o['options'])->keyBy('type');
        $this->assertSame(['contract.start_date', 'contract.end_date', 'contract.cdd_reason'], $types['cdd']['requires']);
        $this->assertFalse($types['interim']['available']);
        // the person of the hiring file (preparatory record, as the assistant creates it)
        $e = Employee::withoutGlobalScopes()->create(['company_id' => $co->id, 'first_name' => 'Noé', 'last_name' => 'Recette', 'hire_date' => '2027-02-01', 'status' => Employee::STATUS_INACTIVE,
            'preparatory_at' => now(), 'job_role_id' => $role->id]);
        $this->as($owner, $co)->postJson("/api/workforce/employees/{$e->id}/contracts", ['contract_type' => 'cdd', 'work_model_key' => 'horaire', 'start_date' => '2027-02-01', 'end_date' => '2027-07-31',
            'cdd_reason' => 'Accroissement temporaire d\'activité', 'weekly_hours' => 35, 'professional_category' => 'ouvrier', 'classification_coefficient' => '138M'])->assertCreated();
        $doc = $this->as($owner, $co)->postJson('/api/workforce/contract/smart/preview', ['employee_id' => $e->id, 'contract_type' => 'cdd'])->assertOk()->json();
        $this->assertTrue($doc['smart']['ready']);
        $this->assertStringContainsString('1 février 2027', $doc['html'], 'dates in the Market\'s language');
        $this->assertStringContainsString('Accroissement temporaire', $doc['html']);
        $this->as($owner, $co)->postJson('/api/workforce/contract/generate', ['template_code' => $doc['smart']['template']['code'], 'employee_id' => $e->id])->assertCreated();
    }

    public function test_company_personalisation_is_kept_over_a_new_platform_version_and_isolated(): void
    {
        $platform = $this->configureTrade();
        [$co, $owner] = $this->company('acme934b');
        [$other, $otherOwner] = $this->company('other934');
        $copy = ContractTemplateService::duplicateFromPlatform($co, $platform->id, $owner->id);
        ContractTemplateService::update($co, $copy->id, ['body_html' => '<h1>Notre contrat</h1>{{#if contract.contract_type == cdd}}<p>CDD maison</p>{{/if}}'], $owner->id);
        ContractTemplateService::publish($co, $copy->id, $owner->id);
        // Platform publishes a new version afterwards
        $v2 = ContractTemplateService::platformVersion($platform->id, $this->manager->id);
        $this->assertSame('example_unvalidated', ContractTemplateService::attrs($v2)['legal_status'], 'a new version is reviewed again');
        ContractTemplateService::platformSetLegalStatus($v2->id, 'in_review', $this->manager->id);
        ContractTemplateService::platformLegalReview($v2->id, $this->reviewer(), ['decision' => 'validated', 'note' => 'Version 2 relue (test)', 'source_checked' => true]);
        ContractTemplateService::platformPublish($v2->id, $this->manager->id);

        $e = $this->hire($co, 'cdi');
        $s = $this->as($owner, $co)->getJson("/api/workforce/contract/smart?employee_id={$e->id}")->json();
        $this->assertSame([$copy->id, true, true], [$s['template']['id'], $s['template']['personalised'], $s['template']['platform_newer']], 'the company keeps its personalisation ; the newer version is said');
        $this->assertStringContainsString('Notre contrat', $this->as($owner, $co)->postJson('/api/workforce/contract/smart/preview', ['employee_id' => $e->id, 'contract_type' => 'cdi'])->json('html'));
        $this->assertSame('<h1>Notre contrat</h1>{{#if contract.contract_type == cdd}}<p>CDD maison</p>{{/if}}', DocumentTemplate::find($copy->id)->body_html);
        // isolation : the other company uses the trade's template, never this one (the services that serve the endpoints)
        $o = $this->hire($other, 'cdi');
        $contract = EmploymentContract::withoutGlobalScopes()->where('employee_id', $o->id)->first();
        $this->assertSame($v2->id, \App\Modules\Workforce\Contract\SmartContract::forContract($other, $contract)['template']['id']);
        $this->expectException(\Illuminate\Database\Eloquent\ModelNotFoundException::class);
        \App\Modules\Workforce\Contract\Services\ContractPreviewService::template($other->id, $copy->id);
    }

    /** ADR-934.2 — a smart contract is published only after a designated reviewer validated THIS content */
    public function test_a_smart_contract_is_published_only_after_its_legal_validation(): void
    {
        $id = $this->platform()->postJson("/api/platform/jobdomains/{$this->jd->id}/functions/ops_manager/contract")->assertOk()->json('id');
        $this->platform()->postJson("/api/platform/contract-templates/{$id}/publish")->assertStatus(422);
        $this->platform()->postJson("/api/platform/contract-templates/{$id}/legal-status", ['legal_status' => 'validated'])->assertStatus(422); // never by the trade manager
        $this->actingAs($this->reviewer(), 'platform')->postJson("/api/platform/contract-templates/{$id}/legal-review", ['decision' => 'validated', 'note' => 'Pas encore soumis (test)', 'source_checked' => true])->assertStatus(422);
        $this->platform()->postJson("/api/platform/contract-templates/{$id}/legal-status", ['legal_status' => 'in_review'])->assertOk();
        $this->platform()->postJson("/api/platform/contract-templates/{$id}/legal-review", ['decision' => 'validated', 'note' => 'Je ne suis pas relecteur', 'source_checked' => true])->assertForbidden();
        $this->actingAs($this->reviewer(), 'platform')->postJson("/api/platform/contract-templates/{$id}/legal-review", ['decision' => 'validated', 'note' => 'Relu sans attestation'])->assertStatus(422);
        $this->actingAs($this->reviewer(), 'platform')->postJson("/api/platform/contract-templates/{$id}/legal-review", ['decision' => 'validated', 'note' => 'Clauses relues (test)', 'source_checked' => true])->assertOk()->assertJsonPath('legal_status', 'validated');
        $this->assertSame('ready', collect($this->platform()->getJson("/api/platform/jobdomains/{$this->jd->id}/functions")->json('functions'))->firstWhere('key', 'ops_manager')['contract']['state']);
        // a change of text after the validation needs a new review
        $this->platform()->putJson("/api/platform/contract-templates/{$id}", ['body_html' => '<h1>Contrat modifié</h1>'])->assertOk()->assertJsonPath('legal_status', 'example_unvalidated');
        $this->platform()->postJson("/api/platform/contract-templates/{$id}/publish")->assertStatus(422);
        // the reviewer reads it from the trade (read route), the trade reader never creates
        $this->actingAs($this->reviewer(), 'platform')->getJson("/api/platform/jobdomains/{$this->jd->id}/functions/ops_manager/contract")->assertOk();
        $this->actingAs($this->reviewer(), 'platform')->postJson("/api/platform/jobdomains/{$this->jd->id}/functions/ops_manager/contract")->assertForbidden();
    }

    /** ADR-934.2 — a hiring may require nothing : the file is created with zero document */
    public function test_a_hiring_with_no_required_document(): void
    {
        $this->configureTrade();
        [$co, $owner] = $this->company('nodoc934');
        $role = JobRole::withoutGlobalScopes()->where('company_id', $co->id)->where('preset_item_key', 'chauffeur_livreur')->firstOrFail();
        $f = $this->as($owner, $co)->postJson('/api/workforce/onboarding-files', ['first_name' => 'Zoé', 'last_name' => 'Sanspiece', 'hire_date' => '2027-03-01', 'job_role_id' => $role->id,
            'items' => [], 'purpose' => 'hiring_onboarding'])->assertCreated()->json();
        $this->assertSame([], $f['items']);
        $this->assertStringStartsWith('employee-', $f['person_ref']);
    }

    /** ADR-934.7 — the hiring proposes what the FUNCTION asks for (pre-selected, never imposed) */
    public function test_the_hiring_proposes_the_requirements_of_the_function(): void
    {
        $this->configureTrade();
        [$co, $owner] = $this->company('fnreq9347');
        $role = JobRole::withoutGlobalScopes()->where('company_id', $co->id)->where('preset_item_key', 'chauffeur_livreur')->firstOrFail();
        $items = collect($this->as($owner, $co)->getJson("/api/workforce/onboarding-files/proposal?job_role_id={$role->id}")->assertOk()->json('items'))->keyBy(fn ($i) => $i['kind'].':'.$i['code']);
        $this->assertArrayHasKey('document:driving_license', $items->all());
        $dl = $items['document:driving_license'];
        $this->assertTrue($dl['suggested']);
        $this->assertSame('function', $dl['sources'][0]['kind']);
        $this->assertSame('Chauffeur-livreur', $dl['sources'][0]['function']);
        // another function does not get it ; and the company may still hire without it (a proposal, not an obligation)
        $ops = JobRole::withoutGlobalScopes()->where('company_id', $co->id)->where('preset_item_key', 'ops_manager')->firstOrFail();
        $other = collect($this->as($owner, $co)->getJson("/api/workforce/onboarding-files/proposal?job_role_id={$ops->id}")->assertOk()->json('items'))->keyBy(fn ($i) => $i['kind'].':'.$i['code']);
        $this->assertFalse(collect($other['document:driving_license']['sources'] ?? [])->contains('kind', 'function'));
        $this->as($owner, $co)->postJson('/api/workforce/onboarding-files', ['first_name' => 'Léo', 'last_name' => 'Libre', 'hire_date' => '2027-03-01', 'job_role_id' => $role->id,
            'items' => [], 'purpose' => 'hiring_onboarding'])->assertCreated();
    }

    /** ADR-934.7 — a file that collects nothing is « to finalise » and the company finalises it ; the recruit can be planned */
    public function test_a_file_with_nothing_to_collect_is_finalised_and_the_recruit_planned(): void
    {
        $this->configureTrade();
        [$co, $owner] = $this->company('empty9347');
        $role = JobRole::withoutGlobalScopes()->where('company_id', $co->id)->where('preset_item_key', 'chauffeur_livreur')->firstOrFail();
        $f = $this->as($owner, $co)->postJson('/api/workforce/onboarding-files', ['first_name' => 'Ana', 'last_name' => 'Vide', 'hire_date' => '2027-03-01', 'job_role_id' => $role->id,
            'items' => [], 'purpose' => 'hiring_onboarding'])->assertCreated()->json();
        $empId = (int) substr($f['person_ref'], 9);
        // the recruit (preparatory) is offered to the planning ; an inactive non-recruit is not
        Employee::withoutGlobalScopes()->create(['company_id' => $co->id, 'first_name' => 'Old', 'last_name' => 'Inactive', 'hire_date' => '2020-01-01', 'status' => Employee::STATUS_INACTIVE]);
        $plannable = collect($this->as($owner, $co)->getJson('/api/workforce/employees?status=plannable&per_page=200')->assertOk()->json('data'))->pluck('id');
        $this->assertTrue($plannable->contains($empId));
        $this->assertFalse(collect($this->as($owner, $co)->getJson('/api/workforce/employees?status=plannable&per_page=200')->json('data'))->contains('last_name', 'Inactive'));
        // its tracking history starts when the person exists, not a year ago
        $first = \App\Modules\Workforce\Time\Tracking\TrackingModeHistory::for(Employee::withoutGlobalScopes()->findOrFail($empId))[0]['from'];
        $this->assertGreaterThanOrEqual(now()->toDateString(), $first);
        $row = collect($this->as($owner, $co)->getJson('/api/workforce/onboarding-files')->assertOk()->json())->flatten(1)->firstWhere('id', $f['id'])
            ?? collect($this->as($owner, $co)->getJson('/api/workforce/onboarding-files')->json('files') ?? [])->firstWhere('id', $f['id']);
        $this->assertSame('to_finalize', $row['bucket']);
        $this->as($owner, $co)->postJson("/api/workforce/onboarding-files/{$f['id']}/finalize", ['hire_date' => '2027-03-01', 'job_role_id' => $role->id])->assertOk()->assertJsonPath('employee_id', $empId);
    }

    /** ADR-934.2 — a trade never writes into a preset family another trade receives */
    public function test_a_trade_writes_only_its_own_preset_families(): void
    {
        JobdomainPresetLink::create(['jobdomain_key' => 'beta-services', 'kind' => 'requirements', 'family_key' => 'req934', 'sort_order' => 2]);
        $this->configureTrade();
        $logi = JobdomainPresetLink::where('jobdomain_key', 'logistique')->where('kind', 'requirements')->value('family_key');
        $this->assertNotSame('req934', $logi, 'Logistique got its own family before writing');
        $this->assertSame('req934', JobdomainPresetLink::where('jobdomain_key', 'beta-services')->where('kind', 'requirements')->value('family_key'));
        $shared = Preset::where('family_key', 'req934')->where('status', 'published')->first();
        $this->assertSame(['id_card'], array_column($shared->content['items'], 'code'), 'beta-services receives exactly what it had');
        $own = Preset::where('family_key', $logi)->where('status', 'published')->orderByDesc('version')->first();
        $this->assertContains('driving_license', array_column($own->content['items'], 'code'));
    }

    // MF-4 — the five spaces became the sections of the trade studio (one rail, the overview first) ; the former
    // spaces keep their address
    public function test_the_trade_page_is_five_spaces_and_verify_opens_in_place(): void
    {
        $page = file_get_contents(resource_path('js/pages/platform/jobdomains/[id]/[tab].vue'));
        // MF-5 : job functions and contract templates are one « roles » section ; their former addresses lead to it
        foreach (['overview', 'identity', 'modules', 'population', 'roles', 'rules', 'file'] as $s) {
            $this->assertStringContainsString("{ key: '$s'", $page);
        }
        $this->assertStringContainsString("functions: 'roles', contracts: 'roles'", $page);
        $this->assertFileDoesNotExist(resource_path('js/pages/platform/jobdomains/_JobdomainFunctions.vue'));
        $this->assertFileDoesNotExist(resource_path('js/pages/platform/jobdomains/_JobdomainContracts.vue'));
        $this->assertStringContainsString('lz-section-rail', $page);
        $this->assertStringNotContainsString('<VTabs', $page, 'no tab layer : the Leezr section rail');
        $this->assertStringContainsString('<JobdomainCompanyPreview', $page);
        $this->assertStringNotContainsString('jd-settings-drawer', $page, 'the settings drawer is dissolved into the spaces');
        $configurator = file_get_contents(resource_path('js/pages/platform/jobdomains/_JobdomainConfigurator.vue'));
        $this->assertStringNotContainsString('/platform/markets/', $configurator, '« Vérifier » never navigates to the Market page');
        $this->assertStringContainsString('<MarketRuleReviewDialog', $configurator);
    }
}
