<?php

namespace Tests\Feature;

use App\Core\Events\ModuleEnabled;
use App\Core\Models\Company;
use App\Core\Workforce\LeaveType;
use Database\Seeders\LeaveTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\ActivatesCompanyModules;
use Tests\TestCase;

/**
 * ADR-962.69 (C1) — enabling / re-enabling the leave module provisions the MISSING reference types only : a Company's
 * type is never rewritten (name, entitlement, approval, payment, order), never re-enabled once archived, never duplicated.
 */
class Adr96269LeaveTypeProvisioningTest extends TestCase
{
    use ActivatesCompanyModules, RefreshDatabase;
    use \Tests\Support\EnsuresDefaultMarket;

    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ensureDefaultMarket();
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        \App\Core\Markets\Market::firstOrCreate(['key' => 'FR'], ['name' => 'France', 'currency' => 'EUR', 'locale' => 'fr-FR', 'timezone' => 'Europe/Paris', 'vat_rate_bps' => 2000, 'dial_code' => '+33', 'flag_code' => 'fr', 'flag_svg' => '']);
        $this->company = Company::create(['name' => 'A', 'slug' => 'c-a-'.uniqid(), 'jobdomain_key' => 'logistique', 'plan_key' => 'business', 'market_key' => 'FR']);
        $this->activateCompanyModules($this->company);
    }

    private function types()
    {
        return LeaveType::withoutGlobalScopes()->where('company_id', $this->company->id);
    }

    public function test_re_enabling_the_module_never_rewrites_nor_revives_a_company_type(): void
    {
        LeaveTypeSeeder::seedForCompany($this->company->id, 'FR');
        $count = $this->types()->count();
        $this->assertGreaterThan(0, $count);

        // the Company's own choices
        $cp = $this->types()->where('code', 'annual_leave')->first();
        $cp->forceFill(['name' => 'Congés annuels', 'annual_entitlement_hundredths' => 2700, 'requires_approval' => false, 'sort_order' => 9,
            'metadata' => ['legal_basis' => 'statutory', 'paid_leave' => ['basis' => 'ouvres', 'entitlement' => 'own']]])->save();
        $unpaid = $this->types()->where('code', 'unpaid')->first();
        $unpaid->forceFill(['enabled' => false, 'archived_at' => now()])->save();
        $rtt = $this->types()->where('code', 'rtt')->first();
        $rtt->delete(); // a reference type the Company does not have : it comes back (missing), the others are untouched

        // re-activation (the listener ignores « first activation » : it runs every time)
        ModuleEnabled::dispatch($this->company, 'workforce_leave');
        LeaveTypeSeeder::seedForCompany($this->company->id, 'FR');

        $this->assertSame($count, $this->types()->count(), 'no duplicate, the missing one provisioned');
        $cp = $cp->fresh();
        $this->assertSame(['Congés annuels', 2700, false, 9, 'own'], [$cp->name, $cp->annual_entitlement_hundredths, (bool) $cp->requires_approval, $cp->sort_order, $cp->metadata['paid_leave']['entitlement']]);
        $unpaid = $unpaid->fresh();
        $this->assertFalse((bool) $unpaid->enabled, 'an archived type stays archived');
        $this->assertNotNull($unpaid->archived_at);
        $this->assertTrue($this->types()->where('code', 'rtt')->exists(), 'a missing reference type is provisioned');
        $this->assertSame('to_configure', $this->types()->where('code', 'rtt')->first()->metadata['acquisition']['status'], 'provisioned non-statutory : acquires nothing until configured');
    }
}
