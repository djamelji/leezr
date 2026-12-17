<?php

namespace Tests\Feature;

use App\Core\Billing\CompanyAddonSubscription;
use App\Core\Jobdomains\Jobdomain;
use App\Core\Markets\Market;
use App\Core\Models\Company;
use App\Core\Models\User;
use App\Core\Modules\CompanyModule;
use App\Core\Modules\ModuleActivationEngine;
use App\Core\Modules\ModuleCommercialPolicy;
use App\Core\Modules\ModuleGate;
use App\Core\Modules\ModuleLifecycle;
use App\Core\Modules\ModuleLifecycleIntent;
use App\Core\Modules\ModuleRegistry;
use App\Core\Modules\PlatformModule;
use App\Core\Plans\PlanRegistry;
use Database\Seeders\ModuleProductConfigSeeder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\SetsUpCompanyRbac;
use Tests\TestCase;

/**
 * INTEG-COMFIX-BILLSEAT — the integration of COM-FIX-01 (saleRefusal) and BILL-SEAT-01 (per-seat pricing).
 *
 *  1. Regression : on the raw merge, enableRefusal() read `$pm`, removed by COM-FIX-01 → every activation threw. The price
 *     gate now goes through ONE canonical path : ModuleCommercialPolicy::pricingRefusal() → priceDetermined() →
 *     ModuleQuoteCalculator::determinable() (the rule blockReason, the quote and the per-seat contract already use).
 *  2. Cascade rule (ChatGPT, confirmed) : Workforce being a per-seat add-on, its deactivation is scheduled at the end of the
 *     paid period with the confirmed cascade (Incidents, Discipline). Until it takes effect the dependents stay OPERATIONAL,
 *     within the existing rights ; afterwards they are operationally SUSPENDED, with no loss of data, configuration or
 *     acquired rights.
 */
class IntegComfixBillseatTest extends TestCase
{
    use RefreshDatabase, SetsUpCompanyRbac;

    private Company $company;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        Model::unguard();
        Jobdomain::create(['key' => 'logistique', 'label' => 'Logistique', 'default_modules' => ['logistics_shipments', 'workforce', 'workforce_incidents', 'workforce_discipline']]);
        Market::create(['key' => 'FR', 'name' => 'France', 'currency' => 'EUR', 'locale' => 'fr-FR', 'timezone' => 'Europe/Paris', 'vat_rate_bps' => 2000, 'dial_code' => '+33', 'flag_code' => 'fr', 'flag_svg' => '']);
        PlanRegistry::sync();
        ModuleRegistry::sync();
        (new ModuleProductConfigSeeder)->run();
        PlatformModule::query()->update(['is_enabled_globally' => true]);
        $this->company = Company::create(['name' => 'Integ', 'slug' => 'integ-'.uniqid(), 'plan_key' => 'business', 'jobdomain_key' => 'logistique', 'market_key' => 'FR']);
        Model::reguard();
        $admin = $this->setUpCompanyRbac($this->company);
        $this->owner = User::factory()->create();
        $this->company->memberships()->create(['user_id' => $this->owner->id, 'role' => 'owner', 'company_role_id' => $admin->id]);
    }

    private function api()
    {
        return $this->actingAs($this->owner)->withHeaders(['X-Company-Id' => $this->company->id, 'Accept' => 'application/json']);
    }

    /** the UI path : enable, and when a strict consent is asked, accept the server quote */
    private function buy(string $key)
    {
        $r = $this->api()->putJson("/api/modules/{$key}/enable");
        if ($r->status() === 409) {
            $hash = $this->api()->getJson("/api/modules/quote?keys[]={$key}")->assertOk()->json('quote_hash');
            $r = $this->api()->putJson("/api/modules/{$key}/enable", ['quote_hash' => $hash]);
        }

        return $r;
    }

    // ── 1. regression : activation, per seat and not per seat ──────────────────────────────────────────────────────

    public function test_a_per_seat_module_is_activated(): void
    {
        $this->assertSame('per_seat', PlatformModule::where('key', 'workforce')->value('addon_pricing')['pricing_model']);
        $this->assertNull(ModuleActivationEngine::enableRefusal($this->company, 'workforce'), 'raw merge : Undefined variable $pm');

        $this->buy('workforce')->assertOk();
        $this->assertTrue(ModuleGate::isActive($this->company->fresh(), 'workforce'));
        $this->assertSame('per_seat', CompanyAddonSubscription::where('company_id', $this->company->id)->where('module_key', 'workforce')->value('pricing_model'));
    }

    public function test_a_flat_module_is_activated_with_its_per_seat_requirement(): void
    {
        $this->assertSame('flat', PlatformModule::where('key', 'workforce_planning')->value('addon_pricing')['pricing_model']);
        $this->assertContains('workforce', ModuleActivationEngine::collectTransitiveRequires('workforce_planning'));
        $this->assertNull(ModuleActivationEngine::enableRefusal($this->company, 'workforce_planning'));

        $this->buy('workforce_planning')->assertOk();
        $c = $this->company->fresh();
        $this->assertTrue(ModuleGate::isActive($c, 'workforce_planning'));
        $this->assertTrue(ModuleGate::isActive($c, 'workforce'), 'its per-seat requirement came along');
    }

    public function test_an_undetermined_per_seat_requirement_refuses_the_activation_and_names_it(): void
    {
        $pricing = PlatformModule::where('key', 'workforce')->value('addon_pricing');
        unset($pricing['pricing_params']['overage_unit_price']['business']);
        PlatformModule::where('key', 'workforce')->update(['addon_pricing' => $pricing]);

        $this->assertSame(['reason' => 'pricing_undetermined', 'module' => 'workforce'], ModuleCommercialPolicy::pricingRefusal($this->company, 'workforce_planning'));
        $refusal = ModuleActivationEngine::enableRefusal($this->company, 'workforce_planning');
        $this->assertSame('pricing_undetermined', $refusal['data']['reason']);
        $this->assertFalse(ModuleGate::isActive($this->company->fresh(), 'workforce'), 'never activated at 0');
    }

    public function test_a_requirement_already_active_is_never_re_priced(): void
    {
        $this->buy('workforce')->assertOk();
        $pricing = PlatformModule::where('key', 'workforce')->value('addon_pricing');
        unset($pricing['pricing_params']['overage_unit_price']['business']);
        PlatformModule::where('key', 'workforce')->update(['addon_pricing' => $pricing]);

        // acquired right : the active per-seat requirement is outside the perimeter, the flat module is priced alone
        $this->assertNull(ModuleCommercialPolicy::pricingRefusal($this->company->fresh(), 'workforce_planning'));
    }

    // ── 2. the cascade rule at the end of the period ───────────────────────────────────────────────────────────────

    public function test_workforce_deactivation_keeps_dependents_operational_until_it_takes_effect_then_suspends_them_without_loss(): void
    {
        $this->buy('workforce')->assertOk();
        $c = $this->company->fresh();
        foreach (['workforce', 'workforce_incidents', 'workforce_discipline'] as $k) {
            $this->assertTrue(ModuleGate::isActive($c, $k), "{$k} granted with Workforce");
        }
        // business data and a configuration, to prove nothing is lost
        $incidentId = DB::table('workforce_work_incidents')->insertGetId(['company_id' => $c->id, 'employee_id' => 1, 'category' => 'other',
            'occurred_on' => now()->toDateString(), 'known_on' => now()->toDateString(), 'title' => 'T', 'description' => 'D',
            'employee_summary' => 'S', 'status' => 'declared', 'declared_by_user_id' => $this->owner->id, 'created_at' => now(), 'updated_at' => now()]);
        CompanyModule::where('company_id', $c->id)->where('module_key', 'workforce_incidents')->first()->update(['config_json' => ['k' => 'v']]);

        // the deactivation is SCHEDULED (per-seat add-on paid ahead), with the confirmed cascade
        $r = $this->api()->putJson('/api/modules/workforce/disable', ['cascade' => true])->assertOk();
        $this->assertSame('deactivate', $r->json('scheduled.action'));
        $this->assertTrue((bool) $r->json('scheduled.cascade'));
        $this->assertEqualsCanonicalizing(['workforce_incidents', 'workforce_discipline'], $r->json('scheduled.dependents'));
        $intent = ModuleLifecycle::pending($c, 'workforce');
        $this->assertSame(ModuleLifecycleIntent::END_OF_PERIOD, $intent->timing);
        $this->assertTrue($intent->effective_at->isFuture());

        // until it takes effect : operational, within the existing rights (nothing sold, nothing renewed beyond the date)
        $c = $c->fresh();
        foreach (['workforce', 'workforce_incidents', 'workforce_discipline'] as $k) {
            $this->assertTrue(ModuleGate::isActive($c, $k), "{$k} still operational before the effective date");
        }
        $this->assertSame(0, CompanyAddonSubscription::where('company_id', $c->id)->whereIn('module_key', ['workforce_incidents', 'workforce_discipline'])->count(), 'never sold');
        $this->assertEquals($intent->effective_at->timestamp, CompanyAddonSubscription::where('company_id', $c->id)->where('module_key', 'workforce')->first()->deactivated_at->timestamp, 'not renewed beyond the date');
        $this->assertNotSame(403, $this->api()->postJson('/api/workforce/work-incidents', [])->status(), 'a write is still allowed');

        // the date passes : operationally suspended
        $this->travelTo($intent->effective_at->addMinute());
        ModuleLifecycle::executeDue($c->id);
        $this->assertSame(ModuleLifecycleIntent::EXECUTED, $intent->fresh()->status);
        $c = $c->fresh();
        foreach (['workforce', 'workforce_incidents', 'workforce_discipline'] as $k) {
            $this->assertFalse(ModuleGate::isActive($c, $k), "{$k} suspended after the effective date");
        }
        $this->assertSame(403, $this->api()->postJson('/api/workforce/work-incidents', [])->status(), 'no operational write');

        // … without any loss : data, configuration, acquired rights
        $this->assertTrue(DB::table('workforce_work_incidents')->where('id', $incidentId)->exists(), 'data kept');
        $this->assertSame(ModuleLifecycle::ARCHIVED, ModuleLifecycle::state($c, 'workforce_incidents'));
        $this->assertNotSame(403, $this->api()->getJson('/api/workforce/work-incidents')->status(), 'the declared historical read stays open');
        $this->assertSame(['k' => 'v'], CompanyModule::where('company_id', $c->id)->where('module_key', 'workforce_incidents')->first()->config_json, 'configuration kept');
        foreach (['workforce_incidents', 'workforce_discipline'] as $k) {
            $this->assertTrue(ModuleCommercialPolicy::holdsRight($c, $k), "{$k} : acquired right kept");
            $this->assertNull(ModuleCommercialPolicy::activationRefusal($c, $k), "{$k} : reactivatable without any sale");
        }
        $this->assertSame(0, CompanyAddonSubscription::where('company_id', $c->id)->whereIn('module_key', ['workforce_incidents', 'workforce_discipline'])->count(), 'never sold');
    }

    public function test_cancelling_the_scheduled_deactivation_keeps_everything_running(): void
    {
        $this->buy('workforce')->assertOk();
        $this->api()->putJson('/api/modules/workforce/disable', ['cascade' => true])->assertOk();
        $intent = ModuleLifecycle::pending($this->company, 'workforce');

        $this->assertTrue(ModuleLifecycle::cancel($this->company, 'workforce')['success'] ?? false);
        $this->assertNull(CompanyAddonSubscription::where('company_id', $this->company->id)->where('module_key', 'workforce')->value('deactivated_at'), 'renewed again');
        $this->travelTo($intent->effective_at->addMinute());
        ModuleLifecycle::executeDue($this->company->id);
        $c = $this->company->fresh();
        foreach (['workforce', 'workforce_incidents', 'workforce_discipline'] as $k) {
            $this->assertTrue(ModuleGate::isActive($c, $k), $k);
        }
    }
}
