<?php

namespace Tests\Feature;

use App\Console\Commands\ActivateIncludedModulesCommand;
use App\Core\Jobdomains\Jobdomain;
use App\Core\Models\Company;
use App\Core\Modules\CompanyModule;
use App\Core\Modules\CompanyModuleActivationReason;
use App\Core\Modules\ModuleCatalogReadModel;
use App\Core\Modules\ModuleDisplayState;
use App\Core\Modules\ModuleGate;
use App\Core\Modules\ModuleRegistry;
use App\Core\Modules\PlatformModule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * ADR-962.29 — included business features are used, not sold :
 *  (a) `modules:activate-included` puts in service, for an EXISTING company, the modules the jobdomain includes and the
 *      plan covers — never a paid option, never a module the company switched off ; dry run by default ;
 *  (c) the catalogue says « Inclus » only when the entitlement grants it (ADR-821), core never shown as plan-locked.
 */
class Adr96229IncludedModulesTest extends TestCase
{
    use RefreshDatabase;

    private function company(string $slug): Company
    {
        $c = Company::create(['name' => $slug, 'slug' => $slug, 'jobdomain_key' => 'logistique']);
        $c->jobdomains()->sync([Jobdomain::where('key', 'logistique')->value('id')]);

        return $c;
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        ModuleRegistry::sync();
        Jobdomain::updateOrCreate(['key' => 'logistique'], ['label' => 'Logistique', 'is_active' => true, 'default_modules' => ['logistics_shipments'], 'allow_custom_fields' => true]);
        PlatformModule::where('key', 'logistics_shipments')->update(['addon_pricing' => null, 'is_enabled_globally' => true]);
    }

    public function test_an_included_module_never_activated_is_put_in_service_only_with_apply(): void
    {
        $c = $this->company('never-activated');
        $this->assertSame(['logistics_shipments'], ActivateIncludedModulesCommand::candidates($c));

        $this->artisan('modules:activate-included', ['--company' => $c->id])->assertExitCode(0);
        $this->assertFalse(ModuleGate::isActive($c, 'logistics_shipments'), 'dry run by default');

        $this->artisan('modules:activate-included', ['--company' => $c->id, '--apply' => true])->assertExitCode(0);
        $this->assertTrue(ModuleGate::isActive($c, 'logistics_shipments'));
        $this->assertSame([], ActivateIncludedModulesCommand::candidates($c), 'idempotent');
    }

    public function test_a_module_the_company_switched_off_stays_off(): void
    {
        $c = $this->company('switched-off');
        CompanyModule::create(['company_id' => $c->id, 'module_key' => 'logistics_shipments', 'is_enabled_for_company' => false]);

        $this->artisan('modules:activate-included', ['--company' => $c->id, '--apply' => true])->assertExitCode(0);
        $this->assertFalse(ModuleGate::isActive($c, 'logistics_shipments'));
        $this->assertSame(0, CompanyModuleActivationReason::where('company_id', $c->id)->where('module_key', 'logistics_shipments')->count());
    }

    public function test_a_priced_default_is_an_option_never_activated_nor_shown_included(): void
    {
        PlatformModule::where('key', 'logistics_shipments')->update(['addon_pricing' => json_encode(['pricing_model' => 'flat', 'pricing_params' => ['price_monthly' => 50]])]);
        $c = $this->company('priced-default');

        $this->assertSame([], ActivateIncludedModulesCommand::candidates($c), 'a paid option is never given away (ADR-821)');
        $row = collect(ModuleCatalogReadModel::forCompany($c))->firstWhere('key', 'logistics_shipments');
        $this->assertNotSame(ModuleDisplayState::INCLUDED->value, $row['display_state']);
        $this->assertNotSame('included', $row['pricing_mode']);
    }

    public function test_core_modules_are_included_even_with_a_plan_requirement_override(): void
    {
        PlatformModule::where('key', 'core.members')->update(['min_plan_override' => 'business']);
        $c = $this->company('core-plan');

        $row = collect(ModuleCatalogReadModel::forCompany($c))->firstWhere('key', 'core.members');
        $this->assertSame(ModuleDisplayState::INCLUDED->value, $row['display_state'], 'a core module is entitled for every plan : never « upgrade required »');
    }
}
