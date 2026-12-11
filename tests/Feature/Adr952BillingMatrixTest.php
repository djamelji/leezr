<?php

namespace Tests\Feature;

use App\Core\Billing\Listeners\AddonBillingListener;
use App\Core\Billing\Invoice;
use App\Core\Billing\InvoiceLine;
use App\Core\Billing\PlatformBillingPolicy;
use App\Core\Billing\Subscription;
use App\Core\Billing\TaxResolver;
use App\Core\Events\ModuleEnabled;
use App\Core\Models\Company;
use App\Core\Modules\ModuleRegistry;
use App\Core\Modules\PlatformModule;
use App\Core\Plans\PlanRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * ADR-952 — billing matrix asked by the ChatGPT review : amount invoiced, period covered and next due date, for monthly
 * and yearly subscriptions, both proration strategies, months of 28 / 29 / 30 / 31 days, activation on the renewal
 * day ; the announced amount equals the invoiced one (tax included) ; a double activation never invoices twice.
 */
class Adr952BillingMatrixTest extends TestCase
{
    use RefreshDatabase;

    private function at(string $today, string $start, string $end, string $interval, string $strategy, int $monthly = 2900): array
    {
        $this->travelTo(CarbonImmutable::parse($today.' 10:00:00'));
        Cache::flush();
        PlatformBillingPolicy::instance()->update(['proration_strategy' => $strategy]);
        Cache::flush();

        return AddonBillingListener::alignedPeriod(new Subscription(['interval' => $interval, 'current_period_start' => $start, 'current_period_end' => $end]), $interval, $monthly);
    }

    public function test_the_matrix_amount_period_and_due_date(): void
    {
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        // [today, period start, period end (= next due date), interval, strategy] => [from, to, amount HT cents]
        $cases = [
            'february 28 days, mid-period' => [['2027-02-15', '2027-02-01', '2027-03-01', 'monthly', 'day_based'], ['2027-02-15', '2027-03-01', 1450]],
            'february 29 days (leap)' => [['2028-02-15', '2028-02-01', '2028-03-01', 'monthly', 'day_based'], ['2028-02-15', '2028-03-01', 1500]],
            '30-day month' => [['2026-11-11', '2026-11-01', '2026-12-01', 'monthly', 'day_based'], ['2026-11-11', '2026-12-01', 1933]],
            '31-day month (rounded down to the cent)' => [['2026-12-11', '2026-12-01', '2027-01-01', 'monthly', 'day_based'], ['2026-12-11', '2027-01-01', 1964]],
            'activation on the renewal day : full period' => [['2026-12-01', '2026-12-01', '2027-01-01', 'monthly', 'day_based'], ['2026-12-01', '2027-01-01', 2900]],
            'no proration : full monthly' => [['2026-12-11', '2026-12-01', '2027-01-01', 'monthly', 'none'], ['2026-12-11', '2027-01-01', 2900]],
            'yearly : 12 months prorated (183/365)' => [['2026-07-02', '2026-01-01', '2027-01-01', 'yearly', 'day_based'], ['2026-07-02', '2027-01-01', 17447]],
            'yearly, no proration : the full year' => [['2026-07-02', '2026-01-01', '2027-01-01', 'yearly', 'none'], ['2026-07-02', '2027-01-01', 34800]],
        ];
        foreach ($cases as $label => [$in, $expected]) {
            $this->assertSame($expected, $this->at(...$in), $label);
        }
        $this->assertSame(34800, AddonBillingListener::periodPrice(2900, 'yearly'), 'a yearly renewal bills twelve months, never one');
        // ADR-962.94 : the renewal writes the lines RenewalQuote::lines composes (add-ons at their period price)
        $this->assertStringContainsString('RenewalQuote::lines(', file_get_contents(app_path('Console/Commands/BillingRenewCommand.php')));
        $this->assertStringContainsString('AddonBillingListener::periodPrice((int) $addon->amount_cents, $interval)', file_get_contents(app_path('Core/Billing/RenewalQuote.php')));
    }

    public function test_announced_equals_invoiced_tax_included_and_a_double_activation_invoices_once(): void
    {
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        ModuleRegistry::sync();
        PlanRegistry::sync();
        \App\Core\Markets\MarketRegistry::sync();
        $this->travelTo(CarbonImmutable::parse('2026-12-11 10:00:00'));
        Cache::flush();
        PlatformBillingPolicy::instance()->update(['proration_strategy' => 'day_based']);
        Cache::flush();
        $company = Company::create(['name' => 'Matrix Co', 'slug' => 'matrix-co', 'plan_key' => 'pro', 'status' => 'active', 'market_key' => 'FR', 'jobdomain_key' => 'logistique']);
        $sub = Subscription::create(['company_id' => $company->id, 'plan_key' => 'pro', 'interval' => 'monthly', 'status' => 'active', 'provider' => 'internal', 'is_current' => 1,
            'current_period_start' => '2026-12-01', 'current_period_end' => '2027-01-01']);
        PlatformModule::where('key', 'logistics_tracking')->update(['addon_pricing' => ['pricing_model' => 'flat', 'pricing_metric' => 'none', 'pricing_params' => ['price_monthly' => 29]]]);

        [, $until, $ht] = AddonBillingListener::alignedPeriod($sub, 'monthly', 2900);
        $announcedTtc = $ht + TaxResolver::compute($ht, TaxResolver::resolveRateBps($company));

        ModuleEnabled::dispatch($company, 'logistics_tracking');
        ModuleEnabled::dispatch($company, 'logistics_tracking'); // double click / replay

        $lines = InvoiceLine::where('type', 'addon')->where('module_key', 'logistics_tracking')->get();
        $this->assertCount(1, $lines, 'one operation, one invoice line');
        $invoice = Invoice::find($lines->first()->invoice_id);
        $this->assertSame($ht, (int) $lines->first()->unit_amount);
        $this->assertSame($announcedTtc, (int) $invoice->amount, 'what the purchase dialog announces is what is invoiced, tax included');
        $this->assertSame('2027-01-01', $until);
        $this->assertSame('2027-01-01', substr((string) $invoice->period_end, 0, 10), 'covers until the subscription due date');
    }
}
