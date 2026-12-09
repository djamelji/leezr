<?php

namespace Tests\Feature;

use App\Core\Billing\CompanyAddonSubscription;
use App\Core\Jobdomains\Jobdomain;
use App\Core\Models\Company;
use App\Core\Models\User;
use App\Core\Modules\CompanyModule;
use App\Core\Modules\ModuleRegistry;
use App\Core\Modules\PlatformModule;
use App\Modules\Platform\Companies\ReadModels\CompanyModuleExplanation;
use App\Platform\Models\PlatformPermission;
use App\Platform\Models\PlatformRole;
use App\Platform\Models\PlatformUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * ADR-962.40 (H5.2a) — Platform reads WHY a company sees each module from the company's own server resolution, plus the
 * activation decision and informative alerts. Nothing is mutated by reading ; the company's payload is unchanged.
 */
class Adr962H52CompanyModuleExplanationTest extends TestCase
{
    use RefreshDatabase;
    use \Tests\Support\EnsuresDefaultMarket;

    private Company $company;

    private const FLAT = ['pricing_model' => 'flat', 'pricing_metric' => 'none', 'pricing_params' => ['price_monthly' => 19]];

    protected function setUp(): void
    {
        parent::setUp();
        $this->ensureDefaultMarket();
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        ModuleRegistry::sync();
        Jobdomain::where('key', 'logistique')->update(['default_modules' => ['logistics_shipments', 'workforce']]);
        PlatformModule::whereIn('key', ['workforce', 'workforce_leave', 'workforce_documents'])->update(['addon_pricing' => self::FLAT, 'min_plan_override' => null]);
        $this->company = Company::create(['name' => 'Expl', 'slug' => 'expl-'.uniqid(), 'jobdomain_key' => 'logistique', 'plan_key' => 'business']);
        $this->company->memberships()->create(['user_id' => User::factory()->create()->id, 'role' => 'owner']);
    }

    protected function tearDown(): void
    {
        ModuleRegistry::clearCache();
        parent::tearDown();
    }

    private function explained(): array
    {
        return collect(CompanyModuleExplanation::forCompany($this->company->fresh()))->keyBy('key')->all();
    }

    private function enable(string $key): void
    {
        CompanyModule::withoutGlobalScopes()->updateOrCreate(['company_id' => $this->company->id, 'module_key' => $key], ['is_enabled_for_company' => true]);
    }

    private function subscribe(string $key): void
    {
        CompanyAddonSubscription::withoutGlobalScopes()->create(['company_id' => $this->company->id, 'module_key' => $key, 'interval' => 'monthly',
            'amount_cents' => 1900, 'currency' => 'EUR', 'activated_at' => now()]);
    }

    public function test_native_activity_and_never_decided(): void
    {
        $m = $this->explained();
        $this->assertSame('native', $m['core.members']['basis']);
        $this->assertSame([], $m['core.members']['alerts']);
        $this->assertSame('activity', $m['logistics_shipments']['basis']);
        $this->assertFalse($m['logistics_shipments']['has_activation_decision']);
        $this->assertContains('never_decided', $m['logistics_shipments']['alerts'], 'included by the activity, no decision recorded');

        $this->enable('logistics_shipments');
        $m = $this->explained();
        $this->assertTrue($m['logistics_shipments']['has_activation_decision']);
        $this->assertNotContains('never_decided', $m['logistics_shipments']['alerts']);
    }

    public function test_paid_option_states_and_paid_not_in_service(): void
    {
        $m = $this->explained();
        $this->assertSame('option', $m['workforce_documents']['basis'], 'on offer, not subscribed');
        $this->assertSame([], $m['workforce_documents']['alerts']);

        $this->subscribe('workforce_documents'); // written without activation (the BillingRecetteSeeder case)
        $m = $this->explained();
        $this->assertSame('subscribed', $m['workforce_documents']['basis']);
        $this->assertContains('paid_not_in_service', $m['workforce_documents']['alerts']);
        $this->assertSame(1900, $m['workforce_documents']['contracted_amount_cents']);
        $this->assertSame(0, CompanyModule::withoutGlobalScopes()->where('company_id', $this->company->id)->where('module_key', 'workforce_documents')->count(),
            'an alert never activates anything');
    }

    public function test_historical_right_shown_included_but_billed(): void
    {
        // a paid option of the activity is not granted by the activity (ADR-821)…
        $this->assertSame('option', $this->explained()['workforce']['basis']);

        // …unless already in service : the historical right, then « Inclus » for the company while a subscription bills it
        $this->enable('workforce');
        $this->subscribe('workforce');
        $m = $this->explained();
        $this->assertSame('historical', $m['workforce']['basis']);
        $this->assertSame('included', $m['workforce']['display_state']);
        $this->assertContains('included_but_billed', $m['workforce']['alerts']);
        $this->assertSame(1, CompanyAddonSubscription::withoutGlobalScopes()->where('company_id', $this->company->id)->count(), 'nothing cancelled');
    }

    public function test_platform_endpoint_explains_and_company_payload_is_unchanged(): void
    {
        $role = PlatformRole::create(['key' => 'r_'.uniqid(), 'name' => 'R']);
        $role->permissions()->sync(PlatformPermission::whereIn('key', ['view_companies'])->pluck('id')->all());
        $op = PlatformUser::create(['first_name' => 'P', 'last_name' => 'U', 'email' => uniqid().'@t.com', 'password' => 'P@ssw0rd!Strong']);
        $op->roles()->attach($role->id);

        $show = $this->actingAs($op, 'platform')->getJson("/api/platform/companies/{$this->company->id}")->assertOk();
        $this->assertSame(\App\Core\Jobdomains\Jobdomain::where('key', 'logistique')->value('label'), $show->json('company.jobdomain_label'), 'activity from jobdomain_key, not the legacy pivot');
        $mods = collect($show->json('modules'))->keyBy('key');
        $this->assertSame('activity', $mods['logistics_shipments']['basis']);
        $this->assertArrayHasKey('alerts', $mods['logistics_shipments']);

        $owner = $this->company->memberships()->first()->user;
        $company = collect($this->actingAs($owner, 'web')->withHeaders(['X-Company-Id' => $this->company->id])->getJson('/api/modules')->assertOk()->json('modules'));
        $this->assertNotEmpty($company);
        $this->assertArrayNotHasKey('basis', $company->first());
        $this->assertArrayNotHasKey('alerts', $company->first());
    }

    public function test_module_page_sale_state_puts_the_declared_status_first(): void
    {
        $detail = fn (string $k) => \App\Modules\Platform\Modules\ReadModels\PlatformModuleReadModel::detail($k)['module']['sale_state'];

        // « in preparation » with every switch on and a price : still not sellable (H5.2b)
        PlatformModule::where('key', 'logistics_fleet')->update(['is_listed' => true, 'is_sellable' => true, 'addon_pricing' => self::FLAT]);
        $this->assertSame('status_blocks', $detail('logistics_fleet'));

        PlatformModule::where('key', 'workforce_leave')->update(['is_listed' => true, 'is_sellable' => true]);
        $this->assertSame('sellable', $detail('workforce_leave'));
        PlatformModule::where('key', 'workforce_leave')->update(['is_sellable' => false]);
        $this->assertSame('switched_off', $detail('workforce_leave'));
        PlatformModule::where('key', 'workforce_leave')->update(['is_sellable' => true, 'addon_pricing' => null]);
        $this->assertSame('no_price', $detail('workforce_leave'));
        $this->assertSame('native', $detail('core.members'));
    }
}
