<?php

namespace Tests\Feature;

use App\Core\Billing\Invoice;
use App\Core\Billing\PlanChangeExecutor;
use App\Core\Billing\PlanChangeIntent;
use App\Core\Billing\Subscription;
use App\Core\Models\Company;
use App\Core\Plans\PlanRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Support\GivesFinancialBasis;
use Tests\TestCase;

/**
 * ADR-962.94 — a deferred plan change (end_of_period / end_of_trial) is applied by the renewal, right before it bills :
 * the renewal invoice carries the NEW offer at its price from the old period end — never the old price, never a free
 * period. A failure bills nothing that run and is retried ; a tariff migration of the previous offer is closed.
 */
class Adr96294ScheduledPlanChangeRenewalTest extends TestCase
{
    use RefreshDatabase, GivesFinancialBasis;

    private Company $company;

    private Subscription $sub;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        PlanRegistry::sync();
        Carbon::setTestNow('2026-03-16 10:00:00');
        $this->company = Company::create(['name' => 'Sched Co', 'slug' => 'sched-co', 'plan_key' => 'business', 'status' => 'active', 'jobdomain_key' => 'logistique']);
        $this->sub = Subscription::create(['company_id' => $this->company->id, 'plan_key' => 'business', 'interval' => 'monthly', 'status' => 'active',
            'provider' => 'internal', 'is_current' => 1, 'plan_price_cents' => 7900, 'plan_price_source' => 'subscribed',
            'current_period_start' => Carbon::parse('2026-03-01'), 'current_period_end' => Carbon::parse('2026-04-01')]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function renewAt(string $at): void
    {
        Carbon::setTestNow($at);
        $this->artisan('billing:renew')->assertSuccessful();
    }

    public function test_a_downgrade_at_period_end_bills_the_new_offer_once_from_the_old_period_end(): void
    {
        $intent = PlanChangeExecutor::schedule($this->company, 'pro', 'monthly', 'end_of_period');
        $this->assertSame('scheduled', $intent->status);

        $this->renewAt('2026-04-01 00:05:00');

        $this->assertSame('executed', $intent->fresh()->status, 'the renewal applied the due change');
        $sub = $this->sub->fresh();
        $this->assertSame('pro', $sub->plan_key);
        $invoices = Invoice::where('company_id', $this->company->id)->get();
        $this->assertCount(1, $invoices, 'one renewal invoice');
        $plan = $invoices->first()->lines()->where('type', 'plan')->first();
        $this->assertSame(2900, (int) $plan->unit_amount, 'billed at the NEW offer price, never the old one');
        $this->assertSame('2026-04-01', $invoices->first()->period_start->toDateString(), 'no free period : the new offer is billed from the old end');
        $this->assertSame('2026-05-01', $invoices->first()->period_end->toDateString());
        $this->assertSame('2026-04-01', $sub->current_period_end->toDateString(), 'the period was not reset by the change (it advances when the invoice is paid)');

        // a second run bills nothing more
        $this->renewAt('2026-04-01 06:00:00');
        $this->assertSame(1, Invoice::where('company_id', $this->company->id)->count());
    }

    public function test_a_change_to_the_free_offer_issues_no_invoice_and_a_cancelled_change_renews_normally(): void
    {
        PlanChangeExecutor::schedule($this->company, 'starter', 'monthly', 'end_of_period');
        $this->renewAt('2026-04-01 00:05:00');
        $this->assertSame('starter', $this->sub->fresh()->plan_key);
        $this->assertSame(0, Invoice::where('company_id', $this->company->id)->count(), 'free offer : no paid invoice');
        $this->assertTrue($this->sub->fresh()->current_period_end->isFuture());

        // another company : the change was cancelled → normal renewal on its offer
        $c = Company::create(['name' => 'C2', 'slug' => 'c2', 'plan_key' => 'business', 'status' => 'active', 'jobdomain_key' => 'logistique']);
        $s = Subscription::create(['company_id' => $c->id, 'plan_key' => 'business', 'interval' => 'monthly', 'status' => 'active', 'provider' => 'internal',
            'is_current' => 1, 'plan_price_cents' => 7900, 'plan_price_source' => 'subscribed',
            'current_period_start' => Carbon::parse('2026-04-01'), 'current_period_end' => Carbon::parse('2026-05-01')]);
        Carbon::setTestNow('2026-04-10');
        $i = PlanChangeExecutor::schedule($c, 'pro', 'monthly', 'end_of_period');
        $i->update(['status' => 'cancelled']);
        $this->renewAt('2026-05-01 00:05:00');
        $this->assertSame('business', $s->fresh()->plan_key);
        $this->assertSame(7900, (int) Invoice::where('company_id', $c->id)->first()->lines()->where('type', 'plan')->value('unit_amount'));
    }

    public function test_a_failed_change_bills_nothing_and_is_retried_and_a_previous_offer_migration_is_closed(): void
    {
        $meta = ['scheduled_price_migration' => ['new_price_cents' => 9900, 'from_cents' => 7900, 'effective_at' => '2026-04-01T00:00:00+00:00', 'notified_at' => '2026-02-01T00:00:00+00:00']];
        $this->sub->update(['metadata' => $meta]);
        $intent = PlanChangeExecutor::schedule($this->company, 'pro', 'monthly', 'end_of_period');

        $fail = true;
        PlanChangeIntent::updating(function () use (&$fail) {
            if ($fail) {
                throw new \RuntimeException('temporary failure');
            }
        });

        $this->renewAt('2026-04-01 00:05:00');
        $this->assertSame('scheduled', $intent->fresh()->status, 'rolled back, still scheduled');
        $this->assertSame(0, Invoice::where('company_id', $this->company->id)->count(), 'the old offer is NOT renewed behind the change');
        $this->assertSame('business', $this->sub->fresh()->plan_key);

        $fail = false;
        $this->renewAt('2026-04-02 00:05:00');
        $this->assertSame('executed', $intent->fresh()->status, 'retried automatically');
        $sub = $this->sub->fresh();
        $this->assertArrayNotHasKey('scheduled_price_migration', $sub->metadata ?? [], 'the migration of the previous offer is closed');
        $this->assertSame(2900, (int) Invoice::where('company_id', $this->company->id)->first()->lines()->where('type', 'plan')->value('unit_amount'),
            'the price of the abandoned offer is never applied to the new one');
        $this->assertSame(1, \Illuminate\Support\Facades\DB::table('platform_audit_logs')->where('action', 'subscription.price_migration_superseded')->count());
    }

    public function test_a_change_at_trial_end_converts_the_trial_on_the_new_offer(): void
    {
        $c = Company::create(['name' => 'Trial Co', 'slug' => 'trial-co', 'plan_key' => 'pro', 'status' => 'active', 'jobdomain_key' => 'logistique']);
        $sub = Subscription::create(['company_id' => $c->id, 'plan_key' => 'pro', 'interval' => 'monthly', 'status' => 'trialing', 'provider' => 'internal',
            'is_current' => 1, 'plan_price_cents' => 2900, 'plan_price_source' => 'subscribed', 'trial_ends_at' => Carbon::parse('2026-04-01'),
            'current_period_start' => Carbon::parse('2026-03-01'), 'current_period_end' => Carbon::parse('2026-04-01')]);
        $this->giveFinancialBasis($c); // ADR-964.1 (D) : the supplement of a scheduled upgrade follows the financial conditions
        PlanChangeExecutor::schedule($c, 'business', 'monthly', 'end_of_trial');
        $this->assertSame('trialing', $sub->fresh()->status);

        $this->renewAt('2026-04-01 00:05:00');

        $sub = $sub->fresh();
        $this->assertSame('business', $sub->plan_key, 'the trial is converted on the NEW offer');
        $invoice = Invoice::where('company_id', $c->id)->first();
        $this->assertSame(7900, (int) $invoice->lines()->where('type', 'plan')->value('unit_amount'));
        $this->assertSame('2026-04-01', $invoice->period_start->toDateString(), 'billed from the trial end, no free period');
    }
}
