<?php

namespace Tests\Feature;

use App\Core\Billing\Adapters\StripePaymentAdapter;
use App\Core\Billing\Invoice;
use App\Core\Billing\Payment;
use App\Core\Billing\PlatformBillingPolicy;
use App\Core\Billing\SpendIntents\BillingSpendIntent;
use App\Core\Billing\Subscription;
use App\Core\Billing\WalletLedger;
use App\Core\Fields\FieldDefinition;
use App\Core\Fields\FieldDefinitionCatalog;
use App\Core\Fields\FieldValue;
use App\Core\Models\Company;
use App\Core\Models\User;
use App\Core\Modules\CompanyModule;
use App\Core\Modules\ModuleRegistry;
use App\Core\Modules\PlatformModule;
use App\Core\Plans\PlanRegistry;
use App\Platform\Models\PlatformSetting;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * Billing Lot 6b step 2 — immediate card settlement of the FIRST PERIOD of a `pending_payment` subscription
 * (kind subscription_period). SIMULATED provider ; the real Stripe TEST recipe is separate.
 */
class BillingLot6bSubscriptionPeriodTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $owner;

    public static array $pi = [];

    public static int $created = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        ModuleRegistry::sync();
        PlanRegistry::sync();
        \App\Core\Markets\MarketRegistry::sync();
        FieldDefinitionCatalog::sync();
        $this->travelTo(CarbonImmutable::parse('2026-12-11 10:00:00'));

        $this->company = Company::create(['name' => 'Pay Now Co', 'slug' => 'pay-now-co', 'plan_key' => 'pro', 'status' => 'active', 'market_key' => 'FR', 'address_country_code' => 'FR', 'jobdomain_key' => 'logistique']);
        foreach (['billing_address' => '1 rue du Port', 'billing_postal_code' => '69000', 'billing_city' => 'Lyon', 'billing_email' => 'compta@paynow.test'] as $code => $v) {
            FieldValue::create(['field_definition_id' => FieldDefinition::where('code', $code)->value('id'), 'model_type' => 'company', 'model_id' => $this->company->id, 'value' => $v]);
        }
        Subscription::create(['company_id' => $this->company->id, 'plan_key' => 'pro', 'interval' => 'monthly', 'status' => 'active', 'provider' => 'stripe',
            'is_current' => true, 'plan_price_cents' => 2900, 'plan_price_source' => 'subscribed', 'current_period_start' => '2026-12-01', 'current_period_end' => '2027-01-01']);
        // the subscription this test is about : paid, awaiting its first period (no trial left)
        Subscription::where('company_id', $this->company->id)->update(['status' => 'pending_payment', 'current_period_start' => null, 'current_period_end' => null]);
        $this->owner = User::factory()->create();
        $this->company->memberships()->create(['user_id' => $this->owner->id, 'role' => 'owner']);

        PlatformModule::where('key', 'workforce_leave')->update(['addon_pricing' => ['pricing_model' => 'flat', 'pricing_metric' => 'none', 'pricing_params' => ['price_monthly' => 31]]]);
        PlatformModule::where('key', 'workforce')->update(['addon_pricing' => ['pricing_model' => 'flat', 'pricing_metric' => 'none', 'pricing_params' => ['price_monthly' => 10]]]);
        $ps = PlatformSetting::instance();
        $ps->update(['billing' => array_merge($ps->billing ?? [], ['driver' => 'stripe'])]);
        // not deferrable (manual mode, no authorisation), no wallet : the activation must be settled immediately
        PlatformBillingPolicy::instance()->update(['deferred_payment_mode' => 'manual', 'auto_apply_wallet_credit' => true]);
        Cache::flush();

        self::$pi = ['status' => 'requires_payment_method'];
        self::$created = 0;
        $this->app->bind(StripePaymentAdapter::class, fn () => new class extends StripePaymentAdapter
        {
            protected function callStripeCreateCustomer(Company $company, array $opts = [])
            {
                return \Stripe\Customer::constructFrom(['id' => 'cus_'.$company->id]);
            }

            protected function callStripeCreateOnSessionPaymentIntent(int $amount, string $currency, string $customerId, array $metadata, array $opts = [], array $allowedMethods = ['card'])
            {
                BillingLot6bSubscriptionPeriodTest::$created++;
                BillingLot6bSubscriptionPeriodTest::$pi += ['amount' => $amount, 'currency' => $currency, 'metadata' => $metadata, 'key' => $opts['idempotency_key'] ?? null];

                return \Stripe\PaymentIntent::constructFrom(['id' => 'pi_'.md5($opts['idempotency_key'] ?? ''), 'client_secret' => 'pi_secret', 'amount' => $amount, 'currency' => $currency, 'status' => 'requires_payment_method']);
            }

            protected function callStripeRetrievePaymentIntent(string $paymentIntentId)
            {
                $p = BillingLot6bSubscriptionPeriodTest::$pi;

                return \Stripe\PaymentIntent::constructFrom(['id' => $paymentIntentId, 'status' => $p['status'], 'amount' => $p['amount'],
                    'amount_received' => $p['amount_received'] ?? ($p['status'] === 'succeeded' ? $p['amount'] : 0), 'currency' => $p['currency'],
                    'metadata' => $p['metadata'], 'last_payment_error' => $p['last_payment_error'] ?? null, 'payment_method' => 'pm_card_visa_42']);
            }

            protected function callStripeRetrievePaymentMethod(string $paymentMethodId)
            {
                return \Stripe\PaymentMethod::constructFrom(['id' => $paymentMethodId, 'type' => 'card', 'card' => ['brand' => 'visa', 'last4' => '4242', 'exp_month' => 12, 'exp_year' => 2034, 'fingerprint' => 'fp_same_card']]);
            }

            protected function callStripeCreateSetupIntent(array $params, array $opts = [])
            {
                return \Stripe\SetupIntent::constructFrom(['id' => 'seti_'.md5($opts['idempotency_key'] ?? ''), 'client_secret' => 'seti_secret']);
            }

            protected function callStripeCancelPaymentIntent(string $paymentIntentId)
            {
                BillingLot6bSubscriptionPeriodTest::$pi['status'] = 'canceled';
            }
        });
    }

    private function api(?User $as = null)
    {
        return $this->actingAs($as ?? $this->owner)->withHeader('X-Company-Id', $this->company->id);
    }

    private function settlement(): array
    {
        return $this->api()->getJson('/api/billing/subscription/settlement')->assertOk()->json();
    }

    private function accept(?string $hash = null)
    {
        return $this->api()->postJson('/api/billing/subscription/settle', ['quote_hash' => $hash ?? $this->settlement()['quote_hash']]);
    }

    private function sub(): Subscription
    {
        return Subscription::where('company_id', $this->company->id)->where('plan_key', 'pro')->firstOrFail();
    }

    // ─── ADR-964.2 — mixed settlement wallet + card ───

    private function credit(int $cents): void
    {
        WalletLedger::credit($this->company, $cents, 'admin_adjustment', null, 'test', actorType: 'system', idempotencyKey: 'test-credit-'.uniqid());
    }

    private function balance(): int
    {
        return WalletLedger::balance($this->company->fresh());
    }

    public function test_mixed_the_wallet_part_is_shown_reserved_at_acceptance_and_the_card_pays_only_the_rest(): void
    {
        $this->credit(1000);
        $q = $this->settlement()['quote'];
        $this->assertSame([3480, 1000, 2480], [$q['total'], $q['wallet_amount'], $q['card_amount']]);

        $res = $this->accept()->assertCreated();
        $this->assertSame(2480, self::$pi['amount'], 'the card is asked only its part');
        $this->assertSame(1000, $res->json('intent.wallet_amount'));
        $this->assertSame(0, $this->balance(), 'the wallet part is reserved at acceptance');

        self::$pi['status'] = 'succeeded';
        $this->api()->postJson('/api/billing/spend-intents/'.$res->json('intent.id').'/confirm')->assertOk()->assertJsonPath('intent.status', 'fulfilled');

        $invoice = Invoice::where('subscription_id', $this->sub()->id)->firstOrFail();
        $this->assertSame(['paid', 3480, 1000, 0], [$invoice->status, (int) $invoice->amount, (int) $invoice->wallet_credit_applied, (int) $invoice->amount_due]);
        $this->assertSame([2480], Payment::where('invoice_id', $invoice->id)->where('status', 'succeeded')->pluck('amount')->map(fn ($a) => (int) $a)->all());
        $this->assertSame(0, $this->balance(), 'one invoice, the wallet used once');
        $debit = \App\Core\Billing\CompanyWalletTransaction::where('type', 'debit')->sole();
        $this->assertSame(['invoice_payment', $invoice->id, 1000], [$debit->source_type, (int) $debit->source_id, (int) $debit->amount], 'the invoice\'s wallet settlement');
        $this->assertNotEmpty(\App\Core\Billing\ReadModels\CompanyBillingReadService::walletCreditSources($invoice->fresh()));

        // a refund : the card part to the bank, within the invoice's headroom (card + wallet)
        $this->assertSame(3480, \App\Core\Billing\PaymentRefundService::invoiceHeadroom($invoice->fresh()));
        $this->assertSame(2480, \App\Core\Billing\PaymentRefundService::allocation(Payment::where('invoice_id', $invoice->id)->sole())['refundable']);
        $this->assertSame('active', $this->sub()->status);
    }

    public function test_mixed_refunds_partial_and_total_never_exceed_what_was_settled_all_sources(): void
    {
        $this->credit(1000);
        $id = $this->accept()->assertCreated()->json('intent.id');
        self::$pi['status'] = 'succeeded';
        $this->api()->postJson("/api/billing/spend-intents/{$id}/confirm")->assertOk();
        $invoice = Invoice::where('subscription_id', $this->sub()->id)->firstOrFail();
        $payment = Payment::where('invoice_id', $invoice->id)->sole();
        $refunds = app(\App\Core\Billing\PaymentRefundService::class);
        $mutations = app(\App\Core\Billing\AdminAdvancedMutationService::class);

        // card part : partial, then beyond what the card paid → refused
        $refunds->request($payment, 1000, 'wallet', 'partial', null, 'r-1', null);
        $this->assertSame(1480, \App\Core\Billing\PaymentRefundService::allocation($payment->fresh())['refundable']); // card paid 2480
        try {
            $refunds->request($payment->fresh(), 1500, 'wallet', 'too much', null, 'r-2', null);
            $this->fail('a refund beyond the card part must be refused');
        } catch (\RuntimeException) {
        }
        $refunds->request($payment->fresh(), 1480, 'wallet', 'rest of the card', null, 'r-3', null);

        // wallet part : a credit note, capped by what the invoice can still give back (card + wallet − given back)
        $this->assertSame(1000, \App\Core\Billing\PaymentRefundService::invoiceHeadroom($invoice->fresh()));
        try {
            $mutations->issueCreditNote($invoice->fresh(), 1001, 'too much', true, 'cn-1');
            $this->fail('a credit note beyond what was settled must be refused');
        } catch (\RuntimeException) {
        }
        $mutations->issueCreditNote($invoice->fresh(), 1000, 'wallet part', true, 'cn-2');
        $this->assertSame(0, \App\Core\Billing\PaymentRefundService::invoiceHeadroom($invoice->fresh()), 'total given back = 3480 = settled (card 2480 + wallet 1000)');
    }

    public function test_mixed_two_distinct_spends_never_use_the_same_wallet_twice(): void
    {
        // the first period and a module activation, both quoted with the whole wallet ; accepted one after the other
        $this->credit(1000);
        $periodHash = $this->settlement()['quote_hash'];
        $moduleQuote = \App\Core\Billing\SpendIntents\ModuleSpendQuote::for($this->company->fresh(), 'workforce_leave');
        $this->assertSame(1000, $moduleQuote['wallet_amount']);

        $this->accept($periodHash)->assertCreated();
        try {
            \App\Core\Billing\SpendIntents\SpendIntentService::acceptModuleActivation($this->company->fresh(), 'workforce_leave', $moduleQuote['hash'], $this->owner->id);
            $this->fail('the second spend was quoted on a wallet the first one reserved');
        } catch (\App\Core\Billing\SpendIntents\SpendIntentRefused $e) {
            $this->assertSame('quote_changed', $e->reason);
        }
        $this->assertSame(1, \App\Core\Billing\CompanyWalletTransaction::where('type', 'debit')->count());
        $this->assertSame(0, $this->balance());
    }

    public function test_mixed_an_abandon_gives_the_wallet_back_at_once_once_and_only_when_no_money_moves(): void
    {
        $this->credit(1000);
        $id = $this->accept()->assertCreated()->json('intent.id');

        $this->api()->postJson("/api/billing/spend-intents/{$id}/abandon")->assertOk()->assertJsonPath('intent.status', 'expired');
        $this->api()->postJson("/api/billing/spend-intents/{$id}/abandon")->assertOk(); // idempotent
        $this->assertSame(1000, $this->balance(), 'given back at once, once');
        $this->assertSame('canceled', self::$pi['status']);

        // a payment in flight is never abandoned
        self::$pi = ['status' => 'requires_payment_method'];
        $id2 = $this->accept()->assertCreated()->json('intent.id');
        self::$pi['status'] = 'processing';
        $this->api()->postJson("/api/billing/spend-intents/{$id2}/abandon")->assertOk()->assertJsonPath('intent.status', 'processing');
        $this->assertSame(0, $this->balance());
    }

    public function test_an_abandon_is_tenant_isolated(): void
    {
        $id = $this->accept()->assertCreated()->json('intent.id');
        $other = Company::create(['name' => 'Other', 'slug' => 'other-co', 'plan_key' => 'pro', 'status' => 'active', 'market_key' => 'FR', 'jobdomain_key' => 'logistique']);
        $stranger = User::factory()->create();
        $other->memberships()->create(['user_id' => $stranger->id, 'role' => 'owner']);

        $this->actingAs($stranger)->withHeader('X-Company-Id', $other->id)->postJson("/api/billing/spend-intents/{$id}/abandon")->assertNotFound();
        $this->assertSame('awaiting_payment', BillingSpendIntent::find($id)->status);
    }

    public function test_the_same_card_typed_again_is_never_listed_twice(): void
    {
        \App\Core\Billing\CompanyPaymentProfile::create(['company_id' => $this->company->id, 'provider_key' => 'stripe', 'method_key' => 'card',
            'provider_payment_method_id' => 'pm_earlier_entry', 'label' => 'Visa •••• 4242', 'is_default' => true, 'metadata' => ['fingerprint' => 'fp_same_card']]);
        $id = $this->accept()->assertCreated()->json('intent.id');
        self::$pi['status'] = 'succeeded';
        $this->api()->postJson("/api/billing/spend-intents/{$id}/confirm")->assertOk()->assertJsonPath('intent.status', 'fulfilled');

        $this->assertSame(1, \App\Core\Billing\CompanyPaymentProfile::where('company_id', $this->company->id)->count());
    }

    public function test_mixed_a_double_click_reserves_the_wallet_once(): void
    {
        $this->credit(1000);
        $hash = $this->settlement()['quote_hash'];
        $first = $this->accept($hash)->assertCreated()->json('intent.id');
        $again = $this->accept($this->settlement()['quote_hash'])->json('intent.id');

        $this->assertSame($first, $again, 'the same spend, the same quote (its own reservation counts as available)');
        $this->assertSame(1, \App\Core\Billing\CompanyWalletTransaction::where('source_type', 'spend_intent')->count());
        $this->assertSame(0, $this->balance());
    }

    public function test_mixed_a_wallet_changed_after_the_quote_needs_a_new_acceptance(): void
    {
        $this->credit(1000);
        $hash = $this->settlement()['quote_hash'];
        WalletLedger::debit($this->company, 400, 'admin_adjustment', null, 'spent elsewhere', actorType: 'system', idempotencyKey: 'spent-'.uniqid());

        $this->accept($hash)->assertStatus(409)->assertJsonPath('reason', 'quote_changed');
        $this->assertSame(0, BillingSpendIntent::count());
        $this->assertSame(600, $this->balance(), 'nothing reserved, the card never asked more');
        $this->assertSame([600, 2880], array_values(array_intersect_key($this->settlement()['quote'], array_flip(['wallet_amount', 'card_amount']))));
    }

    public function test_mixed_a_refusal_keeps_the_reservation_and_only_a_confirmed_cancellation_gives_it_back_once(): void
    {
        $this->credit(1000);
        $id = $this->accept()->assertCreated()->json('intent.id');
        self::$pi['status'] = 'requires_payment_method';
        self::$pi['last_payment_error'] = (object) ['code' => 'card_declined'];
        $this->api()->postJson("/api/billing/spend-intents/{$id}/confirm");
        $this->assertSame('failed', BillingSpendIntent::find($id)->status);
        $this->assertSame(0, $this->balance(), 'a refusal can be retried : nothing released yet');

        $this->travel(31)->minutes();
        $this->artisan('billing:reconcile-spend-intents')->assertSuccessful();
        $this->artisan('billing:reconcile-spend-intents')->assertSuccessful();

        $this->assertSame('expired', BillingSpendIntent::find($id)->status);
        $this->assertSame(1000, $this->balance(), 'given back once the cancellation is confirmed — once');
        $this->assertSame(0, Invoice::where('subscription_id', $this->sub()->id)->count());
    }

    public function test_mixed_a_payment_in_flight_never_releases_the_wallet(): void
    {
        $this->credit(1000);
        $id = $this->accept()->assertCreated()->json('intent.id');
        self::$pi['status'] = 'processing';
        $this->api()->postJson("/api/billing/spend-intents/{$id}/confirm");
        $this->travel(31)->minutes();
        $this->artisan('billing:reconcile-spend-intents')->assertSuccessful();

        $this->assertSame('processing', BillingSpendIntent::find($id)->status);
        $this->assertSame(0, $this->balance());
    }

    public function test_the_first_period_is_quoted_canonically_and_offered_by_card(): void
    {
        $s = $this->settlement();
        $this->assertTrue($s['needed']);
        $this->assertTrue($s['immediate_available']);
        $this->assertFalse($s['decision']['allowed']);
        $this->assertSame([['plan', 2900]], array_map(fn ($l) => [$l['type'], $l['amount']], $s['quote']['lines']));
        $this->assertSame('2026-12-11', substr($s['quote']['period_start'], 0, 10));
        $this->assertSame('2027-01-11', substr($s['quote']['period_end'], 0, 10));
        $this->assertSame($s['quote']['subtotal'] + $s['quote']['tax_amount'], $s['quote']['total']);
    }

    public function test_a_card_payment_activates_the_same_subscription_on_the_accepted_period_once(): void
    {
        [$a, $b] = [$this->accept(), $this->accept()];
        $a->assertCreated();
        $this->assertSame($a->json('intent.id'), $b->json('intent.id'), 'double click = one intent');
        $this->assertSame(1, BillingSpendIntent::count());
        $this->assertNotNull(BillingSpendIntent::first()->provider_payment_id); // one PaymentIntent (provider idempotency key = the intent)
        $id = $a->json('intent.id');
        $total = $a->json('intent.amount_ttc');
        $this->assertSame($total, self::$pi['amount']);

        $this->travel(20)->minutes(); // the bank authentication took time : the ACCEPTED period is kept
        self::$pi['status'] = 'succeeded';
        $this->api()->postJson("/api/billing/spend-intents/{$id}/confirm")->assertOk()->assertJsonPath('intent.status', 'fulfilled');
        $this->api()->postJson("/api/billing/spend-intents/{$id}/confirm")->assertOk(); // replay
        $this->artisan('billing:reconcile-spend-intents')->assertSuccessful();

        $sub = $this->sub();
        $this->assertSame('active', $sub->status);
        $this->assertSame('2026-12-11 10:00:00', $sub->current_period_start->toDateTimeString());
        $this->assertSame('2027-01-11 10:00:00', $sub->current_period_end->toDateTimeString());
        $invoice = Invoice::findOrFail(BillingSpendIntent::find($id)->invoice_id);
        $this->assertSame('paid', $invoice->status);
        $this->assertSame($total, $invoice->amount);
        $this->assertSame($sub->id, $invoice->subscription_id);
        $this->assertSame(1, Payment::count());
        $this->assertSame(1, Invoice::where('subscription_id', $sub->id)->whereNotNull('finalized_at')->count());
        $this->assertSame('pro', $this->company->fresh()->plan_key);
    }

    public function test_the_card_paid_with_becomes_the_company_payment_method_once(): void
    {
        // ADR-964.1 / PP2 — the renewal never asks again for the card the first period was paid with
        $id = $this->accept()->assertCreated()->json('intent.id');
        self::$pi['status'] = 'succeeded';
        $this->api()->postJson("/api/billing/spend-intents/{$id}/confirm")->assertOk()->assertJsonPath('intent.status', 'fulfilled');
        $this->api()->postJson("/api/billing/spend-intents/{$id}/confirm")->assertOk();

        $profiles = \App\Core\Billing\CompanyPaymentProfile::where('company_id', $this->company->id)->get();
        $this->assertCount(1, $profiles);
        $this->assertSame('pm_card_visa_42', $profiles[0]->provider_payment_method_id);
        $this->assertTrue((bool) $profiles[0]->is_default);
        $this->assertSame('Visa •••• 4242', $profiles[0]->label);
    }

    public function test_a_coupon_paid_through_the_spend_intent_is_consumed_once(): void
    {
        $coupon = \App\Core\Billing\BillingCoupon::create(['code' => 'SPEND20', 'name' => 'Spend', 'type' => 'percentage', 'value' => 2000, 'is_active' => true,
            'duration_months' => 3, 'max_uses_per_company' => 1, 'used_count' => 0]);
        $this->sub()->update(['coupon_id' => $coupon->id, 'coupon_months_remaining' => 3]);
        $id = $this->accept()->assertCreated()->json('intent.id');
        self::$pi['status'] = 'succeeded';
        $this->api()->postJson("/api/billing/spend-intents/{$id}/confirm")->assertOk()->assertJsonPath('intent.status', 'fulfilled');
        $this->artisan('billing:reconcile-spend-intents')->assertSuccessful();

        $this->assertSame(1, \App\Core\Billing\BillingCouponUsage::where('coupon_id', $coupon->id)->count());
        $this->assertSame(2, $this->sub()->coupon_months_remaining);
    }

    public function test_a_price_changed_after_the_quote_needs_a_new_acceptance(): void
    {
        $hash = $this->settlement()['quote_hash'];
        Subscription::whereKey($this->sub()->id)->update(['plan_price_cents' => 3900]);
        $this->accept($hash)->assertStatus(409)->assertJsonPath('reason', 'quote_changed');
        $this->assertSame(0, self::$created);
    }

    public function test_a_module_already_invoiced_on_an_overlapping_period_is_not_billed_twice(): void
    {
        // workforce_leave active, its add-on invoiced until 2026-12-20 ; workforce invoiced beyond the whole new period
        foreach (['workforce_leave' => ['2026-12-01', '2026-12-20'], 'workforce' => ['2026-12-01', '2027-02-01']] as $key => [$from, $to]) {
            CompanyModule::updateOrCreate(['company_id' => $this->company->id, 'module_key' => $key], ['is_enabled_for_company' => true]);
            \App\Core\Billing\CompanyAddonSubscription::create(['company_id' => $this->company->id, 'module_key' => $key, 'interval' => 'monthly',
                'amount_cents' => $key === 'workforce' ? 1000 : 3100, 'currency' => 'EUR', 'activated_at' => '2026-12-01']);
            $inv = \App\Core\Billing\InvoiceIssuer::createDraft($this->company, null, $from, $to);
            \App\Core\Billing\InvoiceIssuer::addLine($inv, 'addon', $key, 100, 1, moduleKey: $key, periodStart: $from, periodEnd: $to);
            \App\Core\Billing\InvoiceIssuer::finalize($inv, suppressExternalSideEffects: true);
        }

        $lines = collect($this->settlement()['quote']['lines'])->keyBy(fn ($l) => $l['module_key'] ?? $l['type']);
        $this->assertSame(2900, $lines['plan']['amount']);
        $this->assertFalse($lines->has('workforce'), 'fully covered : not billed again');
        // 2026-12-11 → 2027-01-11 = 31 days ; covered until 12-20 → 22 days left : 3100 × 22 / 31
        $this->assertSame(2200, $lines['workforce_leave']['amount']);
        $this->assertSame(9, $lines['workforce_leave']['metadata']['already_invoiced_days']);
    }

    private function invoiceModule(string $key, string $from, string $to, int $amount = 100): Invoice
    {
        $inv = \App\Core\Billing\InvoiceIssuer::createDraft($this->company, null, $from, $to);
        \App\Core\Billing\InvoiceIssuer::addLine($inv, 'addon', $key, $amount, 1, moduleKey: $key, periodStart: $from, periodEnd: $to);

        return \App\Core\Billing\InvoiceIssuer::finalize($inv, suppressExternalSideEffects: true);
    }

    private function activeAddon(string $key, int $monthly): void
    {
        CompanyModule::updateOrCreate(['company_id' => $this->company->id, 'module_key' => $key], ['is_enabled_for_company' => true]);
        \App\Core\Billing\CompanyAddonSubscription::create(['company_id' => $this->company->id, 'module_key' => $key, 'interval' => 'monthly',
            'amount_cents' => $monthly, 'currency' => 'EUR', 'activated_at' => '2026-12-01']);
    }

    public function test_a_gap_between_two_invoiced_periods_stays_billable(): void
    {
        $this->activeAddon('workforce_leave', 3100);
        $this->invoiceModule('workforce_leave', '2026-12-01', '2026-12-15'); // covers 12-11 → 12-15 : 4 days
        $this->invoiceModule('workforce_leave', '2027-01-05', '2027-02-01'); // covers 01-05 → 01-11 : 6 days

        $line = collect($this->settlement()['quote']['lines'])->firstWhere('module_key', 'workforce_leave');
        // 31 days − 10 covered = 21 billable (the gap 12-15 → 01-05 is NOT hidden by the later invoice)
        $this->assertSame(2100, $line['amount']);
        $this->assertSame(10, $line['metadata']['already_invoiced_days']);
    }

    public function test_a_void_or_fully_credited_invoice_covers_nothing(): void
    {
        $this->activeAddon('workforce_leave', 3100);
        $void = $this->invoiceModule('workforce_leave', '2026-12-01', '2027-02-01');
        $void->update(['status' => 'void']);
        $credited = $this->invoiceModule('workforce_leave', '2026-12-01', '2027-02-01', 3100);
        \App\Core\Billing\CreditNote::create(['number' => 'CN-T-1', 'company_id' => $this->company->id, 'invoice_id' => $credited->id,
            'amount' => $credited->amount, 'currency' => 'EUR', 'reason' => 'service cancelled', 'status' => 'issued', 'issued_at' => now()]);

        $line = collect($this->settlement()['quote']['lines'])->firstWhere('module_key', 'workforce_leave');
        $this->assertSame(3100, $line['amount'], 'nothing really invoiced : the whole period is billable');
    }

    public function test_the_pending_subscription_cannot_be_replaced_while_its_payment_may_move(): void
    {
        $id = $this->accept()->json('intent.id');
        self::$pi['status'] = 'requires_action';
        $this->api()->postJson('/api/billing/checkout', ['plan_key' => 'business', 'billing_interval' => 'monthly'])
            ->assertStatus(409)->assertJsonPath('reason', 'spend_already_in_progress');
        $this->assertSame(1, (int) $this->sub()->is_current);

        // nothing moving any more : cancelled at the provider, released, the replacement goes through
        self::$pi['status'] = 'requires_payment_method';
        $this->api()->postJson('/api/billing/checkout', ['plan_key' => 'business', 'billing_interval' => 'monthly'])->assertOk();
        $this->assertSame('expired', BillingSpendIntent::find($id)->status);
        $this->assertNull(BillingSpendIntent::find($id)->draft_invoice_id);
    }

    public function test_a_payment_for_a_subscription_replaced_meanwhile_never_activates_another_one(): void
    {
        $id = $this->accept()->json('intent.id');
        // replaced behind the lock's back (e.g. Platform) : the paid period has no subscription to apply to
        Subscription::whereKey($this->sub()->id)->update(['is_current' => null, 'status' => 'cancelled']);
        self::$pi['status'] = 'succeeded';
        $this->api()->postJson("/api/billing/spend-intents/{$id}/confirm")->assertOk();

        $intent = BillingSpendIntent::find($id);
        $this->assertSame('paid', $intent->status);
        $this->assertSame('subscription_changed', $intent->failure_reason);
        $this->assertSame('cancelled', $this->sub()->status);
        $this->assertSame(1, \App\Core\Audit\PlatformAuditLog::where('action', 'billing.spend_intent_anomaly')->count());
    }

    public function test_a_deferrable_first_period_does_not_go_through_the_card(): void
    {
        $this->company->update(['deferred_payment_override' => 'allow', 'deferred_payment_allowed' => true]);
        PlatformBillingPolicy::instance()->update(['deferred_outstanding_unlimited' => true]);
        Cache::flush();
        $s = $this->settlement();
        $this->assertTrue($s['decision']['allowed']);
        $this->assertFalse($s['immediate_available']);
        $this->accept($s['quote_hash'])->assertStatus(409)->assertJsonPath('reason', 'immediate_settlement_not_needed');
    }

    public function test_a_company_checkout_on_stripe_is_decided_like_every_engine(): void
    {
        Subscription::where('company_id', $this->company->id)->delete(); // no subscription yet

        // not deferrable, no wallet : pending_payment with its reason — then payable by card from Billing (no dead end)
        $this->api()->postJson('/api/billing/checkout', ['plan_key' => 'pro', 'billing_interval' => 'monthly'])->assertOk()->assertJsonPath('mode', 'internal');
        $this->assertSame('pending_payment', $this->sub()->status);
        $s = $this->settlement();
        $this->assertTrue($s['needed']);
        $this->assertTrue($s['immediate_available']);

        // deferral authorised : active at once, its first period invoiced (deferred) — no card needed
        $this->company->update(['deferred_payment_override' => 'allow', 'deferred_payment_allowed' => true]);
        PlatformBillingPolicy::instance()->update(['deferred_outstanding_unlimited' => true]);
        Cache::flush();
        $this->api()->postJson('/api/billing/checkout', ['plan_key' => 'pro', 'billing_interval' => 'monthly'])->assertOk();
        $this->assertSame('active', $this->sub()->status);
        $this->assertSame(1, Invoice::where('subscription_id', $this->sub()->id)->whereNotNull('finalized_at')->count());
        $this->assertSame(0, BillingSpendIntent::count());
    }

    public function test_paying_needs_billing_manage_and_an_intent_stays_in_its_company(): void
    {
        $id = $this->accept()->json('intent.id');
        $other = Company::create(['name' => 'Other', 'slug' => 'other-co', 'plan_key' => 'pro', 'status' => 'active', 'market_key' => 'FR', 'jobdomain_key' => 'logistique']);
        $u = User::factory()->create();
        $other->memberships()->create(['user_id' => $u->id, 'role' => 'owner']);
        $this->actingAs($u)->withHeader('X-Company-Id', $other->id)->postJson("/api/billing/spend-intents/{$id}/confirm")->assertNotFound();

        $member = User::factory()->create();
        $this->company->memberships()->create(['user_id' => $member->id, 'role' => 'user', 'company_role_id' => \Tests\Support\TestRoles::withoutPermissions($this->company)]);
        $this->api($member)->postJson('/api/billing/subscription/settle', ['quote_hash' => str_repeat('a', 64)])->assertForbidden();
    }
}
