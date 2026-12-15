<?php

namespace Tests\Feature;

use App\Core\Jobdomains\Jobdomain;
use App\Core\Markets\Market;
use App\Core\Modules\ModuleCommercialPolicy;
use App\Core\Modules\ModuleRegistry;
use App\Core\Modules\PlatformModule;
use App\Core\Plans\PlanRegistry;
use Database\Seeders\ModuleProductConfigSeeder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Retour propriétaire (funnel) — the Leezr base (core modules : theme, members, settings, documents, help centre…) is
 * never presented to a prospect as an advantage ; a sector capability is presented only for the trade it serves. The
 * rule is the commercial authority's (ModuleCommercialPolicy::presentable) and changes nothing to what a company starts.
 */
class FunnelCommercialPresentationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Model::unguard();
        Jobdomain::create(['key' => 'logistique', 'label' => 'Logistique', 'is_active' => true, 'signup_available' => true,
            'default_modules' => ['core.theme', 'core.members', 'core.settings', 'core.documents', 'logistics_shipments', 'core.documentation', 'workforce_incidents']]);
        Jobdomain::create(['key' => 'restauration_fiction', 'label' => 'Restauration', 'is_active' => true, 'signup_available' => true,
            'default_modules' => ['core.theme', 'core.members', 'core.settings']]);
        Market::create(['key' => 'FR', 'name' => 'France', 'currency' => 'EUR', 'locale' => 'fr-FR', 'timezone' => 'Europe/Paris', 'vat_rate_bps' => 2000, 'dial_code' => '+33', 'flag_code' => 'fr', 'flag_svg' => '']);
        PlanRegistry::sync();
        ModuleRegistry::sync();
        (new ModuleProductConfigSeeder)->run();
        PlatformModule::query()->update(['is_enabled_globally' => true]);
        Model::reguard();
    }

    public function test_the_leezr_base_is_never_presented_and_a_sector_capability_only_for_its_trade(): void
    {
        foreach (['core.theme', 'core.members', 'core.settings', 'core.documents', 'core.documentation', 'core.support'] as $core) {
            $this->assertFalse(ModuleCommercialPolicy::presentable($core, 'logistique'), "$core is the Leezr base");
        }
        $this->assertTrue(ModuleCommercialPolicy::presentable('workforce_planning', 'restauration_fiction'), 'a real feature is presented');
        $this->assertFalse(ModuleCommercialPolicy::presentable('logistics_tracking', 'logistique'), 'not commercialisable : never presented');

        $compatible = ModuleRegistry::definitions()['logistics_shipments']->compatibleJobdomains;
        if ($compatible !== null) {
            $this->assertTrue(ModuleCommercialPolicy::presentable('logistics_shipments', 'logistique'));
            $this->assertFalse(ModuleCommercialPolicy::presentable('logistics_shipments', 'restauration_fiction'), 'shipments is not a universal advantage');
        }
    }

    public function test_the_public_plan_preview_lists_no_core_module_and_keeps_the_trade_capability(): void
    {
        $plan = array_key_first(PlanRegistry::definitions());
        $modules = collect($this->getJson("/api/public/plans/preview?jobdomain=logistique&plan={$plan}")->assertOk()->json('modules'));

        $this->assertSame([], $modules->where('source', 'core')->values()->all());
        $this->assertFalse($modules->pluck('key')->contains(fn ($k) => str_starts_with($k, 'core.')), 'no core module in a commercial preview');
        $this->assertTrue($modules->pluck('key')->contains('logistics_shipments'), 'the trade capability stays presented for logistics');
        if (\App\Core\Modules\ModuleDependencyResolver::commercialStatus('workforce_incidents', $plan) !== 'included') {
            $this->assertFalse($modules->pluck('key')->contains('workforce_incidents'), 'a paid module the trade recommends is an option, never « included »');
        }

        $other = collect($this->getJson("/api/public/plans/preview?jobdomain=restauration_fiction&plan={$plan}")->assertOk()->json('modules'));
        $this->assertSame([], $other->all(), 'a trade that starts with the base only presents nothing as « included »');
    }
}
