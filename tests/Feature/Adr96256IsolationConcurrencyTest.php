<?php

namespace Tests\Feature;

use App\Core\Billing\Adapters\StripePaymentAdapter;
use App\Core\Billing\CompanyPaymentCustomer;
use App\Core\Billing\CompanyPaymentProfile;
use App\Core\Billing\Dunning\DunningTransitioner;
use App\Core\Billing\DunningEngine;
use App\Core\Billing\Invoice;
use App\Core\Billing\InvoiceBatchPayService;
use App\Core\Billing\InvoiceIssuer;
use App\Core\Billing\Payment;
use App\Core\Billing\PlatformBillingPolicy;
use App\Core\Billing\PlatformPaymentModule;
use App\Core\Billing\Subscription;
use App\Core\Billing\WalletLedger;
use App\Core\Models\Company;
use App\Core\Models\User;
use App\Core\Modules\ModuleRegistry;
use App\Core\Plans\PlanRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * ADR-962.56 — conditions set before the first Stripe TEST transactions on the shared DEV :
 *  - a Stripe TEST account serves several environments : an event whose Stripe customer does not belong to THIS
 *    environment (or to the company it names) is ignored without any write, even if the local ids exist here ;
 *  - a customer payment and an automatic retry can never both collect the same invoice : the customer payment holds
 *    the invoice's recovery claim until its confirmation ; money collected for an invoice settled meanwhile is credited
 *    to the wallet, never lost.
 */
class Adr96256IsolationConcurrencyTest extends TestCase
{
    use RefreshDatabase;

    private const WEBHOOK_SECRET = 'whsec_test_96256';

    private Company $company;

    private Invoice $invoice;

    public array $offSession = [];

    public string $onSessionStatus = 'succeeded';

    public array $onSessionMeta = [];

    public array $canceled = [];

    public bool $stripeDown = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        ModuleRegistry::sync();
        PlanRegistry::sync();
        PlatformPaymentModule::create(['provider_key' => 'stripe', 'name' => 'Stripe', 'is_installed' => true, 'is_active' => true, 'health_status' => 'healthy']);
        config(['billing.stripe.webhook_secret' => self::WEBHOOK_SECRET]);

        $owner = User::factory()->create();
        $this->company = Company::create(['name' => 'Iso Co', 'slug' => 'iso-co', 'plan_key' => 'pro', 'status' => 'active', 'jobdomain_key' => 'logistique']);
        $this->company->memberships()->create(['user_id' => $owner->id, 'role' => 'owner']);
        $sub = Subscription::create(['company_id' => $this->company->id, 'plan_key' => 'pro', 'interval' => 'monthly', 'status' => 'active',
            'provider' => 'internal', 'current_period_start' => now()->subMonth(), 'current_period_end' => now()]);
        CompanyPaymentCustomer::create(['company_id' => $this->company->id, 'provider_key' => 'stripe', 'provider_customer_id' => 'cus_here']);
        CompanyPaymentProfile::create(['company_id' => $this->company->id, 'provider_key' => 'stripe', 'provider_payment_method_id' => 'pm_here',
            'method_key' => 'card', 'label' => 'Visa 4242', 'is_default' => true, 'metadata' => []]);
        $draft = InvoiceIssuer::createDraft($this->company, $sub->id);
        InvoiceIssuer::addLine($draft, 'plan', 'Pro plan', 2900);
        $this->invoice = InvoiceIssuer::finalize($draft);

        $test = $this;
        $this->app->instance(StripePaymentAdapter::class, new class($test) extends StripePaymentAdapter
        {
            public function __construct(private $t) {}

            protected function callStripeCreatePaymentIntentWithMethod(int $amount, string $currency, string $customerId, string $paymentMethodId, array $metadata, array $opts = [])
            {
                $this->t->offSession[] = $amount;

                return \Stripe\PaymentIntent::constructFrom(['id' => 'pi_off_'.count($this->t->offSession), 'object' => 'payment_intent', 'status' => 'succeeded', 'amount' => $amount, 'amount_received' => $amount]);
            }

            public function createOnSessionPaymentIntent(int $amount, string $currency, Company $company, array $metadata = []): \Stripe\PaymentIntent
            {
                $this->t->onSessionMeta = $metadata + ['amount' => $amount];

                return \Stripe\PaymentIntent::constructFrom(['id' => 'pi_on_1', 'object' => 'payment_intent', 'client_secret' => 'pi_on_1_secret_x', 'status' => 'requires_payment_method', 'amount' => $amount]);
            }

            public function cancelPaymentIntent(string $paymentIntentId): void
            {
                $this->t->canceled[] = $paymentIntentId;
                $this->t->onSessionStatus = 'canceled';
            }

            public function retrievePaymentIntent(string $paymentIntentId)
            {
                if ($this->t->stripeDown) {
                    throw new \RuntimeException('stripe unreachable');
                }
                $m = $this->t->onSessionMeta;

                return \Stripe\PaymentIntent::constructFrom(['id' => $paymentIntentId, 'object' => 'payment_intent', 'status' => $this->t->onSessionStatus,
                    'amount' => $m['amount'], 'amount_received' => $m['amount'], 'payment_method' => null,
                    'metadata' => array_diff_key($m, ['amount' => 1])]);
            }
        });
    }

    private function event(string $type, string $customer, string $pi = 'pi_foreign'): \Illuminate\Testing\TestResponse
    {
        $payload = json_encode(['id' => 'evt_'.uniqid(), 'type' => $type, 'created' => time(), 'data' => ['object' => [
            'id' => $pi, 'object' => 'payment_intent', 'amount' => $this->invoice->amount_due, 'amount_received' => $this->invoice->amount_due,
            'currency' => 'eur', 'customer' => $customer, 'payment_method' => 'pm_x',
            'metadata' => ['company_id' => (string) $this->company->id, 'invoice_id' => (string) $this->invoice->id],
            'last_payment_error' => $type === 'payment_intent.payment_failed' ? ['code' => 'card_declined'] : null,
        ]]]);
        $ts = time();

        return $this->call('POST', '/api/webhooks/payments/stripe', [], [], [], ['HTTP_STRIPE_SIGNATURE' => "t={$ts},v1=".hash_hmac('sha256', "{$ts}.{$payload}", self::WEBHOOK_SECRET), 'CONTENT_TYPE' => 'application/json'], $payload);
    }

    public function test_an_event_from_another_environment_is_ignored_even_when_its_local_ids_exist_here(): void
    {
        $this->event('payment_intent.succeeded', 'cus_of_a_local_clone')->assertOk();
        $this->event('payment_intent.payment_failed', 'cus_of_a_local_clone', 'pi_foreign_2')->assertOk();

        $this->assertSame(0, Payment::count(), 'no write');
        $this->assertSame('open', $this->invoice->fresh()->status);
    }

    public function test_an_event_whose_customer_belongs_to_another_company_is_ignored(): void
    {
        $other = Company::create(['name' => 'Other Co', 'slug' => 'other-co', 'plan_key' => 'pro', 'status' => 'active', 'jobdomain_key' => 'logistique']);
        CompanyPaymentCustomer::create(['company_id' => $other->id, 'provider_key' => 'stripe', 'provider_customer_id' => 'cus_other']);

        $this->event('payment_intent.succeeded', 'cus_other')->assertOk();

        $this->assertSame(0, Payment::count());
        $this->assertSame('open', $this->invoice->fresh()->status);
    }

    public function test_an_event_of_this_environment_is_applied(): void
    {
        $this->event('payment_intent.succeeded', 'cus_here', 'pi_ok')->assertOk();

        $this->assertSame('paid', $this->invoice->fresh()->status);
    }

    public function test_a_customer_payment_holds_the_invoice_against_the_scheduled_retry(): void
    {
        DunningTransitioner::markOverdue($this->invoice, PlatformBillingPolicy::instance());
        $r = InvoiceBatchPayService::createPaymentIntent($this->company, [$this->invoice->id]);
        $this->assertSame('payment_required', $r['mode']);

        // the scheduled retry falls due while the customer is on the payment page (within the hold)
        Invoice::withoutGlobalScopes()->where('id', $this->invoice->id)->update(['next_retry_at' => now()->subMinute()]);
        $this->assertSame('claimed_elsewhere', DunningEngine::retryIfDue($this->invoice->fresh(), 'test'));
        $this->assertSame('claimed_elsewhere', DunningEngine::customerAttempt($this->invoice->fresh()));
        $this->assertSame([], $this->offSession, 'no off-session charge while the customer pays');

        InvoiceBatchPayService::confirmPayment($this->company, 'pi_on_1');
        $this->assertSame('paid', $this->invoice->fresh()->status);
        $this->assertTrue(Cache::lock("billing:dunning:invoice:{$this->invoice->id}", 1)->get(), 'hold released at confirmation');
    }

    private function abandonedThenRetry(string $intentStatus): string
    {
        DunningTransitioner::markOverdue($this->invoice, PlatformBillingPolicy::instance());
        InvoiceBatchPayService::createPaymentIntent($this->company, [$this->invoice->id]);
        $this->onSessionStatus = $intentStatus;
        // 20 min later : the hold expired, the scheduled retry falls due
        $this->travel(20)->minutes();
        Cache::lock("billing:dunning:invoice:{$this->invoice->id}")->forceRelease();
        Invoice::withoutGlobalScopes()->where('id', $this->invoice->id)->update(['next_retry_at' => now()->subMinute()]);

        return DunningEngine::retryIfDue($this->invoice->fresh(), 'test');
    }

    public function test_after_the_hold_an_abandoned_customer_payment_is_cancelled_at_stripe_then_the_retry_charges(): void
    {
        $this->abandonedThenRetry('requires_payment_method');

        $this->assertSame(['pi_on_1'], $this->canceled, 'the customer can no longer confirm it');
        $this->assertSame('canceled', Payment::where('provider_payment_id', 'pi_on_1-inv-'.$this->invoice->id)->value('status'));
        $this->assertCount(1, $this->offSession, 'the retry is then the only collection');
    }

    public function test_after_the_hold_a_customer_payment_still_moving_at_stripe_blocks_the_retry(): void
    {
        $this->assertSame('in_flight', $this->abandonedThenRetry('succeeded'));
        $this->assertSame([], $this->offSession);
        $this->assertSame([], $this->canceled);
    }

    public function test_when_stripe_cannot_be_asked_no_second_charge_is_taken(): void
    {
        $this->stripeDown = true;
        $this->assertSame('in_flight', $this->abandonedThenRetry('requires_payment_method'));
        $this->assertSame([], $this->offSession);
    }

    public function test_an_overpayment_is_visible_to_the_operator_until_decided(): void
    {
        InvoiceBatchPayService::createPaymentIntent($this->company, [$this->invoice->id]);
        Invoice::withoutGlobalScopes()->where('id', $this->invoice->id)->update(['status' => 'paid', 'amount_due' => 0, 'paid_at' => now()]);
        InvoiceBatchPayService::confirmPayment($this->company, 'pi_on_1');

        $status = app(\App\Modules\Platform\Billing\Http\PlatformBillingController::class)->recoveryStatus()->getData(true);
        $this->assertSame(1, $status['overpayments_to_review']);
        $this->assertSame('warning', $status['status']);
    }

    public function test_a_bank_payment_stuck_in_processing_is_visible_and_still_blocks(): void
    {
        Payment::create(['company_id' => $this->company->id, 'invoice_id' => $this->invoice->id, 'amount' => 1200, 'currency' => 'EUR',
            'status' => 'processing', 'provider' => 'stripe', 'provider_payment_id' => 'pi_lost_webhook']);
        $this->travel(11)->days();

        $status = app(\App\Modules\Platform\Billing\Http\PlatformBillingController::class)->recoveryStatus()->getData(true);
        $this->assertSame(1, $status['stuck_processing_payments']);
        $this->assertSame('warning', $status['status']);
        $this->assertTrue(\App\Core\Billing\PaymentInFlight::forInvoice($this->invoice->id), 'never a second collection on doubt');
    }

    public function test_an_invoice_held_by_a_running_attempt_is_not_offered(): void
    {
        $lock = Cache::lock("billing:dunning:invoice:{$this->invoice->id}", 600);
        $lock->get();

        $this->expectException(\RuntimeException::class);
        try {
            InvoiceBatchPayService::createPaymentIntent($this->company, [$this->invoice->id]);
        } finally {
            $lock->release();
        }
    }

    public function test_money_collected_for_an_invoice_settled_meanwhile_is_credited_never_lost(): void
    {
        InvoiceBatchPayService::createPaymentIntent($this->company, [$this->invoice->id]);
        $due = $this->invoice->fresh()->amount_due;
        // settled by another way while the customer was on the payment page (e.g. an older SEPA debit confirmed)
        Invoice::withoutGlobalScopes()->where('id', $this->invoice->id)->update(['status' => 'paid', 'amount_due' => 0, 'paid_at' => now()]);

        InvoiceBatchPayService::confirmPayment($this->company, 'pi_on_1');
        InvoiceBatchPayService::confirmPayment($this->company, 'pi_on_1'); // replay

        $this->assertSame($due, WalletLedger::balance($this->company), 'credited once');
        $this->assertDatabaseHas('platform_audit_logs', ['action' => 'billing.payment_after_settlement']);
    }
}
