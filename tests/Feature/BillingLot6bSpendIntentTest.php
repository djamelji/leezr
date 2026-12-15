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
 * Billing Lot 6b — immediate settlement of a paid module activation (docs/bmad/billing-lot6/02-6b-conception.md).
 * SIMULATED provider (Stripe adapter with a scripted PaymentIntent) : the real Stripe TEST recipe is separate.
 */
class BillingLot6bSpendIntentTest extends TestCase
{
    use \Tests\Support\AcceptsQuotedTerms;
    use RefreshDatabase;

    private Company $company;

    private User $owner;

    /** the scripted PaymentIntent : status, amount_received, last_payment_error */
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
                BillingLot6bSpendIntentTest::$created++;
                BillingLot6bSpendIntentTest::$pi += ['amount' => $amount, 'currency' => $currency, 'metadata' => $metadata, 'key' => $opts['idempotency_key'] ?? null];

                return \Stripe\PaymentIntent::constructFrom(['id' => 'pi_'.md5($opts['idempotency_key'] ?? ''), 'client_secret' => 'pi_secret', 'amount' => $amount, 'currency' => $currency, 'status' => 'requires_payment_method']);
            }

            protected function callStripeRetrievePaymentIntent(string $paymentIntentId)
            {
                $p = BillingLot6bSpendIntentTest::$pi;

                return \Stripe\PaymentIntent::constructFrom(['id' => $paymentIntentId, 'status' => $p['status'], 'amount' => $p['amount'],
                    'amount_received' => $p['amount_received'] ?? ($p['status'] === 'succeeded' ? $p['amount'] : 0), 'currency' => $p['currency'],
                    'metadata' => $p['metadata'], 'last_payment_error' => $p['last_payment_error'] ?? null]);
            }

            protected function callStripeCancelPaymentIntent(string $paymentIntentId)
            {
                BillingLot6bSpendIntentTest::$pi['status'] = 'canceled';
            }
        });
    }

    private function api()
    {
        return $this->actingAs($this->owner)->withHeader('X-Company-Id', $this->company->id);
    }

    private function quote(): array
    {
        return $this->api()->getJson('/api/modules/quote?keys[]=workforce_leave')->assertOk()->json();
    }

    private function accept(?string $hash = null)
    {
        return $this->api()->postJson('/api/modules/workforce_leave/settle', ['quote_hash' => $hash ?? $this->quote()['payment']['quote_hash']]);
    }

    private function active(string $key): bool
    {
        return CompanyModule::where('company_id', $this->company->id)->where('module_key', $key)->where('is_enabled_for_company', true)->exists();
    }

    private function moduleInvoices(): int
    {
        return Invoice::where('company_id', $this->company->id)->whereNotNull('finalized_at')->whereHas('lines', fn ($q) => $q->whereIn('module_key', ['workforce', 'workforce_leave']))->count();
    }

    public function test_the_quote_offers_the_immediate_settlement_and_the_standard_activation_is_refused(): void
    {
        $q = $this->quote();
        $this->assertFalse($q['payment']['allowed']);
        $this->assertTrue($q['payment']['immediate_available']);
        $this->assertSame(64, strlen($q['payment']['quote_hash']));
        $this->api()->putJson('/api/modules/workforce_leave/enable', ['quote_hash' => $this->termsHash($this->company, 'workforce_leave')])->assertStatus(422);
        $this->assertFalse($this->active('workforce_leave'));
    }

    public function test_paid_by_card_then_activated_once_with_one_invoice_and_one_payment(): void
    {
        $r = $this->accept()->assertCreated()->json();
        $intent = BillingSpendIntent::findOrFail($r['intent']['id']);
        $this->assertSame('awaiting_payment', $intent->status);
        $this->assertSame('pi_secret', $r['client_secret']);
        $this->assertNull($intent->draftInvoice->finalized_at, 'a draft : no number before payment');
        $this->assertFalse($this->active('workforce_leave'), 'nothing before the payment');
        $this->assertSame($intent->amount_ttc, self::$pi['amount'], 'charged = accepted');
        $this->assertEqualsCanonicalizing(['workforce_leave', 'workforce'], $intent->payload['modules'], 'the paid dependency is in the quote');

        // double click : the same intent and the same PaymentIntent
        $again = $this->accept()->assertCreated()->json();
        $this->assertSame($intent->id, $again['intent']['id']);
        $this->assertSame(1, BillingSpendIntent::count());

        self::$pi['status'] = 'succeeded';
        $done = $this->api()->postJson("/api/billing/spend-intents/{$intent->id}/confirm")->assertOk()->json('intent');
        $this->assertSame('fulfilled', $done['status']);
        $this->assertTrue($this->active('workforce_leave'));
        $this->assertTrue($this->active('workforce'));

        $invoice = Invoice::findOrFail($done['invoice_id']);
        $this->assertSame('paid', $invoice->status);
        $this->assertSame($intent->amount_ttc, (int) $invoice->amount, 'accepted = invoiced = settled');
        $this->assertSame(0, (int) $invoice->wallet_credit_applied);
        $this->assertSame(1, $this->moduleInvoices(), 'the activation never invoiced the modules again');
        $this->assertSame(1, Payment::where('provider_payment_id', $intent->fresh()->provider_payment_id)->count());

        // replays (synchronous return again, webhook, task) : nothing more
        $this->api()->postJson("/api/billing/spend-intents/{$intent->id}/confirm")->assertOk();
        \App\Core\Billing\SpendIntents\SpendIntentFulfiller::sync($intent, 'webhook');
        $this->artisan('billing:reconcile-spend-intents')->assertSuccessful();
        $this->assertSame(1, $this->moduleInvoices());
        $this->assertSame(1, Payment::where('company_id', $this->company->id)->count());
    }

    public function test_mixed_a_module_is_paid_wallet_first_then_by_card_with_one_invoice(): void
    {
        \App\Core\Billing\WalletLedger::credit($this->company, 500, 'admin_adjustment', null, 'test', actorType: 'system', idempotencyKey: 'mix-1');
        $p = $this->quote()['payment'];
        $this->assertSame([500, $p['immediate_amount_ttc'] - 500], [$p['immediate_wallet_amount'], $p['immediate_card_amount']]);

        $id = $this->accept()->assertCreated()->json('intent.id');
        $this->assertSame($p['immediate_card_amount'], self::$pi['amount']);
        self::$pi['status'] = 'succeeded';
        $done = $this->api()->postJson("/api/billing/spend-intents/{$id}/confirm")->assertOk()->assertJsonPath('intent.status', 'fulfilled')->json('intent');

        $invoice = Invoice::findOrFail($done['invoice_id']);
        $this->assertSame([$p['immediate_amount_ttc'], 500, 0], [(int) $invoice->amount, (int) $invoice->wallet_credit_applied, (int) $invoice->amount_due]);
        $this->assertTrue($this->active('workforce_leave'));
        $this->assertSame(0, \App\Core\Billing\WalletLedger::balance($this->company->fresh()));
    }

    public function test_the_webhook_converges_on_the_same_fulfiller_and_a_replay_changes_nothing(): void
    {
        $intent = BillingSpendIntent::findOrFail($this->accept()->json('intent.id'));
        self::$pi['status'] = 'succeeded';
        $event = ['id' => 'evt_1', 'type' => 'payment_intent.succeeded', 'data' => ['object' => [
            'id' => $intent->provider_payment_id, 'customer' => 'cus_'.$this->company->id, 'status' => 'succeeded',
            'metadata' => ['type' => 'spend_intent', 'spend_intent_id' => (string) $intent->id, 'company_id' => (string) $this->company->id],
        ]]];

        $first = app(\App\Core\Billing\Stripe\StripeEventProcessor::class)->process($event);
        $again = app(\App\Core\Billing\Stripe\StripeEventProcessor::class)->process($event); // duplicate delivery

        $this->assertSame('spend_intent_fulfilled', $first->action);
        $this->assertSame('spend_intent_fulfilled', $again->action);
        $this->assertTrue($this->active('workforce_leave'));
        $this->assertSame($intent->id, \App\Core\Billing\CompanyAddonSubscription::where('company_id', $this->company->id)
            ->where('module_key', 'workforce_leave')->value('spend_intent_id'), 'explicit financial link of the activation');
        $this->assertSame(1, Payment::count());
        $this->assertSame(1, $this->moduleInvoices());
    }

    public function test_a_changed_quote_needs_a_new_acceptance(): void
    {
        $hash = $this->quote()['payment']['quote_hash'];
        PlatformModule::where('key', 'workforce_leave')->update(['addon_pricing' => ['pricing_model' => 'flat', 'pricing_metric' => 'none', 'pricing_params' => ['price_monthly' => 40]]]);

        $this->accept($hash)->assertStatus(409)->assertJsonPath('reason', 'quote_changed');
        $this->assertSame(0, BillingSpendIntent::count());
        $this->assertSame(0, self::$created, 'nothing sent to the provider');
    }

    public function test_sca_processing_and_refusal_activate_nothing_and_expiry_releases_only_after_a_confirmed_cancellation(): void
    {
        $id = $this->accept()->json('intent.id');
        foreach (['requires_action' => 'requires_action', 'processing' => 'processing'] as $pi => $state) {
            self::$pi['status'] = $pi;
            $this->assertSame($state, $this->api()->postJson("/api/billing/spend-intents/{$id}/confirm")->json('intent.status'));
            $this->assertFalse($this->active('workforce_leave'));
        }

        self::$pi['status'] = 'requires_payment_method';
        self::$pi['last_payment_error'] = ['code' => 'card_declined'];
        $this->assertSame('failed', $this->api()->postJson("/api/billing/spend-intents/{$id}/confirm")->json('intent.status'));
        $draftId = BillingSpendIntent::find($id)->draft_invoice_id;
        $this->assertNotNull(Invoice::find($draftId), 'a refusal keeps the draft : the customer may retry until expiry');

        // quote validity over : the task cancels the provider payment, and only that CONFIRMED cancellation releases
        $this->travel(31)->minutes();
        $this->artisan('billing:reconcile-spend-intents')->assertSuccessful();
        $intent = BillingSpendIntent::find($id);
        $this->assertSame('expired', $intent->status);
        $this->assertNull(Invoice::find($draftId), 'the draft (no number) is dropped');
        $this->assertFalse($this->active('workforce_leave'));
        $this->assertSame(0, Payment::count());
    }

    public function test_a_payment_still_processing_at_expiry_keeps_everything_and_a_late_success_is_honoured(): void
    {
        $id = $this->accept()->json('intent.id');
        self::$pi['status'] = 'processing';
        $this->travel(31)->minutes();
        $this->artisan('billing:reconcile-spend-intents')->assertSuccessful();
        $this->assertSame('processing', BillingSpendIntent::find($id)->status, 'money may still arrive : nothing released');

        self::$pi['status'] = 'succeeded';
        $this->artisan('billing:reconcile-spend-intents')->assertSuccessful();
        $this->assertSame('fulfilled', BillingSpendIntent::find($id)->status, 'a late success is honoured at the accepted price');
        $this->assertTrue($this->active('workforce_leave'));
    }

    public function test_an_amount_mismatch_is_never_activated_and_raises_an_anomaly(): void
    {
        $id = $this->accept()->json('intent.id');
        self::$pi['status'] = 'succeeded';
        self::$pi['amount_received'] = 100;

        $this->api()->postJson("/api/billing/spend-intents/{$id}/confirm")->assertOk();
        $this->assertFalse($this->active('workforce_leave'));
        $this->assertSame('amount_mismatch', BillingSpendIntent::find($id)->failure_reason);
        $this->assertSame(1, \App\Core\Audit\PlatformAuditLog::where('action', 'billing.spend_intent_anomaly')->count());
    }

    public function test_paid_but_not_activable_stays_paid_and_is_resumed_without_a_new_charge(): void
    {
        $id = $this->accept()->json('intent.id');
        $this->company->update(['financial_freeze' => true]);
        self::$pi['status'] = 'succeeded';

        $this->api()->postJson("/api/billing/spend-intents/{$id}/confirm")->assertOk();
        $intent = BillingSpendIntent::find($id);
        $this->assertSame('paid', $intent->status, 'payment, invoice and ledger kept ; activation pending');
        $this->assertSame('paid', $intent->invoice->status);
        $this->assertFalse($this->active('workforce_leave'));

        $this->company->update(['financial_freeze' => false]);
        $this->artisan('billing:reconcile-spend-intents')->assertSuccessful();
        $this->assertSame('fulfilled', BillingSpendIntent::find($id)->status);
        $this->assertSame(1, self::$created, 'never a new charge');
        $this->assertSame(1, Payment::count());
    }

    public function test_the_wallet_settlement_is_consumed_before_the_activation(): void
    {
        WalletLedger::credit($this->company, 100000, 'admin_adjustment', description: 'prepaid');
        $this->api()->putJson('/api/modules/workforce_leave/enable', ['quote_hash' => $this->termsHash($this->company, 'workforce_leave')])->assertOk()->assertJsonStructure(['spend_intent_id']);
        $intent = BillingSpendIntent::sole();
        $this->assertSame(['wallet', 'fulfilled'], [$intent->settlement, $intent->status]);
        $this->assertSame(0, (int) $intent->invoice->amount_due);
        $this->assertSame(100000 - $intent->amount_ttc, WalletLedger::balance($this->company->fresh()));
        $this->assertSame(1, $this->moduleInvoices());
    }

    public function test_a_wallet_consumed_meanwhile_activates_nothing(): void
    {
        WalletLedger::credit($this->company, 100000, 'admin_adjustment', description: 'prepaid');
        $consumed = false;
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Database\Events\QueryExecuted::class, function ($q) use (&$consumed) {
            if (! $consumed && preg_match('/^insert into ["`]invoice_lines["`]/', $q->sql) === 1 /* ADR-969 — SQLite quotes "x", MySQL `x` */) {
                $consumed = true;
                WalletLedger::debit($this->company, 99000, 'admin_adjustment', description: 'renewal');
            }
        });

        $this->api()->putJson('/api/modules/workforce_leave/enable', ['quote_hash' => $this->termsHash($this->company, 'workforce_leave')])->assertStatus(422)->assertJsonPath('reason', 'wallet_insufficient');
        $this->assertFalse($this->active('workforce_leave'));
        $this->assertSame(0, BillingSpendIntent::count());
        $this->assertSame(0, $this->moduleInvoices());
    }

    public function test_modules_manage_alone_cannot_pay_nor_get_the_module_and_is_told_why(): void
    {
        \App\Company\RBAC\CompanyPermissionCatalog::sync();
        $role = \App\Company\RBAC\CompanyRole::create(['company_id' => $this->company->id, 'key' => 'modmgr', 'name' => 'Modules', 'is_administrative' => true]);
        $role->syncPermissionsSafe(\App\Company\RBAC\CompanyPermission::whereIn('key', ['modules.manage'])->pluck('id')->all());
        $u = User::factory()->create();
        $this->company->memberships()->create(['user_id' => $u->id, 'role' => 'user', 'company_role_id' => $role->id]);
        $api = fn () => $this->actingAs($u)->withHeader('X-Company-Id', $this->company->id);

        $q = $api()->getJson('/api/modules/quote?keys[]=workforce_leave')->assertOk()->json('payment');
        $this->assertTrue($q['immediate_available'], 'the quote says a payment is needed (the UI asks for a billing manager)');
        $api()->postJson('/api/modules/workforce_leave/settle', ['quote_hash' => $q['quote_hash']])->assertForbidden();
        $api()->putJson('/api/modules/workforce_leave/enable', ['quote_hash' => $this->termsHash($this->company, 'workforce_leave')])->assertForbidden()->assertJsonPath('code', 'billing_permission_required'); // ADR-964.5 R16 : told why, wallet or not
        $this->assertFalse($this->active('workforce_leave'));
        $this->assertSame(0, BillingSpendIntent::count());
    }

    public function test_a_second_quote_for_the_same_module_never_leads_to_a_second_payment(): void
    {
        $first = $this->accept()->json('intent.id');
        PlatformModule::where('key', 'workforce_leave')->update(['addon_pricing' => ['pricing_model' => 'flat', 'pricing_metric' => 'none', 'pricing_params' => ['price_monthly' => 40]]]);

        // money may be moving on the first one (authentication in progress) : the new acceptance is refused
        self::$pi['status'] = 'requires_action';
        $this->accept()->assertStatus(409)->assertJsonPath('reason', 'spend_already_in_progress');

        // nothing moving any more : the first one is cancelled at the provider, released, the new quote accepted
        self::$pi['status'] = 'requires_payment_method';
        $second = $this->accept()->assertCreated()->json('intent.id');
        $this->assertNotSame($first, $second);
        $this->assertSame('expired', BillingSpendIntent::find($first)->status);
        $this->assertNull(BillingSpendIntent::find($first)->draft_invoice_id);
    }

    public function test_a_module_activated_by_another_path_after_payment_is_not_honoured_silently(): void
    {
        $id = $this->accept()->json('intent.id');
        $this->company->update(['financial_freeze' => true]);
        self::$pi['status'] = 'succeeded';
        $this->api()->postJson("/api/billing/spend-intents/{$id}/confirm")->assertOk(); // paid, activation blocked
        $this->company->update(['financial_freeze' => false]);
        // meanwhile someone activates it by another path (e.g. Platform), AFTER the payment : its add-on record is more recent
        // than the payment but carries no link to this intent — a date is not a proof
        CompanyModule::updateOrCreate(['company_id' => $this->company->id, 'module_key' => 'workforce_leave'], ['is_enabled_for_company' => true]);
        \App\Core\Billing\CompanyAddonSubscription::updateOrCreate(['company_id' => $this->company->id, 'module_key' => 'workforce_leave'],
            ['interval' => 'monthly', 'amount_cents' => 3100, 'currency' => 'EUR', 'activated_at' => now()->addMinute()]);

        $this->artisan('billing:reconcile-spend-intents')->assertSuccessful();
        $intent = BillingSpendIntent::find($id);
        $this->assertSame('paid', $intent->status);
        $this->assertSame('already_active', $intent->failure_reason);
    }

    public function test_an_activation_delayed_beyond_an_hour_after_payment_is_raised(): void
    {
        $id = $this->accept()->json('intent.id');
        $this->company->update(['financial_freeze' => true]);
        self::$pi['status'] = 'succeeded';
        $this->api()->postJson("/api/billing/spend-intents/{$id}/confirm")->assertOk();
        $this->travel(2)->hours();
        $this->company->update(['financial_freeze' => false]);

        $this->artisan('billing:reconcile-spend-intents')->assertSuccessful();
        $intent = BillingSpendIntent::find($id);
        $this->assertSame('fulfilled', $intent->status);
        $this->assertSame(120, $intent->result['delay_minutes']);
        $this->assertSame(1, \App\Core\Audit\PlatformAuditLog::where('action', 'billing.spend_intent_late_fulfilment')->count());
    }

    public function test_the_prepaid_invoice_keeps_the_historical_structure_an_annexe_of_the_period_invoice(): void
    {
        $sub = Subscription::where('company_id', $this->company->id)->where('is_current', 1)->first();
        $main = \App\Core\Billing\InvoiceIssuer::createDraft($this->company, $sub->id, '2026-12-01', '2027-01-01');
        \App\Core\Billing\InvoiceIssuer::addLine($main, 'plan', 'Pro', 2900, 1);
        $main = \App\Core\Billing\InvoiceIssuer::finalize($main, suppressExternalSideEffects: true);

        $id = $this->accept()->json('intent.id');
        self::$pi['status'] = 'succeeded';
        $this->api()->postJson("/api/billing/spend-intents/{$id}/confirm")->assertOk();

        $invoice = \App\Core\Billing\Invoice::findOrFail(BillingSpendIntent::find($id)->invoice_id);
        $this->assertSame($main->id, $invoice->parent_invoice_id);
        $this->assertSame('paid', $invoice->status);
    }

    public function test_another_company_cannot_read_or_confirm_an_intent(): void
    {
        $id = $this->accept()->json('intent.id');
        $other = Company::create(['name' => 'Other', 'slug' => 'other-co', 'plan_key' => 'pro', 'status' => 'active', 'market_key' => 'FR', 'jobdomain_key' => 'logistique']);
        $u = User::factory()->create();
        $other->memberships()->create(['user_id' => $u->id, 'role' => 'owner']);

        $this->actingAs($u)->withHeader('X-Company-Id', $other->id)->getJson("/api/billing/spend-intents/{$id}")->assertNotFound();
        $this->actingAs($u)->withHeader('X-Company-Id', $other->id)->postJson("/api/billing/spend-intents/{$id}/confirm")->assertNotFound();
    }

    // ─── R16 — permission matrix (ADR-964.5) ─────────────────────────────

    private function memberWith(array $permissions): \App\Core\Models\User
    {
        \App\Company\RBAC\CompanyPermissionCatalog::sync();
        $role = \App\Company\RBAC\CompanyRole::create(['company_id' => $this->company->id, 'key' => 'r16-'.md5(implode(',', $permissions)), 'name' => 'R16', 'is_administrative' => true]);
        $role->permissions()->sync(\App\Company\RBAC\CompanyPermission::whereIn('key', $permissions)->pluck('id')->all());
        $u = \App\Core\Models\User::factory()->create();
        $this->company->memberships()->create(['user_id' => $u->id, 'role' => 'user', 'company_role_id' => $role->id]);

        return $u;
    }

    public function test_r16_every_billing_write_route_requires_billing_manage(): void
    {
        $writes = collect(\Illuminate\Support\Facades\Route::getRoutes()->getRoutes())
            ->filter(fn ($r) => (str_starts_with($r->uri(), 'api/billing/') || $r->uri() === 'api/modules/{key}/settle')
                && array_diff($r->methods(), ['GET', 'HEAD']));
        $this->assertGreaterThan(20, $writes->count());
        $member = $this->memberWith(['modules.manage']);
        foreach ($writes as $r) {
            $this->assertContains('company.access:use-permission,billing.manage', $r->gatherMiddleware(), $r->uri());
            $method = strtolower(array_values(array_diff($r->methods(), ['GET', 'HEAD']))[0]).'Json';
            $uri = '/'.str_replace(['{id}', '{key}'], ['1', 'workforce_leave'], $r->uri());
            $this->actingAs($member)->withHeader('X-Company-Id', $this->company->id)->{$method}($uri)->assertForbidden();
        }
    }

    public function test_r16_a_paid_activation_needs_billing_manage_not_only_modules_manage(): void
    {
        WalletLedger::credit($this->company, 100000, 'admin_adjustment', description: 'prepaid');
        $balance = WalletLedger::balance($this->company);

        $modulesOnly = $this->memberWith(['modules.manage']);
        $this->actingAs($modulesOnly)->withHeader('X-Company-Id', $this->company->id)->putJson('/api/modules/workforce_leave/enable', ['quote_hash' => $this->termsHash($this->company, 'workforce_leave')])
            ->assertForbidden()->assertJsonPath('code', 'billing_permission_required');
        $this->assertFalse($this->active('workforce_leave'));
        $this->assertSame(0, BillingSpendIntent::count());
        $this->assertSame($balance, WalletLedger::balance($this->company), 'no money committed');

        $both = $this->memberWith(['modules.manage', 'billing.manage']);
        $this->actingAs($both)->withHeader('X-Company-Id', $this->company->id)->putJson('/api/modules/workforce_leave/enable', ['quote_hash' => $this->termsHash($this->company, 'workforce_leave')])->assertOk();
        $this->assertTrue($this->active('workforce_leave'));
    }

    public function test_r16_a_company_never_reaches_another_company_s_billing_objects(): void
    {
        WalletLedger::credit($this->company, 100000, 'admin_adjustment', description: 'prepaid');
        $this->api()->putJson('/api/modules/workforce_leave/enable', ['quote_hash' => $this->termsHash($this->company, 'workforce_leave')])->assertOk();
        $intent = BillingSpendIntent::sole();
        $invoiceId = $intent->invoice_id;

        $other = Company::create(['name' => 'Other', 'slug' => 'other-r16', 'plan_key' => 'pro', 'status' => 'active', 'market_key' => 'FR', 'jobdomain_key' => 'logistique']);
        $stranger = \App\Core\Models\User::factory()->create();
        $other->memberships()->create(['user_id' => $stranger->id, 'role' => 'owner']);
        $as = fn () => $this->actingAs($stranger)->withHeader('X-Company-Id', $other->id);

        foreach ([['getJson', "/api/billing/invoices/{$invoiceId}"], ['getJson', "/api/billing/invoices/{$invoiceId}/pdf"], ['postJson', "/api/billing/invoices/{$invoiceId}/retry"],
            ['getJson', "/api/billing/spend-intents/{$intent->id}"], ['postJson', "/api/billing/spend-intents/{$intent->id}/abandon"], ['postJson', "/api/billing/spend-intents/{$intent->id}/confirm"]] as [$m, $uri]) {
            $this->assertContains($as()->{$m}($uri)->status(), [403, 404], $uri);
        }
        // and with the victim's company header, a non-member is refused
        $this->actingAs($stranger)->withHeader('X-Company-Id', $this->company->id)->getJson("/api/billing/invoices/{$invoiceId}")->assertForbidden();
        $this->assertSame('fulfilled', $intent->fresh()->status);
    }

    // ADR-964.5 — Platform derogation recipe : a deferred activation of a company with NO payment method
    public function test_a_deferred_activation_without_payment_method_is_not_charged_nor_told_failed_at_issuance(): void
    {
        \Illuminate\Support\Facades\Notification::fake();
        $this->company->update(['deferred_payment_override' => 'allow', 'deferred_payment_allowed' => true]);
        PlatformBillingPolicy::instance()->update(['deferred_outstanding_unlimited' => true]);
        \Illuminate\Support\Facades\Cache::flush();
        $this->assertSame(0, \App\Core\Billing\CompanyPaymentProfile::where('company_id', $this->company->id)->count());

        $r = $this->api()->putJson('/api/modules/workforce_leave/enable', ['quote_hash' => $this->termsHash($this->company, 'workforce_leave')]);
        $this->assertSame(200, $r->status(), $r->getContent());

        $invoice = Invoice::where('company_id', $this->company->id)->whereHas('lines', fn ($q) => $q->where('module_key', 'workforce_leave'))->sole();
        $this->assertSame('open', $invoice->status, 'collected at its due date, not refused at once');
        $this->assertTrue($invoice->due_at->isFuture());
        $this->assertSame(0, Payment::where('invoice_id', $invoice->id)->count(), 'no bank-less attempt');
        $this->assertSame(0, \Illuminate\Support\Facades\DB::table('notification_events')->where('topic_key', 'billing.payment_failed')->count());
        $this->assertTrue($this->active('workforce_leave'));
    }

    // ADR-964.5 (B) — a deferred activation whose card is REFUSED at issuance : never overdue before its due date
    public function test_a_deferred_activation_with_a_refused_card_waits_for_its_due_date(): void
    {
        \Illuminate\Support\Facades\Notification::fake();
        $this->company->update(['deferred_payment_override' => 'allow', 'deferred_payment_allowed' => true]);
        PlatformBillingPolicy::instance()->update(['deferred_outstanding_unlimited' => true, 'grace_period_days' => 0]);
        \Illuminate\Support\Facades\Cache::flush();
        \App\Core\Billing\CompanyPaymentProfile::create(['company_id' => $this->company->id, 'provider_key' => 'stripe', 'method_key' => 'card',
            'provider_payment_method_id' => 'pm_refused', 'is_default' => true, 'metadata' => ['brand' => 'visa', 'last4' => '0002']]);
        $this->app->bind(StripePaymentAdapter::class, fn () => new class extends StripePaymentAdapter
        {
            public function chargeInvoiceWithPaymentMethod(Invoice $invoice, string $paymentMethodId, ?int $amount = null, ?string $attempt = null): array
            {
                BillingLot6bSpendIntentTest::$created++;

                return ['status' => 'failed', 'error' => 'card_declined', 'code' => 'card_declined', 'provider_payment_id' => 'pi_refused_'.$invoice->id.'_'.$attempt, 'amount' => $invoice->amount_due];
            }

            public function collectInvoice(Invoice $invoice, Company $company, array $metadata = []): array
            {
                return $this->chargeInvoiceWithPaymentMethod($invoice, 'pm_refused', null, $metadata['attempt'] ?? null);
            }
        });

        $this->api()->putJson('/api/modules/workforce_leave/enable', ['quote_hash' => $this->termsHash($this->company, 'workforce_leave')])->assertOk();

        $invoice = Invoice::where('company_id', $this->company->id)->whereHas('lines', fn ($q) => $q->where('module_key', 'workforce_leave'))->sole();
        $activations = Invoice::where('company_id', $this->company->id)->whereHas('lines', fn ($q) => $q->where('type', 'addon'))->get();
        $this->assertSame($activations->count(), self::$created, 'the card was tried once per activation invoice at issuance (allowed by the terms)');
        $this->assertSame(['open'], $activations->pluck('status')->unique()->values()->all(), 'not overdue a month early');
        $this->assertNull($invoice->next_retry_at);
        $this->assertSame('active', Subscription::where('company_id', $this->company->id)->where('is_current', 1)->value('status'));
        $this->assertSame(0, \Illuminate\Support\Facades\DB::table('notification_events')->where('topic_key', 'billing.payment_failed')->count());
        $this->assertSame('active', $this->company->fresh()->status);

        // recovery starts at the due date, not before
        \App\Core\Billing\DunningEngine::processOverdueInvoices();
        $this->assertSame('open', $invoice->fresh()->status);
        $this->travelTo($invoice->due_at->copy()->addMinute());
        \App\Core\Billing\DunningEngine::processOverdueInvoices();
        $this->assertSame('overdue', $invoice->fresh()->status);
    }
}
