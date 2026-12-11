<?php

namespace Tests\Feature;

use App\Core\Billing\CompanyAddonSubscription;
use App\Core\Billing\Listeners\AddonBillingListener;
use App\Core\Billing\PlanChangeExecutor;
use App\Core\Models\Company;
use App\Core\Modules\ModuleRegistry;
use App\Core\Modules\PlatformModule;
use App\Core\Plans\PlanRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Billing Lot 6 D6 — an add-on subscription stores its MONTHLY price (ADR-952 : the listener stores the monthly amount,
 * every reader multiplies by the months of the period through AddonBillingListener::periodPrice). The plan-change sync
 * stored monthly × 12 for a yearly plan, so the next yearly renewal billed the add-on × 144.
 */
class BillingLot6D6AddonIntervalTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_plan_change_to_yearly_keeps_the_monthly_add_on_price_so_the_renewal_bills_it_times_twelve_once(): void
    {
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        ModuleRegistry::sync();
        PlanRegistry::sync();
        PlatformModule::where('key', 'logistics_tracking')->update(['addon_pricing' => [
            'pricing_model' => 'flat', 'pricing_metric' => 'none', 'pricing_params' => ['price_monthly' => 29],
        ]]);

        $company = Company::create(['name' => 'D6 Co', 'slug' => 'd6-co', 'plan_key' => 'pro', 'status' => 'active', 'jobdomain_key' => 'logistique']);
        $addon = CompanyAddonSubscription::create([
            'company_id' => $company->id, 'module_key' => 'logistics_tracking', 'interval' => 'monthly',
            'amount_cents' => 2900, 'currency' => 'EUR', 'activated_at' => now(),
        ]);

        $sync = new \ReflectionMethod(PlanChangeExecutor::class, 'syncAddonSubscriptions');
        $sync->invoke(null, $company, 'pro', 'yearly');

        $addon->refresh();
        $this->assertSame('yearly', $addon->interval);
        $this->assertSame(2900, (int) $addon->amount_cents, 'the stored price stays monthly');
        $this->assertSame(34800, AddonBillingListener::periodPrice((int) $addon->amount_cents, 'yearly'), 'renewal line : 12 months, once');

        // and back to monthly
        $sync->invoke(null, $company, 'pro', 'monthly');
        $this->assertSame(2900, AddonBillingListener::periodPrice((int) $addon->fresh()->amount_cents, 'monthly'));
    }
}
