<?php

namespace Tests\Feature;

use App\Platform\Models\PlatformPermission;
use App\Platform\Models\PlatformRole;
use App\Platform\Models\PlatformUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * ADR-919 — interface rationalisation : one place per setting, no link to a refused page, no refused background call.
 */
class Adr919InterfaceRationalisationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\PlatformSeeder::class);
    }

    private function operator(array $perms, string $key): PlatformUser
    {
        $role = PlatformRole::create(['key' => $key, 'name' => ucfirst($key)]);
        $role->permissions()->sync(PlatformPermission::whereIn('key', $perms)->pluck('id')->all());
        $u = PlatformUser::create(['first_name' => $key, 'last_name' => 'Op', 'email' => $key.'@test.com', 'password' => 'P@ssw0rd!Strong']);
        $u->roles()->attach($role->id);

        return $u;
    }

    private function navKeys(PlatformUser $u): array
    {
        $groups = $this->actingAs($u, 'platform')->getJson('/api/platform/nav')->assertOk()->json('groups');

        return collect($groups)->flatMap(fn ($g) => collect($g['items'] ?? [])->pluck('key'))->all();
    }

    public function test_catalog_entry_follows_the_rights_of_its_tabs(): void
    {
        // the Catalogue hub serves modules, trades, presets, fields, documents and plans : a trades reader reaches it
        $this->assertContains('catalog', $this->navKeys($this->operator(['view_jobdomains'], 'jdreader')));
        $this->assertContains('catalog', $this->navKeys($this->operator(['view_document_catalog'], 'docreader')));
        $this->assertNotContains('catalog', $this->navKeys($this->operator(['view_dashboard'], 'dashonly')));
    }

    public function test_menu_and_page_rights_of_the_catalog_hub_are_the_same(): void
    {
        preg_match("/anyPermission: \[([^\]]+)\]/", file_get_contents(resource_path('js/pages/platform/catalog/[tab].vue')), $m);
        $page = collect(explode(',', $m[1]))->map(fn ($s) => trim($s, " '"))->sort()->values()->all();
        $nav = collect(\App\Modules\Platform\Modules\ModulesModule::manifest()->capabilities->navItems)->firstWhere('key', 'catalog')['anyPermission'];
        $this->assertSame($page, collect($nav)->sort()->values()->all());
    }

    public function test_a_non_numeric_documentation_id_is_not_found_not_an_error(): void
    {
        $u = $this->operator(['manage_documentation'], 'docs');
        foreach (['topics', 'articles', 'groups'] as $kind) {
            $this->actingAs($u, 'platform')->getJson("/api/platform/documentation/$kind/getting-started")->assertNotFound();
        }
    }

    public function test_company_screens_hold_no_raw_technical_configuration(): void
    {
        $module = file_get_contents(resource_path('js/pages/company/modules/[key].vue'));
        $this->assertStringNotContainsString('configurationJson', $module, 'no raw JSON editor for a company');
        // payment providers are billing settings, not part of the module catalogue
        $this->assertStringNotContainsString('PaymentModulesSection', file_get_contents(resource_path('js/pages/platform/modules/_CatalogModules.vue')));
        $this->assertStringContainsString('PaymentModulesSection', file_get_contents(resource_path('js/pages/platform/settings/_SettingsBilling.vue')));
    }

    public function test_links_to_guarded_pages_are_checked_with_the_router_rules(): void
    {
        $can = file_get_contents(resource_path('js/composables/useCan.js'));
        foreach (['meta.module', 'meta.permission', 'meta.anyPermission', "meta.surface === 'structure'"] as $rule) {
            $this->assertStringContainsString($rule, $can, "canOpen applies the router rule $rule");
        }
        foreach (['company/workforce/cockpit/index.vue', 'company/workforce/cockpit/_Watch.vue', 'company/workforce/cockpit/_WorkCenter.vue', 'company/workforce/organization/[tab].vue', 'company/catalogs/[tab].vue'] as $f) {
            $this->assertStringContainsString('canOpen(', file_get_contents(resource_path("js/pages/$f")), "$f checks its links");
        }
    }

    public function test_no_named_link_inherits_the_tab_of_the_current_page(): void
    {
        // a named link to a page whose tab is optional silently reuses the CURRENT page's tab (vue-router param
        // inheritance) : /platform/companies/1/modules → /platform/modules/x/modules. Such links are written as paths.
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(resource_path('js')));
        foreach ($files as $f) {
            if ($f->getExtension() !== 'vue') {
                continue;
            }
            $src = file_get_contents($f->getPathname());
            foreach (['platform-modules-key', 'platform-companies-id'] as $name) {
                preg_match_all("/name: '$name', params: \\{([^}]*)\\}/", $src, $m);
                foreach ($m[1] as $params) {
                    $this->assertStringContainsString('tab', $params, $f->getFilename()." links to $name without its tab");
                }
            }
        }
    }
}
