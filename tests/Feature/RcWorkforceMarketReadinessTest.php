<?php

namespace Tests\Feature;

use App\Core\Markets\Market;
use App\Core\Models\Company;
use App\Core\Modules\CompanyModule;
use App\Core\Modules\ModuleActivationEngine;
use App\Core\Workforce\WorkforceMarketReadiness;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\ActivatesCompanyModules;
use Tests\TestCase;

/**
 * RC (doc 40) — Workforce can not be ACTIVATED for a company whose Market has no validated Workforce referentials
 * (GB) ; FR unaffected ; a Workforce module already active for a company of such a Market is never withdrawn.
 */
class RcWorkforceMarketReadinessTest extends TestCase
{
    use RefreshDatabase, ActivatesCompanyModules;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        foreach ([['FR', 'France', 'EUR', 'fr-FR', 'Europe/Paris'], ['GB', 'United Kingdom', 'GBP', 'en-GB', 'Europe/London']] as [$k, $n, $c, $l, $tz]) {
            Market::firstOrCreate(['key' => $k], ['name' => $n, 'currency' => $c, 'locale' => $l, 'timezone' => $tz, 'vat_rate_bps' => 2000, 'dial_code' => '+33', 'flag_code' => strtolower($k), 'flag_svg' => '', 'is_active' => true, 'is_default' => $k === 'FR']); // CU : FR is the declared default, as in the reference data
        }
        $this->seed(\Database\Seeders\MarketRuleSetSeeder::class);
    }

    private function company(string $market): Company
    {
        return Company::create(['name' => $market.' Co', 'slug' => 'rc-'.$market.'-'.uniqid(), 'jobdomain_key' => 'logistique', 'plan_key' => 'business', 'market_key' => $market]);
    }

    /** G.1 (ADR-909) — a stale / forged cache row « enabled » (no activation reason) never opens Workforce on a Market not ready. */
    public function test_a_cache_row_without_activation_reason_never_bypasses_the_market_guard(): void
    {
        \App\Core\Jobdomains\Jobdomain::where('key', 'logistique')->update(['default_modules' => ['workforce']]);
        $gb = $this->company('GB');
        \App\Core\Jobdomains\JobdomainGate::assignToCompany($gb, 'logistique');
        CompanyModule::updateOrCreate(['company_id' => $gb->id, 'module_key' => 'workforce'], ['is_enabled_for_company' => true]); // the inconsistent state
        $this->assertFalse(\App\Core\Modules\ModuleGate::isActive($gb, 'workforce'), 'requested is not effective');
        $r = ModuleActivationEngine::enable($gb, 'workforce');
        $this->assertSame([false, 'market_not_ready'], [$r['success'], $r['data']['reason'] ?? null], 'the cache row no longer opens the guard');
        $this->assertFalse(\App\Core\Modules\CompanyModuleActivationReason::where('company_id', $gb->id)->where('module_key', 'workforce')->exists());
        \App\Core\Jobdomains\JobdomainGate::assignToCompany($gb, 'logistique'); // re-assigning the activity does not activate it either
        $this->assertFalse(\App\Core\Modules\ModuleGate::isActive($gb, 'workforce'));
        $row = collect(\App\Core\Modules\ModuleCatalogReadModel::forCompany($gb))->firstWhere('key', 'workforce');
        $this->assertSame('market_not_ready', $row['activation_state'] ?? null, 'the three states are told apart');
    }

    public function test_workforce_activation_follows_the_market_readiness_without_touching_existing_activations(): void
    {
        $this->assertTrue(WorkforceMarketReadiness::ready('FR'));
        $this->assertFalse(WorkforceMarketReadiness::ready('GB'));

        // a new GB company receives the jobdomain defaults WITHOUT Workforce
        \App\Core\Jobdomains\Jobdomain::where('key', 'logistique')->update(['default_modules' => ['workforce']]);
        $gb = $this->company('GB');
        \App\Core\Jobdomains\JobdomainGate::assignToCompany($gb, 'logistique');
        $this->assertFalse(CompanyModule::where('company_id', $gb->id)->where('module_key', 'workforce')->where('is_enabled_for_company', true)->exists());

        // an explicit activation is refused with a clear reason
        $r = ModuleActivationEngine::enable($gb, 'workforce');
        $this->assertFalse($r['success']);
        $this->assertSame('market_not_ready', $r['data']['reason']);

        // FR : unchanged
        $fr = $this->company('FR');
        $this->assertNotSame('market_not_ready', ModuleActivationEngine::enable($fr, 'workforce')['data']['reason'] ?? null);
        // a company without a Market follows the default Market (never blocked by omission)
        $legacy = Company::create(['name' => 'Legacy', 'slug' => 'rc-legacy-'.uniqid(), 'jobdomain_key' => 'logistique', 'plan_key' => 'business']);
        $this->assertNotSame('market_not_ready', ModuleActivationEngine::enable($legacy, 'workforce')['data']['reason'] ?? null);

        // an EXISTING GB company that already has Workforce keeps it (re-assigning its jobdomain withdraws nothing)
        $old = $this->company('GB');
        CompanyModule::create(['company_id' => $old->id, 'module_key' => 'workforce', 'is_enabled_for_company' => true]);
        // G.1 : an EFFECTIVE activation (with its reason) — a cache row alone is not an activation (see the test above)
        \App\Core\Modules\CompanyModuleActivationReason::create(['company_id' => $old->id, 'module_key' => 'workforce', 'reason' => \App\Core\Modules\CompanyModuleActivationReason::REASON_DIRECT]);
        \App\Core\Jobdomains\JobdomainGate::assignToCompany($old, 'logistique');
        $this->assertTrue(CompanyModule::where('company_id', $old->id)->where('module_key', 'workforce')->where('is_enabled_for_company', true)->exists());
        $this->assertNotSame('market_not_ready', ModuleActivationEngine::enable($old, 'workforce')['data']['reason'] ?? null);
    }
}
