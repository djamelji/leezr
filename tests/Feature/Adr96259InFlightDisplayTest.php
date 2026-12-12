<?php

namespace Tests\Feature;

use App\Core\Billing\Invoice;
use App\Core\Billing\Payment;
use App\Core\Billing\ReadModels\CompanyBillingReadService;
use App\Core\Models\Company;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * ADR-962.59 — a customer never sees « à payer » an invoice their bank is already paying : the read models mark it
 * « paiement en cours » (server state, no front-end computation), it is no payment issue, and no second payment is
 * offered. Read-only : nothing is asked to Stripe.
 */
class Adr96259InFlightDisplayTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        \App\Core\Markets\MarketRegistry::sync();
    }

    private function company(string $name): Company
    {
        return Company::create(['jobdomain_key' => 'logistique', 'name' => $name, 'slug' => \Illuminate\Support\Str::slug($name).'-'.uniqid(), 'market_key' => 'FR', 'address_country_code' => 'FR']);
    }

    private function inv(Company $c, array $o = []): Invoice
    {
        return Invoice::create(array_merge([
            'company_id' => $c->id, 'number' => uniqid('INV'), 'subtotal' => 1000, 'tax_amount' => 200,
            'tax_rate_bps' => 2000, 'amount' => 1200, 'amount_due' => 1200, 'wallet_credit_applied' => 0,
            'currency' => 'EUR', 'status' => 'overdue', 'issued_at' => now(), 'finalized_at' => now(), 'due_at' => now()->subDays(3),
        ], $o));
    }

    private function processing(Company $c, Invoice $i): void
    {
        Payment::create(['company_id' => $c->id, 'invoice_id' => $i->id, 'amount' => 1200, 'currency' => 'EUR',
            'status' => 'processing', 'provider' => 'stripe', 'provider_payment_id' => 'pi_proc_'.$i->id]);
    }

    public function test_an_overdue_invoice_whose_debit_is_processing_is_in_flight_not_a_payment_issue(): void
    {
        $c = $this->company('Sepa Running');
        $i = $this->inv($c);
        Payment::create(['company_id' => $c->id, 'invoice_id' => $i->id, 'amount' => 1200, 'currency' => 'EUR', 'status' => 'failed', 'provider' => 'stripe', 'provider_payment_id' => 'pi_old']);
        $this->processing($c, $i);

        $ov = CompanyBillingReadService::overview($c);
        $this->assertSame(0, $ov['invoices_overdue']);
        $this->assertFalse($ov['has_payment_issue'], 'the bank is paying : nothing to regularise');
        $this->assertSame(1, $ov['invoices_in_flight']);
        $this->assertSame(1200, $ov['in_flight_amount']);

        $list = CompanyBillingReadService::invoices($c)->getCollection();
        $this->assertTrue($list->first()->payment_in_flight);
        $this->assertTrue(CompanyBillingReadService::invoiceDetail($c, $i->id)['payment_in_flight']);
    }

    public function test_a_refused_payment_without_a_running_debit_stays_to_regularise(): void
    {
        $c = $this->company('Refused');
        $i = $this->inv($c);
        Payment::create(['company_id' => $c->id, 'invoice_id' => $i->id, 'amount' => 1200, 'currency' => 'EUR', 'status' => 'failed', 'provider' => 'stripe', 'provider_payment_id' => 'pi_ko']);

        $ov = CompanyBillingReadService::overview($c);
        $this->assertSame(1, $ov['invoices_overdue']);
        $this->assertTrue($ov['has_payment_issue']);
        $this->assertSame(0, $ov['invoices_in_flight']);
        $this->assertFalse(CompanyBillingReadService::invoiceDetail($c, $i->id)['payment_in_flight']);
    }

    public function test_another_company_s_running_debit_changes_nothing_here(): void
    {
        $a = $this->company('A');
        $b = $this->company('B');
        $ia = $this->inv($a);
        $this->processing($b, $this->inv($b));

        $this->assertSame(1, CompanyBillingReadService::overview($a)['invoices_overdue']);
        $this->assertFalse(CompanyBillingReadService::invoiceDetail($a, $ia->id)['payment_in_flight']);
    }

    public function test_a_suspended_customer_can_pay_online_what_lifts_the_suspension(): void
    {
        $c = $this->company('Suspended');
        \App\Core\Billing\Subscription::create(['company_id' => $c->id, 'plan_key' => 'pro', 'interval' => 'monthly', 'status' => 'suspended',
            'provider' => 'internal', 'current_period_start' => now()->subMonth(), 'current_period_end' => now(), 'plan_price_cents' => 1000]);
        $this->inv($c);
        \App\Core\Billing\PlatformPaymentModule::updateOrCreate(['provider_key' => 'stripe'], ['name' => 'Stripe', 'is_installed' => true, 'is_active' => true,
            'credentials' => ['mode' => 'test', 'test_publishable_key' => 'pk_test_x', 'test_secret_key' => 'sk_test_x']]);

        $this->assertTrue(CompanyBillingReadService::overview($c)['can_pay_online']);
    }

    public function test_the_platform_next_due_says_payment_processing_with_no_action(): void
    {
        $c = $this->company('NextDue');
        \App\Core\Billing\Subscription::create(['company_id' => $c->id, 'plan_key' => 'pro', 'interval' => 'monthly', 'status' => 'past_due',
            'provider' => 'internal', 'current_period_start' => now()->subMonth(), 'current_period_end' => now(), 'plan_price_cents' => 1000]);
        $i = $this->inv($c, ['next_retry_at' => now()->addDay()]);
        $this->processing($c, $i);

        $d = \App\Core\Billing\ReadModels\NextDueReadService::forCompany($c);
        $this->assertSame('payment_processing', $d['state']);
        $this->assertSame('none', $d['next_action']);
        $this->assertTrue($d['outstanding'][0]['payment_in_flight']);
    }
}
