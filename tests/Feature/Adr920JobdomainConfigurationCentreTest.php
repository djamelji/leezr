<?php

namespace Tests\Feature;

use App\Core\Jobdomains\Jobdomain;
use App\Core\Jobdomains\JobdomainRegistry;
use App\Core\Workforce\ConventionCollective;
use App\Core\Workforce\Establishment;
use App\Platform\Models\PlatformPermission;
use App\Platform\Models\PlatformRole;
use App\Platform\Models\PlatformUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BuildsPresenceCompany;
use Tests\TestCase;

/**
 * ADR-920 — ONE trade configuration centre (Platform › Catalogue › Métiers › [métier]) : seven sections, conventions
 * read and legally reviewed in the trade's context (no autonomous referentials page), document types in ONE company
 * place (Catalogues, manual order kept), no write API without a consumer, a page that never stays blank.
 */
class Adr920JobdomainConfigurationCentreTest extends TestCase
{
    use BuildsPresenceCompany, RefreshDatabase;

    private Jobdomain $jd;

    private ConventionCollective $transport;

    protected function setUp(): void
    {
        parent::setUp();
        $this->presenceCompany();
        JobdomainRegistry::sync();
        \App\Core\Jobdomains\JobdomainPresetResolver::clearCache();
        $this->jd = Jobdomain::where('key', 'logistique')->firstOrFail();
        $this->transport = ConventionCollective::create(['idcc' => '16', 'short_name' => 'Transports routiers', 'full_name' => 'Transports routiers', 'market_key' => 'FR', 'is_active' => true]);
        $dsn = ConventionCollective::create(['idcc' => '9999', 'short_name' => 'Sans convention (DSN)', 'full_name' => 'DSN 9999', 'market_key' => 'FR', 'is_active' => true]);
        $this->co->forceFill(['default_convention_collective_id' => $this->transport->id])->save();
        Establishment::withoutGlobalScopes()->create(['company_id' => $this->co->id, 'name' => 'Dépôt', 'convention_collective_id' => $dsn->id]);
    }

    private function operator(array $perms, string $key): PlatformUser
    {
        $role = PlatformRole::create(['key' => $key, 'name' => ucfirst($key)]);
        $role->permissions()->sync(PlatformPermission::whereIn('key', $perms)->pluck('id')->all());
        $u = PlatformUser::create(['first_name' => $key, 'last_name' => 'Op', 'email' => $key.'@test.com', 'password' => 'P@ssw0rd!Strong']);
        $u->roles()->attach($role->id);

        return $u;
    }

    public function test_the_trade_conventions_are_those_it_discovers_or_its_companies_use_never_a_dsn_code(): void
    {
        $r = $this->actingAs($this->operator(['view_jobdomains'], 'reader'), 'platform')->getJson("/api/platform/jobdomains/{$this->jd->id}/conventions")->assertOk()->json();
        $this->assertContains($this->transport->id, $r['relevant_ids'], 'chosen by a company of the trade');
        $this->assertCount(1, $r['relevant_ids'], 'DSN 9999 (« no convention ») is never a convention');
        $this->assertSame('logistique', $r['jobdomain']['key']);
    }

    public function test_the_legal_reviewer_works_in_the_trade_context_read_only(): void
    {
        $rev = $this->operator(['view_markets', 'review_market_rules_legal'], 'jurist');
        $this->actingAs($rev, 'platform')->getJson('/api/platform/jobdomains')->assertOk();
        $this->actingAs($rev, 'platform')->getJson("/api/platform/jobdomains/{$this->jd->id}/conventions")->assertOk();
        $this->actingAs($rev, 'platform')->getJson('/api/platform/rule-governance/conventions')->assertOk()->assertJsonPath('can_legal_review', true);
        // the trade itself stays out of reach : no profile, no write
        $this->actingAs($rev, 'platform')->getJson("/api/platform/jobdomains/{$this->jd->id}/profile")->assertForbidden();
        $this->actingAs($rev, 'platform')->putJson("/api/platform/jobdomains/{$this->jd->id}/conventions/activity-codes", ['activity_codes' => ['FR' => ['52.10B']]])->assertForbidden();
        $this->actingAs($this->operator(['view_dashboard'], 'other'), 'platform')->getJson("/api/platform/jobdomains/{$this->jd->id}/conventions")->assertForbidden();
    }

    public function test_the_start_preview_shows_the_convention_presets_to_the_platform_only(): void
    {
        $body = ['market_key' => 'FR', 'plan_key' => 'business', 'convention_collective_id' => $this->transport->id];
        $p = $this->actingAs($this->operator(['view_jobdomains'], 'reader'), 'platform')->getJson("/api/platform/jobdomains/{$this->jd->id}/start-preview?".http_build_query($body))->assertOk()->json();
        $this->assertArrayHasKey('preset_families', $p);
        $this->assertArrayHasKey('functions', $p);
        $public = $this->postJson('/api/register/preview', $body + ['jobdomain_key' => 'logistique'])->assertOk()->json();
        $this->assertArrayNotHasKey('preset_families', $public, 'no internal vocabulary on the public signup');
    }

    public function test_navigation_has_no_autonomous_referentials_and_the_old_address_leads_to_the_trades(): void
    {
        $nav = collect(\App\Modules\Platform\Markets\MarketsModule::manifest()->capabilities->navItems)->pluck('key');
        $this->assertNotContains('workforceReferentials', $nav);
        $catalog = collect(\App\Modules\Platform\Modules\ModulesModule::manifest()->capabilities->navItems)->firstWhere('key', 'catalog');
        $this->assertContains('review_market_rules_legal', $catalog['anyPermission'], 'the reviewer reaches the trades');
        $alias = file_get_contents(resource_path('js/pages/platform/workforce/referentials/index.vue'));
        $this->assertStringContainsString("router.replace({ name: 'platform-catalog-tab', params: { tab: 'jobdomains' } })", $alias);
    }

    public function test_the_trade_page_has_seven_sections_and_never_stays_blank(): void
    {
        $page = file_get_contents(resource_path('js/pages/platform/jobdomains/[id]/[tab].vue'));
        // ADR-930 : the seven sections now open in the settings drawer ; « conventions » became « references » (the activities live in the configurator)
        foreach (['general', 'modules', 'references', 'fields', 'functions', 'presets', 'setup'] as $s) {
            $this->assertStringContainsString("{ key: '$s'", $page);
        }
        $this->assertStringContainsString('data-test="jd-load-error"', $page, 'a failed load is said, with a retry');
        $this->assertStringContainsString('catch (e) { loadError.value', $page);
        $this->assertStringContainsString('<ConventionLegal', $page, 'legal review in the trade context');
    }

    public function test_document_types_have_one_place_with_their_manual_order(): void
    {
        $catalog = app(\App\Core\Catalogs\CompanyCatalogReadModel::class)->forCompany($this->co);
        $scopes = collect($catalog['documents'])->pluck('scope')->unique()->values()->all();
        $this->assertContains('company_user', $scopes);
        $this->assertContains('company', $scopes, 'company documents too (formerly only in Documents › Types & réglages)');
        $this->assertArrayHasKey('order', $catalog['documents'][0]);
        $page = file_get_contents(resource_path('js/pages/company/catalogs/[tab].vue'));
        foreach (['catalog-doc-up-', 'catalog-doc-down-', 'catalog-doc-require-all-', 'catalog-doc-edit-', 'catalog-doc-archive-', 'catalog-doc-delete-'] as $action) {
            $this->assertStringContainsString($action, $page);
        }
        $this->assertStringNotContainsString('CompanyDocumentActivationCatalog', file_get_contents(resource_path('js/pages/company/documents/_DocumentsSettings.vue')));
    }

    public function test_the_unused_module_settings_write_is_gone_the_read_stays(): void
    {
        $routes = collect(app('router')->getRoutes())->map(fn ($r) => implode('|', $r->methods()).' '.$r->uri());
        $this->assertFalse($routes->contains(fn ($r) => str_starts_with($r, 'PUT') && str_ends_with($r, 'api/modules/{key}/settings')));
        $this->assertTrue($routes->contains(fn ($r) => str_starts_with($r, 'GET') && str_ends_with($r, 'api/modules/{key}/settings')), 'the module page reads its mandatory fields');
    }
}
