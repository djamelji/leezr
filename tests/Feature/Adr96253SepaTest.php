<?php

namespace Tests\Feature;

use App\Core\Billing\Adapters\StripePaymentAdapter;
use App\Core\Billing\CompanyPaymentCustomer;
use App\Core\Billing\CompanyPaymentProfile;
use App\Core\Billing\DunningEngine;
use App\Core\Billing\Invoice;
use App\Core\Billing\InvoiceAutoChargeService;
use App\Core\Billing\InvoiceIssuer;
use App\Core\Billing\Payment;
use App\Core\Billing\PaymentInFlight;
use App\Core\Billing\PlatformPaymentModule;
use App\Core\Billing\ScheduledDebit;
use App\Core\Billing\Subscription;
use App\Core\Models\Company;
use App\Core\Models\User;
use App\Core\Modules\ModuleRegistry;
use App\Core\Plans\PlanRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Tests\TestCase;

/**
 * ADR-962.53 — SEPA, proven on Stripe TEST (RECETTE.md « SEPA ») and locked here : the mandate recorded by the
 * synchronous confirmation survives the setup_intent webhook ; a SEPA PaymentIntent allows sepa_debit ; a debit in
 * « processing » is not a failure and blocks every other collection ; the webhook ends it (collected / failed →
 * recovery) ; replays create nothing. The Stripe API is faked at its lowest level.
 */
class Adr96253SepaTest extends TestCase
{
    use RefreshDatabase;

    private const WEBHOOK_SECRET = 'whsec_test_96253';

    private Company $company;

    private Invoice $invoice;

    public array $calls = [];

    public string $nextStatus = 'processing';

    public ?string $bankCode = null;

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
        $this->company = Company::create(['name' => 'Sepa Co', 'slug' => 'sepa-co', 'plan_key' => 'pro', 'status' => 'active', 'jobdomain_key' => 'logistique']);
        $this->company->memberships()->create(['user_id' => $owner->id, 'role' => 'owner']);
        $sub = Subscription::create(['company_id' => $this->company->id, 'plan_key' => 'pro', 'interval' => 'monthly', 'status' => 'active',
            'provider' => 'internal', 'current_period_start' => now()->subMonth(), 'current_period_end' => now()]);
        CompanyPaymentCustomer::create(['company_id' => $this->company->id, 'provider_key' => 'stripe', 'provider_customer_id' => 'cus_96253']);
        CompanyPaymentProfile::create(['company_id' => $this->company->id, 'provider_key' => 'stripe', 'provider_payment_method_id' => 'pm_sepa',
            'method_key' => 'sepa_debit', 'label' => 'SEPA •••• 2606', 'is_default' => true, 'preferred_debit_day' => 5,
            'metadata' => ['mandate_accepted_at' => now()->toIso8601String(), 'mandate_reference' => 'MNDT-1-abc']]);
        $draft = InvoiceIssuer::createDraft($this->company, $sub->id);
        InvoiceIssuer::addLine($draft, 'plan', 'Pro plan', 2900);
        $this->invoice = InvoiceIssuer::finalize($draft);

        $test = $this;
        $this->app->instance(StripePaymentAdapter::class, new class($test) extends StripePaymentAdapter
        {
            public function __construct(private $t) {}

            protected function callStripeCreatePaymentIntentWithMethod(int $amount, string $currency, string $customerId, string $paymentMethodId, array $metadata, array $opts = [])
            {
                $this->t->calls[] = ['pm' => $paymentMethodId, 'type' => static::methodTypeOf($paymentMethodId), 'key' => $opts['idempotency_key'] ?? ''];

                return \Stripe\PaymentIntent::constructFrom(['id' => 'pi_sepa_'.count($this->t->calls), 'object' => 'payment_intent',
                    'status' => $this->t->nextStatus, 'amount' => $amount, 'amount_received' => $this->t->nextStatus === 'succeeded' ? $amount : 0]);
            }

            public function retrievePaymentMethod(string $paymentMethodId)
            {
                return \Stripe\PaymentMethod::constructFrom(['id' => $paymentMethodId, 'object' => 'payment_method', 'type' => 'sepa_debit',
                    'sepa_debit' => ['bank_code' => '20041', 'country' => 'FR', 'last4' => '2606'], 'billing_details' => ['name' => 'Sepa Co']]);
            }

            public function setDefaultPaymentMethod(string $customerId, string $paymentMethodId): void {}

            public function chargeFailureCode(string $paymentIntentId): ?string
            {
                return $this->t->bankCode;
            }
        });
    }

    private function event(array $event): \Illuminate\Testing\TestResponse
    {
        $payload = json_encode($event + ['created' => time()]);
        $ts = time();
        $sig = hash_hmac('sha256', "{$ts}.{$payload}", self::WEBHOOK_SECRET);

        return $this->call('POST', '/api/webhooks/payments/stripe', [], [], [], ['HTTP_STRIPE_SIGNATURE' => "t={$ts},v1={$sig}", 'CONTENT_TYPE' => 'application/json'], $payload);
    }

    private function intentEvent(string $type, string $pi, ?string $eventId = null): \Illuminate\Testing\TestResponse
    {
        return $this->event(['id' => $eventId ?? 'evt_'.uniqid(), 'type' => $type, 'data' => ['object' => [
            'id' => $pi, 'object' => 'payment_intent', 'amount' => 3480, 'amount_received' => $type === 'payment_intent.succeeded' ? 3480 : 0,
            'currency' => 'eur', 'customer' => 'cus_96253', 'payment_method' => 'pm_sepa',
            'metadata' => ['company_id' => (string) $this->company->id, 'invoice_id' => (string) $this->invoice->id],
            'last_payment_error' => $type === 'payment_intent.payment_failed' ? ['code' => 'payment_method_invalid_parameter', 'message' => 'account information missing or incorrect'] : null,
        ]]]);
    }

    private function scheduleDue(): ScheduledDebit
    {
        // finalize() already scheduled it (debit day 5) : make that one due
        $existing = ScheduledDebit::where('invoice_id', $this->invoice->id)->first();
        if ($existing) {
            $existing->update(['debit_date' => now()->subDay()->toDateString(), 'status' => 'pending']);

            return $existing->fresh();
        }

        return ScheduledDebit::create(['invoice_id' => $this->invoice->id, 'company_id' => $this->company->id,
            'payment_profile_id' => CompanyPaymentProfile::first()->id, 'amount' => $this->invoice->amount_due, 'currency' => 'EUR',
            'debit_date' => now()->subDay()->toDateString(), 'status' => 'pending']);
    }

    public function test_the_setup_intent_webhook_keeps_the_recorded_mandate_and_adds_the_stripe_one(): void
    {
        $this->event(['id' => 'evt_si_1', 'type' => 'setup_intent.succeeded', 'data' => ['object' => [
            'id' => 'seti_1', 'object' => 'setup_intent', 'payment_method' => 'pm_sepa', 'customer' => 'cus_96253', 'mandate' => 'mandate_123',
            'metadata' => ['company_id' => (string) $this->company->id]]]])->assertOk();

        $meta = CompanyPaymentProfile::where('provider_payment_method_id', 'pm_sepa')->first()->metadata;
        $this->assertNotEmpty($meta['mandate_accepted_at'], 'the acceptance is not erased');
        $this->assertSame('MNDT-1-abc', $meta['mandate_reference']);
        $this->assertSame('mandate_123', $meta['stripe_mandate_id']);
    }

    public function test_a_profile_created_by_the_webhook_alone_can_be_debited(): void
    {
        \Illuminate\Support\Facades\DB::table('scheduled_debits')->delete();
        \Illuminate\Support\Facades\DB::table('company_payment_profiles')->delete();
        $this->event(['id' => 'evt_si_2', 'type' => 'setup_intent.succeeded', 'data' => ['object' => [
            'id' => 'seti_2', 'object' => 'setup_intent', 'payment_method' => 'pm_sepa', 'customer' => 'cus_96253', 'mandate' => 'mandate_456',
            'metadata' => ['company_id' => (string) $this->company->id]]]])->assertOk();

        $this->assertNotEmpty(CompanyPaymentProfile::first()->metadata['mandate_accepted_at']);
        $this->assertSame('processing', InvoiceAutoChargeService::attempt($this->invoice));
        $this->assertSame('sepa_debit', $this->calls[0]['type'], 'the PaymentIntent allows sepa_debit');
    }

    public function test_a_processing_debit_blocks_every_other_collection_until_the_webhook(): void
    {
        $debit = $this->scheduleDue();
        $this->artisan('billing:collect-scheduled')->assertSuccessful();

        $this->assertSame('processing', $debit->fresh()->status, 'processing is not a failure');
        $this->assertSame('open', $this->invoice->fresh()->status);
        $this->assertSame('processing', Payment::where('invoice_id', $this->invoice->id)->value('status'));
        $this->assertSame($this->invoice->amount_due, Payment::where('invoice_id', $this->invoice->id)->value('amount'));
        $this->assertTrue(PaymentInFlight::forInvoice($this->invoice->id));
        $this->assertStringContainsString(':scheduled:'.$debit->id.':', $this->calls[0]['key']);

        $this->artisan('billing:collect-scheduled')->assertSuccessful();
        $this->assertSame('processing', InvoiceAutoChargeService::attempt($this->invoice->fresh()));
        $this->assertSame('in_flight', DunningEngine::customerAttempt($this->invoice->fresh()));
        $this->assertCount(1, $this->calls, 'never a second collection while SEPA is in flight');

        $this->intentEvent('payment_intent.succeeded', 'pi_sepa_1', 'evt_ok')->assertOk();
        $this->assertSame('collected', $debit->fresh()->status);
        $this->assertSame('paid', $this->invoice->fresh()->status);
        $this->assertSame(1, Payment::where('invoice_id', $this->invoice->id)->count(), 'the processing row became the payment');

        $this->intentEvent('payment_intent.succeeded', 'pi_sepa_1', 'evt_ok')->assertOk();
        $this->assertSame(1, Payment::where('invoice_id', $this->invoice->id)->count(), 'replay : nothing more');
    }

    public function test_a_rejected_debit_enters_recovery(): void
    {
        $debit = $this->scheduleDue();
        $this->artisan('billing:collect-scheduled')->assertSuccessful();

        $this->intentEvent('payment_intent.payment_failed', 'pi_sepa_1')->assertOk();

        $this->assertSame('failed', $debit->fresh()->status);
        $inv = $this->invoice->fresh();
        $this->assertSame('overdue', $inv->status);
        $this->assertNotNull($inv->next_retry_at);
        $this->assertFalse(PaymentInFlight::forInvoice($inv->id), 'the flight is over : recovery may charge again');
        $this->assertSame(1, Payment::where('invoice_id', $inv->id)->count());
    }

    public function test_a_bank_return_on_the_account_details_makes_this_iban_unusable_but_insufficient_funds_does_not(): void
    {
        $this->scheduleDue();
        $this->artisan('billing:collect-scheduled')->assertSuccessful();
        $this->bankCode = 'incorrect_account_holder_name';
        $this->intentEvent('payment_intent.payment_failed', 'pi_sepa_1')->assertOk();

        $profile = CompanyPaymentProfile::first();
        $this->assertSame('incorrect_account_holder_name', $profile->metadata['unusable_reason'], 'new bank details / mandate required');
        $this->assertSame('incorrect_account_holder_name', Payment::where('provider_payment_id', 'pi_sepa_1')->first()->metadata['bank_failure_code']);
        $this->travelTo($this->invoice->fresh()->next_retry_at->copy()->addMinute());
        DunningEngine::retryIfDue($this->invoice->fresh(), 'test');
        $this->assertCount(1, $this->calls, 'never represented on this mandate');

        // insufficient funds : the normal recovery policy, the IBAN stays usable
        \Illuminate\Support\Facades\DB::table('company_payment_profiles')->update(['metadata' => json_encode(['mandate_accepted_at' => now()->toIso8601String()])]);
        $this->bankCode = 'insufficient_funds';
        $this->intentEvent('payment_intent.payment_failed', 'pi_sepa_x')->assertOk();
        $this->assertArrayNotHasKey('unusable_at', CompanyPaymentProfile::first()->metadata);
    }

    public function test_the_payment_page_never_offers_an_invoice_whose_debit_is_in_flight(): void
    {
        $this->scheduleDue();
        $this->artisan('billing:collect-scheduled')->assertSuccessful();

        $this->expectException(\RuntimeException::class);
        \App\Core\Billing\InvoiceBatchPayService::createPaymentIntent($this->company, [$this->invoice->id]);
    }

    public function test_a_synchronous_refusal_of_a_scheduled_debit_enters_recovery(): void
    {
        $this->nextStatus = 'requires_payment_method';
        $debit = $this->scheduleDue();
        $this->artisan('billing:collect-scheduled')->assertSuccessful();

        $this->assertSame('failed', $debit->fresh()->status);
        $this->assertSame('overdue', $this->invoice->fresh()->status, 'it used to stay open forever');
    }
}
