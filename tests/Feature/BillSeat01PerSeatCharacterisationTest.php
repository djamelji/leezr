<?php

namespace Tests\Feature;

use App\Core\Billing\CompanyAddonSubscription;
use App\Core\Billing\InvoiceLine;
use App\Core\Billing\Listeners\AddonBillingListener;
use App\Core\Billing\PlanChangeExecutor;
use App\Core\Billing\RenewalQuote;
use App\Core\Billing\Subscription;
use App\Core\Events\ModuleEnabled;
use App\Core\Models\Company;
use App\Core\Modules\EntitlementResolver;
use App\Core\Modules\ModuleRegistry;
use App\Core\Modules\PlatformModule;
use App\Core\Modules\Pricing\ModuleQuoteCalculator;
use App\Core\Plans\PlanRegistry;
use Carbon\CarbonImmutable;
use Database\Seeders\ModuleProductConfigSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * BILL-SEAT-01 — these tests first pinned the behaviour found on candidate 7bfd2d2e (framing 4920e57e : per_seat computed
 * as 0, never recorded, a plan change resetting a contracted amount to 0). The implementation lot REWROTE them,
 * deliberately and in the same commit as the behaviour change (DECISIONS Q1, P1-P10) : each test now states the new
 * behaviour of the same path, next to what it replaced (« was : »). The acceptance tests are BillSeat01AcceptanceTest.
 *
 * Prices used are the SEEDED ones (ModuleProductConfigSeeder), nothing invented.
 */
class BillSeat01PerSeatCharacterisationTest extends TestCase
{
    use RefreshDatabase;

    private function catalogue(): void
    {
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        ModuleRegistry::sync();
        PlanRegistry::sync();
        \App\Core\Markets\MarketRegistry::sync();
        PlatformModule::query()->update(['addon_pricing' => null]); // let the product seeder INITIALISE the seeded prices
        $this->seed(ModuleProductConfigSeeder::class);
    }

    private function companyWithMonthlySubscription(string $plan = 'pro'): Company
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-11 10:00:00'));
        Cache::flush();
        $company = Company::create(['name' => 'Seat Co', 'slug' => 'seat-co', 'plan_key' => $plan, 'status' => 'active',
            'market_key' => 'FR', 'jobdomain_key' => 'logistique']);
        Subscription::create(['company_id' => $company->id, 'plan_key' => $plan, 'interval' => 'monthly', 'status' => 'active',
            'provider' => 'internal', 'is_current' => 1, 'current_period_start' => '2026-12-01', 'current_period_end' => '2027-01-01']);

        return $company;
    }

    public function test_the_quote_amount_of_every_seeded_per_seat_module_is_never_zero_without_a_company(): void
    {
        $this->catalogue();
        foreach (['workforce', 'workforce_payroll', 'logistics_fleet'] as $key) {
            $pm = PlatformModule::where('key', $key)->first();
            $this->assertNotNull($pm, "$key is in the catalogue");
            $this->assertSame('per_seat', $pm->addon_pricing['pricing_model'], "$key is seeded per_seat");
            $this->assertNotEmpty($pm->addon_pricing['pricing_params']['overage_unit_price'], "$key has a seeded unit price");
            foreach (['starter', 'pro', 'business'] as $plan) {
                // was : computeAmount `default => 0`. Now (P1) : without a company there is nothing to count → refused, never 0
                $this->assertSame('undetermined', ModuleQuoteCalculator::price($pm, $plan)->status, "$key / $plan undetermined without a company");
                try {
                    ModuleQuoteCalculator::computeAmount($pm, $plan);
                    $this->fail("$key / $plan : computeAmount must not answer 0");
                } catch (\App\Core\Modules\Pricing\UndeterminedPriceException) {
                }
            }
        }
        // the flat neighbour is priced : the zero above is the model, not the data
        $this->assertSame(1900, ModuleQuoteCalculator::computeAmount(PlatformModule::where('key', 'workforce_leave')->first(), 'pro'));
    }

    public function test_activating_workforce_on_a_paying_company_records_the_contract_even_at_a_legitimate_zero(): void
    {
        $this->catalogue();
        $company = $this->companyWithMonthlySubscription();

        // 0 employees ≤ 15 included (pro) : a LEGITIMATE zero — nothing to charge now
        $this->assertSame(0, AddonBillingListener::pendingActivationCharge($company, 'workforce'));
        $this->assertNull(AddonBillingListener::activationLine($company, 'workforce'));
        // was : terms null (« free, no consent »). Now (P3) : the per-seat terms are consented even at zero today
        $this->assertSame(['counted' => 0, 'included' => 15, 'unit_cents' => 200],
            \App\Core\Billing\SpendIntents\ModuleSpendQuote::terms($company, 'workforce')['seats']['workforce']);

        ModuleEnabled::dispatch($company, 'workforce');

        // was : no add-on row (return on amount <= 0). Now : the contract is recorded with its snapshot
        $addon = CompanyAddonSubscription::where('company_id', $company->id)->where('module_key', 'workforce')->first();
        $this->assertNotNull($addon);
        $this->assertSame(['per_seat', 0, 15, 200, 0], [$addon->pricing_model, (int) $addon->amount_cents, (int) $addon->included_quantity, (int) $addon->unit_amount_cents, (int) $addon->billed_quantity]);
        $this->assertFalse(InvoiceLine::where('module_key', 'workforce')->exists(), 'nothing invoiced at activation');

        // the right now rests on an ACTIVE add-on row (gate 5), no longer on the absence of any record
        $this->assertSame(['entitled' => true, 'source' => 'addon', 'reason' => null], EntitlementResolver::check($company, 'workforce'));

        // nothing above the included units : the renewal composition has no line for it
        $lines = RenewalQuote::lines($company, 'pro', 'monthly', 0);
        $this->assertSame([], array_values(array_filter($lines, fn ($l) => $l->moduleKey === 'workforce')));
    }

    public function test_the_quote_returns_a_legitimate_zero_line_for_workforce_within_the_included_units(): void
    {
        $this->catalogue();
        $company = $this->companyWithMonthlySubscription();
        $quote = ModuleQuoteCalculator::quoteForCompany($company, ['workforce'])->toArray();
        $line = collect($quote['lines'])->firstWhere('key', 'workforce');
        $this->assertNotNull($line, 'workforce is listed as a billable line');
        $this->assertSame(0, $line['amount']);
        $this->assertSame('per_seat', $line['pricing_model']);
        $this->assertSame(0, $quote['total']);
    }

    public function test_the_seat_audit_flags_an_active_per_seat_module_and_writes_nothing(): void
    {
        $this->catalogue();
        $company = $this->companyWithMonthlySubscription('starter');
        \App\Core\Modules\CompanyModule::create(['company_id' => $company->id, 'module_key' => 'workforce', 'is_enabled_for_company' => true]);
        \App\Core\Modules\CompanyModuleActivationReason::create(['company_id' => $company->id, 'module_key' => 'workforce', 'reason' => 'direct']);
        foreach (range(1, 7) as $i) { // 7 in post, 1 future hire, 1 former : canonical workforce = 7
            \App\Core\Workforce\Employee::withoutCompanyScope()->create(['company_id' => $company->id, 'first_name' => "P$i", 'last_name' => 'Seat',
                'hire_date' => '2026-01-01', 'status' => 'active']);
        }
        \App\Core\Workforce\Employee::withoutCompanyScope()->create(['company_id' => $company->id, 'first_name' => 'Future', 'last_name' => 'Seat',
            'hire_date' => '2027-03-01', 'status' => 'active']);
        \App\Core\Workforce\Employee::withoutCompanyScope()->create(['company_id' => $company->id, 'first_name' => 'Former', 'last_name' => 'Seat',
            'hire_date' => '2025-01-01', 'termination_date' => '2026-06-30', 'status' => 'terminated']);

        $tables = ['company_addon_subscriptions', 'invoices', 'invoice_lines', 'company_modules', 'workforce_employees', 'subscriptions'];
        $before = array_map(fn ($t) => \Illuminate\Support\Facades\DB::table($t)->count(), array_combine($tables, $tables));

        $this->artisan('billing:seat-audit', ['--company' => $company->id, '--json' => true])->assertExitCode(0);
        \Illuminate\Support\Facades\Artisan::call('billing:seat-audit', ['--company' => $company->id, '--json' => true]);
        $report = json_decode(\Illuminate\Support\Facades\Artisan::output(), true);

        $this->assertSame($before, array_map(fn ($t) => \Illuminate\Support\Facades\DB::table($t)->count(), array_combine($tables, $tables)), 'nothing written');
        $row = collect($report['rows'])->firstWhere('module_key', 'workforce');
        $this->assertNotNull($row);
        // was : computed 0, finding per_seat_computed_as_zero. Now the engine computes the per-seat price for the company
        $this->assertSame(600, $row['computed_monthly_cents']); // (7 − 5) × 3 € seeded
        $this->assertSame(7, $row['seat']['workforce']);
        $this->assertSame(5, $row['seat']['included']); // seeded starter
        $this->assertSame(600, $row['seat']['theoretical_monthly_cents']);
        $this->assertContains('per_seat_price_priced', $row['findings']);
        $this->assertContains('historical_per_seat_without_contract', $row['findings'], 'Q12 : reported, never regularised');
        $this->assertContains('paid_module_without_addon_subscription', $row['findings']); // was : no_addon_subscription (computed 0)
    }

    public function test_a_plan_change_keeps_the_contracted_amount_of_a_historical_row_of_a_per_seat_module(): void
    {
        // Path : a module once sold flat (row with an amount) whose Platform pricing became per_seat (allowed by
        // UpdateModuleConfigUseCase). PlanChangeExecutor::syncAddonSubscriptions recomputes the monthly price → 0.
        $this->catalogue();
        $company = $this->companyWithMonthlySubscription();
        $addon = CompanyAddonSubscription::create(['company_id' => $company->id, 'module_key' => 'workforce', 'interval' => 'monthly',
            'amount_cents' => 1234 /* fictitious historical amount */, 'currency' => 'EUR', 'activated_at' => now()]);

        $sync = new \ReflectionMethod(PlanChangeExecutor::class, 'syncAddonSubscriptions');
        $sync->invoke(null, $company, 'business', 'monthly');

        // was : silently replaced by 0 (R2). Now (P10, Q12) : a historical row is never rewritten
        $this->assertSame(1234, (int) $addon->fresh()->amount_cents, 'the contracted amount is kept');
        $lines = RenewalQuote::lines($company, 'business', 'monthly', 0);
        $wf = array_values(array_filter($lines, fn ($l) => $l->moduleKey === 'workforce'));
        $this->assertCount(1, $wf);
        $this->assertSame(1234, $wf[0]->amount, 'the renewal bills it exactly as before');
    }
}
