<?php

namespace Tests\Feature;

use App\Company\RBAC\CompanyPermission;
use App\Company\RBAC\CompanyRole;
use App\Core\Models\Company;
use App\Core\Models\User;
use App\Core\Modules\CompanyModuleActivationReason;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\ActivatesCompanyModules;
use Tests\Support\SetsUpCompanyRbac;
use Tests\TestCase;

/**
 * ADR-802 — une fonction, un parcours. Invariants statiques (anciennes routes = redirections gardées comme
 * avant, vues regroupées sous la même navigation, un seul formulaire de temps de travail, édition des presets
 * à un seul endroit) et refus HTTP des API réutilisées par les vues regroupées (aucune garde serveur changée).
 */
class Adr802OneFunctionOnePathTest extends TestCase
{
    use ActivatesCompanyModules, RefreshDatabase, SetsUpCompanyRbac;

    private function page(string $rel): string
    {
        return file_get_contents(base_path('resources/js/pages/'.$rel));
    }

    private function additionalRoutes(): string
    {
        return file_get_contents(base_path('resources/js/plugins/1.router/additional-routes.js'));
    }

    /**
     * ADR-962 (H1) — the old addresses are no longer stub pages but redirect RECORDS (additional-routes.js) : one hop
     * to the canonical page, whose own definePage guard (module + permission) is the one applied by the router.
     *
     * @return array<string, array{0:string,1:string,2:string,3:string}> old page file => [old path, redirect target, canonical page, guard the canonical page applies]
     */
    public static function redirects(): array
    {
        $docs = "anyPermission: ['documents.view', 'workforce_documents.view', 'workforce_signature.view']";

        return [
            'liste RH' => ['company/workforce/employees/index.vue', "'/company/workforce/employees'", "name: 'company-people'", 'company/people/index.vue', "anyPermission: ['members.view', 'workforce.view', 'roles.view']"], // ADR-864
            'liste membres' => ['company/members/index.vue', "'/company/members'", "'/company/people'", 'company/people/index.vue', "anyPermission: ['members.view', 'workforce.view', 'roles.view']"],
            'signatures' => ['company/workforce/signature/index.vue', "'/company/workforce/signature'", "'/company/documents/signatures'", 'company/documents/[tab].vue', $docs],
            'modèles de contrat' => ['company/workforce/contract/templates.vue', "'/company/workforce/contract/templates'", "'/company/documents/templates'", 'company/documents/[tab].vue', $docs],
            'documents RH' => ['company/workforce/documents/index.vue', "'/company/workforce/documents'", '/company/documents/${', 'company/documents/[tab].vue', $docs],
        ];
    }

    /** @dataProvider redirects */
    public function test_old_page_is_a_guarded_redirect(string $file, string $oldPath, string $target, string $canonical, string $guard): void
    {
        $this->assertFileDoesNotExist(base_path('resources/js/pages/'.$file), 'a redirect, not a second page');
        $routes = $this->additionalRoutes();
        $this->assertMatchesRegularExpression('/path: '.preg_quote($oldPath, '/').',(?:[^\n]*\n){0,2}[^\n]*redirect/', $routes, "{$oldPath} still redirects");
        $this->assertStringContainsString($target, $routes);
        // an old URL never bypasses permissions : the only page reached is the canonical one, guarded by its own definePage
        $this->assertStringContainsString($guard, $this->page($canonical));
    }

    public function test_hr_list_filters_survive_the_redirect(): void
    {
        $routes = $this->additionalRoutes();
        $this->assertStringContainsString("const PEOPLE_FILTERS = ['q', 'status', 'dept', 'role', 'manager', 'contract']", $routes);
        // ADR-864 — /company/people/hr and /company/workforce/employees land on Personnes, filters kept
        foreach (['/company/people/hr', '/company/workforce/employees'] as $old) {
            $this->assertStringContainsString("{ path: '{$old}', redirect: to => ({ name: 'company-people', query: keepPeopleFilters(to.query) }) }", $routes);
        }
        $this->assertFileDoesNotExist(base_path('resources/js/pages/company/people/hr.vue'));
        // the documents alias keeps the route name declared by the workforce_documents manifest
        $this->assertStringContainsString("name: 'company-workforce-documents'", $routes);
    }

    public function test_former_pages_are_views_without_route_metadata(): void
    {
        foreach (['company/people/_MemberHealth.vue', 'company/people/_PeopleDirectory.vue', 'company/people/_PersonPreview.vue', // ADR-858 : _ProfileFieldsSettings retiré
            'company/workforce/signature/_SignaturesView.vue', 'company/workforce/contract/_ContractTemplatesView.vue', 'company/workforce/documents/_HrDocumentsView.vue'] as $f) {
            $this->assertStringNotContainsString('definePage(', $this->page($f), $f);
        }
    }

    public function test_team_page_hosts_the_specialised_views_with_their_original_guards(): void
    {
        $src = $this->page('company/people/_PeopleSpace.vue'); // ADR-820 : espace monté par /people, /people/hr, /people/roles
        // ADR-864 — the former HR list is no second view : its tools live in Personnes, behind the HR facet + module
        $this->assertStringNotContainsString('PeopleHrTools', $src);
        $this->assertFileDoesNotExist(base_path('resources/js/pages/company/people/_PeopleHrTools.vue'));
        $dir = $this->page('company/people/_PeopleDirectory.vue');
        $this->assertStringContainsString("!!store.facets.hr && moduleStore.isActive('workforce')", $dir);
        foreach (["can('workforce.manage')", "can('workforce.export')", "can('workforce.import')"] as $right) {
            $this->assertStringContainsString($right, $dir);
        }
        // ADR-858 : « Outils → Champs » retiré ; la configuration des champs vit dans Company › Catalogue (même garde API)
        $this->assertStringContainsString("can('settings.manage')", $src);
        $this->assertStringContainsString('to="/company/catalogs/fields"', $src);
        $this->assertStringNotContainsString('ProfileFieldsSettings', $src);
        $this->assertStringContainsString('<MemberHealth v-if="tab === \'people\' && can(\'members.view\')"', $src);
        $this->assertStringNotContainsString("name: 'company-workforce-employees'", $src, 'no link to a second people page');
        $this->assertStringNotContainsString('to="/company/members"', $src);

        // Un seul formulaire de création : « Ajouter » d'Équipe (ADR-864 : aucune création dans l'annuaire).
        $this->assertStringNotContainsString('createEmployee(', $dir);
    }

    public function test_documents_space_embeds_the_views(): void
    {
        $src = $this->page('company/documents/[tab].vue');
        $this->assertStringContainsString("workforce/documents/_HrDocumentsView.vue'", $src);
        $this->assertStringContainsString("workforce/signature/_SignaturesView.vue'", $src);
    }

    public function test_one_working_time_form(): void
    {
        $settings = $this->page('company/workforce/settings/[tab].vue');
        // ADR-840 : same single form ; extra attributes (read-only mode) allowed
        $this->assertMatchesRegularExpression('/<WorkingTimeSetup\b[^>]*@loaded=/', $settings);
        $this->assertMatchesRegularExpression('/<WorkforceRulesSection\s+domain="work-time"\s+:exclude="setupKeys"[^>]*\/>/', $settings);
        $this->assertMatchesRegularExpression('/<WorkforceRulesSection\s+domain="breaks"\s+:exclude="setupKeys"[^>]*\/>/', $settings);
        $this->assertStringContainsString('!props.exclude.includes(x.key)', $this->page('company/workforce/settings/_WorkforceRulesSection.vue'));
        $this->assertStringContainsString("emit('loaded'", $this->page('company/workforce/_WorkingTimeSetup.vue'));
    }

    public function test_preset_owned_by_a_domain_is_edited_only_from_that_domain(): void
    {
        $cat = $this->page('platform/catalog/_CatalogPresets.vue');
        $this->assertSame(3, substr_count($cat, '&& !ownedByDomain"'), 'edit, publish, new version hidden for domain-owned families');
        $this->assertStringContainsString('data-test="preset-open-jobdomain"', $cat);
        $tab = $this->page('platform/jobdomains/_JobdomainPresetTab.vue');
        $this->assertStringContainsString("emit('link', shareChoice)", $tab);
        // ADR-820 : une seule section « Presets » ; chaque famille se lie au domaine par le même chemin.
        $this->assertStringContainsString('@link="fk => linkFamily(k, fk)"', $this->page('platform/jobdomains/[id]/[tab].vue'));
        $this->assertStringNotContainsString("'key' => 'organization-presets'", file_get_contents(app_path('Modules/Platform/Jobdomains/JobdomainsModule.php')));
    }

    // ── HTTP : the APIs behind the grouped views keep their server guards ─────────────────

    private function companyUser(array $permissions, bool $administrative = false): array
    {
        \App\Core\Jobdomains\Jobdomain::where('key', 'logistique')->update(['default_modules' => ['workforce', 'workforce_documents', 'workforce_signature', 'workforce_contract']]);
        $company = Company::create(['name' => 'A802', 'slug' => 'a802-'.uniqid(), 'jobdomain_key' => 'logistique']);
        $this->activateCompanyModules($company);
        foreach (['workforce', 'workforce_documents'] as $m) {
            CompanyModuleActivationReason::firstOrCreate(['company_id' => $company->id, 'module_key' => $m], ['reason' => CompanyModuleActivationReason::REASON_DIRECT]);
        }
        $this->setUpCompanyRbac($company);
        $role = CompanyRole::create(['company_id' => $company->id, 'key' => 'r'.uniqid(), 'name' => 'R', 'is_administrative' => $administrative]);
        $role->syncPermissionsSafe(CompanyPermission::whereIn('key', $permissions)->pluck('id')->all());
        $u = User::factory()->create();
        $company->memberships()->create(['user_id' => $u->id, 'role' => 'user', 'company_role_id' => $role->id]);

        return [$u, $company];
    }

    public function test_driver_like_user_gets_none_of_the_grouped_views_data(): void
    {
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        [$u, $c] = $this->companyUser(['shipments.view_own']);
        $h = ['X-Company-Id' => $c->id];
        foreach (['/api/workforce/employees', '/api/workforce/employees/export', '/api/workforce/employees/import/template', '/api/company/members/1'] as $uri) {
            $this->actingAs($u)->withHeaders($h)->getJson($uri)->assertForbidden();
        }
        $this->actingAs($u)->withHeaders($h)->postJson('/api/company/field-definitions', ['code' => 'x', 'label' => 'X', 'scope' => 'company_user', 'type' => 'string'])->assertForbidden();
        $this->actingAs($u)->withHeaders($h)->postJson('/api/workforce/employees/bulk', [])->assertForbidden();
    }

    public function test_members_manager_without_settings_manage_cannot_write_profile_fields(): void
    {
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        [$u, $c] = $this->companyUser(['members.view', 'members.manage'], true); // members.manage est une permission d'administration
        $this->actingAs($u)->withHeaders(['X-Company-Id' => $c->id])
            ->postJson('/api/company/field-definitions', ['code' => 'x', 'label' => 'X', 'scope' => 'company_user', 'type' => 'string'])
            ->assertForbidden(); // d'où la garde UI `settings.manage` (alignée sur le serveur)
    }

    public function test_hr_viewer_reads_the_hr_view_but_cannot_bulk_or_export(): void
    {
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        [$u, $c] = $this->companyUser(['workforce.view']);
        $h = ['X-Company-Id' => $c->id];
        $this->actingAs($u)->withHeaders($h)->getJson('/api/workforce/employees')->assertOk();
        $this->actingAs($u)->withHeaders($h)->getJson('/api/workforce/employees/export')->assertForbidden();
        $this->actingAs($u)->withHeaders($h)->postJson('/api/workforce/employees/bulk', [])->assertForbidden();
    }
}
