<?php

namespace Tests\Feature;

use App\Core\Billing\Adapters\StripePaymentAdapter;
use App\Core\Billing\CompanyPaymentCustomer;
use App\Core\Billing\CompanyPaymentProfile;
use App\Core\Billing\Dunning\DeclineClassifier;
use App\Core\Billing\DunningEngine;
use App\Core\Billing\Invoice;
use App\Core\Billing\InvoiceAutoChargeService;
use App\Core\Billing\InvoiceIssuer;
use App\Core\Billing\PlatformPaymentModule;
use App\Core\Billing\Subscription;
use App\Core\Models\Company;
use App\Core\Models\User;
use App\Core\Modules\ModuleRegistry;
use App\Core\Plans\PlanRegistry;
use App\Modules\Core\Billing\Http\CompanyPaymentSetupController;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * ADR-962.51 (F2e) — a definitive refusal stops automatic attempts on that method (no bank call), the recovery schedule
 * goes on, and a customer who saves a new card can settle immediately — the announced amount only, once, never
 * concurrently with a scheduled retry. The Stripe API is faked at its lowest level ; the adapter and engine are real.
 */
class Adr96251DefinitiveDeclineTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private Subscription $subscription;

    private Invoice $invoice;

    /** @var list<array{pm:string,amount:int,key:string}> */
    public array $calls = [];

    /** pm id => closure(int $amount): array|never */
    public array $cards = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        ModuleRegistry::sync();
        PlanRegistry::sync();
        PlatformPaymentModule::create(['provider_key' => 'stripe', 'name' => 'Stripe', 'is_installed' => true, 'is_active' => true, 'health_status' => 'healthy']);

        $owner = User::factory()->create();
        $this->company = Company::create(['name' => 'Expired Co', 'slug' => 'expired-co', 'plan_key' => 'pro', 'status' => 'active', 'jobdomain_key' => 'logistique']);
        $this->company->memberships()->create(['user_id' => $owner->id, 'role' => 'owner']);
        $this->subscription = Subscription::create(['company_id' => $this->company->id, 'plan_key' => 'pro', 'interval' => 'monthly', 'status' => 'active',
            'provider' => 'internal', 'current_period_start' => now()->subMonth(), 'current_period_end' => now()]);
        CompanyPaymentCustomer::create(['company_id' => $this->company->id, 'provider_key' => 'stripe', 'provider_customer_id' => 'cus_96251']);
        CompanyPaymentProfile::create(['company_id' => $this->company->id, 'provider_key' => 'stripe', 'provider_payment_method_id' => 'pm_old',
            'method_key' => 'card', 'label' => 'Visa 0069', 'is_default' => true, 'metadata' => ['fingerprint' => 'fp_old', 'exp_month' => 1, 'exp_year' => 2026]]);
        $draft = InvoiceIssuer::createDraft($this->company, $this->subscription->id);
        InvoiceIssuer::addLine($draft, 'plan', 'Pro plan', 2900);
        $this->invoice = InvoiceIssuer::finalize($draft);

        $this->cards['pm_old'] = fn () => $this->decline('pi_old_'.count($this->calls), 'expired_card', 'expired_card');
        $this->cards['pm_new'] = fn (int $a) => ['id' => 'pi_new_'.count($this->calls), 'object' => 'payment_intent', 'status' => 'succeeded', 'amount' => $a, 'amount_received' => $a];

        $test = $this;
        $this->app->instance(StripePaymentAdapter::class, new class($test) extends StripePaymentAdapter
        {
            public function __construct(private $t) {}

            protected function callStripeCreatePaymentIntentWithMethod(int $amount, string $currency, string $customerId, string $paymentMethodId, array $metadata, array $opts = [])
            {
                $this->t->calls[] = ['pm' => $paymentMethodId, 'amount' => $amount, 'key' => $opts['idempotency_key'] ?? ''];

                return \Stripe\PaymentIntent::constructFrom(($this->t->cards[$paymentMethodId])($amount));
            }

            public function retrievePaymentMethod(string $paymentMethodId)
            {
                return \Stripe\PaymentMethod::constructFrom(['id' => $paymentMethodId, 'object' => 'payment_method', 'type' => 'card',
                    'card' => ['brand' => 'visa', 'last4' => $paymentMethodId === 'pm_new' ? '4242' : '0069', 'exp_month' => 12, 'exp_year' => 2030,
                        'fingerprint' => $this->t->fingerprint ?? 'fp_new', 'country' => 'FR', 'funding' => 'credit']]);
            }

            public function detachPaymentMethod(string $paymentMethodId): void {}
        });
    }

    public ?string $fingerprint = null;

    public function decline(string $pi, string $code, ?string $declineCode = null, ?string $advice = null): never
    {
        throw \Stripe\Exception\CardException::factory('Your card was declined.', 402, null,
            ['error' => array_filter(['type' => 'card_error', 'code' => $code, 'decline_code' => $declineCode, 'advice_code' => $advice, 'payment_intent' => ['id' => $pi, 'object' => 'payment_intent']])],
            null, $code, $declineCode);
    }

    private function profile(string $pm): CompanyPaymentProfile
    {
        return CompanyPaymentProfile::where('provider_payment_method_id', $pm)->firstOrFail();
    }

    private function saveCard(?array $settle = null): array
    {
        $request = Request::create('/', 'POST', array_merge(['payment_method_id' => 'pm_new'], $settle ?? []));
        $request->attributes->set('company', $this->company);

        return app(CompanyPaymentSetupController::class)->confirmSetupIntent($request)->getData(true);
    }

    public function test_classification_never_marks_an_ambiguous_refusal_unusable(): void
    {
        $this->assertSame('unusable', DeclineClassifier::classify('card_declined', 'expired_card'));
        $this->assertSame('unusable', DeclineClassifier::classify('expired_card'));
        $this->assertSame('unusable', DeclineClassifier::classify('card_declined', 'stolen_card'));
        $this->assertSame('do_not_retry', DeclineClassifier::classify('card_declined', 'generic_decline', 'do_not_try_again'));
        $this->assertSame('retryable', DeclineClassifier::classify('card_declined', 'do_not_honor'));
        $this->assertSame('retryable', DeclineClassifier::classify('card_declined', 'insufficient_funds', 'try_again_later'));
        $this->assertSame('authentication', DeclineClassifier::classify('authentication_required'));
    }

    public function test_expired_card_is_flagged_and_never_charged_again_while_the_schedule_goes_on(): void
    {
        $this->assertSame('failed', InvoiceAutoChargeService::attempt($this->invoice, $this->subscription));
        $this->assertNotEmpty($this->profile('pm_old')->metadata['unusable_at'] ?? null, 'flagged, not deleted');
        $this->assertDatabaseHas('platform_audit_logs', ['action' => 'billing.payment_method_flagged']);
        $this->assertCount(1, $this->calls);

        $this->travelTo($this->invoice->fresh()->next_retry_at->copy()->addMinute());
        DunningEngine::retryIfDue($this->invoice->fresh(), 'test');

        $this->assertCount(1, $this->calls, 'a skipped method is not a new bank attempt');
        $inv = $this->invoice->fresh();
        $this->assertSame(1, $inv->retry_count, 'the recovery schedule still advances towards its final action');
        $this->assertSame('overdue', $inv->status);
    }

    public function test_temporary_refusal_follows_the_normal_policy(): void
    {
        $this->cards['pm_old'] = fn () => $this->decline('pi_tmp_'.count($this->calls), 'card_declined', 'insufficient_funds', 'try_again_later');
        InvoiceAutoChargeService::attempt($this->invoice, $this->subscription);
        $this->assertArrayNotHasKey('unusable_at', $this->profile('pm_old')->metadata ?? []);

        $this->travelTo($this->invoice->fresh()->next_retry_at->copy()->addMinute());
        DunningEngine::retryIfDue($this->invoice->fresh(), 'test');
        $this->assertCount(2, $this->calls, 'really retried');
    }

    public function test_do_not_try_again_bars_the_method_for_this_invoice_only(): void
    {
        $this->cards['pm_old'] = fn () => $this->decline('pi_dnt', 'card_declined', 'generic_decline', 'do_not_try_again');
        InvoiceAutoChargeService::attempt($this->invoice, $this->subscription);

        $p = $this->profile('pm_old');
        $this->assertArrayNotHasKey('unusable_at', $p->metadata);
        $this->assertSame([$this->invoice->id], $p->metadata['blocked_invoice_ids']);
        $this->assertTrue(\App\Core\Billing\Dunning\PaymentMethodHealth::usableFor($p, $this->invoice->id + 1000), 'another invoice may still use it');
    }

    public function test_new_card_with_consent_settles_the_announced_amount_once_and_restores_the_service(): void
    {
        InvoiceAutoChargeService::attempt($this->invoice, $this->subscription);
        $owed = $this->invoice->fresh()->amount_due;

        $r = $this->saveCard(['settle_outstanding' => true, 'expected_outstanding_cents' => $owed]);

        $this->assertSame('queued', $r['settlement']['status']);
        $this->assertSame('pm_new', end($this->calls)['pm']);
        $this->assertSame($owed, end($this->calls)['amount']);
        $this->assertCount(2, $this->calls, 'exactly one new attempt');
        // ADR-962.52 — a customer payment does not consume the automatic recovery quota
        $this->assertSame(0, $this->invoice->fresh()->retry_count);
    }

    public function test_a_refused_customer_payment_keeps_the_recovery_schedule_untouched(): void
    {
        $this->cards['pm_old'] = fn () => $this->decline('pi_c_'.count($this->calls), 'card_declined', 'insufficient_funds');
        InvoiceAutoChargeService::attempt($this->invoice, $this->subscription);
        $before = $this->invoice->fresh();

        $this->assertSame('failed', DunningEngine::customerAttempt($before));

        $after = $this->invoice->fresh();
        $this->assertSame($before->retry_count, $after->retry_count, 'quota not consumed');
        $this->assertEquals($before->next_retry_at, $after->next_retry_at, 'suspension date neither advanced nor postponed');
        $this->assertDatabaseHas('platform_audit_logs', ['action' => 'billing.customer_payment_attempt']);
        $this->assertStringContainsString(':customer:1:', end($this->calls)['key'], 'own idempotency identity');

        // the scheduled retry then really charges (its key differs from the customer one)
        $this->travelTo($after->next_retry_at->copy()->addMinute());
        DunningEngine::retryIfDue($after, 'test');
        $this->assertCount(3, $this->calls);
        $this->assertStringContainsString(':dunning:0:', end($this->calls)['key']);
        $this->assertSame(1, $this->invoice->fresh()->retry_count);
    }

    public function test_customer_payments_are_limited_per_invoice(): void
    {
        $this->cards['pm_old'] = fn () => $this->decline('pi_r_'.count($this->calls), 'card_declined', 'insufficient_funds');
        InvoiceAutoChargeService::attempt($this->invoice, $this->subscription);
        foreach (range(1, DunningEngine::CUSTOMER_ATTEMPTS_PER_DAY) as $_) {
            $this->assertSame('failed', DunningEngine::customerAttempt($this->invoice->fresh()));
        }
        $n = count($this->calls);
        $this->assertSame(1 + DunningEngine::CUSTOMER_ATTEMPTS_PER_DAY, $n, 'each customer payment was a real bank call');
        $this->assertSame(0, $this->invoice->fresh()->retry_count);
        $this->assertSame('rate_limited', DunningEngine::customerAttempt($this->invoice->fresh()));
        $this->assertCount($n, $this->calls, 'no bank call once limited');
    }

    public function test_without_consent_or_with_a_changed_amount_nothing_is_charged(): void
    {
        InvoiceAutoChargeService::attempt($this->invoice, $this->subscription);

        $r = $this->saveCard();
        $this->assertNull($r['settlement']);
        $this->assertCount(1, $this->calls);

        $this->fingerprint = 'fp_other';
        $this->cards['pm_new2'] = $this->cards['pm_new'];
        $r = $this->saveCard(['settle_outstanding' => true, 'expected_outstanding_cents' => 1]);
        $this->assertSame('amount_changed', $r['settlement']['status'] ?? $r['message']);
        $this->assertCount(1, $this->calls, 'an amount other than the announced one is never charged');
    }

    public function test_a_changed_amount_is_refreshed_and_settled_only_after_a_new_confirmation(): void
    {
        $this->cards['pm_old'] = fn () => $this->decline('pi_x_'.count($this->calls), 'card_declined', 'insufficient_funds');
        InvoiceAutoChargeService::attempt($this->invoice, $this->subscription);
        $r = $this->saveCard(['settle_outstanding' => true, 'expected_outstanding_cents' => 1]);
        $this->assertSame('amount_changed', $r['settlement']['status']);
        $fresh = $r['settlement']['outstanding']['total_cents'];
        $this->assertSame($this->invoice->fresh()->amount_due, $fresh, 'the refreshed amount is returned');
        $n = count($this->calls);

        $settle = function (int $expected) {
            $req = Request::create('/', 'POST', ['expected_outstanding_cents' => $expected]);
            $req->attributes->set('company', $this->company);
            $this->app->instance('request', $req);

            return app(CompanyPaymentSetupController::class)->settleOutstanding($req)->getData(true)['settlement'];
        };
        $this->assertSame('amount_changed', $settle($fresh + 100)['status']);
        $this->assertCount($n, $this->calls);
        $this->assertSame('queued', $settle($fresh)['status']);
        $this->assertSame('pm_new', end($this->calls)['pm']);
        $this->assertSame($fresh, end($this->calls)['amount']);
    }

    public function test_settlement_never_runs_concurrently_with_a_scheduled_retry(): void
    {
        InvoiceAutoChargeService::attempt($this->invoice, $this->subscription);
        $lock = Cache::lock("billing:dunning:invoice:{$this->invoice->id}", 600);
        $this->assertTrue($lock->get(), 'a scheduled retry holds the invoice');

        $this->saveCard(['settle_outstanding' => true, 'expected_outstanding_cents' => $this->invoice->fresh()->amount_due]);

        $this->assertCount(1, $this->calls, 'the settlement found the claim held and charged nothing');
        $lock->release();
    }

    public function test_the_same_card_renewed_replaces_the_unusable_one(): void
    {
        InvoiceAutoChargeService::attempt($this->invoice, $this->subscription);
        $this->fingerprint = 'fp_old'; // the bank reissued the same number with a new expiry

        $r = $this->saveCard();

        $this->assertTrue($r['replaced'] ?? false);
        $this->assertSame(1, CompanyPaymentProfile::where('company_id', $this->company->id)->count(), 'no dead duplicate');
        $p = CompanyPaymentProfile::where('company_id', $this->company->id)->first();
        $this->assertSame('pm_new', $p->provider_payment_method_id);
        $this->assertArrayNotHasKey('unusable_at', $p->metadata);
        $this->assertTrue($p->is_default);
    }
}
