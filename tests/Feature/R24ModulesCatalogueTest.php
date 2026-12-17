<?php

namespace Tests\Feature;

use App\Company\RBAC\CompanyPermission;
use App\Company\RBAC\CompanyRole;
use App\Core\Jobdomains\Jobdomain;
use App\Core\Markets\Market;
use App\Core\Models\Company;
use App\Core\Models\User;
use App\Core\Modules\ModuleCatalogReadModel;
use App\Core\Modules\ModuleCommercialPolicy;
use App\Core\Modules\ModuleManifest;
use App\Core\Modules\ModuleRegistry;
use App\Core\Modules\Pricing\ModuleQuoteCalculator;
use App\Core\Modules\PlatformModule;
use App\Core\Plans\PlanRegistry;
use Database\Seeders\ModuleProductConfigSeeder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\SetsUpCompanyRbac;
use Tests\TestCase;

/**
 * R2.4 LEEZR ONE — Catalogue + Mes modules : the additive server contracts (DECISIONS.md, ChatGPT 2026-12-17).
 *  - every Company add-on declares a functional `domain` from the closed list (presentation only) ;
 *  - `list_price` = THE server price (ModuleQuoteCalculator::price), null when not purchasable / undetermined, commercial data
 *    (never served to a plain member) (Q2) ;
 *  - `upcoming[]` = preview + Platform editorial visibility + JobDomain relevance, without any price or purchase field (Q3) ;
 *  - billing.manage alone may request a quote (commits nothing), never activate (Q7) ;
 *  - Modules is a main navigation entry for modules.manage OR billing.manage.
 */
class R24ModulesCatalogueTest extends TestCase
{
    use RefreshDatabase, SetsUpCompanyRbac;

    private Company $company;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        Model::unguard();
        Jobdomain::create(['key' => 'logistique', 'label' => 'Logistique', 'default_modules' => ['workforce', 'workforce_planning', 'logistics_shipments']]);
        Market::create(['key' => 'FR', 'name' => 'France', 'currency' => 'EUR', 'locale' => 'fr-FR', 'timezone' => 'Europe/Paris', 'vat_rate_bps' => 2000, 'dial_code' => '+33', 'flag_code' => 'fr', 'flag_svg' => '']);
        PlanRegistry::sync();
        ModuleRegistry::sync();
        (new ModuleProductConfigSeeder)->run();
        PlatformModule::query()->update(['is_enabled_globally' => true]);
        $this->company = Company::create(['name' => 'R24', 'slug' => 'r24-'.uniqid(), 'plan_key' => 'business', 'jobdomain_key' => 'logistique', 'market_key' => 'FR']);
        Model::reguard();
        $admin = $this->setUpCompanyRbac($this->company);
        $this->owner = User::factory()->create();
        $this->company->memberships()->create(['user_id' => $this->owner->id, 'role' => 'owner', 'company_role_id' => $admin->id]);
    }

    private function member(array $perms, bool $administrative = false): User
    {
        $role = CompanyRole::create(['company_id' => $this->company->id, 'key' => 'r-'.uniqid(), 'name' => 'R', 'is_administrative' => $administrative]);
        $role->permissions()->sync(CompanyPermission::whereIn('key', $perms)->pluck('id')->all());
        $u = User::factory()->create();
        $this->company->memberships()->create(['user_id' => $u->id, 'role' => 'user', 'company_role_id' => $role->id]);

        return $u;
    }

    private function api(User $u)
    {
        return $this->actingAs($u)->withHeaders(['X-Company-Id' => $this->company->id, 'Accept' => 'application/json']);
    }

    private function row(array $modules, string $key): ?array
    {
        return collect($modules)->firstWhere('key', $key);
    }

    public function test_every_company_addon_declares_a_domain_of_the_closed_list(): void
    {
        foreach (ModuleRegistry::forScope('company') as $key => $m) {
            if ($m->type === 'addon') {
                $this->assertContains($m->domain, ModuleManifest::DOMAINS, "{$key} : functional domain");
            }
        }
    }

    public function test_list_price_is_the_server_price_and_null_when_not_purchasable(): void
    {
        $modules = $this->api($this->owner)->getJson('/api/modules')->assertOk()->json('modules');
        $checked = 0;
        foreach ($modules as $m) {
            if (! $m['purchasable']) {
                $this->assertNull($m['list_price'], "{$m['key']} : no price without purchasability");

                continue;
            }
            if ($m['list_price'] === null) {
                continue; // undetermined : never shown as free
            }
            $price = ModuleQuoteCalculator::price(PlatformModule::where('key', $m['key'])->first(), 'business', $this->company);
            $this->assertSame($price->monthlyCents, $m['list_price']['amount_cents'], $m['key']);
            $this->assertSame('EUR', $m['list_price']['currency']);
            $this->assertSame('month', $m['list_price']['interval']);
            $this->assertSame('excl', $m['list_price']['tax']);
            $checked++;
        }
        $this->assertGreaterThan(0, $checked, 'at least one seeded price is served');
        $this->assertSame(1900, $this->row($modules, 'workforce_leave')['list_price']['amount_cents'], 'seeded flat 19');
    }

    public function test_a_preview_module_is_never_priced_and_fleet_stays_off_sale(): void
    {
        $modules = $this->api($this->owner)->getJson('/api/modules')->assertOk()->json('modules');
        $this->assertNull($this->row($modules, 'logistics_fleet'), 'Fleet (preview, metric undetermined) is not an offer');
        $this->assertFalse(ModuleCommercialPolicy::isPurchasable($this->company, 'logistics_fleet'));
    }

    public function test_a_plain_member_never_receives_a_price_nor_upcoming(): void
    {
        $json = $this->api($this->member(['workforce.view']))->getJson('/api/modules')->assertOk()->json();
        foreach ($json['modules'] as $m) {
            $this->assertNull($m['list_price'], $m['key']);
            $this->assertNull($m['addon_pricing'], $m['key']);
        }
        $this->assertSame([], $json['upcoming']);
    }

    public function test_upcoming_needs_preview_platform_visibility_and_jobdomain_relevance_and_carries_no_price(): void
    {
        $this->assertSame([], ModuleCatalogReadModel::upcoming($this->company), 'nothing announced by default');

        PlatformModule::whereIn('key', ['logistics_fleet', 'workforce_discipline', 'workforce_leave'])->update(['show_as_upcoming' => true]);
        $upcoming = $this->api($this->owner)->getJson('/api/modules')->assertOk()->json('upcoming');
        $keys = array_column($upcoming, 'key');
        $this->assertContains('logistics_fleet', $keys);
        $this->assertContains('workforce_discipline', $keys);
        $this->assertNotContains('workforce_leave', $keys, 'an available module is never « en préparation »');
        foreach ($upcoming as $u) {
            $this->assertSame(['key', 'name', 'domain', 'icon_type', 'icon_name'], array_keys($u), 'no price, no purchase mode, no action');
        }

        Model::unguard();
        $this->company->update(['jobdomain_key' => Jobdomain::create(['key' => 'autre', 'label' => 'Autre', 'default_modules' => []])->key]);
        Model::reguard();
        $this->assertNotContains('logistics_fleet', array_column(ModuleCatalogReadModel::upcoming($this->company->fresh()), 'key'), 'JobDomain relevance');
    }

    public function test_billing_manage_alone_may_request_a_quote_but_never_activate(): void
    {
        $billing = $this->member(['billing.manage']);
        $this->api($billing)->getJson('/api/modules/quote?keys[]=workforce_leave')->assertOk();
        $this->api($billing)->putJson('/api/modules/workforce_leave/enable')->assertForbidden();
        $this->api($this->member(['workforce.view']))->getJson('/api/modules/quote?keys[]=workforce_leave')->assertForbidden();
    }

    public function test_modules_is_a_main_entry_for_modules_or_billing_managers_only(): void
    {
        $entry = function (User $u) {
            foreach ($this->api($u)->getJson('/api/nav')->assertOk()->json('groups') as $g) {
                foreach ($g['items'] ?? [] as $i) {
                    if ($i['key'] === 'modules') {
                        return [$g['key'], $i];
                    }
                }
            }

            return null;
        };
        [$group, $item] = $entry($this->owner);
        $this->assertSame('modules', $group);
        $this->assertNull($item['settings'] ?? null, 'not a Réglages section any more');
        $this->assertNotNull($entry($this->member(['billing.manage'], administrative: true)), 'billing.manage alone (administrative role) consults the catalogue');
        $this->assertNull($entry($this->member(['workforce.view'])), 'a plain member has no Modules entry');
    }
}
