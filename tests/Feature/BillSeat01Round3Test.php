<?php

namespace Tests\Feature;

use App\Core\Billing\BillingCoupon;
use App\Core\Billing\CompanyAddonSubscription;
use App\Core\Billing\Invoice;
use App\Core\Billing\InvoiceIssuer;
use App\Core\Billing\InvoiceLine;
use App\Core\Billing\Listeners\AddonBillingListener;
use App\Core\Billing\Metrics\BusinessMetricRegistry;
use App\Core\Billing\PlanChangeExecutor;
use App\Core\Billing\PlatformBillingPolicy;
use App\Core\Billing\SpendIntents\ModuleSpendQuote;
use App\Core\Billing\Subscription;
use App\Core\Events\ModuleEnabled;
use App\Core\Models\Company;
use App\Core\Models\User;
use App\Core\Modules\CompanyModule;
use App\Core\Modules\CompanyModuleActivationReason;
use App\Core\Modules\EntitlementResolver;
use App\Core\Modules\ModuleRegistry;
use App\Core\Modules\PlatformModule;
use App\Core\Modules\Pricing\ModuleQuoteCalculator;
use App\Core\Modules\Pricing\UndeterminedPriceException;
use App\Core\Modules\SignupOffer;
use App\Core\Plans\PlanRegistry;
use App\Core\Tenancy\CompanyContext;
use App\Core\Workforce\Employee;
use App\Core\Workforce\EmploymentSituation;
use Carbon\CarbonImmutable;
use Database\Seeders\ModuleProductConfigSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * BILL-SEAT-01 round 3 — rulings of 2026-12-17 (DECISIONS.md) : I2 (a status « to confirm » counts only on an employment
 * relationship), C1 (the « no mode » coupon label says what historical coupons do) and P13 (per-seat terms shown in the
 * signup estimate and part of its fingerprint). Prices : seeded per-seat parameters only ; other amounts are FICTITIOUS.
 */
class BillSeat01Round3Test extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        ModuleRegistry::sync();
        PlanRegistry::sync();
        \App\Core\Markets\MarketRegistry::sync();
        PlatformModule::query()->update(['addon_pricing' => null]); // the product seeder INITIALISES the seeded prices
        $this->seed(ModuleProductConfigSeeder::class);
        Cache::flush();
        PlatformBillingPolicy::instance()->update(['proration_strategy' => 'day_based']);
        Cache::flush();
    }

    // ── fixtures ────────────────────────────────────────────────────────────────────────────────────────────────

    private function company(string $plan = 'starter', string $interval = 'monthly', string $start = '2026-12-01', string $end = '2027-01-01', string $status = 'active'): Company
    {
        $c = Company::create(['name' => 'Seat '.uniqid(), 'slug' => 'seat-'.uniqid(), 'plan_key' => $plan, 'status' => 'active',
            'market_key' => 'FR', 'address_country_code' => 'FR', 'jobdomain_key' => 'logistique']);
        Subscription::create(['company_id' => $c->id, 'plan_key' => $plan, 'interval' => $interval, 'status' => $status, 'provider' => 'internal',
            'is_current' => 1, 'plan_price_cents' => 2900 /* fictitious plan price */, 'plan_price_source' => 'subscribed',
            'current_period_start' => $start, 'current_period_end' => $end]);

        return $c;
    }

    private function hire(Company $c, int $n, array $attrs = []): void
    {
        foreach (range(1, $n) as $i) {
            Employee::withoutCompanyScope()->create(array_merge(['company_id' => $c->id, 'first_name' => 'P'.uniqid(), 'last_name' => 'Seat',
                'hire_date' => '2026-01-01', 'status' => 'active'], $attrs));
        }
    }

    private function headcount(Company $c, string $at): int
    {
        return BusinessMetricRegistry::count($c, 'employees', CarbonImmutable::parse($at))->quantity;
    }

    private function addon(Company $c, string $key = 'workforce'): ?CompanyAddonSubscription
    {
        return CompanyAddonSubscription::withoutGlobalScopes()->where('company_id', $c->id)->where('module_key', $key)->first();
    }

    /** @return list<InvoiceLine> */
    private function lines(Company $c, string $key = 'workforce'): array
    {
        return InvoiceLine::where('module_key', $key)->whereIn('invoice_id', Invoice::where('company_id', $c->id)->whereNotIn('status', ['void', 'draft'])->pluck('id'))
            ->orderBy('id')->get()->all();
    }

    private function activate(Company $c, string $key = 'workforce'): void
    {
        CompanyModule::updateOrCreate(['company_id' => $c->id, 'module_key' => $key], ['is_enabled_for_company' => true]);
        CompanyModuleActivationReason::firstOrCreate(['company_id' => $c->id, 'module_key' => $key, 'reason' => 'direct', 'source_module_key' => null]);
        ModuleEnabled::dispatch($c, $key);
    }




    private function contract(Company $c, string $type, array $employee = []): Employee
    {
        $e = Employee::withoutCompanyScope()->create(array_merge(['company_id' => $c->id, 'first_name' => 'P'.uniqid(), 'last_name' => 'Seat',
            'hire_date' => '2026-01-01', 'status' => 'active'], $employee));
        \App\Core\Workforce\EmploymentContract::withoutGlobalScopes()->create(['company_id' => $c->id, 'employee_id' => $e->id, 'contract_type' => $type,
            'work_model_key' => 'horaire', 'weekly_hours' => 35, 'status' => \App\Core\Workforce\EmploymentContract::STATUS_ACTIVE,
            'start_date' => '2026-01-01', 'is_current' => true]);

        return $e;
    }

    /** I2 (ruling 2026-12-17) : « to confirm » counts only on an effective employment relationship */
    public function test_i2_a_status_to_confirm_counts_only_on_an_employment_contract(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-11 10:00:00'));
        $c = $this->company();
        $onCdi = $this->contract($c, 'cdi', ['worker_status' => 'independent']);       // declared independent, employment contract
        $onFreelance = $this->contract($c, 'freelance', ['worker_status' => 'employee']); // declared employee, freelance contract
        $this->assertSame(['to_confirm', 'to_confirm'], [$onCdi->fresh()->workerStatus(), $onFreelance->fresh()->workerStatus()]);

        $count = BusinessMetricRegistry::count($c, 'employees', CarbonImmutable::parse('2026-12-11'));
        $this->assertSame(1, $count->quantity, 'only the file on an employment contract');
        $this->assertSame(1, $count->breakdown['excluded_non_employee']);
    }

    /** C1 (ruling 2026-12-17) : the label says what a « no mode » coupon really does ; its terms are unchanged */
    public function test_c1_the_no_mode_coupon_label_matches_its_behaviour(): void
    {
        $fr = json_decode(file_get_contents(resource_path('js/plugins/i18n/locales/fr.json')), true);
        $en = json_decode(file_get_contents(resource_path('js/plugins/i18n/locales/en.json')), true);
        // coupons.* is what the Platform coupon form renders (it read « Aucun » / « None ») ; platformBilling.coupons.* read
        // « Abonnement uniquement » — both contradicted the historical behaviour (whole invoice)
        foreach (['coupons.addonModeNone', 'platformBilling.coupons.addonModeNone'] as $key) {
            $this->assertSame('Abonnement et tous les modules', data_get($fr, $key), $key);
            $this->assertSame('Subscription and all modules', data_get($en, $key), $key);
        }

        $c = $this->company();
        $coupon = fn (?string $mode, ?array $keys) => BillingCoupon::create(['code' => 'C'.strtoupper(uniqid()), 'name' => 'Test', 'type' => 'percentage',
            'value' => 1000 /* fictitious 10 % */, 'is_active' => true, 'addon_mode' => $mode, 'applicable_addon_keys' => $keys]);
        $invoice = function () use ($c) {
            $i = InvoiceIssuer::createDraft($c, null, '2027-01-01', '2027-02-01');
            InvoiceIssuer::addLine($i, 'plan', 'Plan', 2900);
            InvoiceIssuer::addLine($i, 'addon', 'Workforce', 300, 2, moduleKey: 'workforce');
            InvoiceIssuer::addLine($i, 'addon', 'Leave', 1900, moduleKey: 'workforce_leave');

            return $i;
        };
        $this->assertSame(540, InvoiceIssuer::applyCoupon($invoice(), $coupon(null, null), $c), 'historical : whole invoice');
        $this->assertSame(540, InvoiceIssuer::applyCoupon($invoice(), $coupon(null, ['workforce']), $c), 'historical terms never changed silently');
        $this->assertSame(350, InvoiceIssuer::applyCoupon($invoice(), $coupon('include', ['workforce']), $c), 'include respects the keys');
        $this->assertSame(480, InvoiceIssuer::applyCoupon($invoice(), $coupon('exclude', ['workforce']), $c), 'exclude respects the keys');
    }

    /** P13 : the signup estimate shows the per-seat terms and its fingerprint covers them */
    public function test_p13_per_seat_terms_are_shown_and_fingerprinted_at_signup(): void
    {
        $quote = fn () => \App\Core\Modules\SignupOffer::quote('logistique', 'starter', 'monthly', 'FR', ['workforce_leave'], null);
        $first = $quote();
        $this->assertSame(['workforce' => ['metric' => 'employees', 'included' => 5, 'unit_cents' => 300]], $first['seat_terms'], 'requirement included');

        $wf = PlatformModule::where('key', 'workforce')->first();
        $p = $wf->addon_pricing;
        $p['pricing_params']['overage_unit_price']['starter'] = 4; // FICTITIOUS catalogue change
        $wf->update(['addon_pricing' => $p]);
        $second = $quote();
        $this->assertSame(400, $second['seat_terms']['workforce']['unit_cents']);
        $this->assertSame($first['breakdown']->total, $second['breakdown']->total, 'nothing billed today either way');
        $this->assertNotSame($first['hash'], $second['hash'], 'other per-seat terms : another consent');

        $this->postJson('/api/public/plans/estimate-registration', ['plan_key' => 'starter', 'interval' => 'monthly', 'market_key' => 'FR',
            'jobdomain_key' => 'logistique', 'addon_keys' => ['workforce_leave']])
            ->assertOk()->assertJsonPath('seat_terms.workforce.included', 5)->assertJsonPath('seat_terms.workforce.unit_cents', 400)
            ->assertJsonPath('quote_hash', $second['hash']);
    }
}
