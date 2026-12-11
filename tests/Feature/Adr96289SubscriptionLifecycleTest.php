<?php

namespace Tests\Feature;

use App\Core\Billing\Adapters\InternalPaymentAdapter;
use App\Core\Billing\ChangePlanService;
use App\Core\Billing\PlatformBillingPolicy;
use App\Core\Billing\Subscription;
use App\Core\Models\Company;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Support\GivesFinancialBasis;
use Tests\TestCase;

/**
 * ADR-962.89 (billing audit lot 4) — one current subscription, replaced subscriptions END, the checkout never creates
 * a second subscription nor restarts a trial (DEV #4/#5 : two « trialing » per company after registration).
 */
class Adr96289SubscriptionLifecycleTest extends TestCase
{
    use RefreshDatabase, GivesFinancialBasis;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        \App\Core\Markets\MarketRegistry::sync();
        \App\Core\Plans\PlanRegistry::sync();
    }

    private function company(string $slug): Company
    {
        return Company::create(['name' => $slug, 'slug' => $slug, 'market_key' => 'FR', 'plan_key' => 'pro', 'jobdomain_key' => 'logistique']);
    }

    private function trial(Company $c, string $plan = 'pro'): Subscription
    {
        return Subscription::create([
            'company_id' => $c->id, 'plan_key' => $plan, 'interval' => 'monthly', 'status' => 'trialing', 'provider' => 'internal',
            'is_current' => 1, 'current_period_start' => now(), 'current_period_end' => now()->addDays(14), 'trial_ends_at' => now()->addDays(14),
        ]);
    }

    private function trialPlanKey(): string
    {
        $key = \App\Core\Plans\Plan::where('trial_days', '>', 0)->value('key');
        $this->assertNotNull($key, 'a plan with a trial is needed');

        return $key;
    }

    public function test_registration_checkout_reuses_the_trial_instead_of_creating_a_second_one(): void
    {
        $plan = $this->trialPlanKey();
        $c = $this->company('reuse');
        $trial = $this->trial($c, $plan);

        $result = app(InternalPaymentAdapter::class)->createCheckout($c, $plan, 'monthly');

        $this->assertSame($trial->id, $result->subscriptionId);
        $this->assertSame(1, Subscription::where('company_id', $c->id)->count());
        $this->assertSame('trialing', $trial->fresh()->status);
    }

    public function test_a_replaced_subscription_ends_cancelled_and_a_trial_is_never_restarted(): void
    {
        $plan = $this->trialPlanKey();
        $c = $this->company('replace');
        $this->giveFinancialBasis($c); // Lot 6a-bis
        $old = $this->trial($c, $plan);
        $other = \App\Core\Plans\Plan::where('key', '!=', $plan)->where('price_monthly', '>', 0)->value('key');
        DB::table('plans')->where('key', $other)->update(['trial_days' => 14]);

        $result = app(InternalPaymentAdapter::class)->createCheckout($c, $other, 'monthly');

        $old->refresh();
        $this->assertSame('cancelled', $old->status, 'the replaced trial no longer lingers « trialing »');
        $this->assertNull($old->is_current);
        $new = Subscription::find($result->subscriptionId);
        $this->assertSame('active', $new->status, 'the company already had its trial : no second one');
        $this->assertNull($new->trial_ends_at);
        $this->assertSame(1, Subscription::where('company_id', $c->id)->where('is_current', 1)->count());
        $this->assertSame(1, DB::table('platform_audit_logs')->where('action', 'subscription.superseded')->where('target_id', (string) $old->id)->count());
    }

    public function test_the_company_checkout_endpoint_refuses_a_second_subscription(): void
    {
        $plan = $this->trialPlanKey();
        $c = $this->company('guard');
        $this->trial($c, $plan);
        PlatformBillingPolicy::instance()->update(['admin_approval_required' => false]);
        $other = \App\Core\Plans\Plan::where('key', '!=', $plan)->value('key');

        try {
            app(ChangePlanService::class)->requestUpgrade($c, $other, 'monthly');
            $this->fail('a running subscription must change plan through the plan-change flow');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('plan_key', $e->errors());
        }
        $this->assertSame(1, Subscription::where('company_id', $c->id)->count());
    }

    public function test_regularization_closes_the_older_replaced_subscription_and_keeps_a_newer_one_as_a_conflict(): void
    {
        $c = $this->company('dev4');
        $older = $this->trial($c);
        $older->update(['is_current' => null]);
        $current = $this->trial($c);

        $d = $this->company('newer');
        $this->trial($d);                                        // current (older id)
        $newer = Subscription::create(['company_id' => $d->id, 'plan_key' => 'pro', 'interval' => 'monthly', 'status' => 'trialing',
            'provider' => 'internal', 'is_current' => null, 'current_period_start' => now(), 'current_period_end' => now()->addDays(14),
            'trial_ends_at' => now()->addDays(14)]);                 // orphan NEWER than the current one

        Artisan::call('billing:regularize-current-subscriptions', ['--dry-run' => true]);
        $this->assertSame('trialing', $older->fresh()->status, 'dry-run writes nothing');

        Artisan::call('billing:regularize-current-subscriptions');
        Artisan::call('billing:regularize-current-subscriptions');

        $this->assertSame('cancelled', $older->fresh()->status);
        $this->assertSame('trialing', $current->fresh()->status);
        $this->assertSame(1, (int) $current->fresh()->is_current);
        $this->assertSame('trialing', $newer->fresh()->status, 'a NEWER orphan stays for a human');
        $this->assertSame(1, DB::table('platform_audit_logs')->where('action', 'subscription.superseded')->count(), 'idempotent');
    }

    public function test_an_addon_chosen_before_the_subscription_exists_is_not_invoiced_alone_but_with_the_first_subscription_invoice(): void
    {
        \App\Core\Modules\ModuleRegistry::sync();
        \App\Core\Modules\PlatformModule::where('key', 'logistics_tracking')->update(['addon_pricing' => ['pricing_model' => 'flat', 'pricing_metric' => 'none', 'pricing_params' => ['price_monthly' => 29]]]);
        $c = $this->company('dev5');

        // registration order : the add-on is activated BEFORE the subscription is created (DEV #5)
        \App\Core\Events\ModuleEnabled::dispatch($c, 'logistics_tracking');

        $this->assertSame(1, \App\Core\Billing\CompanyAddonSubscription::where('company_id', $c->id)->count(), 'the add-on is tracked');
        $this->assertSame(0, \App\Core\Billing\Invoice::where('company_id', $c->id)->count(), 'no standalone add-on invoice (trial or not)');

        // the first subscription invoice carries it
        $sub = $this->trial($c);
        $lines = collect(\App\Core\Billing\PricingEngine::forCurrentPeriod($sub, $c, 'fr-FR')->lines)->pluck('moduleKey')->filter()->values()->all();
        $this->assertSame(['logistics_tracking'], $lines);
    }

    public function test_an_unconverted_trial_does_not_regain_access_when_its_conversion_invoice_goes_overdue(): void
    {
        $c = $this->company('dev4-access');
        $sub = Subscription::create([
            'company_id' => $c->id, 'plan_key' => 'pro', 'interval' => 'monthly', 'status' => 'trialing', 'provider' => 'internal', 'is_current' => 1,
            'current_period_start' => now()->subDays(20), 'current_period_end' => now()->subDays(6), 'trial_ends_at' => now()->subDays(6),
        ]);
        $invoice = \App\Core\Billing\InvoiceIssuer::createDraft($c, $sub->id, now()->subDays(6)->toDateString(), now()->addDays(24)->toDateString());
        \App\Core\Billing\InvoiceIssuer::addLine($invoice, 'plan', 'Pro', 2900, 1);
        $invoice = \App\Core\Billing\InvoiceIssuer::finalize($invoice);

        $this->assertFalse($c->fresh()->hasBusinessAccess(), 'expired trial : restricted (ADR-571)');

        \App\Core\Billing\Dunning\DunningTransitioner::markOverdue($invoice->fresh(), PlatformBillingPolicy::instance());
        $this->assertSame('past_due', $sub->fresh()->status);
        $this->assertFalse($c->fresh()->hasBusinessAccess(), 'the dunning grace is not a paid period for a trial that never converted');

        // a customer who WAS paying keeps the grace
        $d = $this->company('payer');
        Subscription::create(['company_id' => $d->id, 'plan_key' => 'pro', 'interval' => 'monthly', 'status' => 'past_due', 'provider' => 'internal', 'is_current' => 1,
            'current_period_start' => now()->subMonth(), 'current_period_end' => now()]);
        $this->assertTrue($d->fresh()->hasBusinessAccess());
    }
}
