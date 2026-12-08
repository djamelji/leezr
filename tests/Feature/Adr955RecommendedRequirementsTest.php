<?php

namespace Tests\Feature;

use App\Core\Documents\DocumentType;
use App\Core\Documents\DocumentTypeActivation;
use App\Core\Documents\DocumentTypeCatalog;
use App\Core\Fields\FieldDefinitionCatalog;
use App\Core\Markets\MarketRegistry;
use App\Core\Models\Company;
use App\Core\Models\Membership;
use App\Core\Models\User;
use App\Core\Modules\CompanyModuleActivationReason;
use App\Core\Presets\JobdomainPresetLink;
use App\Core\Presets\PresetService;
use App\Core\Requirements\Requirement;
use App\Core\Requirements\RequirementAuthority;
use App\Core\Workforce\JobRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\ActivatesCompanyModules;
use Tests\Support\SetsUpCompanyRbac;
use Tests\TestCase;

/**
 * ADR-955 (lot C) — an EXISTING company adopts, explicitly, the documents its JobDomain recommends per position
 * (driving licence for driving positions) : suggested, never imposed (ADR-820), refused under the role authority,
 * and then required for the people of that position — with or without an account.
 */
class Adr955RecommendedRequirementsTest extends TestCase
{
    use RefreshDatabase, ActivatesCompanyModules, SetsUpCompanyRbac;

    private Company $c;
    private User $owner;
    private JobRole $driver;
    private JobRole $picker;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        MarketRegistry::sync();
        FieldDefinitionCatalog::sync();
        DocumentTypeCatalog::sync();
        \App\Core\Jobdomains\Jobdomain::where('key', 'logistique')->update(['default_modules' => ['workforce']]);
        $this->c = Company::create(['name' => 'Transports', 'slug' => 'adr955', 'jobdomain_key' => 'logistique', 'market_key' => 'FR', 'plan_key' => 'pro']);
        $this->activateCompanyModules($this->c);
        CompanyModuleActivationReason::firstOrCreate(['company_id' => $this->c->id, 'module_key' => 'workforce'], ['reason' => CompanyModuleActivationReason::REASON_DIRECT]);
        foreach (DocumentType::where('is_system', true)->get() as $i => $t) {
            DocumentTypeActivation::create(['company_id' => $this->c->id, 'document_type_id' => $t->id, 'enabled' => true, 'order' => $i, 'required_override' => false]);
        }
        $admin = $this->setUpCompanyRbac($this->c);
        $this->owner = User::factory()->create();
        Membership::create(['user_id' => $this->owner->id, 'company_id' => $this->c->id, 'role' => 'owner', 'company_role_id' => $admin->id]);
        $this->driver = JobRole::withoutGlobalScopes()->create(['company_id' => $this->c->id, 'title' => 'Chauffeur-livreur', 'level' => 'agent', 'source' => 'preset', 'preset_item_key' => 'chauffeur_livreur']);
        $this->picker = JobRole::withoutGlobalScopes()->create(['company_id' => $this->c->id, 'title' => 'Préparateur', 'level' => 'agent', 'source' => 'preset', 'preset_item_key' => 'preparateur_commandes']);

        JobdomainPresetLink::where('jobdomain_key', 'logistique')->where('kind', 'requirements')->delete();
        $preset = PresetService::createDraft('requirements', ['family_key' => 'adr955_requirements', 'label' => 'Logistique', 'jobdomain_key' => 'logistique', 'content' => ['items' => [
            ['kind' => 'document', 'code' => 'medical_certificate', 'level' => 'default'],
            ['kind' => 'document', 'code' => 'driving_license', 'level' => 'default', 'job_role_keys' => ['chauffeur_livreur']],
            ['kind' => 'field', 'code' => 'birth_date', 'level' => 'default'],
        ]]], null);
        PresetService::publish($preset, null);
        JobdomainPresetLink::create(['jobdomain_key' => 'logistique', 'kind' => 'requirements', 'family_key' => 'adr955_requirements', 'sort_order' => 2]);
        DB::table('company_document_settings')->updateOrInsert(['company_id' => $this->c->id], ['requirements_authority' => RequirementAuthority::POSITION]);
        RequirementAuthority::flush();
    }

    private function api(string $method, string $uri, array $body = [])
    {
        return $this->actingAs($this->owner)->withHeaders(['X-Company-Id' => $this->c->id, 'X-Locale' => 'fr'])->json($method, '/api'.$uri, $body);
    }

    private function licenceRequiredFor(JobRole $job): bool
    {
        $type = DocumentType::where('code', 'driving_license')->where('is_system', true)->first();
        $map = \App\Core\Documents\DocumentResolverService::positionMap($this->c->id, $job->id);

        return isset($map[$type->id]) && $map[$type->id]['visible'] && $map[$type->id]['required'];
    }

    public function test_the_licence_is_suggested_for_driving_positions_and_nothing_is_required_before_adoption(): void
    {
        $items = collect($this->api('GET', '/workforce/requirements/recommended')->assertOk()->json('items'));

        $this->assertSame(['document:driving_license@chauffeur_livreur', 'document:medical_certificate@all'], $items->pluck('key')->sort()->values()->all(), 'person documents only (no field)');
        $licence = $items->firstWhere('key', 'document:driving_license@chauffeur_livreur');
        $this->assertTrue($licence['suggested']);
        $this->assertSame(['Chauffeur-livreur'], $licence['positions']);
        $this->assertFalse($items->firstWhere('key', 'document:medical_certificate@all')['suggested'], 'asked from everyone : an explicit choice');
        $this->assertFalse($this->licenceRequiredFor($this->driver), 'ADR-820 : never implied');
    }

    public function test_adopting_requires_the_licence_for_the_driving_position_only(): void
    {
        $this->api('POST', '/workforce/requirements/recommended/adopt', ['keys' => ['document:driving_license@chauffeur_livreur']])->assertOk();

        $this->assertTrue($this->licenceRequiredFor($this->driver));
        $this->assertFalse($this->licenceRequiredFor($this->picker));
        $this->assertSame('identical', collect($this->api('GET', '/workforce/requirements/recommended')->json('items'))->firstWhere('key', 'document:driving_license@chauffeur_livreur')['status']);
        $this->assertSame(1, Requirement::where('company_id', $this->c->id)->where('source', 'preset')->count(), 'only the chosen item');
        $this->assertDatabaseHas('preset_applications', ['company_id' => $this->c->id, 'family_key' => 'adr955_requirements']);
    }

    public function test_a_field_key_or_the_role_authority_is_refused(): void
    {
        $this->api('POST', '/workforce/requirements/recommended/adopt', ['keys' => ['field:birth_date@all']])->assertStatus(422);

        DB::table('company_document_settings')->where('company_id', $this->c->id)->update(['requirements_authority' => RequirementAuthority::ROLE]);
        RequirementAuthority::flush();
        $this->api('POST', '/workforce/requirements/recommended/adopt', ['keys' => ['document:driving_license@chauffeur_livreur']])->assertStatus(422);
        $this->assertSame(0, Requirement::where('company_id', $this->c->id)->count());
    }
}
