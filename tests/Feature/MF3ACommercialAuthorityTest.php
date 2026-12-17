<?php

namespace Tests\Feature;

use App\Core\Billing\CompanyAddonSubscription;
use App\Core\Billing\PlatformBillingPolicy;
use App\Core\Billing\PlatformPaymentModule;
use App\Core\Billing\Subscription;
use App\Core\Fields\FieldDefinition;
use App\Core\Fields\FieldDefinitionCatalog;
use App\Core\Fields\FieldValue;
use App\Core\Jobdomains\JobdomainRegistry;
use App\Core\Markets\Market;
use App\Core\Models\Company;
use App\Core\Models\User;
use App\Core\Modules\CompanyModule;
use App\Core\Modules\ModuleRegistry;
use App\Core\Modules\PlatformModule;
use App\Core\Plans\PlanRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * MF-3A — one commercial authority (signup = catalogue = activation), amounts shown = accepted = billed, and a strict
 * server-side financial consent (quote fingerprint) for every activation that costs something.
 */
class MF3ACommercialAuthorityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        ModuleRegistry::sync();
        PlanRegistry::sync();
        JobdomainRegistry::sync();
        \App\Core\Markets\MarketRegistry::sync();
        FieldDefinitionCatalog::sync();
        Market::where('key', 'FR')->update(['vat_rate_bps' => 2000]);
        // the DEV catalogue : paid options, preview modules priced, internal modules unlisted
        PlatformModule::where('key', 'workforce')->update(['addon_pricing' => ['pricing_model' => 'per_seat', 'pricing_metric' => 'employees', 'pricing_params' => ['included' => ['pro' => 15], 'overage_unit_price' => ['pro' => 2]]], 'is_listed' => true, 'is_sellable' => true]);
        PlatformModule::where('key', 'workforce_leave')->update(['addon_pricing' => ['pricing_model' => 'flat', 'pricing_metric' => 'none', 'pricing_params' => ['price_monthly' => 19]], 'is_listed' => true, 'is_sellable' => true]);
        PlatformModule::where('key', 'workforce_payroll')->update(['addon_pricing' => ['pricing_model' => 'flat', 'pricing_metric' => 'none', 'pricing_params' => ['price_monthly' => 39]], 'is_listed' => true, 'is_sellable' => true]);
        PlatformModule::where('key', 'logistics_tracking')->update(['addon_pricing' => ['pricing_model' => 'flat', 'pricing_metric' => 'none', 'pricing_params' => ['price_monthly' => 29]], 'is_listed' => true, 'is_sellable' => true]);
        PlatformModule::where('key', 'workforce_contract')->update(['addon_pricing' => ['pricing_model' => 'internal', 'pricing_metric' => 'none', 'pricing_params' => []], 'is_listed' => false, 'is_sellable' => false]);
        Cache::flush();
    }

    // ─── A. one commercial authority at signup ───────────────────────

    public function test_the_public_offer_excludes_preview_and_internal_modules_and_says_the_paid_requirements(): void
    {
        $addons = collect($this->getJson('/api/public/addons?jobdomain=logistique&plan=pro&market=FR')->assertOk()->json('addons'))->keyBy('key');

        $this->assertFalse($addons->has('logistics_tracking'), 'a preview module is never offered');
        $this->assertFalse($addons->has('workforce_contract'), 'an internal module is never offered at 0 €');
        $this->assertSame(1900, $addons['workforce_leave']['price']);
        $this->assertSame(['workforce_leave'], $addons['workforce_payroll']['requires'], 'payroll brings leave (paid) : said');
    }

    public function test_the_estimate_bills_the_paid_requirement_once_and_refuses_an_unsellable_option(): void
    {
        $estimate = $this->estimate(['workforce_payroll', 'workforce_leave'])->assertOk()->json();
        $addonLines = collect($estimate['lines'])->where('type', 'addon')->keyBy('moduleKey');
        $this->assertSame([3900, 1900], [$addonLines['workforce_payroll']['amount'], $addonLines['workforce_leave']['amount']]);
        $this->assertCount(2, $addonLines, 'a shared requirement is billed once');
        $this->assertSame(64, strlen($estimate['quote_hash']));

        $this->estimate(['logistics_tracking'])->assertStatus(422)->assertJsonPath('refusal.reason', 'not_commercialisable');
        $this->estimate(['workforce_payroll'])->assertStatus(422)->assertJsonPath('refusal.reason', 'paid_requirement_not_chosen')
            ->assertJsonPath('refusal.key', 'workforce_leave');
    }

    // ─── B/C/D. signup : consent, atomicity, no silent refusal ─────────

    public function test_a_signup_with_an_unsellable_option_or_an_unchosen_paid_requirement_creates_nothing(): void
    {
        $users = User::count();
        $this->register(['addon_keys' => ['logistics_tracking']])->assertStatus(422)->assertJsonValidationErrors('addon_keys');
        $this->register(['addon_keys' => ['workforce_payroll']])->assertStatus(422)->assertJsonValidationErrors('addon_keys');
        $this->assertSame($users, User::count());
        $this->assertSame(0, Company::where('name', 'MF3A Transports')->count());
    }

    public function test_a_paid_signup_needs_the_fingerprint_of_the_terms_shown(): void
    {
        $this->register(['plan_key' => 'pro', 'addon_keys' => ['workforce_leave']])->assertStatus(422)->assertJsonValidationErrors('quote_hash');
        $this->register(['plan_key' => 'pro', 'addon_keys' => ['workforce_leave'], 'quote_hash' => str_repeat('a', 64)])->assertStatus(422)->assertJsonValidationErrors('quote_hash');
        $this->assertSame(0, Company::where('name', 'MF3A Transports')->count(), 'refused before anything is created');

        $hash = $this->estimate(['workforce_leave'], 'pro')->json('quote_hash');
        $this->register(['plan_key' => 'pro', 'addon_keys' => ['workforce_leave'], 'quote_hash' => $hash])->assertCreated();
        $company = Company::where('name', 'MF3A Transports')->firstOrFail();
        $this->assertTrue(CompanyModule::where('company_id', $company->id)->where('module_key', 'workforce_leave')->where('is_enabled_for_company', true)->exists());
    }

    public function test_terms_changed_between_display_and_signup_are_refused(): void
    {
        $hash = $this->estimate(['workforce_leave'], 'pro')->json('quote_hash');
        PlatformModule::where('key', 'workforce_leave')->update(['addon_pricing' => ['pricing_model' => 'flat', 'pricing_metric' => 'none', 'pricing_params' => ['price_monthly' => 25]]]);

        $this->register(['plan_key' => 'pro', 'addon_keys' => ['workforce_leave'], 'quote_hash' => $hash])->assertStatus(422)->assertJsonValidationErrors('quote_hash');
        $this->assertSame(0, Company::where('name', 'MF3A Transports')->count());
    }

    public function test_a_free_signup_needs_no_financial_confirmation(): void
    {
        $this->register(['plan_key' => 'starter'])->assertCreated();
    }

    public function test_a_payment_provider_failure_after_creation_leaves_a_resumable_signup(): void
    {
        PlatformBillingPolicy::instance()->update(['trial_requires_payment_method' => true]);
        $this->app->bind(\App\Core\Billing\Adapters\InternalPaymentAdapter::class, fn () => new class extends \App\Core\Billing\Adapters\InternalPaymentAdapter
        {
            public function createCheckout(Company $company, string $planKey, string $interval = 'monthly'): \App\Core\Billing\CheckoutResult
            {
                throw new \RuntimeException('provider down');
            }
        });
        $hash = $this->estimate([], 'pro')->json('quote_hash');

        $this->register(['plan_key' => 'pro', 'quote_hash' => $hash])->assertCreated()->assertJsonPath('checkout_pending', true);
        $this->assertAuthenticated();

        // the trial chosen stays the company's offer (not replaced by a payment demand)
        $company = Company::latest('id')->first();
        $this->assertSame(['trialing'], \App\Core\Billing\Subscription::where('company_id', $company->id)->where('is_current', 1)->pluck('status')->all());
    }

    public function test_a_paid_signup_whose_provider_fails_keeps_its_terms_and_is_payable_from_billing(): void
    {
        \App\Core\Plans\Plan::where('key', 'pro')->update(['trial_days' => 0]);
        $this->app->bind(\App\Core\Billing\Adapters\InternalPaymentAdapter::class, fn () => new class extends \App\Core\Billing\Adapters\InternalPaymentAdapter
        {
            public function createCheckout(Company $company, string $planKey, string $interval = 'monthly'): \App\Core\Billing\CheckoutResult
            {
                throw new \RuntimeException('provider down');
            }
        });
        $hash = $this->estimate([], 'pro')->json('quote_hash');

        $this->register(['plan_key' => 'pro', 'quote_hash' => $hash])->assertCreated()->assertJsonPath('checkout_pending', true);
        $company = Company::latest('id')->first();
        $subs = \App\Core\Billing\Subscription::where('company_id', $company->id)->where('is_current', 1)->get();
        $this->assertCount(1, $subs);
        $this->assertSame(['pending_payment', 'pro'], [$subs[0]->status, $subs[0]->plan_key]);

        // Billing shows the offer awaiting payment, with its amount (the shared « pay now » of the first period)
        $owner = $company->memberships()->first()->user;
        $settlement = $this->actingAs($owner)->withHeader('X-Company-Id', $company->id)->getJson('/api/billing/subscription/settlement')
            ->assertOk()->assertJsonPath('needed', true)->assertJsonPath('quote.plan_key', 'pro');
        $this->assertGreaterThan(0, $settlement->json('quote.total'));

        // no premium right before payment (ADR-737) : business actions paused, billing reachable to pay
        $this->assertFalse($company->fresh()->hasBusinessAccess());
        $this->actingAs($owner)->withHeader('X-Company-Id', $company->id)->postJson('/api/company/members', ['email' => 'x@recipe.test'])
            ->assertStatus(402)->assertJsonPath('code', 'subscription_required');

        // a second attempt (checkout again) never creates a second subscription
        $this->actingAs($owner)->withHeader('X-Company-Id', $company->id)->postJson('/api/billing/checkout', ['plan_key' => 'pro']);
        $this->assertSame(1, \App\Core\Billing\Subscription::where('company_id', $company->id)->whereIn('status', ['pending_payment', 'active', 'trialing'])->where('is_current', 1)->count());
    }

    // ─── C. company side : strict consent on the quote fingerprint ─────

    public function test_a_paid_activation_without_or_with_another_quote_is_refused_and_bills_nothing(): void
    {
        [$company, $owner] = $this->payingCompany();
        $api = fn () => $this->actingAs($owner)->withHeader('X-Company-Id', $company->id);

        $api()->putJson('/api/modules/workforce_leave/enable')->assertStatus(409)->assertJsonPath('code', 'quote_required');
        $api()->putJson('/api/modules/workforce_leave/enable', ['quote_hash' => str_repeat('b', 64)])->assertStatus(409)->assertJsonPath('code', 'quote_changed');
        $this->assertFalse($this->active($company, 'workforce_leave'));
        // BILL-SEAT-01 : the fixture's workforce now carries its zero per-seat contract ; nothing for the refused activation
        $this->assertSame(0, CompanyAddonSubscription::where('company_id', $company->id)->where('module_key', '!=', 'workforce')->count());

        $quote = $api()->getJson('/api/modules/quote?keys[]=workforce_leave')->assertOk()->json();
        $this->assertSame(['workforce_leave' => 1900], $quote['terms']['recurring']);
        PlatformModule::where('key', 'workforce_leave')->update(['addon_pricing' => ['pricing_model' => 'flat', 'pricing_metric' => 'none', 'pricing_params' => ['price_monthly' => 25]]]);
        $api()->putJson('/api/modules/workforce_leave/enable', ['quote_hash' => $quote['quote_hash']])->assertStatus(409)
            ->assertJsonPath('code', 'quote_changed')->assertJsonPath('terms.recurring.workforce_leave', 2500);
        $this->assertFalse($this->active($company, 'workforce_leave'));

        $fresh = $api()->getJson('/api/modules/quote?keys[]=workforce_leave')->json('quote_hash');
        $api()->putJson('/api/modules/workforce_leave/enable', ['quote_hash' => $fresh])->assertOk();
        $this->assertTrue($this->active($company, 'workforce_leave'));
    }

    public function test_a_trial_activation_that_bills_only_at_renewal_still_needs_consent(): void
    {
        [$company, $owner] = $this->payingCompany(trial: true);
        $api = fn () => $this->actingAs($owner)->withHeader('X-Company-Id', $company->id);

        $quote = $api()->getJson('/api/modules/quote?keys[]=workforce_leave')->assertOk()->json();
        $this->assertNull($quote['terms']['immediate_total'], 'nothing charged now during the trial');
        $api()->putJson('/api/modules/workforce_leave/enable')->assertStatus(409);
        $api()->putJson('/api/modules/workforce_leave/enable', ['quote_hash' => $quote['quote_hash']])->assertOk();
    }

    public function test_a_free_activation_needs_no_financial_confirmation_and_a_paid_schedule_needs_one(): void
    {
        [$company, $owner] = $this->payingCompany();
        $api = fn () => $this->actingAs($owner)->withHeader('X-Company-Id', $company->id);

        // an option that costs nothing : no financial confirmation
        PlatformModule::where('key', 'workforce_documents')->update(['addon_pricing' => ['pricing_model' => 'flat', 'pricing_metric' => 'none', 'pricing_params' => ['price_monthly' => 0]]]);
        $api()->putJson('/api/modules/workforce_documents/enable')->assertOk();

        $at = now()->addDays(10)->toDateString();
        $api()->postJson('/api/modules/workforce_leave/schedule-activation', ['effective_at' => $at])->assertStatus(409)->assertJsonPath('code', 'quote_required');
        $hash = $api()->getJson('/api/modules/quote?keys[]=workforce_leave&effective_at='.$at)->json('quote_hash');
        $api()->postJson('/api/modules/workforce_leave/schedule-activation', ['effective_at' => $at, 'quote_hash' => $hash])->assertOk();
    }

    // ─── E. public promises follow the real offer ──────────────────────

    public function test_the_public_offer_says_whether_a_trial_needs_a_payment_method_and_withdrawn_articles_are_unpublished(): void
    {
        PlatformBillingPolicy::instance()->update(['trial_requires_payment_method' => true]);
        $this->getJson('/api/public/plans')->assertOk()->assertJsonPath('billing_policy.trial_requires_payment_method', true);

        $this->seed(\Database\Seeders\HelpCenterSeeder::class);
        foreach (['automatisation-des-workflows', 'les-plans-disponibles', 'les-modules-complementaires'] as $slug) {
            $this->assertFalse((bool) \App\Core\Documentation\DocumentationArticle::where('slug', $slug)->value('is_published'), $slug);
        }
    }

    // ─── helpers ───────────────────────────────────────────────────────

    private function estimate(array $addons, string $plan = 'pro')
    {
        return $this->postJson('/api/public/plans/estimate-registration', array_filter(['plan_key' => $plan, 'interval' => 'monthly',
            'market_key' => 'FR', 'jobdomain_key' => 'logistique', 'addon_keys' => $addons ?: null]));
    }

    private function register(array $over = [])
    {
        PlatformPaymentModule::firstOrCreate(['provider_key' => 'internal'], ['name' => 'Internal', 'is_installed' => true, 'is_active' => true, 'health_status' => 'healthy']);

        return $this->postJson('/api/register', array_merge([
            'first_name' => 'Alex', 'last_name' => 'Martin', 'email' => 'alex.mf3a@example.test', 'password' => 'P4ssw0rd!Long', 'password_confirmation' => 'P4ssw0rd!Long',
            'company_name' => 'MF3A Transports', 'jobdomain_key' => 'logistique', 'plan_key' => 'starter', 'market_key' => 'FR', 'billing_interval' => 'monthly',
            'dynamic_fields' => ['siret' => '12345678901234', 'company_address' => '1 rue du Port', 'company_postal_code' => '69000', 'company_city' => 'Lyon'],
        ], $over));
    }

    /** @return array{0: Company, 1: User} */
    private function payingCompany(bool $trial = false): array
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-11 10:00:00'));
        $company = Company::create(['name' => 'Consent Co', 'slug' => 'consent-co', 'plan_key' => 'pro', 'status' => 'active', 'market_key' => 'FR', 'address_country_code' => 'FR', 'jobdomain_key' => 'logistique']);
        foreach (['billing_address' => '1 rue du Port', 'billing_postal_code' => '69000', 'billing_city' => 'Lyon', 'billing_email' => 'compta@consent.test'] as $code => $v) {
            FieldValue::create(['field_definition_id' => FieldDefinition::where('code', $code)->value('id'), 'model_type' => 'company', 'model_id' => $company->id, 'value' => $v]);
        }
        Subscription::create(['company_id' => $company->id, 'plan_key' => 'pro', 'interval' => 'monthly', 'status' => $trial ? 'trialing' : 'active', 'provider' => 'internal',
            'is_current' => true, 'plan_price_cents' => 2900, 'plan_price_source' => 'subscribed', 'current_period_start' => '2026-12-01', 'current_period_end' => '2027-01-01',
            'trial_ends_at' => $trial ? '2027-01-01' : null]);
        $owner = User::factory()->create();
        $company->memberships()->create(['user_id' => $owner->id, 'role' => 'owner']);
        // deferred payment allowed : the activation proceeds once consented (the payment path is not under test here)
        PlatformBillingPolicy::instance()->update(['deferred_payment_mode' => 'automatic', 'deferred_outstanding_unlimited' => true]);
        \App\Core\Modules\ModuleActivationEngine::enable($company, 'workforce');
        Cache::flush();

        return [$company, $owner];
    }

    private function active(Company $company, string $key): bool
    {
        return CompanyModule::where('company_id', $company->id)->where('module_key', $key)->where('is_enabled_for_company', true)->exists();
    }
}
