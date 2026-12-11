<?php

namespace Tests\Feature;

use App\Core\Audit\PlatformAuditLog;
use App\Core\Billing\Listeners\AddonBillingListener;
use App\Core\Billing\PaidActivationGate;
use App\Core\Billing\PlatformBillingPolicy;
use App\Core\Billing\Subscription;
use App\Core\Billing\WalletLedger;
use App\Core\Fields\FieldDefinition;
use App\Core\Fields\FieldDefinitionCatalog;
use App\Core\Fields\FieldValue;
use App\Core\Models\Company;
use App\Platform\Models\PlatformRole;
use App\Platform\Models\PlatformUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * ADR-952 — owner decisions of 2026-12-08 : deferred payment RESERVED to companies Platform authorises (traced, with a
 * reason) ; the Platform « Prorata » and « Rythme des options » settings are READ by the engines.
 */
class Adr952DeferredPaymentProrationTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        \App\Core\Markets\MarketRegistry::sync();
        FieldDefinitionCatalog::sync();
        $this->company = Company::create(['name' => 'Gate Co', 'slug' => 'gate-co', 'plan_key' => 'pro', 'status' => 'active', 'market_key' => 'FR', 'jobdomain_key' => 'logistique']);
    }

    private function completeIdentity(): void
    {
        foreach (['billing_address' => '1 rue du Port', 'billing_postal_code' => '69000', 'billing_city' => 'Lyon', 'billing_email' => 'compta@gate.test'] as $code => $v) {
            FieldValue::create(['field_definition_id' => FieldDefinition::where('code', $code)->value('id'), 'model_type' => 'company', 'model_id' => $this->company->id, 'value' => $v]);
        }
    }

    public function test_a_paid_activation_needs_identity_then_an_authorisation_or_a_real_way_to_pay(): void
    {
        $this->assertSame('billing_identity_required', PaidActivationGate::refusal($this->company, 3480)['code']);

        $this->completeIdentity();
        $this->assertSame(['code' => 'deferred_payment_not_allowed', 'reason' => 'manual_not_authorised'], PaidActivationGate::refusal($this->company, 3480), 'identity alone is not an authorisation');

        WalletLedger::credit($this->company, 5000, 'admin_adjustment', description: 'prepaid');
        $this->assertNull(PaidActivationGate::refusal($this->company->refresh(), 3480), 'a prepaid wallet covering the amount pays');
        $this->assertSame('deferred_payment_not_allowed', PaidActivationGate::refusal($this->company, 9000)['code'], 'not when it does not cover it');

        $this->company->update(['deferred_payment_allowed' => true]);
        $this->assertSame('limit_not_configured', PaidActivationGate::refusal($this->company->refresh(), 9000)['reason'], 'Lot 6a : an authorisation without any configured limit is never read as unlimited');
        \App\Core\Billing\PlatformBillingPolicy::instance()->update(['deferred_outstanding_unlimited' => true]);
        $this->assertNull(PaidActivationGate::refusal($this->company->refresh(), 9000), 'authorised by Platform');
        $this->assertFalse((bool) Company::create(['name' => 'New', 'slug' => 'new-co', 'plan_key' => 'starter', 'market_key' => 'FR', 'jobdomain_key' => 'logistique'])->refresh()->deferred_payment_allowed, 'never authorised by default');
    }

    public function test_platform_authorisation_needs_the_billing_right_a_reason_and_is_audited(): void
    {
        $admin = PlatformUser::create(['first_name' => 'Bill', 'last_name' => 'Ing', 'email' => 'billing@test.com', 'password' => 'P@ssw0rd!Strong']);
        $admin->roles()->attach(PlatformRole::where('key', 'super_admin')->first());
        $url = "/api/platform/billing/companies/{$this->company->id}/deferred-payment";

        $this->actingAs($admin, 'platform')->getJson($url)->assertOk()->assertJsonPath('deferred_payment_allowed', false);
        $this->actingAs($admin, 'platform')->putJson($url, ['allowed' => true])->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->actingAs($admin, 'platform')->putJson($url, ['allowed' => true, 'reason' => 'Client grand compte, contrat signé'])->assertOk()->assertJsonPath('deferred_payment_allowed', true);

        $log = PlatformAuditLog::where('action', 'company.deferred_payment_changed')->where('target_id', (string) $this->company->id)->firstOrFail();
        $this->assertSame(['deferred_payment_allowed' => false, 'deferred_payment_override' => 'inherit', 'deferred_max_outstanding_cents' => null], $log->diff_before);
        $this->assertSame(['deferred_payment_allowed' => true, 'deferred_payment_override' => 'allow', 'deferred_max_outstanding_cents' => null], $log->diff_after);
        $this->assertSame('Client grand compte, contrat signé', $log->metadata['reason'] ?? null);

        $nobody = PlatformUser::create(['first_name' => 'No', 'last_name' => 'Body', 'email' => 'nobody@test.com', 'password' => 'P@ssw0rd!Strong']);
        $this->actingAs($nobody, 'platform')->putJson($url, ['allowed' => false, 'reason' => 'test'])->assertForbidden();
    }

    public function test_the_add_on_activation_follows_the_due_date_and_the_proration_setting(): void
    {
        $this->travelTo(now()->startOfDay()->setDate(2026, 12, 11));
        $sub = new Subscription(['interval' => 'monthly', 'current_period_start' => '2026-12-01', 'current_period_end' => '2026-12-31']);

        Cache::flush();
        PlatformBillingPolicy::instance()->update(['proration_strategy' => 'day_based']);
        Cache::flush();
        [$start, $end, $amount] = AddonBillingListener::alignedPeriod($sub, 'monthly', 3000);
        $this->assertSame(['2026-12-11', '2026-12-31'], [$start, $end], 'aligned on the subscription due date (no overlap with the renewal)');
        $this->assertSame(2000, $amount, '20 of 30 days');

        PlatformBillingPolicy::instance()->update(['proration_strategy' => 'none']);
        Cache::flush();
        $this->assertSame(3000, AddonBillingListener::alignedPeriod($sub, 'monthly', 3000)[2], '« aucun prorata » : full amount, announced');

        $this->assertSame(['2026-12-11', '2027-01-11', 3000], AddonBillingListener::alignedPeriod(null, 'monthly', 3000), 'no current period : one full month, never an invented prorata');
    }

    public function test_plan_changes_follow_the_proration_setting_and_monthly_add_ons_are_refused(): void
    {
        foreach (['PricingEngine.php' => '! $policy->prorates()', 'PlanChangeExecutor.php' => 'PlatformBillingPolicy::instance()->prorates()'] as $f => $needle) {
            $this->assertStringContainsString($needle, file_get_contents(app_path("Core/Billing/{$f}")), $f);
        }
        $this->assertStringContainsString("private const ADDON_BILLING_INTERVAL = ['plan_aligned'];", file_get_contents(app_path('Modules/Platform/Billing/Http/PlatformBillingPolicyController.php')));
        $settings = file_get_contents(resource_path('js/pages/platform/settings/_SettingsBilling.vue'));
        $this->assertStringContainsString('data-test="billing-proration-strategy"', $settings, 'the setting is on screen');
        $this->assertStringContainsString("value: 'monthly', props: { disabled: true }", $settings, 'own monthly cycle said unavailable');
    }
}
