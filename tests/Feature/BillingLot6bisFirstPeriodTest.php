<?php

namespace Tests\Feature;

use App\Core\Billing\Adapters\InternalPaymentAdapter;
use App\Core\Billing\Invoice;
use App\Core\Billing\NullPaymentGateway;
use App\Core\Billing\PlatformBillingPolicy;
use App\Core\Billing\Subscription;
use App\Core\Billing\WalletLedger;
use App\Core\Models\Company;
use App\Core\Modules\ModuleRegistry;
use App\Core\Plans\Plan;
use App\Core\Plans\PlanRegistry;
use App\Modules\Platform\Billing\UseCases\ApproveSubscriptionUseCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use Tests\Support\GivesFinancialBasis;
use Tests\TestCase;

/**
 * Billing Lot 6a-bis (P1) — no paid period starts without a financial basis, whatever the engine : the PROD engine
 * (`internal`) made a paid plan `active` with no invoice for a company coming back after its trial / an expiry.
 */
class BillingLot6bisFirstPeriodTest extends TestCase
{
    use RefreshDatabase, GivesFinancialBasis;

    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        \App\Core\Markets\MarketRegistry::sync();
        ModuleRegistry::sync();
        PlanRegistry::sync();
        $this->company = Company::create(['name' => 'Back Co', 'slug' => 'back-co', 'plan_key' => 'starter', 'status' => 'active', 'market_key' => 'FR', 'jobdomain_key' => 'logistique']);
        // it already had its trial, which expired : a new checkout gets no second trial (ADR-962.89)
        Subscription::create(['company_id' => $this->company->id, 'plan_key' => 'pro', 'interval' => 'monthly', 'status' => 'expired', 'provider' => 'internal',
            'trial_ends_at' => now()->subMonth(), 'current_period_start' => now()->subMonths(2), 'current_period_end' => now()->subMonth()]);
        Cache::flush();
    }

    private function invoices(): int
    {
        return Invoice::where('company_id', $this->company->id)->whereNotNull('finalized_at')->count();
    }

    public function test_internal_engine_without_a_financial_basis_activates_nothing_and_resumes_once_the_basis_exists(): void
    {
        $result = app(InternalPaymentAdapter::class)->createCheckout($this->company, 'pro', 'monthly');

        $sub = Subscription::find($result->subscriptionId);
        $this->assertSame('pending_payment', $sub->status, 'no paid period without a financial basis');
        $this->assertTrue($sub->restrictsBusinessAccess());
        $this->assertSame(0, $this->invoices());
        $this->assertSame('starter', $this->company->fresh()->plan_key, 'no paid entitlement');
        $this->assertSame(__('billing.first_period_refused.billing_identity_required'), $result->message, 'the reason is explicit');

        // the conditions are met (Platform authorises deferral) : the SAME checkout resumes on the same subscription
        $this->giveFinancialBasis($this->company);
        $again = app(InternalPaymentAdapter::class)->createCheckout($this->company->fresh(), 'pro', 'monthly');
        $this->assertSame($sub->id, $again->subscriptionId);
        $this->assertSame('active', $sub->fresh()->status);
        $this->assertSame('pro', $this->company->fresh()->plan_key);
        $invoice = Invoice::where('company_id', $this->company->id)->whereNotNull('finalized_at')->sole();
        $this->assertSame('open', $invoice->status, 'deferred : payable at its due date');
        $this->assertTrue($invoice->due_at->isFuture());
        $this->assertSame(2900, (int) $invoice->lines()->where('type', 'plan')->value('unit_amount'));

        // replay : already in place, never a second first invoice
        app(InternalPaymentAdapter::class)->createCheckout($this->company->fresh(), 'pro', 'monthly');
        $this->assertSame(1, $this->invoices());
        $this->assertSame(1, Subscription::where('company_id', $this->company->id)->where('is_current', 1)->count());
    }

    public function test_a_covering_prepaid_wallet_settles_the_first_period_immediately(): void
    {
        $this->giveFinancialBasis($this->company);
        $this->company->update(['deferred_payment_override' => 'inherit', 'deferred_payment_allowed' => false]); // manual mode : no deferral
        PlatformBillingPolicy::instance()->update(['auto_apply_wallet_credit' => true]);
        WalletLedger::credit($this->company, 10000, 'admin_adjustment', description: 'prepaid');

        $result = app(InternalPaymentAdapter::class)->createCheckout($this->company->fresh(), 'pro', 'monthly');

        $this->assertSame('active', Subscription::find($result->subscriptionId)->status);
        $invoice = Invoice::where('company_id', $this->company->id)->whereNotNull('finalized_at')->sole();
        $this->assertSame(0, (int) $invoice->amount_due, 'settled by the wallet at finalisation');
        $this->assertSame(10000 - (int) $invoice->amount, WalletLedger::balance($this->company->fresh()));
    }

    public function test_a_wallet_consumed_between_the_decision_and_the_invoice_activates_nothing(): void
    {
        $this->giveFinancialBasis($this->company);
        $this->company->update(['deferred_payment_override' => 'inherit', 'deferred_payment_allowed' => false]); // no deferral
        PlatformBillingPolicy::instance()->update(['auto_apply_wallet_credit' => true]);
        WalletLedger::credit($this->company, 10000, 'admin_adjustment', description: 'prepaid');
        // a renewal consumes the wallet once the decision (« wallet ») is taken, before this invoice is finalised
        $consumed = false;
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Database\Events\QueryExecuted::class, function ($q) use (&$consumed) {
            if (! $consumed && preg_match('/^insert into ["`]invoice_lines["`]/', $q->sql) === 1 /* ADR-969 — SQLite quotes "x", MySQL `x` */) {
                $consumed = true;
                WalletLedger::debit($this->company, 9000, 'admin_adjustment', description: 'renewal');
            }
        });

        $result = app(InternalPaymentAdapter::class)->createCheckout($this->company->fresh(), 'pro', 'monthly');

        $this->assertTrue($consumed);
        $this->assertSame('pending_payment', Subscription::find($result->subscriptionId)->status);
        $this->assertSame(0, $this->invoices(), 'the invoice and its wallet debit are rolled back');
        $this->assertSame('starter', $this->company->fresh()->plan_key);
    }

    public function test_a_repeated_stripe_checkout_reuses_its_pending_subscription_and_its_setup_intent(): void
    {
        $calls = [];
        $adapter = new class($calls) extends \App\Core\Billing\Adapters\StripePaymentAdapter
        {
            public function __construct(public array &$calls) {}

            protected function callStripeCreateSetupIntent(array $params, array $opts = [])
            {
                $this->calls[] = $opts['idempotency_key'] ?? null;

                return \Stripe\SetupIntent::constructFrom(['id' => 'seti_'.md5($opts['idempotency_key'] ?? ''), 'client_secret' => 'sec_'.md5($opts['idempotency_key'] ?? '')]);
            }

            protected function callStripeCreateCustomer(\App\Core\Models\Company $company, array $opts = [])
            {
                $this->calls[] = $opts['idempotency_key'] ?? null;

                return \Stripe\Customer::constructFrom(['id' => 'cus_'.$company->id]);
            }
        };

        $a = $adapter->createCheckout($this->company, 'pro', 'monthly');
        $b = $adapter->createCheckout($this->company->fresh(), 'pro', 'monthly');

        $this->assertSame($a->subscriptionId, $b->subscriptionId, 'one pending subscription, reused');
        $this->assertSame('pending_payment', Subscription::find($a->subscriptionId)->status);
        $this->assertSame(1, Subscription::where('company_id', $this->company->id)->where('status', 'pending_payment')->count());
        $this->assertSame($a->clientSecret, $b->clientSecret, 'the same SetupIntent (same idempotency key)');
        $this->assertSame('billing:customer:'.$this->company->id, $calls[0], 'the Stripe customer is created once, idempotently');
        $this->assertSame(0, $this->invoices());
    }

    public function test_the_null_engine_follows_the_same_rule(): void
    {
        $result = (new NullPaymentGateway)->createCheckout($this->company, 'pro', 'monthly');

        $this->assertSame('pending_payment', Subscription::find($result->subscriptionId)->status);
        $this->assertSame(0, $this->invoices());
    }

    public function test_an_approval_is_not_a_payment(): void
    {
        PlatformBillingPolicy::instance()->update(['admin_approval_required' => true]);
        Cache::flush();
        $pending = Subscription::find(app(InternalPaymentAdapter::class)->createCheckout($this->company, 'pro', 'monthly')->subscriptionId);
        $this->assertSame('pending', $pending->status);

        try {
            app(ApproveSubscriptionUseCase::class)->execute($pending->id);
            $this->fail('an approval without a financial basis must not activate a paid period');
        } catch (ValidationException $e) {
            $this->assertSame([__('billing.first_period_refused.billing_identity_required')], $e->errors()['subscription']);
        }
        $this->assertSame('pending', $pending->fresh()->status, 'nothing approved (rolled back)');
        $this->assertSame(0, $this->invoices());
        $this->assertSame('starter', $this->company->fresh()->plan_key);

        $this->giveFinancialBasis($this->company);
        $approved = app(ApproveSubscriptionUseCase::class)->execute($pending->id);
        $this->assertSame('active', $approved->status);
        $this->assertSame(1, $this->invoices(), 'the approved paid period is invoiced');
    }

    public function test_a_first_eligible_trial_and_a_free_plan_are_untouched(): void
    {
        $fresh = Company::create(['name' => 'New Co', 'slug' => 'new-co', 'plan_key' => 'starter', 'status' => 'active', 'market_key' => 'FR', 'jobdomain_key' => 'logistique']);
        $this->assertGreaterThan(0, (int) Plan::where('key', 'pro')->value('trial_days'));

        $trial = Subscription::find(app(InternalPaymentAdapter::class)->createCheckout($fresh, 'pro', 'monthly')->subscriptionId);
        $this->assertSame('trialing', $trial->status);
        $this->assertSame(0, Invoice::where('company_id', $fresh->id)->count());
    }
}
