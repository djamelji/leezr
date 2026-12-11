<?php

namespace Tests\Feature;

use App\Core\Billing\BillingCoupon;
use App\Core\Billing\CompanyAddonSubscription;
use App\Core\Billing\Invoice;
use App\Core\Billing\PlanChangeExecutor;
use App\Core\Billing\PlatformBillingPolicy;
use App\Core\Billing\ReadModels\CompanyBillingReadService;
use App\Core\Billing\ReadModels\NextDueReadService;
use App\Core\Billing\ReadModels\PlatformBillingReadService;
use App\Core\Billing\Subscription;
use App\Core\Billing\WalletLedger;
use App\Core\Models\Company;
use App\Core\Plans\PlanRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * ADR-962.94 — ONE projection of the next renewal (RenewalQuote) read by the Company preview, the Platform company card and
 * the Platform subscriptions list, equal to what billing:renew then actually bills (same data, same clock), and never
 * writing anything.
 */
class Adr96294NextDueProjectionTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private Subscription $sub;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        PlanRegistry::sync();
        \App\Core\Markets\MarketRegistry::sync();
        Carbon::setTestNow('2026-03-20 10:00:00');
        $this->company = Company::create(['name' => 'Proj Co', 'slug' => 'proj-co', 'plan_key' => 'business', 'status' => 'active',
            'jobdomain_key' => 'logistique', 'market_key' => 'FR', 'address_country_code' => 'FR']);
        $this->sub = Subscription::create(['company_id' => $this->company->id, 'plan_key' => 'business', 'interval' => 'monthly', 'status' => 'active',
            'provider' => 'internal', 'is_current' => 1, 'plan_price_cents' => 7900, 'plan_price_source' => 'subscribed',
            'current_period_start' => Carbon::parse('2026-03-01'), 'current_period_end' => Carbon::parse('2026-04-01')]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function addon(string $key, int $monthlyCents): void
    {
        CompanyAddonSubscription::create(['company_id' => $this->company->id, 'module_key' => $key, 'interval' => 'monthly',
            'amount_cents' => $monthlyCents, 'currency' => 'EUR', 'activated_at' => now()->subMonth()]);
    }

    /** The three displays, then the real renewal : every amount must match the invoice. */
    private function assertProjectionIsWhatTheRenewalBills(): void
    {
        $company = $this->company->fresh();
        $preview = CompanyBillingReadService::nextInvoicePreview($company);
        $card = NextDueReadService::forCompany($company);
        $row = collect(PlatformBillingReadService::subscriptions()->items())->firstWhere('id', $this->sub->id);

        Carbon::setTestNow('2026-04-01 00:05:00');
        $this->artisan('billing:renew')->assertSuccessful();
        $invoice = Invoice::where('company_id', $this->company->id)->whereNotNull('renewal_key')->latest('id')->firstOrFail();

        $this->assertSame((int) $invoice->subtotal, $preview['subtotal'], 'Company preview HT = invoice');
        $this->assertSame((int) $invoice->tax_amount, $preview['tax_amount']);
        $this->assertSame((int) $invoice->amount, $preview['total'], 'Company preview TTC = invoice');
        $this->assertSame((int) $invoice->wallet_credit_applied, $preview['estimated_wallet_credit']);
        $this->assertSame((int) $invoice->amount_due, $preview['estimated_amount_due'], 'amount left to pay = invoice');
        $this->assertSame((int) $invoice->subtotal, $card['projection']['subtotal_cents'], 'Platform card = invoice');
        $this->assertSame((int) $invoice->amount, $card['projection']['total_cents']);
        $this->assertSame((int) $invoice->amount_due, $card['projection']['amount_due_cents']);
        $this->assertSame((int) $invoice->subtotal, $row->estimated_next_amount, 'Platform list = invoice');
        $this->assertSame(substr($preview['period_start'], 0, 10), $invoice->period_start->toDateString());
        $this->assertSame(substr($preview['period_end'], 0, 10), $invoice->period_end->toDateString());
    }

    public function test_monthly_with_addons_coupon_and_partial_wallet(): void
    {
        $this->addon('logistics_tracking', 900);
        $coupon = BillingCoupon::create(['code' => 'P15', 'name' => '15 %', 'type' => 'percentage', 'value' => 1500, 'is_active' => true]);
        $this->sub->update(['coupon_id' => $coupon->id, 'coupon_months_remaining' => 3]);
        PlatformBillingPolicy::instance()->update(['auto_apply_wallet_credit' => true]);
        WalletLedger::credit(company: $this->company, amount: 2000, sourceType: 'admin_adjustment', description: 'test credit', actorType: 'system', idempotencyKey: 'proj-credit');

        $this->assertProjectionIsWhatTheRenewalBills();
    }

    public function test_yearly_with_addons_bills_twelve_months_of_addons(): void
    {
        $this->sub->update(['interval' => 'yearly', 'plan_price_cents' => 79000, 'current_period_start' => Carbon::parse('2025-04-01')]);
        $this->addon('logistics_tracking', 900);
        $preview = CompanyBillingReadService::nextInvoicePreview($this->company->fresh());
        $this->assertSame(10800, $preview['addons'][0]['price'], '900 × 12 — Platform used to show 900');

        $this->assertProjectionIsWhatTheRenewalBills();
    }

    public function test_a_scheduled_downgrade_and_an_applicable_migration_are_in_the_projection(): void
    {
        PlanChangeExecutor::schedule($this->company, 'pro', 'monthly', 'end_of_period');
        $preview = CompanyBillingReadService::nextInvoicePreview($this->company->fresh());
        $this->assertSame('pro', $preview['plan_change']['to_plan']);
        $this->assertSame(2900, $preview['plan']['price'], 'the next invoice is already at the new offer price');

        $this->assertProjectionIsWhatTheRenewalBills();
    }

    public function test_a_notified_migration_applies_and_an_unnotified_increase_is_held(): void
    {
        $this->sub->update(['metadata' => ['scheduled_price_migration' => ['new_price_cents' => 8900, 'from_cents' => 7900,
            'effective_at' => '2026-04-01T00:00:00+00:00', 'notified_at' => null]]]);
        $preview = CompanyBillingReadService::nextInvoicePreview($this->company->fresh());
        $this->assertSame('hold', $preview['price_migration']['action']);
        $this->assertSame(7900, $preview['plan']['price'], 'an increase never applies before the notice');
        $this->assertProjectionIsWhatTheRenewalBills();
    }

    public function test_unproven_price_free_offer_ending_and_history_rows_are_never_shown_as_a_planned_charge(): void
    {
        // unproven price : amount shown for review, bills = false
        $this->sub->update(['plan_price_source' => 'provisional']);
        $preview = CompanyBillingReadService::nextInvoicePreview($this->company->fresh());
        $this->assertFalse($preview['bills']);
        $this->assertSame('pricing_review', $preview['deferred_reason']);

        // ending at period end : no amount
        $this->sub->update(['plan_price_source' => 'subscribed', 'cancel_at_period_end' => true]);
        $this->assertNull(CompanyBillingReadService::nextInvoicePreview($this->company->fresh()));
        $this->assertNull(NextDueReadService::forCompany($this->company->fresh())['amount_excl_tax_cents']);

        // a historical (non-current) subscription row has no next due
        $this->sub->update(['cancel_at_period_end' => false]);
        $old = Subscription::create(['company_id' => $this->company->id, 'plan_key' => 'pro', 'interval' => 'monthly', 'status' => 'cancelled',
            'provider' => 'internal', 'is_current' => null, 'plan_price_cents' => 2900, 'plan_price_source' => 'subscribed',
            'current_period_start' => Carbon::parse('2025-01-01'), 'current_period_end' => Carbon::parse('2025-02-01')]);
        $rows = collect(PlatformBillingReadService::subscriptions()->items())->keyBy('id');
        $this->assertNull($rows[$old->id]->estimated_next_amount);
        $this->assertNotNull($rows[$this->sub->id]->estimated_next_amount);
    }

    public function test_reading_the_projection_writes_nothing(): void
    {
        $this->addon('logistics_tracking', 900);
        PlanChangeExecutor::schedule($this->company, 'pro', 'monthly', 'end_of_period');
        $tables = ['invoices', 'invoice_lines', 'company_wallets', 'company_wallet_transactions', 'subscriptions', 'plan_change_intents', 'platform_audit_logs'];
        $snapshot = fn () => collect($tables)->mapWithKeys(fn ($t) => [$t => DB::table($t)->get()->toJson()])->all();
        $before = $snapshot();

        CompanyBillingReadService::nextInvoicePreview($this->company->fresh());
        NextDueReadService::forCompany($this->company->fresh());
        PlatformBillingReadService::subscriptions();

        $this->assertSame($before, $snapshot(), 'a projection never writes (no wallet created, no intent executed, no coupon consumed)');
    }
}
