<?php

namespace Tests\Feature;

use App\Core\Billing\BillingMetricsCalculationService;
use App\Core\Billing\ReadModels\LifecycleMetricsReadService;
use App\Core\Billing\ReadModels\ReceivablesReadService;
use App\Core\Billing\Subscription;
use App\Core\Billing\SubscriptionLifecycle;
use App\Core\Fields\FieldDefinitionCatalog;
use App\Core\Markets\MarketRegistry;
use App\Core\Models\Company;
use App\Core\Modules\ModuleRegistry;
use App\Core\Plans\PlanRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * ADR-968 — canonical Billing indicators : receivables (one source, distinct indicators, per currency, exact cents), churn
 * and trial conversion from the lifecycle journal (never status + updated_at), MRR per currency (never summed across).
 */
class Adr968BillingCanonicalTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        ModuleRegistry::sync();
        PlanRegistry::sync();
        MarketRegistry::sync();
        FieldDefinitionCatalog::sync();
        Carbon::setTestNow('2026-06-01 12:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function company(string $slug, string $market = 'FR'): Company
    {
        return Company::create(['name' => $slug, 'slug' => $slug, 'plan_key' => 'pro', 'status' => 'active', 'market_key' => $market, 'jobdomain_key' => 'logistique']);
    }

    private function invoice(Company $c, array $a): int
    {
        return DB::table('invoices')->insertGetId(array_merge(['company_id' => $c->id, 'number' => 'INV-'.uniqid(), 'amount' => 0, 'subtotal' => 0, 'tax_amount' => 0,
            'amount_due' => 0, 'currency' => 'EUR', 'status' => 'open', 'finalized_at' => now(), 'created_at' => now(), 'updated_at' => now()], $a));
    }

    private function sub(Company $c, string $status, string $plan = 'pro', array $extra = []): Subscription
    {
        return Subscription::create(array_merge(['company_id' => $c->id, 'plan_key' => $plan, 'interval' => 'monthly', 'status' => $status,
            'is_current' => in_array($status, ['trialing', 'active', 'past_due'], true) ? 1 : null, 'current_period_start' => now(), 'current_period_end' => now()->addMonth()], $extra));
    }

    public function test_receivables_one_source_distinct_indicators_exact_cents_per_currency(): void
    {
        $a = $this->company('a');
        $b = $this->company('b', 'GB');
        $at = Carbon::parse('2026-06-01 12:00:00');
        $this->invoice($a, ['amount' => 1001, 'amount_due' => 1001, 'due_at' => '2026-06-01 12:00:00']);              // due exactly now : NOT past due
        $this->invoice($a, ['amount' => 5000, 'amount_due' => 1999, 'due_at' => '2026-05-31 23:59:59']);              // partial payment : remaining 1999, past due (d0_30)
        $this->invoice($a, ['amount' => 3480, 'amount_due' => 3480, 'status' => 'overdue', 'due_at' => '2026-03-01']);  // in dunning, d90_plus
        $this->invoice($a, ['amount' => 700, 'amount_due' => 700, 'status' => 'uncollectible', 'due_at' => '2026-04-15']); // failed SEPA : in recovery, d31_60
        $wo = $this->invoice($a, ['amount' => 900, 'amount_due' => 900, 'status' => 'uncollectible', 'due_at' => '2026-01-01']);
        DB::table('financial_ledger_entries')->insert(['company_id' => $a->id, 'entry_type' => 'writeoff', 'account_code' => 'BAD_DEBT', 'debit' => 900, 'credit' => 0,
            'currency' => 'EUR', 'reference_type' => 'invoice', 'reference_id' => $wo, 'correlation_id' => 'wo', 'recorded_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $this->invoice($a, ['amount' => 400, 'amount_due' => 400, 'status' => 'void', 'voided_at' => now(), 'due_at' => '2026-01-01']); // void : never
        $this->invoice($a, ['amount' => 400, 'amount_due' => 0, 'status' => 'paid', 'due_at' => '2026-01-01']);                         // paid : never
        $this->invoice($a, ['amount' => 600, 'amount_due' => 600, 'status' => 'draft', 'due_at' => '2026-01-01']);                      // draft : never
        // a credit note credits the wallet and is NOT imputed : the claim stays whole until applied
        $cn = $this->invoice($a, ['amount' => 2000, 'amount_due' => 2000, 'due_at' => '2026-05-20']);
        DB::table('credit_notes')->insert(['company_id' => $a->id, 'invoice_id' => $cn, 'number' => 'CN-1', 'amount' => 500, 'currency' => 'EUR', 'reason' => 't', 'status' => 'issued',
            'created_at' => now(), 'updated_at' => now()]);
        $this->invoice($b, ['amount' => 1500, 'amount_due' => 1500, 'currency' => 'GBP', 'due_at' => '2026-05-01']);

        $s = app(ReceivablesReadService::class)->snapshot(null, $at)['currencies'];
        $this->assertSame(['EUR', 'GBP'], array_keys($s), 'never summed across currencies');
        $eur = $s['EUR'];
        $this->assertSame([1001 + 1999 + 3480 + 700 + 2000, 1001, 1999 + 3480 + 700 + 2000], [$eur['outstanding_cents'], $eur['not_due_cents'], $eur['past_due_cents']]);
        $this->assertSame([3480, 700, 900], [$eur['in_dunning_cents'], $eur['in_recovery_cents'], $eur['written_off_cents']]);
        $this->assertSame(['d0_30' => 1999 + 2000, 'd31_60' => 700, 'd61_90' => 0, 'd90_plus' => 3480], $eur['aging'], 'one bucket per claim, remaining amounts');
        $this->assertSame($eur['past_due_cents'], array_sum($eur['aging']));
        $this->assertSame(1500, $s['GBP']['past_due_cents']);
        // the perimeter is the caller's
        $this->assertSame(['GBP'], array_keys(app(ReceivablesReadService::class)->snapshot($b->id, $at)['currencies']));
        $this->assertSame(4, app(ReceivablesReadService::class)->pastDue($a->id, $at)->count());
        $this->assertSame(3, app(ReceivablesReadService::class)->pastDue($a->id, $at, 7)->count(), 'late by 7 days at least : overdue, in recovery, the one with a credit note');
    }

    public function test_churn_is_an_effective_loss_never_a_plan_change_and_a_reactivation_is_not_churn(): void
    {
        Carbon::setTestNow('2026-04-01 00:00:00');
        $lost = $this->sub($this->company('lost'), 'active');
        $changed = $this->company('changed');
        $old = $this->sub($changed, 'active');
        $gone = $this->sub($this->company('gone', 'GB'), 'active', 'business');
        $back = $this->company('back');
        $backSub = $this->sub($back, 'active');
        $this->sub($this->company('stays'), 'active');

        Carbon::setTestNow('2026-05-10 00:00:00');
        SubscriptionLifecycle::because('customer_immediate', fn () => $lost->update(['status' => 'cancelled', 'is_current' => null]));
        $new = $this->sub($changed, 'active', 'business', ['is_current' => null]); // the checkout path : the replacement, then supersede
        Subscription::supersedeCurrent($changed->id, $new->id, 'plan_change');
        $new->update(['is_current' => 1]);
        SubscriptionLifecycle::because('dunning', fn () => $gone->update(['status' => 'cancelled', 'is_current' => null]));
        SubscriptionLifecycle::because('end_of_period', fn () => $backSub->update(['status' => 'cancelled', 'is_current' => null]));
        Carbon::setTestNow('2026-05-20 00:00:00');
        $this->sub($back, 'active'); // came back within the window (its former subscription is no longer current)

        $c = app(LifecycleMetricsReadService::class)->churn(Carbon::parse('2026-05-01'), Carbon::parse('2026-06-01'));
        $this->assertTrue($c['history_complete']);
        $this->assertSame([5, 2, 1], [$c['initial_companies'], $c['churned_companies'], $c['reactivated_companies']], 'lost + gone ; the plan change and the return are not churn');
        $this->assertSame(0.4, $c['customer_rate']);
        $this->assertSame(['initial_mrr_cents' => 4 * 2900, 'churned_mrr_cents' => 2900, 'rate' => 0.25, 'rate_basis' => 'terminations_only'], $c['revenue']['EUR']);
        $this->assertSame(['initial_mrr_cents' => 7900, 'churned_mrr_cents' => 7900, 'rate' => 1.0, 'rate_basis' => 'terminations_only'], $c['revenue']['GBP'], 'revenue churn per currency');
        $this->assertSame('superseded', DB::table('subscription_lifecycle_events')->where('subscription_id', $old->id)->orderByDesc('id')->value('event'), 'a plan change is recorded as a supersession');
        $this->assertFalse(app(LifecycleMetricsReadService::class)->churn(Carbon::parse('2026-01-01'), Carbon::parse('2026-02-01'))['history_complete'], 'before the journal : incomplete, never invented');
    }

    public function test_trial_conversion_by_cohort_one_outcome_per_trial(): void
    {
        Carbon::setTestNow('2026-05-01 00:00:00');
        $converted = $this->sub($this->company('t1'), 'trialing', 'pro', ['trial_ends_at' => now()->addDays(14)]);
        $viaCheckout = $this->company('t2');
        $t2 = $this->sub($viaCheckout, 'trialing', 'pro', ['trial_ends_at' => now()->addDays(14)]);
        $expired = $this->sub($this->company('t3'), 'trialing', 'pro', ['trial_ends_at' => now()->addDays(14)]);
        $unpaid = $this->sub($this->company('t4'), 'trialing', 'pro', ['trial_ends_at' => now()->addDays(14)]);
        $running = $this->sub($this->company('t5'), 'trialing', 'pro', ['trial_ends_at' => now()->addDays(60)]);

        Carbon::setTestNow('2026-05-15 00:00:00');
        $converted->update(['status' => 'active']);
        $paid = $this->sub($viaCheckout, 'active', 'business', ['is_current' => null]);
        Subscription::supersedeCurrent($viaCheckout->id, $paid->id, 'checkout');
        $paid->update(['is_current' => 1]);
        $expired->markExpired();
        $unpaid->update(['status' => 'past_due']);
        $converted->update(['status' => 'past_due']);
        $converted->update(['status' => 'active']); // a later recovery is not a second conversion

        $r = app(LifecycleMetricsReadService::class)->trialConversion(Carbon::parse('2026-04-15'), Carbon::parse('2026-05-15'), Carbon::parse('2026-06-01'));
        $this->assertSame(5, $r['trials']);
        $this->assertSame(['converted' => 2, 'to_free' => 0, 'expired' => 1, 'cancelled' => 0, 'ended_unpaid' => 1, 'running' => 1], $r['outcomes']);
        $this->assertSame(0.5, $r['rate'], 'converted / decided (running excluded)');
        $this->assertSame(1, DB::table('subscription_lifecycle_events')->where('subscription_id', $converted->id)->where('event', 'converted')->count());
        $this->assertSame('recovered', DB::table('subscription_lifecycle_events')->where('subscription_id', $converted->id)->orderByDesc('id')->value('event'));
        $this->assertNotNull($running);
        $this->assertNotNull($t2);
    }

    public function test_mrr_scalar_is_the_reporting_currency_never_a_sum_across_currencies(): void
    {
        config(['billing.reporting_currency' => 'EUR']);
        $this->sub($this->company('eur'), 'active');
        $this->sub($this->company('gbp', 'GB'), 'active', 'business');
        $m = app(BillingMetricsCalculationService::class)->calculate();
        $this->assertSame(2900, $m['mrr'], 'EUR only');
        $this->assertSame(2900 * 12, $m['arr']);
        $this->assertSame(['EUR' => 2900, 'GBP' => 7900], $m['mrr_by_currency']);
        $this->assertTrue($m['multi_currency']);
        $this->assertSame(['GBP'], $m['other_currencies']);
        $this->assertSame(7900 * 12, $m['components_by_currency']['GBP']['arr']);
        $this->assertNull($m['churn_rate'], 'nothing measurable yet : null, never a fake 0');
    }

    /** ADR-968.3 / .5 — the risk and KPI datasets : canonical past due (open AND overdue), integer cents per currency, MTD calendar period */
    public function test_widget_datasets_are_canonical_integer_and_per_currency(): void
    {
        $a = $this->company('wa');
        $this->invoice($a, ['amount' => 1000, 'amount_due' => 1000, 'status' => 'open', 'due_at' => '2026-05-01']);
        $this->invoice($a, ['amount' => 2000, 'amount_due' => 2000, 'status' => 'overdue', 'due_at' => '2026-04-01']);
        $risk = \App\Core\Billing\ReadModels\PlatformBillingWidgetsReadService::riskDataset('company', $a->id);
        $this->assertSame(2, $risk['pending_dunning'], 'an invoice already in dunning is still late (was : open only)');
        $this->assertSame(['past_due_cents' => 3000, 'in_dunning_cents' => 2000, 'in_recovery_cents' => 0], $risk['past_due_by_currency']['EUR']);

        DB::table('financial_ledger_entries')->insert([
            ['company_id' => $a->id, 'entry_type' => 'invoice_issued', 'account_code' => 'REVENUE', 'debit' => 0, 'credit' => 1001, 'currency' => 'EUR', 'reference_type' => 'invoice',
                'reference_id' => 1, 'correlation_id' => 'r1', 'recorded_at' => '2026-06-01 08:00:00', 'created_at' => now(), 'updated_at' => now()],
            ['company_id' => $a->id, 'entry_type' => 'invoice_issued', 'account_code' => 'REVENUE', 'debit' => 0, 'credit' => 5000, 'currency' => 'GBP', 'reference_type' => 'invoice',
                'reference_id' => 2, 'correlation_id' => 'r2', 'recorded_at' => '2026-06-01 09:00:00', 'created_at' => now(), 'updated_at' => now()],
            ['company_id' => $a->id, 'entry_type' => 'invoice_issued', 'account_code' => 'REVENUE', 'debit' => 0, 'credit' => 7777, 'currency' => 'EUR', 'reference_type' => 'invoice',
                'reference_id' => 3, 'correlation_id' => 'r3', 'recorded_at' => '2026-05-25 09:00:00', 'created_at' => now(), 'updated_at' => now()], // last month : not MTD
        ]);
        $from = \App\Modules\Dashboard\PeriodParser::parse('mtd');
        $this->assertSame('2026-06-01T00:00:00+00:00', $from->toIso8601String(), 'MTD starts on the 1st, not 30 days ago');
        $k = \App\Core\Billing\ReadModels\PlatformBillingWidgetsReadService::kpisDataset('global', null, $from, now());
        $this->assertSame(['EUR' => 1001, 'GBP' => 5000], array_map(fn ($c) => $c['revenue'], $k['by_currency']));
        $this->assertSame(1001, $k['revenue'], 'the scalar is the reporting currency, an integer');
        $this->assertTrue($k['multi_currency']);
        $this->assertSame(3000, $k['by_currency']['EUR']['outstanding'], 'outstanding = canonical receivable');
    }

    /** ADR-968.6 / .7 / .8 — trials past their end are not running ; every queue supervised ; last_login_at is the last authentication */
    public function test_trials_queues_and_last_login(): void
    {
        $this->sub($this->company('run'), 'trialing', 'pro', ['trial_ends_at' => now()->addDays(3)]);
        $this->sub($this->company('late'), 'trialing', 'pro', ['trial_ends_at' => now()->subDay()]);
        $w = (new \App\Modules\Dashboard\Widgets\PlatformTrialsEndingWidget)->resolve([]);
        $this->assertSame([1, 1, 1], [$w['total'], $w['ending_7d'], $w['ended_unsettled']]);

        $stats = \App\Core\Automation\ScheduledTaskRegistry::queueStats();
        foreach (['default', 'ai', 'billing', 'billing_slow'] as $q) {
            $this->assertArrayHasKey("queue_{$q}_failed_24h", $stats);
        }
        $this->assertArrayHasKey('measured_at', $stats);

        $u = \App\Core\Models\User::factory()->create();
        event(new \Illuminate\Auth\Events\Login('web', $u, false));
        $first = $u->fresh()->last_login_at;
        Carbon::setTestNow('2026-06-03 09:00:00');
        event(new \Illuminate\Auth\Events\Login('web', $u, false));
        $this->assertTrue($u->fresh()->last_login_at->greaterThan($first), 'the last authentication, not the first one');
    }

    /** ADR-968.9 — revenue and cash series per currency (the scalar series mixes them) */
    public function test_timeseries_per_currency(): void
    {
        $a = $this->company('ts');
        $row = fn ($type, $acc, $d, $c, $cur, $at) => ['company_id' => $a->id, 'entry_type' => $type, 'account_code' => $acc, 'debit' => $d, 'credit' => $c, 'currency' => $cur,
            'reference_type' => 'invoice', 'reference_id' => 1, 'correlation_id' => uniqid(), 'recorded_at' => $at, 'created_at' => now(), 'updated_at' => now()];
        DB::table('financial_ledger_entries')->insert([
            $row('payment_received', 'CASH', 1000, 0, 'EUR', '2026-05-31 10:00:00'),
            $row('payment_received', 'CASH', 300, 0, 'GBP', '2026-05-31 11:00:00'),
            $row('payment_received', 'CASH', 50, 0, 'EUR', '2026-06-01 09:00:00'),
            $row('invoice_issued', 'REVENUE', 0, 700, 'GBP', '2026-06-01 09:00:00'),
        ]);
        $t = \App\Core\Billing\ReadModels\PlatformBillingWidgetsReadService::timeseriesDataset('global', null, Carbon::parse('2026-05-31'), now());
        $this->assertSame('MULTI', $t['currency']);
        $this->assertSame(['EUR', 'GBP'], array_keys($t['by_currency']));
        $this->assertSame([1000, 50], $t['by_currency']['EUR']['cashflow_trend']['series']);
        $this->assertSame([300, 0], $t['by_currency']['GBP']['cashflow_trend']['series']);
        $this->assertSame([0, 700], $t['by_currency']['GBP']['revenue_trend']['series']);
        $this->assertSame([0, 0], $t['by_currency']['EUR']['revenue_trend']['series']);
    }

    /** ADR-969.3 — a suspension is a risk, not a loss ; a loss after it counts at its real date ; MRR movements add up */
    public function test_suspension_is_not_churn_and_mrr_movements_add_up(): void
    {
        Carbon::setTestNow('2026-04-01 00:00:00');
        $susp = $this->sub($this->company('susp'), 'active');
        $later = $this->sub($this->company('later'), 'active');
        $up = $this->sub($this->company('up'), 'active');
        $this->sub($this->company('same'), 'active');

        Carbon::setTestNow('2026-05-05 00:00:00');
        $susp->update(['status' => 'past_due']);
        $susp->update(['status' => 'suspended', 'is_current' => null]);
        $later->update(['status' => 'past_due']);
        Carbon::setTestNow('2026-05-20 00:00:00');
        SubscriptionLifecycle::because('dunning', fn () => $later->update(['status' => 'cancelled', 'is_current' => null])); // the loss, at its real date (not at the 1st failure)
        $big = $this->sub($up->company, 'active', 'business', ['is_current' => null]);
        Subscription::supersedeCurrent($up->company_id, $big->id, 'plan_change');
        $big->update(['is_current' => 1]);
        $this->sub($this->company('fresh'), 'active');

        $c = app(LifecycleMetricsReadService::class)->churn(Carbon::parse('2026-05-01'), Carbon::parse('2026-06-01'));
        $this->assertSame([4, 1, 1], [$c['initial_companies'], $c['churned_companies'], $c['suspended_at_to']], 'susp is still a (suspended) customer ; later is lost on the day of its cancellation');
        $m = $c['mrr_movements']['EUR'];
        $this->assertSame(['start_mrr_cents' => 4 * 2900, 'new_mrr_cents' => 2900, 'reactivation_mrr_cents' => 0, 'expansion_mrr_cents' => 7900 - 2900,
            'contraction_mrr_cents' => 0, 'churned_mrr_cents' => 2900, 'paused_mrr_cents' => 2900, 'end_mrr_cents' => 2900 + 7900 + 2900], $m);
        $this->assertSame($m['end_mrr_cents'], $m['start_mrr_cents'] + $m['new_mrr_cents'] + $m['reactivation_mrr_cents'] + $m['expansion_mrr_cents']
            - $m['contraction_mrr_cents'] - $m['churned_mrr_cents'] - $m['paused_mrr_cents']);
    }

    /** ADR-969.2 — the journal follows the business transaction : rollback leaves nothing, a repeated write is recorded once, dunning paths are journaled */
    public function test_transitions_are_transactional_idempotent_and_never_bypassed(): void
    {
        $s = $this->sub($this->company('tx'), 'active');
        $count = fn () => DB::table('subscription_lifecycle_events')->where('subscription_id', $s->id)->count();
        $before = $count();
        try {
            DB::transaction(function () use ($s) {
                $s->update(['status' => 'past_due']);
                throw new \RuntimeException('payment provider down');
            });
        } catch (\RuntimeException) {
        }
        $this->assertSame($before, $count(), 'a rolled back transition leaves no event');

        $a = Subscription::find($s->id);
        $b = Subscription::find($s->id);
        $a->update(['status' => 'past_due']);
        $b->update(['status' => 'past_due']); // a second worker that loaded the same state
        $this->assertSame($before + 1, $count(), 'one transition, one event');

        // the dunning recovery path (was a mass update, invisible to the journal)
        \App\Core\Billing\Dunning\DunningTransitioner::checkReactivation($s->company, $s->id);
        $this->assertSame('recovered', DB::table('subscription_lifecycle_events')->where('subscription_id', $s->id)->orderByDesc('id')->value('event'));
    }

    /**
     * ADR-969.5 — the DEV observation (23 open invoices past due, never overdue) reproduced on an isolated base with a
     * controlled clock and faked outputs : past due is counted from the due instant, overdue (dunning) only once the
     * scheduled run passes the grace period ; the journal records the subscription going past_due. Nothing is sent for real.
     */
    public function test_past_due_before_dunning_then_overdue_after_the_scheduled_run(): void
    {
        \Illuminate\Support\Facades\Mail::fake();
        \Illuminate\Support\Facades\Notification::fake();
        $c = $this->company('dun');
        $s = $this->sub($c, 'active');
        $inv = $this->invoice($c, ['subscription_id' => $s->id, 'amount' => 3480, 'amount_due' => 3480, 'due_at' => '2026-05-30 12:00:00']); // 2 days late, grace 3
        $rec = app(ReceivablesReadService::class);
        $this->assertSame(1, $rec->pastDue($c->id)->count(), 'past due from the due instant, whatever the dunning');
        \App\Core\Billing\DunningEngine::processOverdueInvoices();
        $this->assertSame('open', DB::table('invoices')->where('id', $inv)->value('status'), 'within the grace period : not in dunning yet');

        Carbon::setTestNow('2026-06-03 12:00:01'); // the next scheduled run, grace elapsed
        \App\Core\Billing\DunningEngine::processOverdueInvoices();
        $this->assertSame('overdue', DB::table('invoices')->where('id', $inv)->value('status'));
        $this->assertSame(3480, $rec->snapshot($c->id)['currencies']['EUR']['in_dunning_cents']);
        $this->assertSame('past_due', DB::table('subscription_lifecycle_events')->where('subscription_id', $s->id)->orderByDesc('id')->value('event'), 'journaled (was a mass update)');
    }
}
