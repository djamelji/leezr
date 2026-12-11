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
use App\Core\Modules\ModuleRegistry;
use App\Core\Modules\PlatformModule;
use App\Core\Plans\PlanRegistry;
use App\Platform\Models\PlatformSetting;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * Billing Lot 6b step 3 — an IMMEDIATE paid plan change : the deferred decision is ENFORCED (6a only observed it) ; not
 * deferrable → 402 with the quote, nothing changed ; paid now by card (spend intent plan_change) → PlanChangeExecutor on
 * the prepaid invoice. SIMULATED provider ; the real Stripe TEST recipe is separate.
 */
class BillingLot6bPlanChangeTest extends TestCase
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
        // upgrades are immediate (prorated) : the supplement is a new spend
        PlatformBillingPolicy::instance()->update(['upgrade_timing' => 'immediate', 'downgrade_timing' => 'immediate']);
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
                BillingLot6bPlanChangeTest::$created++;
                BillingLot6bPlanChangeTest::$pi += ['amount' => $amount, 'currency' => $currency, 'metadata' => $metadata, 'key' => $opts['idempotency_key'] ?? null];

                return \Stripe\PaymentIntent::constructFrom(['id' => 'pi_'.md5($opts['idempotency_key'] ?? ''), 'client_secret' => 'pi_secret', 'amount' => $amount, 'currency' => $currency, 'status' => 'requires_payment_method']);
            }

            protected function callStripeRetrievePaymentIntent(string $paymentIntentId)
            {
                $p = BillingLot6bPlanChangeTest::$pi;

                return \Stripe\PaymentIntent::constructFrom(['id' => $paymentIntentId, 'status' => $p['status'], 'amount' => $p['amount'],
                    'amount_received' => $p['amount_received'] ?? ($p['status'] === 'succeeded' ? $p['amount'] : 0), 'currency' => $p['currency'],
                    'metadata' => $p['metadata'], 'last_payment_error' => $p['last_payment_error'] ?? null]);
            }

            protected function callStripeCreateSetupIntent(array $params, array $opts = [])
            {
                return \Stripe\SetupIntent::constructFrom(['id' => 'seti_'.md5($opts['idempotency_key'] ?? ''), 'client_secret' => 'seti_secret']);
            }

            protected function callStripeCancelPaymentIntent(string $paymentIntentId)
            {
                BillingLot6bPlanChangeTest::$pi['status'] = 'canceled';
            }
        });
    }

    private function api()
    {
        return $this->actingAs($this->owner)->withHeader('X-Company-Id', $this->company->id);
    }

    private function change(string $to = 'business', string $interval = 'monthly', string $key = 'k1')
    {
        return $this->api()->postJson('/api/billing/plan-change', ['idempotency_key' => $key, 'to_plan_key' => $to, 'to_interval' => $interval]);
    }

    private function accept(array $quote402, string $to = 'business', string $interval = 'monthly')
    {
        return $this->api()->postJson('/api/billing/plan-change/settle', ['quote_hash' => $quote402['quote_hash'], 'to_plan_key' => $to, 'to_interval' => $interval]);
    }

    private function sub(): Subscription
    {
        return Subscription::where('company_id', $this->company->id)->firstOrFail();
    }

    public function test_an_upgrade_not_deferrable_answers_payment_required_and_changes_nothing(): void
    {
        $r = $this->change()->assertStatus(402)->assertJsonPath('reason', 'payment_required')->assertJsonPath('immediate_available', true);
        $q = $r->json('quote');
        $this->assertSame('pro', $q['from_plan_key']);
        $this->assertSame($q['proration']['net'], $q['subtotal']);
        $this->assertGreaterThan(0, $q['total']);
        $this->assertSame('pro', $this->company->fresh()->plan_key);
        $this->assertSame('pro', $this->sub()->plan_key);
        $this->assertSame(0, \App\Core\Billing\PlanChangeIntent::count());
        $this->assertSame(0, Invoice::whereNotNull('finalized_at')->count());
    }

    public function test_paid_by_card_the_change_runs_once_on_the_prepaid_invoice(): void
    {
        $q = $this->change()->json();
        $a = $this->accept($q)->assertCreated();
        $this->assertSame($a->json('intent.id'), $this->accept($q)->json('intent.id'), 'double click = one intent');
        $id = $a->json('intent.id');
        $this->assertSame($q['quote']['total'], self::$pi['amount']);
        $this->assertSame('pro', $this->company->fresh()->plan_key, 'the current offer is kept until the payment is confirmed');

        self::$pi['status'] = 'succeeded';
        $this->api()->postJson("/api/billing/spend-intents/{$id}/confirm")->assertOk()->assertJsonPath('intent.status', 'fulfilled');
        $this->api()->postJson("/api/billing/spend-intents/{$id}/confirm")->assertOk();
        $this->artisan('billing:reconcile-spend-intents')->assertSuccessful();

        $this->assertSame('business', $this->company->fresh()->plan_key);
        $this->assertSame('business', $this->sub()->plan_key);
        $intent = BillingSpendIntent::find($id);
        $invoices = Invoice::where('company_id', $this->company->id)->whereNotNull('finalized_at')->get();
        $this->assertCount(1, $invoices, 'one proration invoice : the prepaid one');
        $this->assertSame('paid', $invoices[0]->status);
        $this->assertSame($q['quote']['total'], $invoices[0]->amount);
        $this->assertSame(1, Payment::count());
        $change = \App\Core\Billing\PlanChangeIntent::firstOrFail();
        $this->assertSame('executed', $change->status);
        $this->assertSame($intent->invoice_id, $change->proration_snapshot['prepaid_invoice_id']);
    }

    public function test_mixed_a_plan_change_is_paid_wallet_first_then_by_card(): void
    {
        \App\Core\Billing\WalletLedger::credit($this->company, 700, 'admin_adjustment', null, 'test', actorType: 'system', idempotencyKey: 'mix-pc');
        $q = $this->change()->assertStatus(402)->json();
        $this->assertSame([700, $q['quote']['total'] - 700], [$q['quote']['wallet_amount'], $q['quote']['card_amount']]);

        $id = $this->accept($q)->assertCreated()->json('intent.id');
        $this->assertSame($q['quote']['card_amount'], self::$pi['amount']);
        self::$pi['status'] = 'succeeded';
        $this->api()->postJson("/api/billing/spend-intents/{$id}/confirm")->assertOk()->assertJsonPath('intent.status', 'fulfilled');

        $this->assertSame('business', $this->sub()->plan_key);
        $invoice = Invoice::whereNotNull('finalized_at')->sole();
        $this->assertSame([$q['quote']['total'], 700, 'paid'], [(int) $invoice->amount, (int) $invoice->wallet_credit_applied, $invoice->status]);
    }

    public function test_a_deferrable_upgrade_keeps_the_historical_path(): void
    {
        $this->company->update(['deferred_payment_override' => 'allow', 'deferred_payment_allowed' => true]);
        PlatformBillingPolicy::instance()->update(['deferred_outstanding_unlimited' => true]);
        Cache::flush();
        $this->change()->assertOk()->assertJsonPath('intent.status', 'executed');
        $this->assertSame('business', $this->company->fresh()->plan_key);
        // the historical proration invoice, settled at term (the historical charge attempt at issuance has no method here)
        $this->assertSame(1, Invoice::whereNotNull('finalized_at')->where('amount_due', '>', 0)->count());
        $this->assertSame(0, BillingSpendIntent::count());
    }

    public function test_a_downgrade_is_not_a_spend(): void
    {
        Subscription::whereKey($this->sub()->id)->update(['plan_key' => 'business']);
        $this->company->update(['plan_key' => 'business']);
        $this->change('pro')->assertOk()->assertJsonPath('intent.status', 'executed');
        $this->assertSame('pro', $this->company->fresh()->plan_key);
    }

    public function test_a_renewal_between_acceptance_and_payment_changes_nothing_and_is_raised(): void
    {
        $id = $this->accept($this->change()->json())->json('intent.id');
        Subscription::whereKey($this->sub()->id)->update(['current_period_start' => '2027-01-01', 'current_period_end' => '2027-02-01']);
        self::$pi['status'] = 'succeeded';
        $this->api()->postJson("/api/billing/spend-intents/{$id}/confirm")->assertOk();

        $intent = BillingSpendIntent::find($id);
        $this->assertSame('paid', $intent->status);
        $this->assertSame('subscription_changed', $intent->failure_reason);
        $this->assertSame('pro', $this->sub()->plan_key);
    }

    public function test_the_next_day_the_quote_changed(): void
    {
        $q = $this->change()->json();
        $this->travel(1)->days();
        $this->accept($q)->assertStatus(409)->assertJsonPath('reason', 'quote_changed');
    }

    public function test_one_payable_change_at_a_time(): void
    {
        $this->accept($this->change()->json())->assertCreated();
        self::$pi['status'] = 'requires_action';
        $yearly = $this->change('business', 'yearly', 'k2')->assertStatus(402)->json();
        $this->accept($yearly, 'business', 'yearly')->assertStatus(409)->assertJsonPath('reason', 'spend_already_in_progress');
    }

    // ── ADR-964.1 (D) — scheduled upgrade : the policy applies to the SUPPLEMENT at renewal ──────────────────────────

    private function scheduleUpgrade(): \App\Core\Billing\PlanChangeIntent
    {
        PlatformBillingPolicy::instance()->update(['upgrade_timing' => 'end_of_period']);
        Cache::flush();
        $this->change()->assertOk()->assertJsonPath('intent.status', 'scheduled');

        return \App\Core\Billing\PlanChangeIntent::where('status', 'scheduled')->sole();
    }

    private function renewAt(string $when): void
    {
        $this->travelTo(CarbonImmutable::parse($when));
        // the renewal of the CURRENT offer is paid by the wallet (exactly Pro TTC, less than the supplement) : the period
        // advances ; the supplement itself is not covered, so the upgrade is not deferrable
        WalletLedger::credit($this->company, 3480, 'admin_adjustment', description: 'renewal funds', actorType: 'system', idempotencyKey: 'fund-'.$when);
        $this->artisan('billing:renew')->assertSuccessful();
    }

    public function test_a_concurrent_collection_of_the_same_invoice_neither_charges_nor_tells_a_refusal(): void
    {
        $invoice = \App\Core\Billing\InvoiceIssuer::createDraft($this->company, $this->sub()->id, '2026-12-01', '2027-01-01');
        \App\Core\Billing\InvoiceIssuer::addLine($invoice, 'plan', 'Pro', 2900, 1);
        $invoice = \App\Core\Billing\InvoiceIssuer::finalize($invoice);
        $this->assertSame('open', $invoice->status);
        \Illuminate\Support\Facades\Notification::fake();

        $held = Cache::lock("billing:autocharge:invoice:{$invoice->id}", 120);
        $this->assertTrue($held->get(), 'another collection is running');

        $this->assertSame('processing', \App\Core\Billing\InvoiceAutoChargeService::attempt($invoice));
        $this->assertSame(0, Payment::where('invoice_id', $invoice->id)->count(), 'no charge, no refusal recorded');
        $this->assertSame('open', $invoice->fresh()->status, 'not sent to recovery');
        \Illuminate\Support\Facades\Notification::assertNothingSent();
        $held->release();
    }

    public function test_a_module_invoice_of_the_new_period_never_stands_for_the_renewal(): void
    {
        // a module activated in the minute the period ended : its invoice has the subscription and the NEW period's dates
        $this->travelTo(CarbonImmutable::parse('2027-01-01 10:00:00'));
        $sub = $this->sub();
        $addon = \App\Core\Billing\InvoiceIssuer::createDraft($this->company, $sub->id, '2027-01-01', '2027-02-01');
        \App\Core\Billing\InvoiceIssuer::addLine($addon, 'addon', 'Addon Congés', 3100, 1, moduleKey: 'workforce_leave');
        \App\Core\Billing\InvoiceIssuer::finalize($addon)->update(['status' => 'paid', 'amount_due' => 0, 'paid_at' => now()]);

        $this->renewAt('2027-01-01 10:00:00');

        $renewal = Invoice::where('company_id', $this->company->id)->whereNotNull('renewal_key')->first();
        $this->assertNotNull($renewal, 'the plan is billed : the period never advances on a module invoice');
        $this->assertNotSame($addon->id, $renewal->id);
        $this->assertTrue($renewal->lines()->where('type', 'plan')->exists());
        $this->assertSame('2027-02-01', $this->sub()->current_period_end->toDateString());
    }

    public function test_an_add_on_billed_on_the_new_period_at_its_activation_is_not_billed_again_by_the_renewal(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-01-01 10:00:00'));
        \App\Core\Billing\CompanyAddonSubscription::create(['company_id' => $this->company->id, 'module_key' => 'workforce_leave',
            'interval' => 'monthly', 'amount_cents' => 3100, 'currency' => 'EUR', 'activated_at' => now()]);
        $addon = \App\Core\Billing\InvoiceIssuer::createDraft($this->company, $this->sub()->id, '2027-01-01', '2027-02-01');
        \App\Core\Billing\InvoiceIssuer::addLine($addon, 'addon', 'Addon Congés', 3100, 1, moduleKey: 'workforce_leave');
        \App\Core\Billing\InvoiceIssuer::finalize($addon)->update(['status' => 'paid', 'amount_due' => 0, 'paid_at' => now()]);

        $this->renewAt('2027-01-01 10:00:00');

        $renewal = Invoice::where('company_id', $this->company->id)->whereNotNull('renewal_key')->firstOrFail();
        $this->assertTrue($renewal->lines()->where('type', 'plan')->exists());
        $this->assertFalse($renewal->lines()->where('module_key', 'workforce_leave')->exists(), 'the add-on is billed once for the period');

        // the following renewal bills it again with the plan (the activation covered one period only)
        $this->renewAt('2027-02-01 10:00:00');
        $next = Invoice::where('company_id', $this->company->id)->whereNotNull('renewal_key')->whereKeyNot($renewal->id)->firstOrFail();
        $this->assertTrue($next->lines()->where('module_key', 'workforce_leave')->exists());
    }

    public function test_d_a_scheduled_upgrade_not_deferrable_is_held_and_the_current_offer_renews(): void
    {
        $intent = $this->scheduleUpgrade();
        $this->renewAt('2027-01-01 10:00:00');

        $this->assertSame('awaiting_payment', $intent->fresh()->status);
        $this->assertSame('pro', $this->sub()->plan_key, 'current offer kept');
        $this->assertSame('pro', $this->company->fresh()->plan_key);
        $this->assertSame(2900, $this->sub()->plan_price_cents, 'contractual price kept');
        $this->assertSame('2027-02-01', $this->sub()->current_period_end->toDateString(), 'renewed');
        $held = $intent->fresh()->proration_snapshot['awaiting_payment'];
        $this->assertSame(PlanRegistryPrice::monthly('business') - 2900, $held['supplement_ht']);
        $this->assertTrue(\App\Core\Audit\CompanyAuditLog::where('action', 'subscription.plan_change_awaiting_payment')->exists());
        $this->assertSame($intent->id, $this->api()->getJson('/api/billing/subscription')->assertOk()->json('subscription.awaiting_change.id'));
    }

    public function test_d_the_held_change_is_paid_on_the_effective_period_then_applied_once(): void
    {
        $intent = $this->scheduleUpgrade();
        $this->renewAt('2027-01-01 10:00:00');
        $this->travelTo(CarbonImmutable::parse('2027-01-11 10:00:00'));

        $q = $this->api()->getJson('/api/billing/plan-change/awaiting')->assertOk()->assertJsonPath('needed', true)->json();
        $this->assertSame('2027-01-01', substr($q['quote']['period_start'], 0, 10), 'prorata of the EFFECTIVE (renewed) period');
        $id = $this->accept($q)->assertCreated()->json('intent.id');
        self::$pi['status'] = 'succeeded';
        $this->api()->postJson("/api/billing/spend-intents/{$id}/confirm")->assertOk()->assertJsonPath('intent.status', 'fulfilled');

        $this->assertSame('business', $this->sub()->plan_key);
        $this->assertSame('settled', $intent->fresh()->status);
        $this->assertSame(1, Invoice::where('company_id', $this->company->id)->whereNotNull('finalized_at')->whereHas('lines', fn ($l) => $l->where('type', 'proration'))->count());
        $this->assertSame($q['quote']['total'], BillingSpendIntent::find($id)->amount_ttc);
    }

    public function test_d_paid_on_the_renewal_day_it_costs_only_the_supplement(): void
    {
        $this->scheduleUpgrade();
        $this->renewAt('2027-01-01 10:00:00'); // the renewed period starts now : the whole Pro period was just billed

        $q = $this->api()->getJson('/api/billing/plan-change/awaiting')->assertOk()->json('quote');
        $business = PlanRegistryPrice::monthly('business');
        $this->assertSame(2900, $q['proration']['credit'], 'the Pro period already billed is credited in full');
        $this->assertSame($business - 2900, $q['subtotal'], 'never the period billed twice');
    }

    public function test_b_a_cancellation_at_period_end_drops_the_scheduled_change(): void
    {
        $intent = $this->scheduleUpgrade();
        $this->api()->putJson('/api/billing/subscription/cancel', ['idempotency_key' => 'b-cancel'])->assertOk()->assertJsonPath('timing', 'end_of_period');
        $this->assertSame('active', $this->sub()->status, 'rights kept until the end of the paid period');

        $this->renewAt('2027-01-01 10:00:00');
        $this->assertSame('cancelled', $this->sub()->status);
        $this->assertSame('cancelled', $intent->fresh()->status, 'never executed after the end');
        $this->assertSame(0, Invoice::where('company_id', $this->company->id)->whereNotNull('renewal_key')->count(), 'no renewal invoice');
    }

    public function test_the_scheduled_change_shows_the_offer_name_not_its_key(): void
    {
        $intent = $this->scheduleUpgrade();
        $res = $this->api()->getJson('/api/billing/overview')->assertOk();
        $this->assertSame($intent->to_plan_key, $res->json('subscription.scheduled_change.to_plan_key'));
        $this->assertSame(\App\Core\Plans\Plan::where('key', $intent->to_plan_key)->value('name'), $res->json('subscription.scheduled_change.to_plan_name'));
    }

    public function test_b_the_effective_cancellation_waits_for_a_payment_in_flight(): void
    {
        $intent = $this->scheduleUpgrade();
        $this->api()->putJson('/api/billing/subscription/cancel', ['idempotency_key' => 'b-cancel-2'])->assertOk();
        $spend = \App\Core\Billing\SpendIntents\BillingSpendIntent::create(['company_id' => $this->company->id, 'kind' => 'plan_change',
            'status' => 'paid', 'amount_ttc' => 120, 'currency' => 'EUR', 'quote' => [], 'quote_hash' => 'h', 'settlement' => 'card',
            'payload' => [], 'idempotency_key' => 'b-inflight', 'accepted_at' => now(), 'expires_at' => now()->addHour()]);

        $this->renewAt('2027-01-01 10:00:00');
        $this->assertSame('active', $this->sub()->status, 'a paid, not yet fulfilled change is never abandoned');
        $this->assertSame('scheduled', $intent->fresh()->status);

        $spend->update(['status' => 'fulfilled']);
        $this->artisan('billing:renew')->assertSuccessful();
        $this->assertSame('cancelled', $this->sub()->status);
        $this->assertSame('cancelled', $intent->fresh()->status);
    }

    public function test_d_a_deferrable_scheduled_upgrade_applies_at_renewal(): void
    {
        $this->company->update(['deferred_payment_override' => 'allow', 'deferred_payment_allowed' => true]);
        PlatformBillingPolicy::instance()->update(['deferred_outstanding_unlimited' => true]);
        $intent = $this->scheduleUpgrade();
        $this->renewAt('2027-01-01 10:00:00');
        $this->assertSame('executed', $intent->fresh()->status);
        $this->assertSame('business', $this->sub()->plan_key);
    }

    public function test_d_a_platform_derogation_applies_at_renewal(): void
    {
        $intent = $this->scheduleUpgrade();
        $intent->update(['commercial_nature' => 'derogation', 'commercial_reason' => 'Accord commercial']);
        $this->renewAt('2027-01-01 10:00:00');
        $this->assertSame('executed', $intent->fresh()->status);
        $this->assertSame('business', $this->sub()->plan_key);
    }

    public function test_d_an_unpaid_held_change_expires_at_the_following_renewal_never_while_paying(): void
    {
        $intent = $this->scheduleUpgrade();
        $this->renewAt('2027-01-01 10:00:00');
        $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00:00'));
        $this->accept($this->api()->getJson('/api/billing/plan-change/awaiting')->json())->assertCreated(); // payment started, uncertain

        $this->renewAt('2027-02-01 10:00:00');
        $this->assertSame('awaiting_payment', $intent->fresh()->status, 'a payment in flight : never expired before reconciliation');

        BillingSpendIntent::query()->update(['status' => 'cancelled']);
        $this->renewAt('2027-03-01 10:00:00');
        $this->assertSame('expired', $intent->fresh()->status);
        $this->assertSame('pro', $this->sub()->plan_key);
    }

    public function test_d_the_company_cancels_a_held_change(): void
    {
        $intent = $this->scheduleUpgrade();
        $this->renewAt('2027-01-01 10:00:00');
        $this->api()->deleteJson('/api/billing/plan-change')->assertOk();
        $this->assertSame('cancelled', $intent->fresh()->status);
        $this->api()->getJson('/api/billing/plan-change/awaiting')->assertJsonPath('needed', false);
    }

    public function test_d_a_scheduled_downgrade_is_not_a_spend(): void
    {
        Subscription::whereKey($this->sub()->id)->update(['plan_key' => 'business', 'plan_price_cents' => PlanRegistryPrice::monthly('business')]);
        $this->company->update(['plan_key' => 'business']);
        PlatformBillingPolicy::instance()->update(['downgrade_timing' => 'end_of_period']);
        Cache::flush();
        $this->change('pro')->assertOk()->assertJsonPath('intent.status', 'scheduled');
        $this->renewAt('2027-01-01 10:00:00');
        $this->assertSame('pro', $this->sub()->plan_key);
    }
}

final class PlanRegistryPrice
{
    public static function monthly(string $key): int
    {
        return (int) \App\Core\Plans\Plan::where('key', $key)->value('price_monthly');
    }
}
