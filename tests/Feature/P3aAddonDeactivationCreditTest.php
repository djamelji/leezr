<?php

namespace Tests\Feature;

use App\Core\Billing\AddonDeactivationCredit;
use App\Core\Billing\CompanyAddonSubscription;
use App\Core\Billing\CreditNote;
use App\Core\Billing\Invoice;
use App\Core\Billing\InvoiceLine;
use App\Core\Billing\Listeners\AddonCreditListener;
use App\Core\Billing\PlatformBillingPolicy;
use App\Core\Billing\Subscription;
use App\Core\Billing\WalletLedger;
use App\Core\Events\ModuleDisabled;
use App\Core\Models\Company;
use App\Core\Modules\ModuleRegistry;
use App\Core\Modules\PlatformModule;
use App\Core\Plans\PlanRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * P3-a — the immediate add-on deactivation credit rests on the financial proofs : the line invoiced for the running
 * period (contractual amount), the share of its invoice collected, credit notes deducted, the days left. Never
 * activated_at + interval (0 from the second period on), never today's catalogue price, never twice.
 */
class P3aAddonDeactivationCreditTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private Subscription $sub;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        ModuleRegistry::sync();
        PlanRegistry::sync();
        $this->company = Company::create(['name' => 'Credit Co', 'slug' => 'credit-co', 'plan_key' => 'pro', 'status' => 'active', 'jobdomain_key' => 'logistique']);
        WalletLedger::ensureWallet($this->company);
        PlatformBillingPolicy::instance()->update(['addon_deactivation_timing' => 'immediate']);
        PlatformBillingPolicy::clearCache();
        $this->subscription('monthly', 10, 20);
    }

    private function subscription(string $interval, int $daysAgo, int $daysLeft, string $status = 'active'): void
    {
        Subscription::where('company_id', $this->company->id)->update(['is_current' => 0]);
        $this->sub = Subscription::create(['company_id' => $this->company->id, 'plan_key' => 'pro', 'interval' => $interval,
            'status' => $status, 'provider' => 'internal', 'is_current' => 1,
            'current_period_start' => now()->subDays($daysAgo)->startOfDay(), 'current_period_end' => now()->addDays($daysLeft)->startOfDay()]);
    }

    private function addon(int $activatedDaysAgo = 70, int $amount = 2900): CompanyAddonSubscription
    {
        return CompanyAddonSubscription::create(['company_id' => $this->company->id, 'module_key' => 'logistics_tracking',
            'amount_cents' => $amount, 'currency' => 'EUR', 'interval' => $this->sub->interval, 'activated_at' => now()->subDays($activatedDaysAgo)]);
    }

    /** an invoice carrying the add-on line for [start, end) — status paid / open, wallet part, as issued */
    private function invoice(int $line, CarbonImmutable $start, CarbonImmutable $end, string $status = 'paid', int $wallet = 0, int $planLine = 0): Invoice
    {
        $total = $line + $planLine;
        $inv = Invoice::create(['company_id' => $this->company->id, 'subscription_id' => $this->sub->id, 'number' => 'CR-'.uniqid(),
            'subtotal' => $total, 'tax_amount' => 0, 'tax_rate_bps' => 0, 'amount' => $total, 'wallet_credit_applied' => $wallet,
            'amount_due' => $status === 'paid' ? 0 : $total - $wallet, 'currency' => 'EUR', 'status' => $status,
            'period_start' => $start->toDateString(), 'period_end' => $end->toDateString(),
            'issued_at' => $start, 'finalized_at' => $start, 'paid_at' => $status === 'paid' ? $start : null]);
        if ($planLine) {
            InvoiceLine::create(['invoice_id' => $inv->id, 'type' => 'plan', 'description' => 'Plan', 'quantity' => 1, 'unit_amount' => $planLine, 'amount' => $planLine]);
        }
        InvoiceLine::create(['invoice_id' => $inv->id, 'type' => 'addon', 'module_key' => 'logistics_tracking', 'description' => 'Addon',
            'quantity' => 1, 'unit_amount' => $line, 'amount' => $line]);

        return $inv;
    }

    private function period(): array
    {
        return [CarbonImmutable::instance($this->sub->current_period_start), CarbonImmutable::instance($this->sub->current_period_end)];
    }

    private function deactivate(): int
    {
        $before = WalletLedger::balance($this->company);
        (new AddonCreditListener)->handle(new ModuleDisabled($this->company, 'logistics_tracking'));

        return WalletLedger::balance($this->company) - $before;
    }

    public function test_second_period_renewal_credits_the_days_left_where_activated_at_gave_zero(): void
    {
        $this->addon(70); // activated_at + 1 month : long past
        [$s, $e] = $this->period();
        $this->invoice(2900, $s, $e, planLine: 4900); // the renewal invoice : plan + add-on

        $this->assertSame(0, CompanyAddonSubscription::first()->proratedCreditCents()); // the old basis
        $this->assertSame((int) round(2900 * 20 / 30), $this->deactivate());
    }

    public function test_first_period_annexe_from_activation_to_period_end(): void
    {
        $this->addon(4);
        [, $e] = $this->period();
        $this->invoice(1500, CarbonImmutable::now()->subDays(4)->startOfDay(), $e); // prorated activation annexe : 24 days

        $this->assertSame((int) round(1500 * 20 / 24), $this->deactivate());
    }

    public function test_yearly_subscription(): void
    {
        $this->subscription('yearly', 65, 300);
        $this->addon(65);
        [$s, $e] = $this->period();
        $this->invoice(34800, $s, $e);

        $this->assertSame((int) round(34800 * 300 / 365), $this->deactivate());
    }

    public function test_trial_or_nothing_invoiced_credits_nothing(): void
    {
        $this->subscription('monthly', 3, 11, 'trialing');
        $this->addon(3);

        $this->assertSame(0, $this->deactivate());
        $this->assertNotNull(CompanyAddonSubscription::first()->deactivated_at); // deactivated all the same
    }

    public function test_unpaid_credits_nothing_and_partly_settled_credits_its_share(): void
    {
        $this->addon(70);
        [$s, $e] = $this->period();
        $inv = $this->invoice(3000, $s, $e, 'open');
        $this->assertSame(0, AddonDeactivationCredit::compute($this->company, 'logistics_tracking')['cents']);

        $inv->update(['wallet_credit_applied' => 1500, 'amount_due' => 1500]);
        $this->assertSame((int) round(3000 * 20 / 30 * 0.5), $this->deactivate());
    }

    public function test_the_contractual_amount_not_todays_catalogue_price(): void
    {
        PlatformModule::where('key', 'logistics_tracking')->update(['addon_pricing' => ['pricing_model' => 'flat', 'pricing_params' => ['price_monthly' => 99]]]);
        $this->addon(70, 2900);
        [$s, $e] = $this->period();
        $this->invoice(2900, $s, $e);

        $this->assertSame((int) round(2900 * 20 / 30), $this->deactivate());
    }

    public function test_credit_notes_already_issued_are_deducted(): void
    {
        $this->addon(70);
        [$s, $e] = $this->period();
        $inv = $this->invoice(3000, $s, $e);
        CreditNote::create(['number' => 'CN-1', 'company_id' => $this->company->id, 'invoice_id' => $inv->id, 'amount' => 3000,
            'currency' => 'EUR', 'reason' => 'refund', 'status' => 'applied', 'issued_at' => now()]);

        $this->assertSame(0, $this->deactivate()); // fully credited already : nothing more
    }

    public function test_never_credited_twice_for_the_same_paid_line(): void
    {
        $addon = $this->addon(70);
        [$s, $e] = $this->period();
        $this->invoice(2900, $s, $e);

        $first = $this->deactivate();
        $this->assertGreaterThan(0, $first);
        // reactivated without a new invoice, then deactivated again in the same period : the same line is not paid twice
        $addon->update(['deactivated_at' => null]);
        $this->assertSame(0, $this->deactivate());
        $this->assertSame(1, \App\Core\Billing\CompanyWalletTransaction::where('source_type', 'addon_prorated_credit')->count());
    }

    public function test_end_of_period_and_cancellation_credit_nothing(): void
    {
        PlatformBillingPolicy::instance()->update(['addon_deactivation_timing' => 'end_of_period']);
        PlatformBillingPolicy::clearCache();
        $this->addon(70);
        [$s, $e] = $this->period();
        $this->invoice(2900, $s, $e);

        $this->assertSame(0, $this->deactivate());
        $this->assertSame($e->toDateString(), CompanyAddonSubscription::first()->deactivated_at->toDateString());
    }
}
