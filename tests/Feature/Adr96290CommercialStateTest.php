<?php

namespace Tests\Feature;

use App\Core\Billing\InvoiceIssuer;
use App\Core\Billing\ReadModels\CompanyBillingReadService;
use App\Core\Billing\Subscription;
use App\Core\Models\Company;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * ADR-962.90 (billing audit lot 4) — ONE commercial state projected from the existing state machine : an ended trial
 * never reads « trial », whatever the technical status ; every scope receives the same projection.
 */
class Adr96290CommercialStateTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        \App\Core\Markets\MarketRegistry::sync();
        \App\Core\Plans\PlanRegistry::sync();
    }

    private int $n = 0;

    private function sub(array $attrs): Subscription
    {
        $this->n++;
        $c = Company::create(['name' => "c{$this->n}", 'slug' => "c{$this->n}", 'market_key' => 'FR', 'plan_key' => 'pro', 'jobdomain_key' => 'logistique']);

        return Subscription::create(array_merge([
            'company_id' => $c->id, 'plan_key' => 'pro', 'interval' => 'monthly', 'provider' => 'internal', 'is_current' => 1,
            'current_period_start' => now()->subDays(10), 'current_period_end' => now()->addDays(20),
        ], $attrs));
    }

    public function test_the_projection_covers_every_state(): void
    {
        $this->assertSame('trial', $this->sub(['status' => 'trialing', 'trial_ends_at' => now()->addDays(10)])->commercialState());
        $this->assertSame('trial_ending', $this->sub(['status' => 'trialing', 'trial_ends_at' => now()->addDay()])->commercialState());
        $this->assertSame('trial_ended_payment_due', $this->sub(['status' => 'trialing', 'trial_ends_at' => now()->subDay()])->commercialState());
        $this->assertSame('active', $this->sub(['status' => 'active'])->commercialState());
        $this->assertSame('ending', $this->sub(['status' => 'active', 'cancel_at_period_end' => true])->commercialState());
        $this->assertSame('payment_overdue', $this->sub(['status' => 'past_due'])->commercialState());
        $this->assertSame('payment_pending', $this->sub(['status' => 'pending_payment'])->commercialState());
        $this->assertSame('ended', $this->sub(['status' => 'expired', 'is_current' => null])->commercialState());
        $this->assertSame('ended', $this->sub(['status' => 'cancelled', 'is_current' => null])->commercialState());
    }

    public function test_a_payment_in_flight_reads_processing_never_overdue_nor_trial_ended(): void
    {
        $sub = $this->sub(['status' => 'trialing', 'trial_ends_at' => now()->subDay()]);
        $invoice = InvoiceIssuer::createDraft($sub->company, $sub->id, now()->toDateString(), now()->addMonth()->toDateString());
        InvoiceIssuer::addLine($invoice, 'plan', 'Pro', 2900, 1);
        $invoice = InvoiceIssuer::finalize($invoice);
        DB::table('payments')->insert(['company_id' => $sub->company_id, 'invoice_id' => $invoice->id, 'subscription_id' => $sub->id, 'provider' => 'stripe',
            'provider_payment_id' => 'pi_test_inflight', 'amount' => $invoice->amount, 'currency' => 'EUR', 'status' => 'processing', 'created_at' => now(), 'updated_at' => now()]);

        $this->assertSame('payment_processing', $sub->fresh()->commercialState());
    }

    public function test_the_company_read_model_never_shows_a_running_trial_after_its_end(): void
    {
        $sub = $this->sub(['status' => 'trialing', 'trial_ends_at' => now()->subDay(), 'current_period_end' => now()->subDay()]);

        $overview = CompanyBillingReadService::overview($sub->company);

        $this->assertSame('trial_ended_payment_due', $overview['commercial_state']);
        $this->assertSame('trial_ended_payment_due', $overview['subscription']['commercial_state']);
        $this->assertNull($overview['trial'], 'no « 0 days of trial left » banner');

        $running = $this->sub(['status' => 'trialing', 'trial_ends_at' => now()->addDays(10)]);
        $this->assertNotNull(CompanyBillingReadService::overview($running->company)['trial']);
    }

    public function test_the_current_subscription_wins_over_a_replaced_one_created_the_same_second(): void
    {
        $current = $this->sub(['status' => 'trialing', 'trial_ends_at' => now()->addDays(10)]);
        DB::table('subscriptions')->insert(['company_id' => $current->company_id, 'plan_key' => 'business', 'interval' => 'monthly', 'status' => 'active',
            'provider' => 'internal', 'is_current' => null, 'current_period_start' => now(), 'current_period_end' => now()->addMonth(),
            'created_at' => $current->created_at, 'updated_at' => now()]);

        $this->assertSame($current->id, CompanyBillingReadService::currentSubscription($current->company)['id']);
    }
}
