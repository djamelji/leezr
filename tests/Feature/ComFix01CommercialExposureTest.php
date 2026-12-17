<?php

namespace Tests\Feature;

use App\Company\RBAC\CompanyPermission;
use App\Company\RBAC\CompanyRole;
use App\Core\Billing\CompanyAddonSubscription;
use App\Core\Jobdomains\Jobdomain;
use App\Core\Markets\Market;
use App\Core\Models\Company;
use App\Core\Models\User;
use App\Core\Modules\Capabilities;
use App\Core\Modules\CompanyModule;
use App\Core\Modules\ModuleActivationEngine;
use App\Core\Modules\ModuleCatalogReadModel;
use App\Core\Modules\ModuleCommercialPolicy;
use App\Core\Modules\ModuleGate;
use App\Core\Modules\ModuleManifest;
use App\Core\Modules\ModuleRegistry;
use App\Core\Modules\PlatformModule;
use App\Core\Plans\PlanRegistry;
use Database\Seeders\ModuleProductConfigSeeder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\SetsUpCompanyRbac;
use Tests\TestCase;

/**
 * COM-FIX-01 — commercial exposure.
 *  CF1 (ADR-986 §2.4, §12) : catalogue prices, pricing modes, purchasability and contracted amounts are served, per company and
 *      per role, only to modules.manage / billing.manage ; a plain member reads activation states only (server-side filtering).
 *  CF2 (ADR-732, ADR-818) : a Company add-on that declares no commercial status is NOT sellable (fail-safe) ; Discipline is
 *      declared « preview » ; every purchase / activation path refuses a module that cannot be sold ; a company that already
 *      holds it keeps it (sale availability ≠ right of use).
 */
class ComFix01CommercialExposureTest extends TestCase
{
    use RefreshDatabase, SetsUpCompanyRbac;

    private Company $company;

    private User $owner;

    private const PRICED = 'workforce_leave'; // seeded catalogue price (ModuleProductConfigSeeder)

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
        Model::reguard();
        [$this->company, $this->owner] = $this->companyWithOwner('Com A');
        CompanyAddonSubscription::create(['company_id' => $this->company->id, 'module_key' => self::PRICED, 'amount_cents' => 1700,
            'currency' => 'EUR', 'interval' => 'monthly', 'activated_at' => now()]);
    }

    /** @return array{0: Company, 1: User} */
    private function companyWithOwner(string $name): array
    {
        Model::unguard();
        $c = Company::create(['name' => $name, 'slug' => 'comfix-'.uniqid(), 'plan_key' => 'business', 'jobdomain_key' => 'logistique', 'market_key' => 'FR']);
        Model::reguard();
        $admin = $this->setUpCompanyRbac($c);
        $u = User::factory()->create();
        $c->memberships()->create(['user_id' => $u->id, 'role' => 'owner', 'company_role_id' => $admin->id]);

        return [$c, $u];
    }

    private function member(array $perms, ?Company $c = null, ?User $u = null): User
    {
        $c ??= $this->company;
        $role = CompanyRole::create(['company_id' => $c->id, 'key' => 'r-'.uniqid(), 'name' => 'R', 'is_administrative' => false]);
        $role->permissions()->sync(CompanyPermission::whereIn('key', $perms)->pluck('id')->all());
        $u ??= User::factory()->create();
        $c->memberships()->create(['user_id' => $u->id, 'role' => 'user', 'company_role_id' => $role->id]);

        return $u;
    }

    private function api(User $u, ?Company $c = null)
    {
        return $this->actingAs($u)->withHeaders(['X-Company-Id' => ($c ?? $this->company)->id, 'Accept' => 'application/json']);
    }

    private function catalogue(User $u, ?Company $c = null): array
    {
        return $this->api($u, $c)->getJson('/api/modules')->assertOk()->json();
    }

    private function entry(array $payload, string $key): ?array
    {
        return collect($payload['modules'])->firstWhere('key', $key);
    }

    // ── CF1 ─────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_plain_employee_receives_no_commercial_data_but_keeps_activation_states(): void
    {
        $employee = $this->member(['shipments.view_own']);
        $payload = $this->catalogue($employee);

        $this->assertNotEmpty($payload['modules'], 'the catalogue (activation states) is still served');
        foreach ($payload['modules'] as $m) {
            $this->assertArrayHasKey('is_active', $m);
            $this->assertArrayHasKey('display_state', $m);
            foreach (ModuleCatalogReadModel::COMMERCIAL_FIELDS as $field) {
                $this->assertArrayHasKey($field, $m, "graceful absence : the key $field stays");
                $this->assertNull($m[$field], "{$m['key']}.$field must not reach a plain member");
            }
        }
        $this->assertSame([], $payload['addon_subscriptions']);
        // R1 — no offer / plan / upsell hint either : the state is active, or not active (reason withheld) ; nor the plan
        $this->assertNull($payload['company_plan_key']);
        $this->assertNull($payload['addon_deactivation_timing']);
        foreach ($payload['modules'] as $m) {
            $this->assertContains($m['display_state'], ['active', 'inactive', 'market_not_ready'], "{$m['key']} : no commercial display state");
            $this->assertSame($m['is_active'], $m['display_state'] === 'active');
        }
        $raw = json_encode($payload);
        foreach (['pricing_model', 'pricing_params', 'price_monthly', '1700', 'locked_plan', 'locked_addon', 'contact_sales', '"business"'] as $needle) {
            $this->assertStringNotContainsString($needle, $raw, "no catalogue price nor contracted amount in the payload ($needle)");
        }
    }

    public function test_modules_manage_billing_manage_and_owner_see_prices(): void
    {
        foreach (['owner' => $this->owner, 'modules.manage' => $this->member(['modules.manage']), 'billing.manage' => $this->member(['billing.manage'])] as $who => $u) {
            $payload = $this->catalogue($u);
            $priced = $this->entry($payload, self::PRICED);
            $this->assertNotNull($priced, "$who : ".self::PRICED.' listed');
            $this->assertNotNull($priced['addon_pricing'], "$who sees the catalogue price");
            $this->assertNotNull($priced['pricing_mode'], "$who sees the pricing mode");
            $this->assertSame(1700, $priced['contracted_amount_cents'], "$who sees the contracted amount");
            $this->assertSame(1700, $payload['addon_subscriptions'][0]['amount_cents'] ?? null, "$who sees the subscription");
            $this->assertSame('business', $payload['company_plan_key'], "$who sees the plan");
            $this->assertNotNull($priced['commercial_status']);
            $this->assertNotSame('inactive', $priced['display_state'], "$who reads the real display state");
        }
    }

    public function test_the_filter_is_per_company_a_billing_manager_elsewhere_is_a_plain_member_here(): void
    {
        [$other] = $this->companyWithOwner('Com B');
        $u = $this->member(['billing.manage'], $other); // billing.manage in B…
        $this->member(['shipments.view_own'], $this->company, $u); // …plain member in A

        $inA = $this->catalogue($u, $this->company);
        $this->assertNull($this->entry($inA, self::PRICED)['addon_pricing'] ?? null, 'no price in A : the right held in B does not cross');
        $this->assertSame([], $inA['addon_subscriptions']);

        $inB = $this->catalogue($u, $other);
        $this->assertNotNull($this->entry($inB, self::PRICED)['addon_pricing'], 'prices in B where the right is held');
        $this->assertSame([], $inB['addon_subscriptions'], "A's subscription never appears in B");
        $this->assertStringNotContainsString('1700', json_encode($inB), "A's contracted amount never leaks into B");
    }

    public function test_no_cross_tenant_read_of_the_catalogue(): void
    {
        [$other] = $this->companyWithOwner('Com C');
        $this->api($this->owner, $other)->getJson('/api/modules')->assertForbidden();
    }

    public function test_every_other_endpoint_serving_prices_is_closed_to_a_plain_member(): void
    {
        $employee = $this->member(['shipments.view_own']);
        $this->api($employee)->getJson('/api/modules/quote?keys[]='.self::PRICED)->assertForbidden();
        $this->api($employee)->getJson('/api/modules/'.self::PRICED.'/deactivation-preview')->assertForbidden();
        $this->api($employee)->getJson('/api/modules/'.self::PRICED.'/activation-preview')->assertForbidden();
        $this->api($employee)->getJson('/api/modules/'.self::PRICED.'/settings')->assertForbidden();
        $this->api($employee)->getJson('/api/billing/overview')->assertForbidden();
        $this->api($employee)->getJson('/api/billing/subscription')->assertForbidden();
        // and the configuration audience (modules.manage) does get a priced quote
        $this->api($this->member(['modules.manage']))->getJson('/api/modules/quote?keys[]='.self::PRICED)->assertOk()->assertJsonPath('quote_hash', fn ($h) => is_string($h));
    }

    // ── CF2 ─────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_every_company_addon_declares_its_commercial_status_explicitly(): void
    {
        $undeclared = [];
        foreach (ModuleRegistry::definitions() as $key => $m) {
            if ($m->scope === 'company' && $m->type === 'addon' && $m->commercialStatus === null) {
                $undeclared[] = $key;
            }
        }
        $this->assertSame([], $undeclared, 'Company add-ons without an explicit commercialStatus : '.implode(', ', $undeclared));
        $this->assertSame('preview', ModuleCommercialPolicy::statusFor('workforce_discipline'));
        $this->assertSame('preview', ModuleCommercialPolicy::statusFor('workforce_incidents'), 'architect rule : no price, no quote path → not purchasable');
        foreach (['workforce', 'workforce_leave', 'workforce_planning', 'workforce_documents', 'workforce_referral',
            'workforce_contract', 'workforce_signature', 'workforce_payroll', 'logistics_shipments'] as $k) {
            $this->assertSame('available', ModuleCommercialPolicy::statusFor($k), "$k explicitly qualified");
        }
    }

    public function test_an_addon_without_declaration_is_not_sellable_fail_safe(): void
    {
        $ref = new \ReflectionProperty(ModuleRegistry::class, 'cache');
        $defs = ModuleRegistry::definitions();
        $defs['comfix_unqualified'] = new ModuleManifest(key: 'comfix_unqualified', name: 'X', description: 'X', surface: 'operations', sortOrder: 999,
            capabilities: new Capabilities(navItems: [], routeNames: ['x']), permissions: [], bundles: [], scope: 'company', type: 'addon');
        $ref->setValue(null, $defs);
        try {
            Model::unguard();
            PlatformModule::create(['key' => 'comfix_unqualified', 'name' => 'X', 'is_enabled_globally' => true, 'is_listed' => true, 'is_sellable' => true,
                'addon_pricing' => ['pricing_model' => 'flat', 'pricing_metric' => 'none', 'pricing_params' => ['price_monthly' => 9]]]);
            Model::reguard();
            $this->assertSame(ModuleCommercialPolicy::UNQUALIFIED, ModuleCommercialPolicy::statusFor('comfix_unqualified'));
            $this->assertSame('not_commercialisable', ModuleCommercialPolicy::blockReason($this->company, 'comfix_unqualified'), 'listed, sellable and priced : still not sold');
            $this->assertFalse(ModuleCommercialPolicy::presentable('comfix_unqualified', 'logistique'));
            $this->assertSame('not_commercialisable', ModuleCommercialPolicy::activationRefusal($this->company, 'comfix_unqualified'));
            // core / platform modules are not objects of sale : unchanged
            $this->assertSame('available', ModuleCommercialPolicy::statusFor('core.members'));
        } finally {
            ModuleRegistry::clearCache();
        }
    }

    public function test_discipline_is_never_offered_quoted_activated_scheduled_or_paid_by_a_company_without_it(): void
    {
        $key = 'workforce_discipline';
        $this->assertSame('not_commercialisable', ModuleCommercialPolicy::blockReason($this->company, $key));
        $this->assertNull($this->entry($this->catalogue($this->owner), $key), 'not exposed to a company that does not hold it (ADR-818)');

        // without a price : self-service activation refused as such
        $this->api($this->owner)->putJson("/api/modules/$key/enable")->assertStatus(422)->assertJsonPath('reason', 'not_commercialisable');
        $this->api($this->owner)->getJson("/api/modules/quote?keys[]=$key")->assertStatus(422)->assertJsonPath('reason', 'not_commercialisable');
        $this->api($this->owner)->postJson("/api/modules/$key/schedule-activation", ['effective_at' => now()->addWeek()->toDateString()])
            ->assertStatus(422)->assertJsonPath('reason', 'not_commercialisable');

        // even if Platform puts a price on it : nothing is sold, quoted or paid
        PlatformModule::where('key', $key)->update(['is_listed' => true, 'is_sellable' => true,
            'addon_pricing' => json_encode(['pricing_model' => 'flat', 'pricing_metric' => 'none', 'pricing_params' => ['price_monthly' => 49]])]);
        $this->assertSame('not_commercialisable', ModuleCommercialPolicy::blockReason($this->company, $key));
        $this->api($this->owner)->putJson("/api/modules/$key/enable")->assertStatus(422)->assertJsonPath('reason', 'not_commercialisable');
        $this->api($this->owner)->getJson("/api/modules/quote?keys[]=$key")->assertStatus(422)->assertJsonPath('reason', 'not_commercialisable');
        $this->api($this->owner)->postJson("/api/modules/$key/settle", ['quote_hash' => str_repeat('a', 64)])
            ->assertStatus(422)->assertJsonPath('reason', 'not_commercialisable');
        $this->assertFalse(ModuleGate::isActive($this->company, $key));
        $this->assertSame(0, CompanyAddonSubscription::where('company_id', $this->company->id)->where('module_key', $key)->count(), 'nothing contracted');
        $this->assertDatabaseMissing('billing_spend_intents', ['company_id' => $this->company->id]);
    }

    public function test_a_company_that_already_holds_discipline_keeps_it(): void
    {
        $key = 'workforce_discipline';
        // historical holder : granted before (Platform, through the activity profile) and activated
        Jobdomain::where('key', 'logistique')->update(['default_modules' => ['workforce', 'workforce_planning', 'logistics_shipments', 'workforce_incidents', $key]]);
        $this->company->refresh();
        foreach (['workforce', 'workforce_incidents', $key] as $k) {
            $this->assertTrue(ModuleActivationEngine::enable($this->company, $k)['success'], "$k : a Platform grant is a right of use, not a sale");
        }
        $this->assertTrue(ModuleGate::isActive($this->company, $key));

        // the right of use stays : active, listed, without any price or purchase
        $entry = $this->entry($this->catalogue($this->owner), $key);
        $this->assertNotNull($entry, 'a holder keeps seeing its module');
        $this->assertTrue($entry['is_active']);
        $this->assertSame('preview', $entry['commercial_status']);
        $this->assertNull($entry['addon_pricing']);
        $this->assertFalse($entry['purchasable']);
        $this->assertNull($entry['purchase_mode']);

        // deactivated then reactivated by the holder : its historical right, never a purchase
        $this->assertTrue(ModuleActivationEngine::disable($this->company, $key)['success']);
        $this->assertNull(ModuleCommercialPolicy::activationRefusal($this->company, $key));
        $this->api($this->owner)->putJson("/api/modules/$key/enable")->assertOk();
        $this->assertTrue(ModuleGate::isActive($this->company->fresh(), $key));
    }

    public function test_a_historical_holder_without_activity_grant_keeps_its_activation(): void
    {
        $key = 'workforce_discipline';
        // a company activated before the module was declared « preview » (row + activation reason) and not granted by its profile
        CompanyModule::create(['company_id' => $this->company->id, 'module_key' => $key, 'is_enabled_for_company' => true]);
        $this->assertTrue(ModuleCommercialPolicy::holdsRight($this->company, $key));
        $this->assertNull(ModuleCommercialPolicy::activationRefusal($this->company, $key), 'never refused as a sale : it already has it');
        $this->assertNotNull($this->entry($this->catalogue($this->owner), $key), 'still listed for its holder');
    }

    public function test_a_reconciliation_row_is_not_a_right_of_use(): void
    {
        $key = 'workforce_discipline';
        // system:sync (ReconcileModuleEntitlementsCommand) writes an INACTIVE row for every module : never a right
        CompanyModule::create(['company_id' => $this->company->id, 'module_key' => $key, 'is_enabled_for_company' => false]);
        $this->assertFalse(ModuleCommercialPolicy::holdsRight($this->company, $key));
        $this->assertSame('not_commercialisable', ModuleCommercialPolicy::activationRefusal($this->company, $key));
        $this->api($this->owner)->putJson("/api/modules/$key/enable")->assertStatus(422)->assertJsonPath('reason', 'not_commercialisable');
        $this->assertNull($this->entry($this->catalogue($this->owner), $key));
    }

    // ── Tenant Guardian round : R2 (dependencies), R3 (holders stay listed), R4 (Platform creation), Incidents ──────────

    private function grantByActivity(array $extra): void
    {
        Jobdomain::where('key', 'logistique')->update(['default_modules' => array_merge(['workforce', 'workforce_planning', 'logistics_shipments'], $extra)]);
        $this->company->refresh();
    }

    public function test_a_non_sellable_requirement_not_held_refuses_the_whole_activation_quote_and_payment(): void
    {
        // a sellable, priced add-on requiring a « preview » module the company does not hold
        $ref = new \ReflectionProperty(ModuleRegistry::class, 'cache');
        $defs = ModuleRegistry::definitions();
        $defs['comfix_needs_tracking'] = new ModuleManifest(key: 'comfix_needs_tracking', name: 'Needs tracking', description: 'X', surface: 'operations',
            sortOrder: 999, capabilities: new Capabilities(navItems: [], routeNames: ['x']), permissions: [], bundles: [], scope: 'company', type: 'addon',
            requires: ['logistics_tracking'], commercialStatus: 'available');
        $ref->setValue(null, $defs);
        try {
            Model::unguard();
            PlatformModule::create(['key' => 'comfix_needs_tracking', 'name' => 'Needs tracking', 'is_enabled_globally' => true, 'is_listed' => true, 'is_sellable' => true,
                'addon_pricing' => ['pricing_model' => 'flat', 'pricing_metric' => 'none', 'pricing_params' => ['price_monthly' => 9]]]);
            Model::reguard();
            $this->assertSame(['reason' => 'dependency_not_commercialisable', 'module' => 'logistics_tracking'], ModuleCommercialPolicy::saleRefusal($this->company, 'comfix_needs_tracking'));
            $r = ModuleActivationEngine::enable($this->company, 'comfix_needs_tracking');
            $this->assertFalse($r['success']);
            $this->assertSame('dependency_not_commercialisable', $r['data']['reason']);
            $this->assertSame(['logistics_tracking'], $r['data']['missing']);
            $this->api($this->owner)->getJson('/api/modules/quote?keys[]=comfix_needs_tracking')->assertStatus(422)->assertJsonPath('reason', 'dependency_not_commercialisable');
            $this->api($this->owner)->postJson('/api/modules/comfix_needs_tracking/settle', ['quote_hash' => str_repeat('a', 64)])
                ->assertStatus(422)->assertJsonPath('reason', 'dependency_not_commercialisable');
            $this->assertFalse(ModuleGate::isActive($this->company, 'logistics_tracking'), 'the requirement was never activated');
            $this->assertDatabaseMissing('billing_spend_intents', ['company_id' => $this->company->id]);
        } finally {
            ModuleRegistry::clearCache();
        }
    }

    public function test_current_sellable_pairs_still_activate_with_their_requirements(): void
    {
        foreach (['workforce_leave', 'workforce_payroll', 'workforce_contract', 'workforce_signature', 'workforce_planning', 'workforce_documents'] as $k) {
            $this->assertNull(ModuleCommercialPolicy::saleRefusal($this->company, $k), "$k and its requirements are sellable");
        }
        $this->api($this->owner)->getJson('/api/modules/quote?keys[]=workforce_payroll')->assertOk();
    }

    public function test_discipline_holder_through_activity_keeps_incidents_as_dependency_disable_and_re_enable(): void
    {
        // Platform grant of Discipline ONLY : Incidents comes as its dependency (jobdomain_dependency)
        $this->grantByActivity(['workforce_discipline']);
        $this->assertTrue(ModuleCommercialPolicy::holdsRight($this->company, 'workforce_incidents'), 'the dependency of a granted module is a right');
        $this->assertNull(ModuleCommercialPolicy::saleRefusal($this->company, 'workforce_discipline'));
        $this->assertTrue(ModuleActivationEngine::enable($this->company, 'workforce')['success']);
        $this->api($this->owner)->putJson('/api/modules/workforce_discipline/enable')->assertOk();
        $this->assertTrue(ModuleGate::isActive($this->company, 'workforce_discipline'));
        $this->assertTrue(ModuleGate::isActive($this->company, 'workforce_incidents'), 'Incidents activated as its requirement');

        // disabled : still listed, re-activatable (put back in service), never priced
        $this->assertTrue(ModuleActivationEngine::disable($this->company, 'workforce_discipline')['success']);
        $entry = $this->entry($this->catalogue($this->owner), 'workforce_discipline');
        $this->assertNotNull($entry, 'R3 : a holder keeps seeing its module after disabling it');
        $this->assertTrue($entry['reactivatable']);
        $this->assertFalse($entry['is_active']);
        $this->assertNull($entry['addon_pricing']);
        $this->api($this->owner)->getJson('/api/modules/quote?keys[]=workforce_discipline')->assertOk()->assertJsonPath('total', 0);
        $this->api($this->owner)->getJson('/api/modules/workforce_discipline/activation-preview')->assertOk()->assertJsonPath('can_activate', true);
        $this->api($this->owner)->putJson('/api/modules/workforce_discipline/enable')->assertOk();
        $this->assertTrue(ModuleGate::isActive($this->company->fresh(), 'workforce_incidents'));
    }

    public function test_incidents_holder_directly_keeps_it_re_enables_and_schedules(): void
    {
        $this->grantByActivity(['workforce_incidents']);
        $this->assertTrue(ModuleActivationEngine::enable($this->company, 'workforce')['success']);
        $this->api($this->owner)->putJson('/api/modules/workforce_incidents/enable')->assertOk();
        $entry = $this->entry($this->catalogue($this->owner), 'workforce_incidents');
        $this->assertTrue($entry['is_active']);
        $this->assertSame('preview', $entry['commercial_status']);
        $this->assertFalse($entry['reactivatable'], 'active : nothing to put back');

        $this->assertTrue(ModuleActivationEngine::disable($this->company, 'workforce_incidents')['success']);
        $this->assertTrue($this->entry($this->catalogue($this->owner), 'workforce_incidents')['reactivatable']);
        // scheduled activation of a held module : accepted (no price, no consent needed)
        $this->api($this->owner)->postJson('/api/modules/workforce_incidents/schedule-activation', ['effective_at' => now()->addWeek()->toDateString()])->assertOk();
        $this->api($this->owner)->postJson('/api/modules/workforce_incidents/lifecycle/cancel')->assertOk();
        $this->api($this->owner)->putJson('/api/modules/workforce_incidents/enable')->assertOk();
        $this->assertTrue(ModuleGate::isActive($this->company->fresh(), 'workforce_incidents'));
    }

    public function test_a_priced_module_off_sale_the_company_has_is_listed_but_never_put_back_in_service(): void
    {
        // ADR-732 unchanged : a price on a module off sale never sells it again, even to a company that had it
        CompanyModule::create(['company_id' => $this->company->id, 'module_key' => 'logistics_fleet', 'is_enabled_for_company' => true]);
        $entry = $this->entry($this->catalogue($this->owner), 'logistics_fleet');
        $this->assertNotNull($entry, 'still listed (its holder sees it)');
        $this->assertFalse($entry['is_active']);
        $this->assertFalse($entry['reactivatable']);
        $this->assertNull($entry['addon_pricing']);
        $this->api($this->owner)->putJson('/api/modules/logistics_fleet/enable')->assertStatus(422)->assertJsonPath('reason', 'not_commercialisable');
    }

    public function test_incidents_is_not_offered_to_a_company_without_any_right(): void
    {
        $this->assertNull($this->entry($this->catalogue($this->owner), 'workforce_incidents'));
        $this->api($this->owner)->getJson('/api/modules/workforce_incidents/activation-preview')->assertOk()
            ->assertJsonPath('can_activate', false)->assertJsonPath('blocked.0.reason', 'not_commercialisable');
        $this->api($this->owner)->putJson('/api/modules/workforce_incidents/enable')->assertStatus(422)->assertJsonPath('reason', 'not_commercialisable');
        $this->api($this->owner)->getJson('/api/modules/quote?keys[]=workforce_incidents')->assertStatus(422)->assertJsonPath('reason', 'not_commercialisable');
    }

    public function test_platform_company_creation_uses_the_single_commercial_authority(): void
    {
        $classes = fn () => collect(\App\Modules\Platform\Companies\Creation\PlatformCompanyCreationCatalog::modules('logistique', 'business'))->pluck('class', 'key');
        $c = $classes();
        $this->assertSame('unavailable', $c['logistics_tracking'], 'priced preview');
        $this->assertSame('unavailable', $c['workforce_discipline']);
        $this->assertSame('unavailable', $c['workforce_incidents']);
        $this->assertSame('option', $c['workforce_leave'], 'sellable priced add-on');

        // an undeclared add-on (fail-safe), even unpriced : the shared authority refuses it
        $ref = new \ReflectionProperty(ModuleRegistry::class, 'cache');
        $defs = ModuleRegistry::definitions();
        $defs['comfix_unqualified'] = new ModuleManifest(key: 'comfix_unqualified', name: 'X', description: 'X', surface: 'operations', sortOrder: 999,
            capabilities: new Capabilities(navItems: [], routeNames: ['x']), permissions: [], bundles: [], scope: 'company', type: 'addon');
        $ref->setValue(null, $defs);
        try {
            Model::unguard();
            PlatformModule::create(['key' => 'comfix_unqualified', 'name' => 'X', 'is_enabled_globally' => true]);
            Model::reguard();
            $this->assertSame('unavailable', $classes()['comfix_unqualified']);
        } finally {
            ModuleRegistry::clearCache();
        }
    }

    // ── « non commercialisable ≠ non utilisable » : a module off sale granted by the activity profile, REAL seeded prices ──

    private function profileGrants(array $modules): void
    {
        // the activity profile (Platform) grants these modules ; prices stay the seeded ones (Workforce per_seat)
        Jobdomain::where('key', 'logistique')->update(['default_modules' => array_merge(['logistics_shipments', 'workforce'], $modules)]);
        $this->assertSame('per_seat', PlatformModule::where('key', 'workforce')->value('addon_pricing')['pricing_model'], 'real seeded price');
    }

    /** Workforce held actively, as after a purchase (row + direct reason) : the source does not matter. */
    private function holdWorkforce(Company $c): void
    {
        CompanyModule::updateOrCreate(['company_id' => $c->id, 'module_key' => 'workforce'], ['is_enabled_for_company' => true]);
        \App\Core\Modules\CompanyModuleActivationReason::firstOrCreate(['company_id' => $c->id, 'module_key' => 'workforce',
            'reason' => \App\Core\Modules\CompanyModuleActivationReason::REASON_DIRECT, 'source_module_key' => null]);
    }

    private function newCompany(): array
    {
        Model::unguard();
        $new = Company::create(['name' => 'New Co', 'slug' => 'comfix-new-'.uniqid(), 'plan_key' => 'business', 'jobdomain_key' => 'logistique', 'market_key' => 'FR']);
        Model::reguard();
        $owner = User::factory()->create();
        $new->memberships()->create(['user_id' => $owner->id, 'role' => 'owner']);

        return [$new->fresh(), $owner];
    }

    /** Registers a delivered, unpriced company add-on granted by the profile (restored by ModuleRegistry::clearCache()). */
    private function fakeAddon(string $key, ?string $status, array $requires = []): void
    {
        $ref = new \ReflectionProperty(ModuleRegistry::class, 'cache');
        $defs = ModuleRegistry::definitions();
        $defs[$key] = new ModuleManifest(key: $key, name: $key, description: 'X', surface: 'operations', sortOrder: 999,
            capabilities: new Capabilities(navItems: [], routeNames: ['x']), permissions: [], bundles: [], scope: 'company', type: 'addon',
            requires: $requires, commercialStatus: $status);
        $ref->setValue(null, $defs);
        Model::unguard();
        PlatformModule::create(['key' => $key, 'name' => $key, 'is_enabled_globally' => true]);
        Model::reguard();
    }

    public function test_creation_with_real_prices_activates_granted_preview_modules_only_over_the_workforce_held(): void
    {
        $this->profileGrants(['workforce_incidents', 'workforce_discipline']);
        // plan level (catalogue, preview) : Workforce is a priced option → never activated by the grant alone
        $classes = collect(\App\Core\Jobdomains\Modernization\VersionedCompanyInitializer::classifyModules(
            ['workforce_incidents', 'workforce_discipline', 'logistics_tracking'], 'logistique', 'business'))->keyBy('key');
        $this->assertFalse($classes['workforce_incidents']['activated_at_creation']);
        $this->assertFalse($classes['logistics_tracking']['activated_at_creation'], 'a priced module off sale is never given');
        $c = collect(\App\Modules\Platform\Companies\Creation\PlatformCompanyCreationCatalog::modules('logistique', 'business'))->pluck('class', 'key');
        $this->assertSame('with_dependency', $c['workforce_incidents'], 'usable, with Workforce');
        $this->assertSame('option', $c['workforce'], 'Workforce stays a paid option');

        // a new company that does not hold Workforce : nothing activated, nothing bought by cascade
        [$new, $owner] = $this->newCompany();
        $out = \App\Core\Jobdomains\Modernization\VersionedCompanyInitializer::initializeNew($new, 'logistique', ['rbac' => ['owner']], $owner->id);
        foreach (['workforce', 'workforce_incidents', 'workforce_discipline'] as $k) {
            $this->assertNotContains($k, $out['modules']['activated']);
            $this->assertFalse(ModuleGate::isActive($new->fresh(), $k), $k);
        }
        $this->assertSame(0, CompanyAddonSubscription::where('company_id', $new->id)->count(), 'no purchase');

        $this->assertSame([], \App\Core\Modules\ProfileGrantedModules::activateAtCreation($new->fresh()), 'Workforce not chosen');

        // the Workforce chosen at creation (switched on right after the initialisation) : the granted preview modules follow
        $this->holdWorkforce($new);
        $this->assertEqualsCanonicalizing(['workforce_incidents', 'workforce_discipline'], \App\Core\Modules\ProfileGrantedModules::activateAtCreation($new->fresh()));
        $this->assertTrue(ModuleGate::isActive($new->fresh(), 'workforce_incidents'));
        $this->assertTrue(ModuleGate::isActive($new->fresh(), 'workforce_discipline'));
        $this->assertSame(0, CompanyAddonSubscription::where('company_id', $new->id)->count(), 'no purchase');
    }

    public function test_activate_included_command_switches_on_incidents_only_once_workforce_is_held(): void
    {
        $this->profileGrants(['workforce_incidents']);
        $c = $this->company->fresh();
        $subs = CompanyAddonSubscription::where('company_id', $c->id)->count();
        $this->assertNotContains('workforce_incidents', \App\Console\Commands\ActivateIncludedModulesCommand::candidates($c), 'Workforce not held');
        $this->assertNotContains('workforce', \App\Console\Commands\ActivateIncludedModulesCommand::candidates($c), 'a paid option is never given');
        $this->artisan('modules:activate-included', ['--company' => $c->id, '--apply' => true])->assertExitCode(0);
        $this->assertFalse(ModuleGate::isActive($c->fresh(), 'workforce'), 'nothing bought by cascade');
        $this->assertFalse(ModuleGate::isActive($c->fresh(), 'workforce_incidents'));

        $this->holdWorkforce($c);
        $this->assertContains('workforce_incidents', \App\Console\Commands\ActivateIncludedModulesCommand::candidates($c->fresh()));
        $this->artisan('modules:activate-included', ['--company' => $c->id, '--apply' => true])->assertExitCode(0);
        $this->assertTrue(ModuleGate::isActive($c->fresh(), 'workforce_incidents'));
        $this->assertNotContains('workforce_incidents', \App\Console\Commands\ActivateIncludedModulesCommand::candidates($c->fresh()), 'idempotent');
        $this->assertNotContains('workforce_discipline', \App\Console\Commands\ActivateIncludedModulesCommand::candidates($c->fresh()), 'not granted');
        $this->assertSame($subs, CompanyAddonSubscription::where('company_id', $c->id)->count(), 'no purchase');
    }

    public function test_activate_included_command_never_switches_back_on_a_requirement_the_admin_turned_off(): void
    {
        // R1 with the real catalogue : Workforce disabled with cascade → Incidents and Workforce stay off
        $this->profileGrants(['workforce_incidents']);
        $c = $this->company->fresh();
        $this->holdWorkforce($c);
        ModuleActivationEngine::disable($c, 'workforce', true);
        $this->assertFalse(ModuleGate::isActive($c->fresh(), 'workforce'));
        $this->assertSame([], array_intersect(['workforce', 'workforce_incidents'], \App\Console\Commands\ActivateIncludedModulesCommand::candidates($c->fresh())));
        $this->artisan('modules:activate-included', ['--company' => $c->id, '--apply' => true])->assertExitCode(0);
        $this->assertFalse(ModuleGate::isActive($c->fresh(), 'workforce'));
        $this->assertFalse(ModuleGate::isActive($c->fresh(), 'workforce_incidents'));

        // the same with a requirement INCLUDED in the plan (Shipments, unpriced) : switched off by the admin → never back on
        try {
            $this->fakeAddon('comfix_preview_child', 'preview', ['logistics_shipments']);
            Jobdomain::where('key', 'logistique')->update(['default_modules' => ['logistics_shipments', 'comfix_preview_child']]);
            $this->holdWorkforce($c);
            CompanyModule::updateOrCreate(['company_id' => $c->id, 'module_key' => 'logistics_shipments'], ['is_enabled_for_company' => true]);
            \App\Core\Modules\CompanyModuleActivationReason::firstOrCreate(['company_id' => $c->id, 'module_key' => 'logistics_shipments',
                'reason' => \App\Core\Modules\CompanyModuleActivationReason::REASON_DIRECT, 'source_module_key' => null]);
            $this->assertTrue(ModuleActivationEngine::disable($c->fresh(), 'logistics_shipments', true)['success'] ?? false, 'the admin switches Shipments off');
            $this->assertFalse(ModuleGate::isActive($c->fresh(), 'logistics_shipments'));
            $this->assertSame('requirement_switched_off', \App\Core\Modules\ModuleDependencyResolver::companyUsageStatus($c->fresh(), 'comfix_preview_child'));
            $this->artisan('modules:activate-included', ['--company' => $c->id, '--apply' => true])->assertExitCode(0);
            $this->assertFalse(ModuleGate::isActive($c->fresh(), 'logistics_shipments'));
            $this->assertFalse(ModuleGate::isActive($c->fresh(), 'comfix_preview_child'));
        } finally {
            ModuleRegistry::clearCache();
        }
    }

    public function test_only_preview_is_usable_off_sale_never_deprecated_nor_unqualified(): void
    {
        $c = $this->company->fresh();
        try {
            $this->fakeAddon('comfix_preview', 'preview');
            $this->fakeAddon('comfix_deprecated', 'deprecated');
            $this->fakeAddon('comfix_unqualified2', null);
            Jobdomain::where('key', 'logistique')->update(['default_modules' => ['logistics_shipments', 'comfix_preview', 'comfix_deprecated', 'comfix_unqualified2']]);
            $candidates = \App\Console\Commands\ActivateIncludedModulesCommand::candidates($c);
            $this->assertContains('comfix_preview', $candidates, 'control : unpriced preview granted');
            $this->assertNotContains('comfix_deprecated', $candidates);
            $this->assertNotContains('comfix_unqualified2', $candidates);
            $this->assertSame('not_on_sale', \App\Core\Modules\ModuleDependencyResolver::usageStatus('comfix_deprecated', 'business'));
            $this->assertSame('not_on_sale', \App\Core\Modules\ModuleDependencyResolver::usageStatus('comfix_unqualified2', 'business'));
        } finally {
            ModuleRegistry::clearCache();
        }
    }

    public function test_a_granted_preview_module_with_a_price_is_never_usable_nor_activated(): void
    {
        // R4 : the priced off-sale branch alone — Incidents granted by the profile, Workforce held, but Incidents priced
        $this->profileGrants(['workforce_incidents']);
        $c = $this->company->fresh();
        $this->holdWorkforce($c);
        $this->assertContains('workforce_incidents', \App\Console\Commands\ActivateIncludedModulesCommand::candidates($c->fresh()), 'control');
        PlatformModule::where('key', 'workforce_incidents')->update(['addon_pricing' => json_encode(['pricing_model' => 'flat', 'pricing_params' => ['price_monthly' => 9]])]);
        $this->assertSame('not_on_sale', \App\Core\Modules\ModuleDependencyResolver::usageStatus('workforce_incidents', 'business'));
        $this->assertSame('not_on_sale', \App\Core\Modules\ModuleDependencyResolver::companyUsageStatus($c->fresh(), 'workforce_incidents'));
        $this->assertNotContains('workforce_incidents', \App\Console\Commands\ActivateIncludedModulesCommand::candidates($c->fresh()));
        $this->artisan('modules:activate-included', ['--company' => $c->id, '--apply' => true])->assertExitCode(0);
        $this->assertFalse(ModuleGate::isActive($c->fresh(), 'workforce_incidents'));
    }

    // ── round 5 : the right of use follows the acquisition of the requirement, without the command ───────────────────────

    private function buyWorkforce(): void
    {
        $r = $this->api($this->owner)->putJson('/api/modules/workforce/enable');
        if ($r->status() === 409) { // a strict consent : the quote accepted, as the UI does
            $hash = $this->api($this->owner)->getJson('/api/modules/quote?keys[]=workforce')->assertOk()->json('quote_hash');
            $r = $this->api($this->owner)->putJson('/api/modules/workforce/enable', ['quote_hash' => $hash]);
        }
        $r->assertOk();
    }

    public function test_buying_workforce_through_the_company_endpoint_switches_on_the_granted_preview_modules_at_once(): void
    {
        $this->profileGrants(['workforce_incidents', 'workforce_discipline']);
        $c = $this->company->fresh();
        $this->assertFalse(ModuleGate::isActive($c, 'workforce_incidents'));

        $this->buyWorkforce();
        $c = $c->fresh();
        $this->assertTrue(ModuleGate::isActive($c, 'workforce'));
        $this->assertTrue(ModuleGate::isActive($c, 'workforce_incidents'), 'no command run');
        $this->assertTrue(ModuleGate::isActive($c, 'workforce_discipline'), 'Incidents, then Discipline');
        $this->assertSame([], array_intersect(['workforce_incidents', 'workforce_discipline'], \App\Console\Commands\ActivateIncludedModulesCommand::candidates($c)), 'nothing left for the command');
        $this->assertSame(0, CompanyAddonSubscription::where('company_id', $c->id)->whereIn('module_key', ['workforce_incidents', 'workforce_discipline'])->count(), 'never sold');

        // deactivating Workforce : the granted modules follow the existing cascade.
        // INTEG-COMFIX-BILLSEAT : Workforce is now a per-seat add-on paid ahead (BILL-SEAT-01), so its deactivation — and the
        // cascade the admin confirmed — takes effect at the END OF THE PERIOD (ChatGPT rule) : until then the dependents stay
        // operational ; afterwards all three are switched off (data, configuration and rights kept : IntegComfixBillseatTest).
        $r = $this->api($this->owner)->putJson('/api/modules/workforce/disable', ['cascade' => true])->assertOk();
        $this->assertEqualsCanonicalizing(['workforce_incidents', 'workforce_discipline'], $r->json('scheduled.dependents'));
        $this->assertTrue((bool) $r->json('scheduled.cascade'));
        foreach (['workforce', 'workforce_incidents', 'workforce_discipline'] as $k) {
            $this->assertTrue(ModuleGate::isActive($c->fresh(), $k), "{$k} operational until the deactivation takes effect");
        }
        $this->travelTo(\App\Core\Modules\ModuleLifecycle::pending($c, 'workforce')->effective_at->addMinute());
        \App\Core\Modules\ModuleLifecycle::executeDue($c->id);
        foreach (['workforce', 'workforce_incidents', 'workforce_discipline'] as $k) {
            $this->assertFalse(ModuleGate::isActive($c->fresh(), $k), $k);
        }
    }

    public function test_re_enabling_workforce_never_switches_back_on_incidents_the_admin_switched_off(): void
    {
        $this->profileGrants(['workforce_incidents']);
        $this->buyWorkforce();
        $this->assertTrue(ModuleGate::isActive($this->company->fresh(), 'workforce_incidents'));
        $this->api($this->owner)->putJson('/api/modules/workforce_incidents/disable')->assertOk(); // the admin's decision
        $this->assertFalse(ModuleGate::isActive($this->company->fresh(), 'workforce_incidents'));

        $this->api($this->owner)->putJson('/api/modules/workforce/disable', ['cascade' => true])->assertOk();
        $this->buyWorkforce();
        $c = $this->company->fresh();
        $this->assertTrue(ModuleGate::isActive($c, 'workforce'));
        $this->assertFalse(ModuleGate::isActive($c, 'workforce_incidents'), 'the false row is respected');
    }

    public function test_the_listener_is_idempotent_and_ignores_modules_nothing_usable_depends_on(): void
    {
        $this->profileGrants(['workforce_incidents']);
        $c = $this->company->fresh();
        $this->holdWorkforce($c);
        $this->assertSame([], \App\Core\Modules\ProfileGrantedModules::onModuleEnabled(new \App\Core\Events\ModuleEnabled($c, 'logistics_shipments')), 'unrelated module');
        $this->assertSame(['workforce_incidents'], \App\Core\Modules\ProfileGrantedModules::onModuleEnabled(new \App\Core\Events\ModuleEnabled($c->fresh(), 'workforce')));
        $this->assertSame([], \App\Core\Modules\ProfileGrantedModules::onModuleEnabled(new \App\Core\Events\ModuleEnabled($c->fresh(), 'workforce')), 'idempotent');
    }

    // ── round 6 : the free cascade never cancels the billing of the requirement (F1) ; a requirement ending is not held (F2)

    public function test_a_failing_free_dependent_never_cancels_the_billing_of_the_requirement(): void
    {
        $this->profileGrants(['workforce_incidents']);
        PlatformModule::where('key', 'workforce')->update(['addon_pricing' => json_encode(['pricing_model' => 'flat', 'pricing_metric' => 'none', 'pricing_params' => ['price_monthly' => 29]])]);
        $c = $this->company->fresh();
        $billedWhenTheDependentStarted = null;
        \Illuminate\Support\Facades\Event::listen(\App\Core\Events\ModuleEnabled::class, function ($e) use (&$billedWhenTheDependentStarted, $c) {
            if ($e->moduleKey === 'workforce_incidents') {
                $billedWhenTheDependentStarted = CompanyAddonSubscription::where('company_id', $c->id)->where('module_key', 'workforce')->exists();
                throw new \RuntimeException('a dependent listener fails');
            }
        });

        // the paths without an outer transaction (company invoice/deferred enable, Platform enable) call the engine directly
        $result = ModuleActivationEngine::enable($c, 'workforce');

        $this->assertTrue($result['success'], 'the acquisition completes');
        $this->assertTrue(ModuleGate::isActive($c->fresh(), 'workforce'));
        $this->assertSame(1, CompanyAddonSubscription::where('company_id', $c->id)->where('module_key', 'workforce')->whereNull('deactivated_at')->count(), 'Workforce billed');
        $this->assertTrue($billedWhenTheDependentStarted, 'billing runs BEFORE the free cascade (listener order)');
        $this->assertSame(0, CompanyAddonSubscription::where('company_id', $c->id)->where('module_key', 'workforce_incidents')->count(), 'the free dependent is never sold');
    }

    public function test_a_requirement_whose_deactivation_is_scheduled_is_not_held(): void
    {
        $this->profileGrants(['workforce_incidents']);
        $c = $this->company->fresh();
        $this->holdWorkforce($c);
        \App\Core\Modules\ModuleLifecycleIntent::create(['company_id' => $c->id, 'module_key' => 'workforce', 'action' => \App\Core\Modules\ModuleLifecycleIntent::DEACTIVATE,
            'timing' => \App\Core\Modules\ModuleLifecycleIntent::END_OF_PERIOD, 'effective_at' => now()->addDays(10), 'cascade' => false, 'dependents' => [],
            'status' => \App\Core\Modules\ModuleLifecycleIntent::SCHEDULED]);
        $this->assertNotNull(\App\Core\Modules\ModuleLifecycle::pending($c, 'workforce'));

        $this->assertSame('requirement_ending', \App\Core\Modules\ModuleDependencyResolver::companyUsageStatus($c->fresh(), 'workforce_incidents'));
        $this->assertNotContains('workforce_incidents', \App\Console\Commands\ActivateIncludedModulesCommand::candidates($c->fresh()), 'command path');
        $this->assertSame([], \App\Core\Modules\ProfileGrantedModules::onModuleEnabled(new \App\Core\Events\ModuleEnabled($c->fresh(), 'workforce')), 'listener path');
        $this->assertFalse(ModuleGate::isActive($c->fresh(), 'workforce_incidents'));
    }

    // ── round 7 (N1) : a database failure inside an outer transaction is never swallowed ──────────────────────────────────

    public function test_a_concurrency_error_of_the_dependent_inside_an_outer_transaction_propagates(): void
    {
        $this->profileGrants(['workforce_incidents']);
        PlatformModule::where('key', 'workforce')->update(['addon_pricing' => json_encode(['pricing_model' => 'flat', 'pricing_metric' => 'none', 'pricing_params' => ['price_monthly' => 29]])]);
        $c = $this->company->fresh();
        \Illuminate\Support\Facades\Event::listen(\App\Core\Events\ModuleEnabled::class, function ($e) {
            if ($e->moduleKey === 'workforce_incidents') { // a deadlock : MySQL has rolled the whole outer transaction back
                throw new \Illuminate\Database\QueryException('mysql', 'update company_modules', [], new \PDOException('Deadlock found when trying to get lock', 40001));
            }
        });

        $thrown = null;
        try {
            \Illuminate\Support\Facades\DB::transaction(function () use ($c) { // e.g. SpendIntentFulfiller, signup, Platform creation
                ModuleActivationEngine::enable($c, 'workforce');
                \App\Core\Modules\CompanyModuleActivationReason::create(['company_id' => $c->id, 'module_key' => 'core.members',
                    'reason' => 'written_after', 'source_module_key' => null]); // what the caller writes afterwards
            });
        } catch (\PDOException|\Illuminate\Database\QueryException $e) { // Laravel turns it into a DeadlockException inside a transaction
            $thrown = $e;
        }

        $this->assertNotNull($thrown, 'propagated to the caller, never swallowed');
        $this->assertStringContainsString('Deadlock', $thrown->getMessage());
        // the caller stops : it never goes on to write (and commit) after a rolled-back activation. (The rollback itself is
        // MySQL's ; the in-memory test database does not roll back on a simulated deadlock, so only the propagation is asserted.)
        $this->assertSame(0, \App\Core\Modules\CompanyModuleActivationReason::where('company_id', $c->id)->where('reason', 'written_after')->count(), 'nothing written after it');
    }

    public function test_a_non_database_failure_of_the_dependent_is_still_swallowed_and_logged_accurately(): void
    {
        $this->profileGrants(['workforce_incidents']);
        PlatformModule::where('key', 'workforce')->update(['addon_pricing' => json_encode(['pricing_model' => 'flat', 'pricing_metric' => 'none', 'pricing_params' => ['price_monthly' => 29]])]);
        $c = $this->company->fresh();
        \Illuminate\Support\Facades\Event::listen(\App\Core\Events\ModuleEnabled::class, function ($e) {
            if ($e->moduleKey === 'workforce_incidents') {
                throw new \RuntimeException('a follow-up listener fails');
            }
        });
        \Illuminate\Support\Facades\Log::spy();

        $this->assertTrue(ModuleActivationEngine::enable($c, 'workforce')['success']);
        $this->assertSame(1, CompanyAddonSubscription::where('company_id', $c->id)->where('module_key', 'workforce')->count(), 'Workforce billed');
        // the engine had committed Incidents before its follow-up listener failed : logged as such
        $this->assertTrue(ModuleGate::isActive($c->fresh(), 'workforce_incidents'));
        \Illuminate\Support\Facades\Log::shouldHaveReceived('warning')->withArgs(fn ($msg, $ctx = []) => $msg === 'profile-granted module switched on, but a follow-up listener failed'
            && ($ctx['module_key'] ?? null) === 'workforce_incidents')->once();
    }
}
