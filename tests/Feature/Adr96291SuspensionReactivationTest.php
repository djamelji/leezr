<?php

namespace Tests\Feature;

use App\Core\Billing\CompanyAddonSubscription;
use App\Core\Billing\Dunning\DunningTransitioner;
use App\Core\Billing\InvoiceIssuer;
use App\Core\Billing\PlatformBillingPolicy;
use App\Core\Billing\Subscription;
use App\Core\Models\Company;
use App\Core\Plans\PlanRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * ADR-962.91 (billing audit lot 4, E6) — a company suspended for non-payment that PAYS gets back exactly what it had :
 * its subscription (current again, renewals resume), its business access, and the paid add-ons the suspension cut —
 * never the ones it had cancelled itself, never a new add-on invoice, no module to reconfigure.
 */
class Adr96291SuspensionReactivationTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private Subscription $sub;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        PlanRegistry::sync();
        PlatformBillingPolicy::instance()->update(['failure_action' => 'suspend']);
        $this->company = Company::create(['name' => 'Susp Co', 'slug' => 'susp-co', 'plan_key' => 'pro', 'status' => 'active', 'jobdomain_key' => 'logistique']);
        $this->sub = Subscription::create(['company_id' => $this->company->id, 'plan_key' => 'pro', 'interval' => 'monthly', 'status' => 'past_due',
            'provider' => 'internal', 'is_current' => 1, 'current_period_start' => now()->subMonth(), 'current_period_end' => now()]);
    }

    private function addon(string $key, ?string $deactivatedAt = null): CompanyAddonSubscription
    {
        return CompanyAddonSubscription::create(['company_id' => $this->company->id, 'module_key' => $key, 'interval' => 'monthly', 'amount_cents' => 900,
            'currency' => 'EUR', 'activated_at' => now()->subMonths(2), 'deactivated_at' => $deactivatedAt]);
    }

    public function test_paying_after_a_suspension_restores_subscription_access_and_only_the_addons_the_suspension_cut(): void
    {
        $kept = $this->addon('logistics_tracking');
        $cancelledByCompany = $this->addon('logistics_fleet', now()->subWeek()->toDateTimeString());
        $invoice = InvoiceIssuer::finalize(tap(InvoiceIssuer::createDraft($this->company, $this->sub->id, now()->subMonth()->toDateString(), now()->toDateString()),
            fn ($i) => InvoiceIssuer::addLine($i, 'plan', 'Pro', 2900, 1)));
        $invoice->update(['status' => 'uncollectible']);

        DunningTransitioner::applyFailureAction($this->company->fresh(), PlatformBillingPolicy::instance());

        $this->assertSame('suspended', $this->company->fresh()->status);
        $this->assertSame('billing', $this->company->fresh()->suspension_reason, 'ADR-962.92 : the dunning records why');
        $this->assertSame('suspended', $this->sub->fresh()->status);
        $this->assertNotNull($kept->fresh()->deactivated_at, 'the suspension cuts the paid add-on');

        // the company pays its debt
        $invoice->forceFill(['status' => 'paid', 'amount_due' => 0, 'paid_at' => now()])->save();
        DunningTransitioner::checkReactivation($this->company->fresh(), $this->sub->id);

        $this->assertSame('active', $this->company->fresh()->status);
        $this->assertNull($this->company->fresh()->suspension_reason);
        $sub = $this->sub->fresh();
        $this->assertSame('active', $sub->status, 'the subscription comes back');
        $this->assertSame(1, (int) $sub->is_current, 'current again : renewals resume');
        $this->assertTrue($this->company->fresh()->hasBusinessAccess(), 'business access restored');
        $this->assertNull($kept->fresh()->deactivated_at, 'the add-on the suspension cut is restored (no reconfiguration, no new invoice)');
        $this->assertNotNull($cancelledByCompany->fresh()->deactivated_at, 'an add-on the company had cancelled stays cancelled');
    }

    public function test_an_elapsed_period_restarts_today_a_running_one_is_kept_and_a_newer_current_subscription_is_never_touched(): void
    {
        // elapsed during the suspension → restarts today (no retroactive billing of months without access)
        $this->sub->update(['status' => 'suspended', 'is_current' => null, 'current_period_end' => now()->subMonth()]);
        $this->company->update(['status' => 'suspended', 'suspension_reason' => 'billing']);
        DunningTransitioner::checkReactivation($this->company->fresh(), null);
        $sub = $this->sub->fresh();
        $this->assertSame('active', $sub->status);
        $this->assertTrue($sub->current_period_end->isSameDay(now()), 'the next renewal bills from today');

        // idempotent
        DunningTransitioner::checkReactivation($this->company->fresh(), null);
        $this->assertSame(1, \Illuminate\Support\Facades\DB::table('platform_audit_logs')->where('action', 'company.restored_after_payment')->count());

        // another company : suspended quickly, its period still runs → kept ; a NEWER current subscription → untouched
        $c = Company::create(['name' => 'B', 'slug' => 'b-co', 'plan_key' => 'pro', 'status' => 'suspended', 'suspension_reason' => 'billing', 'jobdomain_key' => 'logistique']);
        $old = Subscription::create(['company_id' => $c->id, 'plan_key' => 'pro', 'interval' => 'monthly', 'status' => 'suspended', 'provider' => 'internal',
            'is_current' => null, 'current_period_start' => now()->subDays(5), 'current_period_end' => now()->addDays(25)]);
        $end = $old->current_period_end->toDateTimeString();
        DunningTransitioner::checkReactivation($c, null);
        $this->assertSame('active', $old->fresh()->status);
        $this->assertSame($end, $old->fresh()->current_period_end->toDateTimeString(), 'a running period is kept');

        $d = Company::create(['name' => 'D', 'slug' => 'd-co', 'plan_key' => 'pro', 'status' => 'suspended', 'suspension_reason' => 'billing', 'jobdomain_key' => 'logistique']);
        $stale = Subscription::create(['company_id' => $d->id, 'plan_key' => 'pro', 'interval' => 'monthly', 'status' => 'suspended', 'provider' => 'internal',
            'is_current' => null, 'current_period_start' => now()->subMonths(3), 'current_period_end' => now()->subMonths(2)]);
        Subscription::create(['company_id' => $d->id, 'plan_key' => 'business', 'interval' => 'monthly', 'status' => 'active', 'provider' => 'internal',
            'is_current' => 1, 'current_period_start' => now(), 'current_period_end' => now()->addMonth()]);
        DunningTransitioner::checkReactivation($d, null);
        $this->assertSame('suspended', $stale->fresh()->status, 'the company subscribed again meanwhile : the old one stays');
    }

    /** ADR-962.92 — a payment never lifts a Platform decision ; a partial settlement never lifts anything. */
    public function test_a_payment_never_lifts_a_manual_suspension_nor_a_partial_settlement(): void
    {
        $kept = $this->addon('logistics_tracking');
        $mk = fn (int $cents) => InvoiceIssuer::finalize(tap(InvoiceIssuer::createDraft($this->company, $this->sub->id, now()->subMonth()->toDateString(), now()->toDateString()),
            fn ($i) => InvoiceIssuer::addLine($i, 'plan', 'Pro', $cents, 1)));
        $first = $mk(2900);
        $second = $mk(900);
        $first->update(['status' => 'uncollectible']);
        $second->update(['status' => 'overdue']);
        DunningTransitioner::applyFailureAction($this->company->fresh(), PlatformBillingPolicy::instance());

        // partial : one of the two debts paid → still suspended, nothing restored
        $first->forceFill(['status' => 'paid', 'amount_due' => 0, 'paid_at' => now()])->save();
        DunningTransitioner::checkReactivation($this->company->fresh(), $this->sub->id);
        $this->assertSame('suspended', $this->company->fresh()->status, 'a debt remains');
        $this->assertSame('suspended', $this->sub->fresh()->status);
        $this->assertNotNull($kept->fresh()->deactivated_at);

        // the Platform suspends it on top (fraud, security…) — then the company pays everything
        $this->actingAsPlatformSuspend();
        $this->assertSame('manual', $this->company->fresh()->suspension_reason, 'a Platform decision overrides the billing reason');
        $second->forceFill(['status' => 'paid', 'amount_due' => 0, 'paid_at' => now()])->save();
        DunningTransitioner::checkReactivation($this->company->fresh(), $this->sub->id);
        $this->assertSame('suspended', $this->company->fresh()->status, 'a payment never lifts a Platform suspension');
        $this->assertSame('suspended', $this->sub->fresh()->status, 'nothing restored behind the Platform decision');
        $this->assertNotNull($kept->fresh()->deactivated_at);

        // a later dunning escalation keeps the manual reason
        DunningTransitioner::applyFailureAction($this->company->fresh(), PlatformBillingPolicy::instance());
        $this->assertSame('manual', $this->company->fresh()->suspension_reason);

        // a company suspended by the Platform with all invoices paid stays suspended
        $c = Company::create(['name' => 'M', 'slug' => 'm-co', 'plan_key' => 'pro', 'status' => 'suspended', 'suspension_reason' => 'manual', 'jobdomain_key' => 'logistique']);
        DunningTransitioner::checkReactivation($c, null);
        $this->assertSame('suspended', $c->fresh()->status);
    }

    private function actingAsPlatformSuspend(): void
    {
        app(\App\Modules\Platform\Companies\Http\CompanyController::class)->suspend($this->company->id);
    }

    public function test_a_downgrade_preview_says_which_usage_exceeds_the_target_limits_without_deleting_anything(): void
    {
        foreach (range(1, 6) as $n) {
            $this->company->memberships()->create(['user_id' => \App\Core\Models\User::factory()->create()->id, 'role' => $n === 1 ? 'owner' : 'user', 'company_role_id' => $n === 1 ? null : \Tests\Support\TestRoles::withoutPermissions($this->company)]);
        }

        $over = \App\Core\Billing\ReadModels\CompanyBillingReadService::overLimitsFor($this->company, 'starter');

        $this->assertSame([['key' => 'members', 'used' => 6, 'limit' => 5]], $over);
        $this->assertSame([], \App\Core\Billing\ReadModels\CompanyBillingReadService::overLimitsFor($this->company, 'pro'), 'pro : unlimited members');
        $this->assertSame(6, $this->company->memberships()->count(), 'nothing deleted');
    }
}
