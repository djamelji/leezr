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
use Tests\TestCase;

/**
 * ADR-962.48 (F2) — a refused payment always enters recovery.
 *
 * Proven defect (Stripe TEST recipe 2026-12-09, docs/bmad/billing-stripe-recipe-962/RECETTE.md, scenario B) : the
 * payment_failed webhook set the invoice overdue WITHOUT next_retry_at nor past_due, the synchronous path recorded a
 * second payment row, and every retry reused the same Stripe idempotency key. Here the Stripe API call is faked at its
 * lowest level (callStripeCreatePaymentIntentWithMethod) : everything above it is the real adapter and engine.
 */
class Adr96248PaymentRefusalRecoveryTest extends TestCase
{
    use RefreshDatabase;

    private const WEBHOOK_SECRET = 'whsec_test_96248';

    private Company $company;

    private Subscription $subscription;

    private Invoice $invoice;

    /** @var list<array{amount:int,key:string}> */
    public array $calls = [];

    /** @var \Closure(int $amount, string $key): mixed  returns a PaymentIntent array or throws */
    public \Closure $stripe;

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
        $this->company = Company::create(['name' => 'Refusal Co', 'slug' => 'refusal-co', 'plan_key' => 'pro', 'status' => 'active', 'jobdomain_key' => 'logistique']);
        $this->company->memberships()->create(['user_id' => $owner->id, 'role' => 'owner']);
        // the recipe case : a subscription without its own provider, collected through the default payment profile
        $this->subscription = Subscription::create([
            'company_id' => $this->company->id, 'plan_key' => 'pro', 'interval' => 'monthly', 'status' => 'active',
            'provider' => 'internal', 'current_period_start' => now()->subMonth(), 'current_period_end' => now(),
        ]);
        CompanyPaymentCustomer::create(['company_id' => $this->company->id, 'provider_key' => 'stripe', 'provider_customer_id' => 'cus_96248']);
        CompanyPaymentProfile::create(['company_id' => $this->company->id, 'provider_key' => 'stripe', 'provider_payment_method_id' => 'pm_96248',
            'method_key' => 'card', 'label' => 'Visa 0341', 'is_default' => true, 'metadata' => []]);

        $draft = InvoiceIssuer::createDraft($this->company, $this->subscription->id);
        InvoiceIssuer::addLine($draft, 'plan', 'Pro plan', 2900);
        $this->invoice = InvoiceIssuer::finalize($draft);

        $this->stripe = fn (int $amount, string $key) => $this->decline('pi_decline_'.count($this->calls));
        $test = $this;
        $this->app->instance(StripePaymentAdapter::class, new class($test) extends StripePaymentAdapter
        {
            public function __construct(private $t) {}

            protected function callStripeCreatePaymentIntentWithMethod(int $amount, string $currency, string $customerId, string $paymentMethodId, array $metadata, array $opts = [])
            {
                $this->t->calls[] = ['amount' => $amount, 'key' => $opts['idempotency_key'] ?? ''];
                $result = ($this->t->stripe)($amount, $opts['idempotency_key'] ?? '');

                return \Stripe\PaymentIntent::constructFrom($result);
            }
        });
    }

    // ── helpers ────────────────────────────────────────────────────────────────────────────────────────────────────

    public function decline(string $pi, string $code = 'card_declined'): never
    {
        throw \Stripe\Exception\CardException::factory('Your card was declined.', 402, null,
            ['error' => ['type' => 'card_error', 'code' => $code, 'decline_code' => 'generic_decline', 'payment_intent' => ['id' => $pi, 'object' => 'payment_intent']]],
            null, $code, 'generic_decline');
    }

    private function intent(string $id, string $status, int $amount): array
    {
        return ['id' => $id, 'object' => 'payment_intent', 'status' => $status, 'amount' => $amount, 'amount_received' => $status === 'succeeded' ? $amount : 0];
    }

    private function webhook(string $type, string $pi, ?string $code = 'card_declined', ?string $eventId = null): \Illuminate\Testing\TestResponse
    {
        $payload = json_encode([
            'id' => $eventId ?? 'evt_'.uniqid(), 'type' => $type, 'created' => time(),
            'data' => ['object' => [
                'id' => $pi, 'amount' => $this->invoice->amount_due, 'amount_received' => $type === 'payment_intent.succeeded' ? $this->invoice->amount_due : 0,
                'currency' => 'eur', 'customer' => 'cus_96248', 'payment_method' => 'pm_96248',
                'metadata' => ['company_id' => (string) $this->company->id, 'invoice_id' => (string) $this->invoice->id],
                'last_payment_error' => $code ? ['code' => $code, 'message' => 'declined'] : null,
            ]],
        ]);
        $ts = time();
        $sig = hash_hmac('sha256', "{$ts}.{$payload}", self::WEBHOOK_SECRET);

        return $this->call('POST', '/api/webhooks/payments/stripe', [], [], [], ['HTTP_STRIPE_SIGNATURE' => "t={$ts},v1={$sig}", 'CONTENT_TYPE' => 'application/json'], $payload);
    }

    private function policy(): PlatformBillingPolicy
    {
        return PlatformBillingPolicy::instance();
    }

    // ── F2a / F2b : synchronous refusal ────────────────────────────────────────────────────────────────────────────

    public function test_synchronous_refusal_enters_dunning_with_one_payment_row(): void
    {
        $this->assertSame('failed', InvoiceAutoChargeService::attempt($this->invoice, $this->subscription));

        $inv = $this->invoice->fresh();
        $this->assertSame('overdue', $inv->status);
        $first = ($this->policy()->retry_intervals_days ?? [1, 3, 7])[0];
        $this->assertLessThan(5, abs($inv->next_retry_at->diffInSeconds(now()->addDays($first))), 'next retry follows the policy');
        $this->assertSame('past_due', $this->subscription->fresh()->status);

        $this->assertSame(1, Payment::where('invoice_id', $inv->id)->count());
        $this->assertDatabaseHas('payments', ['invoice_id' => $inv->id, 'provider_payment_id' => 'pi_decline_1', 'status' => 'failed']);
        // F2c : the renewal charge has its own attempt identity, amount included
        $this->assertSame("billing:invoice:{$inv->id}:charge:pm_96248:auto:{$inv->amount_due}", $this->calls[0]['key']);
    }

    public function test_lot6_d2_success_at_issuance_reactivates_a_billing_suspension(): void
    {
        // the previous overdue was settled elsewhere ; the company is still billing-suspended, the subscription past_due
        Subscription::whereKey($this->subscription->id)->update(['status' => 'past_due']);
        $this->company->update(['status' => 'suspended', 'suspension_reason' => 'billing']);
        $this->stripe = fn (int $amount, string $key) => $this->intent('pi_ok_d2', 'succeeded', $amount);

        $this->assertSame('paid', InvoiceAutoChargeService::attempt($this->invoice, $this->subscription->fresh()));

        $this->assertSame('active', $this->subscription->fresh()->status);
        $this->assertSame('active', $this->company->fresh()->status);
    }

    public function test_paid_trial_whose_conversion_is_refused_leaves_trialing(): void
    {
        // a paid trial at its end (state set directly : the model forbids active → trialing, a real trial is created so)
        Subscription::whereKey($this->subscription->id)->update(['status' => 'trialing', 'trial_ends_at' => now()]);
        $this->subscription->refresh();

        InvoiceAutoChargeService::attempt($this->invoice, $this->subscription);

        $this->assertSame('past_due', $this->subscription->fresh()->status, 'no more service on an unpaid trial conversion');
        $this->assertSame('overdue', $this->invoice->fresh()->status);
    }

    public function test_synchronous_refusal_then_webhook_is_one_transition_and_one_row(): void
    {
        InvoiceAutoChargeService::attempt($this->invoice, $this->subscription);
        $retryAt = $this->invoice->fresh()->next_retry_at;

        $this->travel(5)->minutes();
        $this->webhook('payment_intent.payment_failed', 'pi_decline_1')->assertOk();

        $inv = $this->invoice->fresh();
        $this->assertSame('overdue', $inv->status);
        $this->assertTrue($inv->next_retry_at->equalTo($retryAt), 'the second transition changes nothing');
        $this->assertSame(0, $inv->retry_count);
        $this->assertSame(1, Payment::where('invoice_id', $inv->id)->count(), 'the webhook updates the same row');
    }

    // ── F2a : webhook only, replays, out of order ──────────────────────────────────────────────────────────────────

    public function test_webhook_refusal_alone_enters_dunning_and_replay_creates_nothing(): void
    {
        $this->webhook('payment_intent.payment_failed', 'pi_web_1', 'card_declined', 'evt_96248_dup')->assertOk();
        $this->webhook('payment_intent.payment_failed', 'pi_web_1', 'card_declined', 'evt_96248_dup')->assertOk();

        $inv = $this->invoice->fresh();
        $this->assertSame('overdue', $inv->status);
        $this->assertNotNull($inv->next_retry_at);
        $this->assertSame('past_due', $this->subscription->fresh()->status);
        $this->assertSame(1, Payment::where('invoice_id', $inv->id)->count());
        $this->assertSame(1, \DB::table('webhook_events')->where('event_id', 'evt_96248_dup')->count());
    }

    public function test_late_refusal_never_downgrades_a_paid_invoice_nor_a_succeeded_payment(): void
    {
        $this->stripe = fn (int $amount) => $this->intent('pi_ok_1', 'succeeded', $amount);
        $this->assertSame('paid', InvoiceAutoChargeService::attempt($this->invoice, $this->subscription));

        $this->webhook('payment_intent.payment_failed', 'pi_ok_1')->assertOk();

        $this->assertSame('paid', $this->invoice->fresh()->status);
        $this->assertSame('active', $this->subscription->fresh()->status);
        $this->assertDatabaseHas('payments', ['provider_payment_id' => 'pi_ok_1', 'status' => 'succeeded']);
    }

    // ── preserved behaviours : SCA, processing ─────────────────────────────────────────────────────────────────────

    public function test_authentication_required_waits_for_the_customer(): void
    {
        $this->stripe = fn () => $this->decline('pi_sca_1', 'authentication_required');

        $this->assertSame('requires_action', InvoiceAutoChargeService::attempt($this->invoice, $this->subscription));
        $this->webhook('payment_intent.payment_failed', 'pi_sca_1', 'authentication_required')->assertOk();

        $this->assertSame('open', $this->invoice->fresh()->status, 'no blind retry of a charge needing the customer');
        $this->assertNull($this->invoice->fresh()->next_retry_at);
        $this->assertSame('active', $this->subscription->fresh()->status);
    }

    public function test_processing_is_not_a_failure(): void
    {
        $this->stripe = fn (int $amount) => $this->intent('pi_sepa_1', 'processing', $amount);

        $this->assertSame('processing', InvoiceAutoChargeService::attempt($this->invoice, $this->subscription));

        $this->assertSame('open', $this->invoice->fresh()->status);
        $this->assertSame(0, Payment::where('invoice_id', $this->invoice->id)->where('status', 'failed')->count());
        $this->assertSame('active', $this->subscription->fresh()->status);
    }

    // ── F2c : each retry is a real new attempt ─────────────────────────────────────────────────────────────────────

    public function test_each_retry_has_its_own_key_and_a_success_ends_recovery(): void
    {
        InvoiceAutoChargeService::attempt($this->invoice, $this->subscription);
        $id = $this->invoice->id;
        $amount = $this->invoice->fresh()->amount_due;

        $this->travelTo($this->invoice->fresh()->next_retry_at->copy()->addMinute());
        DunningEngine::retryIfDue($this->invoice->fresh(), 'test');
        $this->assertSame(1, $this->invoice->fresh()->retry_count);

        $this->stripe = fn (int $a) => $this->intent('pi_ok_retry', 'succeeded', $a);
        $this->travelTo($this->invoice->fresh()->next_retry_at->copy()->addMinute());
        $this->assertSame('provider_attempted', DunningEngine::retryIfDue($this->invoice->fresh(), 'test'));

        $keys = array_column($this->calls, 'key');
        $this->assertSame([
            "billing:invoice:{$id}:charge:pm_96248:auto:{$amount}",
            "billing:invoice:{$id}:charge:pm_96248:dunning:0:{$amount}",
            "billing:invoice:{$id}:charge:pm_96248:dunning:1:{$amount}",
        ], $keys, 'three attempts, three identities');

        // the provider accepted : the webhook finalizes (paid, recovery stops, service restored)
        $this->webhook('payment_intent.succeeded', 'pi_ok_retry', null)->assertOk();
        $inv = $this->invoice->fresh();
        $this->assertSame('paid', $inv->status);
        $this->assertNull($inv->next_retry_at);
        $this->assertSame('active', $this->subscription->fresh()->status);
    }

    public function test_provider_payment_after_suspension_restores_the_company(): void
    {
        InvoiceAutoChargeService::attempt($this->invoice, $this->subscription);
        $this->company->update(['status' => 'suspended', 'suspension_reason' => 'billing']);

        $this->webhook('payment_intent.succeeded', 'pi_late_ok', null)->assertOk();

        $this->assertSame('active', $this->company->fresh()->status, 'nothing outstanding any more');
        $this->assertSame('active', $this->subscription->fresh()->status);
    }

    public function test_replaying_the_same_claimed_attempt_reuses_its_key(): void
    {
        $this->invoice->update(['status' => 'overdue', 'next_retry_at' => now()->subMinute(), 'retry_count' => 2]);
        $adapter = app(StripePaymentAdapter::class);

        $adapter->chargeInvoiceWithPaymentMethod($this->invoice->fresh(), 'pm_96248', null, \App\Core\Billing\Dunning\DunningRetryStrategy::attemptId($this->invoice->fresh()));
        $adapter->chargeInvoiceWithPaymentMethod($this->invoice->fresh(), 'pm_96248', null, \App\Core\Billing\Dunning\DunningRetryStrategy::attemptId($this->invoice->fresh()));

        $this->assertSame($this->calls[0]['key'], $this->calls[1]['key'], 'a technical replay (restart) is protected by Stripe');
    }

    public function test_split_wallet_and_card_remainder_is_its_own_operation(): void
    {
        $this->invoice->update(['status' => 'overdue', 'next_retry_at' => now()->subMinute()]);
        WalletLedger::credit($this->company, 1000, 'admin_adjustment', null, 'test credit');
        $amount = $this->invoice->fresh()->amount_due;

        DunningEngine::retryIfDue($this->invoice->fresh(), 'test');

        $this->assertSame([$amount, $amount - 1000], array_column($this->calls, 'amount'));
        $this->assertNotSame($this->calls[0]['key'], $this->calls[1]['key'], 'another amount, another identity (Stripe rejects a reused key with other parameters)');
        $this->assertStringEndsWith(':dunning:0:'.($amount - 1000), $this->calls[1]['key']);
    }

    // ── exhaustion : the configured final action applies ───────────────────────────────────────────────────────────

    public function test_exhausted_recovery_applies_the_final_action(): void
    {
        InvoiceAutoChargeService::attempt($this->invoice, $this->subscription);
        $max = $this->policy()->max_retry_attempts;

        for ($i = 0; $i < $max + 2 && $this->invoice->fresh()->status === 'overdue'; $i++) {
            $next = $this->invoice->fresh()->next_retry_at;
            if (! $next) {
                break;
            }
            $this->travelTo($next->copy()->addMinute());
            DunningEngine::retryIfDue($this->invoice->fresh(), 'test');
        }

        $this->assertSame('uncollectible', $this->invoice->fresh()->status);
        $this->assertSame($this->policy()->failure_action === 'suspend' ? 'suspended' : $this->company->fresh()->status, $this->company->fresh()->status);
        $this->assertSame($max + 1, count($this->calls), 'the renewal charge then exactly max_retry_attempts retries');
    }
}
