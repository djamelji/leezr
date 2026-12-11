<?php

namespace Tests\Feature;

use App\Core\Billing\Invoice;
use App\Core\Billing\InvoiceLine;
use App\Core\Billing\PaidActivationGate;
use App\Core\Billing\PlatformBillingPolicy;
use App\Core\Billing\Subscription;
use App\Core\Billing\WalletLedger;
use App\Core\Events\ModuleEnabled;
use App\Core\Fields\FieldDefinition;
use App\Core\Fields\FieldDefinitionCatalog;
use App\Core\Fields\FieldValue;
use App\Core\Models\Company;
use App\Core\Modules\ModuleRegistry;
use App\Core\Modules\PlatformModule;
use App\Core\Plans\PlanRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * ADR-952 — last controls before PROD (ChatGPT review) : full cycle activation → invoice → due date → renewal, monthly
 * and yearly, contiguous periods (no overlap, no gap) ; a wallet-funded purchase is REALLY debited, a second one beyond
 * the balance is refused ; rounding is explicit : prorata and VAT rounded down to the cent, everywhere.
 */
class Adr952CycleAndWalletTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        ModuleRegistry::sync();
        PlanRegistry::sync();
        \App\Core\Markets\MarketRegistry::sync();
        PlatformModule::where('key', 'logistics_tracking')->update(['addon_pricing' => ['pricing_model' => 'flat', 'pricing_metric' => 'none', 'pricing_params' => ['price_monthly' => 29]]]);
    }

    private function policy(array $v): void
    {
        Cache::flush();
        PlatformBillingPolicy::instance()->update($v);
        Cache::flush();
    }

    private function company(string $interval, string $start, string $end, int $planPrice): array
    {
        $c = Company::create(['name' => 'Cycle '.$interval, 'slug' => 'cycle-'.$interval.'-'.uniqid(), 'plan_key' => 'pro', 'status' => 'active', 'market_key' => 'FR', 'address_country_code' => 'FR', 'jobdomain_key' => 'logistique']);
        $s = Subscription::create(['company_id' => $c->id, 'plan_key' => 'pro', 'interval' => $interval, 'status' => 'active', 'provider' => 'internal', 'is_current' => true,
            'plan_price_cents' => $planPrice, 'plan_price_source' => 'subscribed', 'current_period_start' => $start, 'current_period_end' => $end]);

        return [$c, $s];
    }

    private function addonLines(Company $c)
    {
        return InvoiceLine::where('type', 'addon')->where('module_key', 'logistics_tracking')
            ->whereIn('invoice_id', Invoice::where('company_id', $c->id)->pluck('id'))->get()
            ->map(fn ($l) => ['ht' => (int) $l->unit_amount, 'from' => substr((string) Invoice::find($l->invoice_id)->period_start, 0, 10), 'to' => substr((string) Invoice::find($l->invoice_id)->period_end, 0, 10)])->sortBy('from')->values()->all();
    }

    public function test_monthly_and_yearly_cycles_are_contiguous_and_billed_once_per_period(): void
    {
        $this->policy(['proration_strategy' => 'day_based']);

        // monthly : activation 11/12 (21/31 days, rounded down), renewal 01/01 → full month
        $this->travelTo(CarbonImmutable::parse('2026-12-11 10:00:00'));
        [$m] = $this->company('monthly', '2026-12-01', '2027-01-01', 2900);
        ModuleEnabled::dispatch($m, 'logistics_tracking');

        // yearly : activation 02/07 (183/365 of 12 months), renewal 01/01 → twelve months
        $this->travelTo(CarbonImmutable::parse('2026-07-02 10:00:00'));
        [$y] = $this->company('yearly', '2026-01-01', '2027-01-01', 29000);
        ModuleEnabled::dispatch($y, 'logistics_tracking');

        $this->travelTo(CarbonImmutable::parse('2027-01-01 12:00:00'));
        Artisan::call('billing:renew');

        $this->assertSame([['ht' => 1964, 'from' => '2026-12-11', 'to' => '2027-01-01'], ['ht' => 2900, 'from' => '2027-01-01', 'to' => '2027-02-01']], $this->addonLines($m), 'monthly : prorata then full month, contiguous');
        $this->assertSame([['ht' => 17447, 'from' => '2026-07-02', 'to' => '2027-01-01'], ['ht' => 34800, 'from' => '2027-01-01', 'to' => '2028-01-01']], $this->addonLines($y), 'yearly : prorata of 12 months then 12 months, contiguous');
    }

    public function test_a_wallet_funded_purchase_is_really_debited_and_a_second_one_beyond_the_balance_is_refused(): void
    {
        $this->policy(['proration_strategy' => 'none', 'auto_apply_wallet_credit' => true]);
        $this->travelTo(CarbonImmutable::parse('2026-12-11 10:00:00'));
        [$c] = $this->company('monthly', '2026-12-01', '2027-01-01', 2900);
        FieldDefinitionCatalog::sync();
        foreach (['billing_address' => '1 rue du Port', 'billing_postal_code' => '69000', 'billing_city' => 'Lyon', 'billing_email' => 'compta@cycle.test'] as $code => $v) {
            FieldValue::create(['field_definition_id' => FieldDefinition::where('code', $code)->value('id'), 'model_type' => 'company', 'model_id' => $c->id, 'value' => $v]);
        }
        WalletLedger::credit($c, 5000, 'admin_adjustment', description: 'prepaid');

        $ttc = 2900 + \App\Core\Billing\TaxResolver::compute(2900, \App\Core\Billing\TaxResolver::resolveRateBps($c)); // 3480
        $this->assertNull(PaidActivationGate::refusal($c, $ttc), 'balance 5000 covers 3480');
        ModuleEnabled::dispatch($c, 'logistics_tracking');

        $invoice = Invoice::where('company_id', $c->id)->whereNotNull('finalized_at')->latest('id')->firstOrFail();
        $this->assertSame($ttc, (int) $invoice->wallet_credit_applied, 'the wallet is really debited at invoicing');
        $this->assertSame(0, (int) $invoice->amount_due, 'nothing left owed : no hidden deferred payment');
        $this->assertSame(5000 - $ttc, WalletLedger::balance($c->fresh()));

        $this->assertSame('deferred_payment_not_allowed', PaidActivationGate::refusal($c->fresh(), $ttc)['code'], 'a second purchase beyond the remaining 1520 is refused');
        $this->assertStringContainsString('Cache::lock("paid-activation:{$company->id}"', file_get_contents(app_path('Core/Billing/DeferredPaymentPolicy.php')), 'two close purchases run one after the other');
        $this->assertStringContainsString('DeferredPaymentPolicy::spendLock($company', file_get_contents(app_path('Modules/Core/Modules/Http/CompanyModuleController.php')));
    }

    public function test_rounding_is_down_to_the_cent_for_prorata_and_tax(): void
    {
        $this->assertStringContainsString('(int) floor($daysRemaining / $totalDays * $newPriceCents)', file_get_contents(app_path('Core/Billing/ProrationCalculator.php')));
        $this->assertStringContainsString('(int) floor($subtotal * $rateBps / 10000)', file_get_contents(app_path('Core/Billing/TaxResolver.php')));
    }
}
