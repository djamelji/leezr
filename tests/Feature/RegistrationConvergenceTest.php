<?php

namespace Tests\Feature;

use App\Core\Billing\Adapters\StripePaymentAdapter;
use App\Core\Billing\CompanyPaymentCustomer;
use App\Core\Billing\Invoice;
use App\Core\Billing\Payment;
use App\Core\Billing\PlatformBillingPolicy;
use App\Core\Billing\SpendIntents\SubscriptionSpendQuote;
use App\Core\Billing\Subscription;
use App\Core\Models\Company;
use App\Core\Models\User;
use App\Core\Modules\ModuleRegistry;
use App\Core\Modules\PlatformModule;
use App\Core\Plans\PlanRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * ADR-964.1 — registration convergence. The first period of a paid subscription registered with a method (SEPA mandate,
 * card fallback) is the CANONICAL first-period invoice (plan + chosen modules + coupon + tax, the spend quote's amount),
 * the ONLY invoice charged, through the common engine (payment journal) ; a SEPA debit activates when it is confirmed
 * (webhook) ; a free trial is never charged before its end.
 */
class RegistrationConvergenceTest extends TestCase
{
    use \Tests\Support\AcceptsQuotedTerms;
    use RefreshDatabase;

    private Company $company;

    private User $owner;

    private Subscription $subscription;

    public static string $method = 'card';

    public static string $status = 'succeeded';

    public static array $charged = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        ModuleRegistry::sync();
        PlanRegistry::sync();
        \App\Core\Markets\MarketRegistry::sync();
        \App\Core\Fields\FieldDefinitionCatalog::sync();
        $this->travelTo('2026-12-11 10:00:00');

        $this->owner = User::factory()->create();
        $this->company = Company::create(['name' => 'Conv Co', 'slug' => 'conv-co', 'plan_key' => 'pro', 'status' => 'active', 'jobdomain_key' => 'logistique']);
        $this->company->memberships()->create(['user_id' => $this->owner->id, 'role' => 'owner']);
        foreach (['billing_address' => '1 rue du Port', 'billing_postal_code' => '69000', 'billing_city' => 'Lyon', 'billing_email' => 'compta@conv.test'] as $code => $v) {
            \App\Core\Fields\FieldValue::create(['field_definition_id' => \App\Core\Fields\FieldDefinition::where('code', $code)->value('id'),
                'model_type' => 'company', 'model_id' => $this->company->id, 'value' => $v]);
        }
        CompanyPaymentCustomer::create(['company_id' => $this->company->id, 'provider_key' => 'stripe', 'provider_customer_id' => 'cus_conv']);

        PlatformModule::where('key', 'workforce_leave')->update(['addon_pricing' => ['pricing_model' => 'flat', 'pricing_metric' => 'none', 'pricing_params' => ['price_monthly' => 31]]]);
        Cache::flush();
        // chosen at signup, before the subscription exists : enabled and tracked, billed with the first subscription invoice
        \App\Core\Modules\CompanyModule::updateOrCreate(['company_id' => $this->company->id, 'module_key' => 'workforce_leave'], ['is_enabled_for_company' => true]);
        \App\Core\Billing\CompanyAddonSubscription::create(['company_id' => $this->company->id, 'module_key' => 'workforce_leave', 'interval' => 'monthly',
            'amount_cents' => 3100, 'currency' => 'EUR', 'activated_at' => now()]);

        $this->subscription = Subscription::create(['company_id' => $this->company->id, 'plan_key' => 'pro', 'status' => 'pending_payment',
            'provider' => 'stripe', 'interval' => 'monthly', 'is_current' => 1]);

        self::$method = 'card';
        self::$status = 'succeeded';
        self::$charged = [];
        $this->app->bind(StripePaymentAdapter::class, fn () => new class extends StripePaymentAdapter
        {
            protected function callStripeRetrievePaymentMethod(string $paymentMethodId)
            {
                return RegistrationConvergenceTest::$method === 'sepa_debit'
                    ? \Stripe\PaymentMethod::constructFrom(['id' => $paymentMethodId, 'type' => 'sepa_debit', 'sepa_debit' => ['last4' => '3000', 'bank_code' => '37040044', 'country' => 'DE'], 'billing_details' => ['name' => 'Owner']])
                    : \Stripe\PaymentMethod::constructFrom(['id' => $paymentMethodId, 'type' => 'card', 'card' => ['brand' => 'visa', 'last4' => '4242', 'exp_month' => 12, 'exp_year' => 2034]]);
            }

            protected function callStripeCreatePaymentIntentWithMethod(int $amount, string $currency, string $customerId, string $paymentMethodId, array $metadata, array $opts = [])
            {
                RegistrationConvergenceTest::$charged[] = ['amount' => $amount, 'invoice_id' => $metadata['invoice_id'] ?? null, 'pm' => $paymentMethodId];

                return \Stripe\PaymentIntent::constructFrom(['id' => 'pi_conv_'.count(RegistrationConvergenceTest::$charged), 'amount' => $amount,
                    'amount_received' => RegistrationConvergenceTest::$status === 'succeeded' ? $amount : 0, 'currency' => $currency,
                    'status' => RegistrationConvergenceTest::$status, 'metadata' => $metadata]);
            }
        });
    }

    private function confirm(string $pm = 'pm_conv')
    {
        return $this->actingAs($this->owner)->postJson('/api/register/confirm-payment', ['payment_method_id' => $pm, 'subscription_id' => $this->subscription->id]);
    }

    public function test_the_first_period_is_the_canonical_invoice_with_the_chosen_modules_and_only_it_is_charged(): void
    {
        $expected = SubscriptionSpendQuote::for($this->company)['total'];
        $foreign = Invoice::create(['company_id' => $this->company->id, 'number' => 'X-1', 'status' => 'open', 'amount' => 999, 'subtotal' => 999,
            'amount_due' => 999, 'currency' => 'EUR', 'finalized_at' => now(), 'issued_at' => now(), 'due_at' => now()]);

        $this->confirm()->assertOk()->assertJsonPath('subscription_status', 'active');

        $invoice = Invoice::where('subscription_id', $this->subscription->id)->firstOrFail();
        $this->assertSame($expected, $invoice->amount, 'the spend quote amount : plan + module + tax');
        $this->assertTrue($invoice->lines()->where('module_key', 'workforce_leave')->exists(), 'the module chosen at signup is billed on the first term');
        $this->assertSame('paid', $invoice->status);
        $this->assertCount(1, self::$charged);
        $this->assertSame($invoice->id, (int) self::$charged[0]['invoice_id']);
        $this->assertSame('open', $foreign->fresh()->status, 'never an invoice foreign to the operation');
        $this->assertSame(1, Payment::where('invoice_id', $invoice->id)->where('status', 'succeeded')->count(), 'journalled payment');
        $sub = $this->subscription->fresh();
        $this->assertSame('2026-12-11', $sub->current_period_start->toDateString());
        $this->assertSame('2027-01-11', $sub->current_period_end->toDateString());
    }

    public function test_a_refused_signup_payment_does_not_use_up_the_coupon(): void
    {
        $coupon = \App\Core\Billing\BillingCoupon::create(['code' => 'REFUSE20', 'name' => 'Refuse', 'type' => 'percentage', 'value' => 2000, 'is_active' => true,
            'duration_months' => 3, 'max_uses_per_company' => 1, 'used_count' => 0]);
        $this->subscription->update(['coupon_id' => $coupon->id, 'coupon_months_remaining' => 3]);
        self::$status = 'requires_payment_method';

        $this->confirm()->assertStatus(402);

        $this->assertSame(0, \App\Core\Billing\BillingCouponUsage::where('coupon_id', $coupon->id)->count());
        $this->assertSame(3, $this->subscription->fresh()->coupon_months_remaining);
    }

    public function test_the_signup_coupon_is_consumed_once_and_counts_one_month(): void
    {
        $coupon = \App\Core\Billing\BillingCoupon::create(['code' => 'CONV20', 'name' => 'Conv', 'type' => 'percentage', 'value' => 2000, 'is_active' => true,
            'duration_months' => 3, 'max_uses_per_company' => 1, 'used_count' => 0]);
        $this->subscription->update(['coupon_id' => $coupon->id, 'coupon_months_remaining' => 3]);

        $this->confirm()->assertOk();

        $invoice = Invoice::where('subscription_id', $this->subscription->id)->firstOrFail();
        \App\Core\Billing\FirstPeriodSettlement::consumeCoupon($invoice, $this->subscription->fresh()); // replay : idempotent
        $this->assertTrue($invoice->lines()->where('type', 'discount')->exists());
        $this->assertSame(1, \App\Core\Billing\BillingCouponUsage::where('coupon_id', $coupon->id)->count(), 'one usage, never twice');
        $this->assertSame(1, $coupon->fresh()->used_count);
        $this->assertSame(2, $this->subscription->fresh()->coupon_months_remaining, 'the first period is one of its 3 months');
    }

    public function test_a_refusal_keeps_pending_and_a_retry_reuses_the_same_invoice(): void
    {
        self::$status = 'requires_payment_method';
        $this->confirm()->assertStatus(402);
        $this->assertSame('pending_payment', $this->subscription->fresh()->status);

        self::$status = 'succeeded';
        $this->confirm('pm_conv_2')->assertOk()->assertJsonPath('subscription_status', 'active');
        $this->assertSame(1, Invoice::where('subscription_id', $this->subscription->id)->count(), 'one first-period invoice');
        $this->assertSame(1, Payment::where('status', 'succeeded')->count());
    }

    public function test_a_sepa_debit_in_flight_activates_only_when_the_webhook_confirms_it_once(): void
    {
        self::$method = 'sepa_debit';
        self::$status = 'processing';
        $this->confirm('pm_sepa')->assertStatus(202)->assertJsonPath('payment_in_flight', true)->assertJsonPath('subscription_status', 'pending_payment');
        $invoice = Invoice::where('subscription_id', $this->subscription->id)->firstOrFail();
        $this->assertSame('open', $invoice->status);
        $this->confirm('pm_sepa')->assertStatus(202);
        $this->assertCount(1, self::$charged, 'a debit in flight is never collected twice');

        $event = ['id' => 'evt_conv', 'type' => 'payment_intent.succeeded', 'data' => ['object' => ['id' => 'pi_conv_1', 'amount' => $invoice->amount,
            'amount_received' => $invoice->amount, 'currency' => 'eur', 'customer' => 'cus_conv', 'payment_method' => 'pm_sepa',
            'metadata' => ['invoice_id' => (string) $invoice->id, 'company_id' => (string) $this->company->id]]]];
        app(\App\Core\Billing\Stripe\StripeEventProcessor::class)->process($event);
        app(\App\Core\Billing\Stripe\StripeEventProcessor::class)->process($event);

        $this->assertSame('paid', $invoice->fresh()->status);
        $this->assertSame('active', $this->subscription->fresh()->status);
        $this->assertSame(1, Payment::where('invoice_id', $invoice->id)->where('status', 'succeeded')->count());
    }

    public function test_an_absolute_block_is_never_bypassed_at_signup(): void
    {
        \App\Core\Fields\FieldValue::where('model_type', 'company')->where('model_id', $this->company->id)->delete(); // no billing identity
        $this->confirm()->assertStatus(422)->assertJsonPath('reason', 'billing_identity_required');
        $this->assertSame([], self::$charged, 'nothing charged');
        $this->assertSame(0, Invoice::where('subscription_id', $this->subscription->id)->count(), 'nothing invoiced');
        $this->assertSame('pending_payment', $this->subscription->fresh()->status);
    }

    public function test_a_free_trial_is_never_charged_at_signup(): void
    {
        $platform = \App\Platform\Models\PlatformUser::create(['first_name' => 'Bill', 'last_name' => 'Ing', 'email' => 'conv@test.com', 'password' => 'P@ssw0rd!Strong']);
        $platform->roles()->attach(\App\Platform\Models\PlatformRole::where('key', 'super_admin')->first());
        $this->actingAs($platform, 'platform')->putJson('/api/platform/billing/billing-policy', ['trial_charge_timing' => 'immediate'])->assertUnprocessable();
        $this->assertSame('end_of_trial', PlatformBillingPolicy::instance()->trial_charge_timing);
    }

    private function signup(array $fields, bool $same = true)
    {
        \App\Core\Plans\Plan::where('key', 'pro')->update(['trial_days' => 0]);
        $this->app['auth']->forgetGuards();
        $this->get('/sanctum/csrf-cookie');

        return $this->postJson('/api/register', $this->withAcceptedTerms(['first_name' => 'Paid', 'last_name' => 'Now', 'email' => 'paid-now@example.test',
            'password' => 'P@ssw0rd!Strong', 'password_confirmation' => 'P@ssw0rd!Strong', 'company_name' => 'Paid Now Co',
            'jobdomain_key' => 'logistique', 'plan_key' => 'pro', 'billing_same_as_company' => $same, 'dynamic_fields' => ['siret' => '73282932000074'] + $fields]));
    }

    public function test_a_paid_plan_without_trial_needs_its_billing_identity_before_anything_is_created(): void
    {
        $this->signup([])->assertUnprocessable()
            ->assertJsonValidationErrors(['dynamic_fields.company_address', 'dynamic_fields.company_postal_code', 'dynamic_fields.company_city'])
            ->assertJsonMissingValidationErrors(['dynamic_fields.billing_email']); // defaulted to the account e-mail
        $this->assertNull(User::where('email', 'paid-now@example.test')->first(), 'nothing created');
    }

    public function test_with_its_address_the_billing_identity_is_complete_and_the_email_is_the_accounts(): void
    {
        $this->signup(['company_address' => '1 rue du Port', 'company_postal_code' => '69002', 'company_city' => 'Lyon'])->assertCreated();
        $company = User::where('email', 'paid-now@example.test')->firstOrFail()->companies()->firstOrFail();
        $this->assertSame([], \App\Core\Billing\BillingIdentity::missingFor($company));
    }
}
