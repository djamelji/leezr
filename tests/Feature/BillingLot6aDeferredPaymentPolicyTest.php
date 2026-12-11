<?php

namespace Tests\Feature;

use App\Core\Billing\DeferredPaymentPolicy;
use App\Core\Billing\Invoice;
use App\Core\Billing\InvoiceIssuer;
use App\Core\Billing\PaidActivationGate;
use App\Core\Billing\Payment;
use App\Core\Billing\PlatformBillingPolicy;
use App\Core\Billing\Subscription;
use App\Core\Billing\WalletLedger;
use App\Core\Fields\FieldDefinition;
use App\Core\Fields\FieldDefinitionCatalog;
use App\Core\Fields\FieldValue;
use App\Core\Models\Company;
use App\Core\Modules\ModuleRegistry;
use App\Core\Modules\PlatformModule;
use App\Core\Plans\PlanRegistry;
use App\Core\Audit\PlatformAuditLog;
use App\Platform\Models\PlatformRole;
use App\Platform\Models\PlatformUser;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * Billing Lot 6a — DeferredPaymentPolicy : decision matrix (modes × overrides), absolute blocks, the three states of
 * the limit, the canonical outstanding (currency, void, wallet once, negative wallet), the exposure priced by the
 * invoicing code (paid requires included), re-decision at execution, Platform settings and override (audited).
 */
class BillingLot6aDeferredPaymentPolicyTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private Subscription $subscription;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        ModuleRegistry::sync();
        PlanRegistry::sync();
        \App\Core\Markets\MarketRegistry::sync();
        FieldDefinitionCatalog::sync();
        $this->travelTo(CarbonImmutable::parse('2026-12-11 10:00:00'));

        $this->company = Company::create(['name' => 'Lot6 Co', 'slug' => 'lot6-co', 'plan_key' => 'pro', 'status' => 'active', 'market_key' => 'FR', 'address_country_code' => 'FR', 'jobdomain_key' => 'logistique']);
        foreach (['billing_address' => '1 rue du Port', 'billing_postal_code' => '69000', 'billing_city' => 'Lyon', 'billing_email' => 'compta@lot6.test'] as $code => $v) {
            FieldValue::create(['field_definition_id' => FieldDefinition::where('code', $code)->value('id'), 'model_type' => 'company', 'model_id' => $this->company->id, 'value' => $v]);
        }
        $this->subscription = Subscription::create(['company_id' => $this->company->id, 'plan_key' => 'pro', 'interval' => 'monthly', 'status' => 'active', 'provider' => 'internal',
            'is_current' => true, 'plan_price_cents' => 2900, 'plan_price_source' => 'subscribed', 'current_period_start' => '2026-12-01', 'current_period_end' => '2027-01-01']);
    }

    private function policy(array $v): void
    {
        Cache::flush();
        PlatformBillingPolicy::instance()->update($v);
        Cache::flush();
    }

    private function invoice(int $amount, string $status = 'open', ?string $currency = null): Invoice
    {
        $draft = InvoiceIssuer::createDraft($this->company, $this->subscription->id);
        InvoiceIssuer::addLine($draft, 'plan', 'Pro', $amount);
        $inv = InvoiceIssuer::finalize($draft);
        $inv->update(['status' => $status] + ($currency ? ['currency' => $currency] : []));

        return $inv->fresh();
    }

    private function decide(int $amount = 1000): array
    {
        return DeferredPaymentPolicy::evaluate($this->company->fresh(), $amount);
    }

    public function test_decision_matrix_modes_by_overrides(): void
    {
        $this->policy(['deferred_outstanding_unlimited' => true, 'deferred_min_age_days' => 0, 'auto_apply_wallet_credit' => false]);
        Payment::create(['company_id' => $this->company->id, 'amount' => 2900, 'currency' => 'EUR', 'status' => 'succeeded', 'provider' => 'offline']);

        $expected = [
            'disabled' => ['inherit' => 'deferred_disabled', 'allow' => 'deferred_disabled', 'deny' => 'deferred_disabled'],
            'automatic' => ['inherit' => null, 'allow' => null, 'deny' => 'override_deny'],
            'manual' => ['inherit' => 'manual_not_authorised', 'allow' => null, 'deny' => 'override_deny'],
            'conditional' => ['inherit' => null, 'allow' => null, 'deny' => 'override_deny'],
        ];
        foreach ($expected as $mode => $byOverride) {
            $this->policy(['deferred_payment_mode' => $mode]);
            foreach ($byOverride as $override => $reason) {
                $this->company->update(['deferred_payment_override' => $override, 'deferred_payment_allowed' => $override === 'allow']);
                $d = $this->decide();
                $this->assertSame($reason, $d['reason'], "{$mode} × {$override}");
                $this->assertSame($reason === null, $d['deferred'], "{$mode} × {$override}");
            }
        }

        // conditional : the age counts from the FIRST successful payment ; an unset criterion is never a yes
        $this->company->update(['deferred_payment_override' => 'inherit', 'deferred_payment_allowed' => false]);
        $this->policy(['deferred_payment_mode' => 'conditional', 'deferred_min_age_days' => 30]);
        $this->assertSame('insufficient_history', $this->decide()['reason']);
        $this->travel(31)->days();
        $this->assertNull($this->decide()['reason']);
        $this->policy(['deferred_min_age_days' => null]);
        $this->assertSame('criteria_not_configured', $this->decide()['reason']);
        $this->company->update(['deferred_payment_override' => 'allow']);
        $this->assertNull($this->decide()['reason'], 'allow skips the ordinary criteria');
    }

    public function test_absolute_blocks_are_never_lifted_and_an_overdue_invoice_leaves_only_an_immediate_settlement(): void
    {
        $this->policy(['deferred_payment_mode' => 'automatic', 'deferred_outstanding_unlimited' => true, 'auto_apply_wallet_credit' => true]);
        $this->company->update(['deferred_payment_override' => 'allow']);
        WalletLedger::credit($this->company, 50000, 'admin_adjustment', description: 'prepaid');

        $overdue = $this->invoice(1000, 'overdue');
        $d = $this->decide(3000);
        $this->assertSame('overdue_invoice', $d['reason']);
        $this->assertFalse($d['deferred']);
        $this->assertSame('wallet', $d['settlement'], 'paying now stays possible');
        $overdue->update(['status' => 'paid', 'amount_due' => 0]);

        $this->company->update(['financial_freeze' => true]);
        $this->assertSame(['allowed' => false, 'settlement' => null, 'reason' => 'financial_freeze'], array_intersect_key($this->decide(), array_flip(['allowed', 'settlement', 'reason'])));
        $this->company->update(['financial_freeze' => false, 'status' => 'suspended', 'suspension_reason' => 'manual']);
        $this->assertSame('company_suspended', $this->decide()['reason']);
        $this->assertSame(['code' => 'company_suspended'], PaidActivationGate::refusal($this->company->fresh(), 1000));
        $this->company->update(['status' => 'active', 'suspension_reason' => null]);

        FieldValue::where('model_type', 'company')->where('model_id', $this->company->id)->delete();
        $this->assertSame('billing_identity_required', $this->decide()['reason']);
        $this->assertFalse($this->decide()['allowed'], 'not even by the wallet');
    }

    public function test_the_limit_has_three_states_and_the_outstanding_is_canonical(): void
    {
        $this->policy(['deferred_payment_mode' => 'automatic', 'auto_apply_wallet_credit' => true, 'deferred_outstanding_unlimited' => false, 'deferred_max_outstanding_cents' => null]);
        $this->assertSame('limit_not_configured', $this->decide()['reason'], 'NULL is not configured, never unlimited');

        $this->policy(['deferred_max_outstanding_cents' => 0]);
        $this->assertSame('outstanding_limit', $this->decide(1)['reason'], '0 = no new exposure');

        $this->policy(['deferred_max_outstanding_cents' => 10000]);
        $this->invoice(5000);                 // open, counted (TTC with VAT)
        $open = (int) Invoice::where('company_id', $this->company->id)->sum('amount_due');
        $this->invoice(9000, 'void');         // excluded
        $this->invoice(9000, 'open', 'USD');  // another currency : never summed with EUR
        $d = $this->decide(10000 - $open);
        $this->assertSame($open, $d['outstanding']['outstanding_cents']);
        $this->assertNull($d['reason'], 'exactly at the limit');
        $this->assertSame('outstanding_limit', $this->decide(10000 - $open + 1)['reason']);

        WalletLedger::credit($this->company, 2000, 'admin_adjustment', description: 'prepaid');
        $this->assertNull($this->decide(10000 - $open + 2000)['reason'], 'the wallet the invoicing applies is deducted, once');
        $this->policy(['auto_apply_wallet_credit' => false]);
        $this->assertSame('outstanding_limit', $this->decide(10000 - $open + 2000)['reason'], 'not when Platform does not apply it');

        $this->company->update(['deferred_max_outstanding_cents' => 100000]);
        $this->assertNull($this->decide(50000)['reason'], 'the company own limit wins');
        $this->policy(['deferred_outstanding_unlimited' => true]);
        $this->assertSame('outstanding_limit', $this->decide(200000)['reason'], 'an own limit applies even under a general unlimited');
    }

    public function test_the_exposure_is_what_the_activation_invoices_paid_requires_included_and_is_re_decided_at_execution(): void
    {
        PlatformModule::where('key', 'logistics_tracking')->update(['addon_pricing' => ['pricing_model' => 'flat', 'pricing_metric' => 'none', 'pricing_params' => ['price_monthly' => 29]]]);
        PlatformModule::where('key', 'logistics_shipments')->update(['addon_pricing' => ['pricing_model' => 'flat', 'pricing_metric' => 'none', 'pricing_params' => ['price_monthly' => 10]]]);
        $this->policy(['proration_strategy' => 'day_based', 'auto_apply_wallet_credit' => false]);

        $exposure = DeferredPaymentPolicy::moduleActivationExposure($this->company, 'logistics_tracking');
        // what ModuleActivationEngine::enable dispatches for a module and its newly activated requires (the activation
        // rules — commercialisation, plan — are its own concern ; here : the billing of what it activates)
        foreach (['logistics_shipments', 'logistics_tracking'] as $key) {
            \App\Core\Events\ModuleEnabled::dispatch($this->company, $key);
            \App\Core\Modules\CompanyModule::updateOrCreate(['company_id' => $this->company->id, 'module_key' => $key], ['is_enabled_for_company' => true]);
        }

        $invoiced = (int) Invoice::where('company_id', $this->company->id)->whereNotNull('finalized_at')->sum('amount');
        $this->assertGreaterThan(0, $invoiced);
        $this->assertSame($invoiced, $exposure, 'checked amount = invoiced amount (dependency, prorata, VAT)');
        $this->assertSame(2, Invoice::where('company_id', $this->company->id)->count(), 'the paid dependency has its own invoice');
        $this->assertSame(0, DeferredPaymentPolicy::moduleActivationExposure($this->company, 'logistics_tracking'), 'already active and invoiced : nothing more');

        // re-decided at execution : a limit that allowed this spend before it was invoiced refuses the same amount after
        $this->policy(['deferred_payment_mode' => 'automatic', 'deferred_outstanding_unlimited' => false, 'deferred_max_outstanding_cents' => $exposure]);
        $this->assertSame('outstanding_limit', $this->decide($exposure)['reason'], 'the first spend now weighs in the outstanding');
        $this->assertSame($exposure, $this->decide(0)['outstanding']['outstanding_cents']);
    }

    public function test_the_migration_converts_and_traces_historical_authorisations_and_never_uncaps_by_default(): void
    {
        $migration = require database_path('migrations/2026_12_31_000700_billing_lot6_deferred_payment_policy.php');
        PlatformBillingPolicy::instance(); // the singleton row exists (as on DEV / PROD)

        // none to convert (the real inventory of DEV and PROD) : the general limit stays « not configured »
        $migration->down();
        $migration->up();
        Cache::flush();
        $this->assertFalse((bool) PlatformBillingPolicy::instance()->deferred_outstanding_unlimited);

        // one historical authorisation : `allow`, traced, its absence of limit kept EXPLICITLY
        $migration->down();
        \Illuminate\Support\Facades\DB::table('companies')->where('id', $this->company->id)->update(['deferred_payment_allowed' => true]);
        $migration->up();
        Cache::flush();
        $this->assertSame('allow', $this->company->fresh()->deferred_payment_override);
        $this->assertTrue((bool) PlatformBillingPolicy::instance()->deferred_outstanding_unlimited);
        $this->assertSame(1, PlatformAuditLog::where('action', 'company.deferred_payment_migrated')->where('target_id', (string) $this->company->id)->count());
    }

    public function test_platform_settings_and_override_are_validated_and_audited(): void
    {
        $admin = PlatformUser::create(['first_name' => 'Bill', 'last_name' => 'Ing', 'email' => 'lot6@test.com', 'password' => 'P@ssw0rd!Strong']);
        $admin->roles()->attach(PlatformRole::where('key', 'super_admin')->first());

        $this->actingAs($admin, 'platform')->putJson('/api/platform/billing/billing-policy', ['deferred_payment_mode' => 'sometimes'])->assertStatus(422);
        $this->actingAs($admin, 'platform')->putJson('/api/platform/billing/billing-policy', [
            'deferred_payment_mode' => 'conditional', 'deferred_min_age_days' => 60, 'deferred_max_outstanding_cents' => 25000, 'deferred_outstanding_unlimited' => false,
        ])->assertOk();
        Cache::flush();
        $p = PlatformBillingPolicy::instance();
        $this->assertSame(['conditional', 60, 25000, false], [$p->deferred_payment_mode, $p->deferred_min_age_days, $p->deferred_max_outstanding_cents, $p->deferred_outstanding_unlimited]);

        $url = "/api/platform/billing/companies/{$this->company->id}/deferred-payment";
        $this->actingAs($admin, 'platform')->putJson($url, ['override' => 'deny'])->assertStatus(422)->assertJsonValidationErrors('reason');
        $this->actingAs($admin, 'platform')->putJson($url, ['override' => 'deny', 'reason' => 'Retards répétés'])->assertOk()
            ->assertJsonPath('override', 'deny')->assertJsonPath('decision.reason', 'override_deny');
        $this->actingAs($admin, 'platform')->putJson($url, ['override' => 'allow', 'max_outstanding_cents' => 50000, 'reason' => 'Grand compte'])->assertOk()
            ->assertJsonPath('override', 'allow')->assertJsonPath('max_outstanding_cents', 50000)->assertJsonPath('deferred_payment_allowed', true)
            ->assertJsonPath('decision.deferred', true)->assertJsonPath('decision.limit_cents', 50000);

        $log = PlatformAuditLog::where('action', 'company.deferred_payment_changed')->latest('id')->firstOrFail();
        $this->assertSame('deny', $log->diff_before['deferred_payment_override']);
        $this->assertSame(['deferred_payment_allowed' => true, 'deferred_payment_override' => 'allow', 'deferred_max_outstanding_cents' => 50000], $log->diff_after);
        $this->assertSame('Grand compte', $log->metadata['reason']);
    }
}
