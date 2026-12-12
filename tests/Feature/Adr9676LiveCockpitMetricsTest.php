<?php

namespace Tests\Feature;

use App\Core\Billing\BillingMetricsCalculationService;
use App\Core\Billing\LedgerEntry;
use App\Core\Devices\DeviceAvailability;
use App\Core\Models\Company;
use App\Modules\Platform\Devices\DevicePresenceFilter;
use App\Modules\Platform\LiveCockpit\Metrics\CockpitMetric;
use App\Modules\Platform\LiveCockpit\Metrics\CockpitMetricCache;
use App\Modules\Platform\LiveCockpit\Metrics\CockpitMetricRegistry;
use App\Platform\Models\PlatformPermission;
use App\Platform\Models\PlatformRole;
use App\Platform\Models\PlatformUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * ADR-967.6 (LC-1) — the Live Cockpit metric registry : definitions, double permission filter (catalog and values),
 * no fictitious zero, no sum across currencies, values identical to their canonical source, cache freshness.
 */
class Adr9676LiveCockpitMetricsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        Cache::flush();
    }

    private function operator(array $permissions): PlatformUser
    {
        $op = PlatformUser::create(['first_name' => 'Op'.Str::random(3), 'last_name' => 'Lc', 'email' => Str::lower(Str::random(8)).'@platform.test', 'password' => 'P@ssw0rd!Strong']);
        $role = PlatformRole::create(['key' => 'r_'.Str::lower(Str::random(6)), 'name' => 'R '.Str::random(4)]);
        $role->permissions()->sync(PlatformPermission::whereIn('key', $permissions)->pluck('id')->all());
        $op->roles()->attach($role);

        return $op;
    }

    private function values(PlatformUser $op, array $keys = []): array
    {
        $q = $keys ? '?'.http_build_query(['keys' => $keys]) : '';

        return collect($this->actingAs($op, 'platform')->getJson('/api/platform/cockpit/metrics'.$q)->assertOk()->json('metrics'))->keyBy('key')->all();
    }

    private function ledger(string $type, string $account, float $debit, float $credit, string $currency, int $daysAgo = 2): void
    {
        $company = Company::first() ?? Company::create(['name' => 'Co', 'slug' => 'co-'.Str::random(4), 'plan_key' => 'pro', 'jobdomain_key' => 'logistique']);
        LedgerEntry::create(['company_id' => $company->id, 'entry_type' => $type, 'account_code' => $account, 'debit' => $debit, 'credit' => $credit,
            'currency' => $currency, 'reference_type' => 'payment', 'reference_id' => random_int(1, 99999), 'correlation_id' => (string) Str::uuid(), 'recorded_at' => now()->subDays($daysAgo)]);
    }

    public function test_every_metric_is_fully_declared_translated_and_guarded_by_an_existing_permission(): void
    {
        $permissions = PlatformPermission::pluck('key')->all();
        $locales = ['fr' => json_decode(file_get_contents(resource_path('js/plugins/i18n/locales/fr.json')), true), 'en' => json_decode(file_get_contents(resource_path('js/plugins/i18n/locales/en.json')), true)];
        $metrics = app(CockpitMetricRegistry::class)->all();
        $this->assertGreaterThanOrEqual(40, count($metrics));

        foreach ($metrics as $key => $m) {
            $this->assertContains($m->family, ['commercial', 'finance', 'activity', 'technical'], $key);
            $this->assertContains($m->quality, CockpitMetric::QUALITIES, $key);
            $this->assertContains($m->unit, ['count', 'money', 'ratio', 'state', 'series', 'breakdown'], $key);
            $this->assertContains($m->permission, $permissions, "$key : its source permission must exist");
            $this->assertNotSame('view_live_cockpit', $m->permission, "$key : the cockpit access never grants the data");
            $this->assertSame('cockpit.metric.'.$key, $m->capability());
            if ($m->quality === 'unavailable') {
                $this->assertNull($m->resolve, "$key : declared unavailable, nothing is computed");
                $this->assertNotNull($m->reason, "$key : an unavailable metric always says why");
            }
            if ($m->quality === 'estimated') {
                $this->assertNotNull($m->reason, "$key : an estimate is always documented");
            }
            foreach ($locales as $lang => $l) {
                // vue-i18n reads a dot as nesting : liveCockpit.metrics.billing.mrr.label
                $entry = data_get($l, 'liveCockpit.metrics.'.$key);
                $this->assertNotEmpty($entry['label'] ?? null, "$lang label $key");
                $this->assertNotEmpty($entry['definition'] ?? null, "$lang definition $key");
                $this->assertNotEmpty($l['liveCockpit']['period'][$m->period] ?? null, "$lang period {$m->period}");
                if ($m->reason) {
                    $this->assertNotEmpty($l['liveCockpit']['reasons'][$m->reason] ?? null, "$lang reason {$m->reason}");
                }
            }
        }
        // ChatGPT LC-1 review : a calculation bug is never an estimate — what Billing has not fixed stays unavailable
        foreach (['users.human_presence', 'billing.wallet_total'] as $k) {
            $this->assertSame('unavailable', $metrics[$k]->quality, $k);
        }
        // LC-1.1 : requalified once Billing published its canonical definitions (ADR-968.2-968.9)
        foreach (['trials.in_progress', 'subscriptions.churn_30d', 'trials.conversion_rate', 'billing.unpaid', 'billing.collected_month', 'billing.receivables'] as $k) {
            $this->assertSame('canonical', $metrics[$k]->quality, $k);
        }
    }

    public function test_double_filter_applies_to_catalog_and_values_and_an_unauthorised_metric_is_never_computed(): void
    {
        $this->actingAs($this->operator(['view_companies', 'view_billing']), 'platform')->getJson('/api/platform/cockpit/metrics/catalog')->assertForbidden();
        $this->actingAs($this->operator(['view_companies', 'view_billing']), 'platform')->getJson('/api/platform/cockpit/metrics')->assertForbidden();

        $bare = $this->operator(['view_live_cockpit']);
        $this->assertSame([], $this->actingAs($bare, 'platform')->getJson('/api/platform/cockpit/metrics/catalog')->assertOk()->json('metrics'));
        $this->assertSame([], $this->values($bare));

        // Commercial operator : companies yes, finance never — not even computed when asked explicitly
        $this->app->instance(BillingMetricsCalculationService::class, new class extends BillingMetricsCalculationService
        {
            public function recurringPortfolio(): array
            {
                throw new \LogicException('an unauthorised metric must never be computed');
            }
        });
        $sales = $this->operator(['view_live_cockpit', 'view_companies']);
        $catalog = collect($this->actingAs($sales, 'platform')->getJson('/api/platform/cockpit/metrics/catalog')->json('metrics'));
        $this->assertSame(['view_companies'], $catalog->pluck('permission')->unique()->values()->all());
        $values = $this->values($sales, ['companies.total', 'billing.mrr', 'companies.paying', 'does.not.exist']);
        $this->assertSame(['companies.total'], array_keys($values), 'not permitted or unknown : silently absent');
    }

    public function test_values_equal_their_source_never_a_fictitious_zero_and_never_a_sum_across_currencies(): void
    {
        $op = $this->operator(['view_live_cockpit', 'view_companies', 'view_billing', 'view_usage_monitoring']);
        Company::create(['name' => 'A', 'slug' => 'a-co', 'plan_key' => 'pro', 'jobdomain_key' => 'logistique', 'status' => 'active']);
        Company::create(['name' => 'B', 'slug' => 'b-co', 'plan_key' => 'pro', 'jobdomain_key' => 'logistique', 'status' => 'suspended']);

        $this->app->instance(BillingMetricsCalculationService::class, new class extends BillingMetricsCalculationService
        {
            public function recurringPortfolio(): array
            {
                return ['by_currency' => ['EUR' => 120000, 'USD' => 5000], 'active_subscriptions' => 3, 'past_due_subscriptions' => 1, 'mrr' => 125000,
                    'companies' => [1 => ['status' => 'active', 'monthly' => 100000], 2 => ['status' => 'active', 'monthly' => 0], 3 => ['status' => 'past_due', 'monthly' => 25000]]];
            }
        });
        $v = $this->values($op);

        $this->assertSame(2, $v['companies.total']['value']);
        $this->assertSame(['active' => 1, 'suspended' => 1], $v['companies.by_status']['value']);
        $this->assertSame(1, $v['companies.paying']['value'], 'active with a monthly amount ; free and past_due are not paying');
        $this->assertSame(['EUR' => 120000, 'USD' => 5000], $v['billing.mrr']['by_currency']);
        $this->assertNull($v['billing.mrr']['value'], 'the multi-currency scalar of the source is never exposed');
        $this->assertSame(['EUR' => 1440000, 'USD' => 60000], $v['billing.arr']['by_currency']);
        $this->assertSame('unavailable', $v['billing.mrr_history']['quality']);
        $this->assertSame('multi_currency_not_split', $v['billing.mrr_history']['reason']);

        foreach (['users.human_presence', 'billing.wallet_total'] as $k) {
            if (isset($v[$k])) {
                $this->assertSame('unavailable', $v[$k]['quality'], $k);
                $this->assertNull($v[$k]['value'], "$k : null, never 0");
                $this->assertNull($v[$k]['by_currency'], $k);
            }
        }
    }

    public function test_ledger_amounts_follow_the_billing_read_models_per_currency(): void
    {
        $op = $this->operator(['view_live_cockpit', 'view_billing']);
        $this->ledger('payment_received', 'CASH', 3000, 0, 'EUR');
        $this->ledger('payment_received', 'CASH', 2000, 0, 'EUR', 40); // outside the 30-day window
        $this->ledger('invoice_issued', 'REVENUE', 0, 2500, 'EUR');

        $v = $this->values($op, ['billing.collected_30d', 'billing.invoiced_30d']);
        $this->assertSame(['EUR' => 3000], $v['billing.collected_30d']['by_currency']);
        $this->assertSame(['EUR' => 2500], $v['billing.invoiced_30d']['by_currency']);
        $this->assertSame('rolling_30d', $v['billing.collected_30d']['period'], 'never presented as this month');

        $this->ledger('payment_received', 'CASH', 700, 0, 'USD');
        $this->ledger('refund_issued', 'REFUND', 150, 0, 'USD');
        Cache::flush();
        $v = $this->values($op, ['billing.collected_30d', 'billing.invoiced_30d', 'billing.refunds_30d']);
        $this->assertSame('canonical', $v['billing.collected_30d']['quality'], 'ADR-968.9 : the source now splits currencies');
        $this->assertSame(['EUR' => 3000, 'USD' => 700], $v['billing.collected_30d']['by_currency'], 'per currency, never summed');
        $this->assertSame(150, $v['billing.refunds_30d']['by_currency']['USD']);
        $this->assertSame(['EUR' => 2500], $v['billing.invoiced_30d']['by_currency'], 'a per-currency source stays exact');
    }

    /** LC-1.1 — the month to date starts on the 1st in the Billing reporting time zone, never 30 rolling days */
    public function test_collected_this_month_is_a_calendar_period_in_the_reporting_time_zone(): void
    {
        \Illuminate\Support\Carbon::setTestNow('2026-06-10 12:00:00');
        config(['billing.reporting_timezone' => 'Europe/Paris']);
        $op = $this->operator(['view_live_cockpit', 'view_billing']);
        $company = Company::create(['name' => 'Co', 'slug' => 'co-mtd', 'plan_key' => 'pro', 'jobdomain_key' => 'logistique']);
        foreach ([['2026-06-01 00:30:00', 1100], ['2026-05-31 21:30:00', 2200], ['2026-05-31 22:30:00', 4400]] as [$at, $cents]) {
            // 2026-05-31 22:30 UTC is 2026-06-01 00:30 in Paris : this month ; 21:30 UTC is still May in Paris
            LedgerEntry::create(['company_id' => $company->id, 'entry_type' => 'payment_received', 'account_code' => 'CASH', 'debit' => $cents, 'credit' => 0,
                'currency' => 'EUR', 'reference_type' => 'payment', 'reference_id' => random_int(1, 99999), 'correlation_id' => (string) Str::uuid(), 'recorded_at' => $at]);
        }
        $v = $this->values($op, ['billing.collected_month', 'billing.collected_30d']);
        $expected = (int) array_sum(\App\Core\Billing\ReadModels\PlatformBillingWidgetsReadService::timeseriesDataset('global', null,
            \App\Modules\Dashboard\PeriodParser::parse('mtd'), now())['by_currency']['EUR']['cashflow_trend']['series']);
        $this->assertSame('month_to_date', $v['billing.collected_month']['period']);
        $this->assertSame(['EUR' => $expected], $v['billing.collected_month']['by_currency'], 'equal to the canonical source');
        $this->assertSame(['EUR' => 7700], $v['billing.collected_30d']['by_currency']);
        \Illuminate\Support\Carbon::setTestNow();
    }

    /** LC-1.1 — receivables and unpaid from the single source of claims (invoices), not the ledger AR */
    public function test_receivables_and_unpaid_come_from_the_canonical_claims_snapshot(): void
    {
        $op = $this->operator(['view_live_cockpit', 'view_billing']);
        $company = Company::create(['name' => 'Co', 'slug' => 'co-ar', 'plan_key' => 'pro', 'jobdomain_key' => 'logistique']);
        $inv = fn (array $a) => \Illuminate\Support\Facades\DB::table('invoices')->insert(array_merge(['company_id' => $company->id, 'number' => 'INV-'.uniqid(),
            'amount' => 0, 'subtotal' => 0, 'tax_amount' => 0, 'amount_due' => 0, 'currency' => 'EUR', 'status' => 'open', 'finalized_at' => now(),
            'created_at' => now(), 'updated_at' => now()], $a));
        $inv(['amount' => 1000, 'amount_due' => 1000, 'due_at' => now()->addDays(10)]);                       // not due
        $inv(['amount' => 2500, 'amount_due' => 2500, 'due_at' => now()->subDays(3)]);                        // past due
        $inv(['amount' => 900, 'amount_due' => 900, 'status' => 'void', 'voided_at' => now(), 'due_at' => now()->subDays(9)]); // void : never
        $inv(['amount' => 1500, 'amount_due' => 1500, 'currency' => 'GBP', 'status' => 'overdue', 'due_at' => now()->subDays(40)]);
        $this->ledger('invoice_issued', 'AR', 99999, 0, 'EUR'); // a ledger AR that disagrees : never read

        $v = $this->values($op, ['billing.receivables', 'billing.unpaid']);
        $snap = app(\App\Core\Billing\ReadModels\ReceivablesReadService::class)->snapshot()['currencies'];
        $this->assertSame(['EUR' => 3500, 'GBP' => 1500], $v['billing.receivables']['by_currency']);
        $this->assertSame(['EUR' => $snap['EUR']['outstanding_cents'], 'GBP' => $snap['GBP']['outstanding_cents']], $v['billing.receivables']['by_currency']);
        $this->assertSame(['EUR' => 2500, 'GBP' => 1500], $v['billing.unpaid']['by_currency']);
        $this->assertSame('money', $v['billing.unpaid']['unit']);
    }

    /** LC-1.1 — trials and lifecycle ratios follow Billing ; a partial journal is said (exact over its coverage), no population is not 0 */
    public function test_trials_and_lifecycle_ratios_follow_billing_and_say_when_they_are_partial_or_empty(): void
    {
        $op = $this->operator(['view_live_cockpit', 'view_billing']);
        $mk = fn (string $slug) => Company::create(['name' => $slug, 'slug' => $slug, 'plan_key' => 'pro', 'jobdomain_key' => 'logistique', 'status' => 'active']);
        foreach ([['run', now()->addDays(3)], ['far', now()->addDays(20)], ['late', now()->subDay()]] as [$slug, $end]) {
            \App\Core\Billing\Subscription::create(['company_id' => $mk($slug)->id, 'plan_key' => 'pro', 'interval' => 'monthly', 'status' => 'trialing', 'is_current' => 1,
                'current_period_start' => now(), 'current_period_end' => now()->addMonth(), 'trial_ends_at' => $end]);
        }
        $v = $this->values($op, ['trials.in_progress', 'trials.ending_7d', 'subscriptions.churn_30d', 'trials.conversion_rate']);
        $w = (new \App\Modules\Dashboard\Widgets\PlatformTrialsEndingWidget)->resolve([]);
        $this->assertSame([2, 1], [$v['trials.in_progress']['value'], $v['trials.ending_7d']['value']], 'an ended trial is never in progress');
        $this->assertSame([$w['total'], $w['ending_7d']], [$v['trials.in_progress']['value'], $v['trials.ending_7d']['value']]);

        $churn = app(\App\Core\Billing\ReadModels\LifecycleMetricsReadService::class)->churn(now()->subDays(30), now());
        foreach (['subscriptions.churn_30d' => $churn['customer_rate'], 'trials.conversion_rate' => null] as $k => $source) {
            if ($v[$k]['value'] === null) {
                $this->assertSame('unavailable', $v[$k]['quality'], "$k : nothing measurable is not 0");
                $this->assertSame('no_measurable_population', $v[$k]['reason']);
            } else {
                $this->assertContains($v[$k]['quality'], ['canonical', 'estimated'], $k);
            }
        }
        $this->assertSame($churn['customer_rate'], $v['subscriptions.churn_30d']['value']);
        if (! $churn['history_complete'] && $churn['customer_rate'] !== null) {
            $this->assertSame(['canonical', 'lifecycle_history_partial'], [$v['subscriptions.churn_30d']['quality'], $v['subscriptions.churn_30d']['reason']], 'coverage is said, not turned into an estimate');
        }
    }

    public function test_cache_keeps_the_real_computation_instant_serves_stale_honestly_and_is_invalidated_per_metric(): void
    {
        $calls = 0;
        $m = new CockpitMetric('test.metric', 'technical', 'count', 'instant', 'canonical', 'view_alerts', 'test', 60, function () use (&$calls) {
            $calls++;

            return ['value' => $calls];
        });
        $cache = app(CockpitMetricCache::class);

        $first = $cache->read($m);
        $this->travel(30)->seconds();
        $again = $cache->read($m);
        $this->assertSame([1, 1, 'fresh'], [$first['value'], $again['value'], $again['freshness']]);
        $this->assertSame($first['as_of'], $again['as_of'], 'a cache read never resets as_of');

        $this->travel(40)->seconds();                         // past the TTL, another request is recomputing
        $lock = Cache::lock('cockpit:metric:test.metric:compute', 30);
        $lock->get();
        $stale = $cache->read($m);
        $this->assertSame([1, 'stale'], [$stale['value'], $stale['freshness']]);
        $lock->release();
        $this->assertSame([2, 'fresh'], [($r = $cache->read($m))['value'], $r['freshness']]);
        $this->assertSame(2, $calls, 'one computation at a time');

        $cache->forget('test.metric');                         // LC-2 : a business event refreshes the metric at once
        $this->assertSame(3, $cache->read($m)['value']);

        $broken = new CockpitMetric('test.broken', 'technical', 'count', 'instant', 'canonical', 'view_alerts', 'test', 60, fn () => throw new \RuntimeException('source down'));
        $err = $cache->read($broken);
        $this->assertTrue($err['error']);
        $this->assertNull($err['value'], 'an error is never a 0');
        $this->assertNull(Cache::get('cockpit:metric:test.broken'), 'an error is never cached');
    }

    public function test_device_presence_is_not_measured_while_the_supervision_is_unreliable(): void
    {
        $op = $this->operator(['view_live_cockpit', 'view_devices']);
        Cache::put('devices:availability:grace_until', now()->addMinutes(5)->getTimestamp(), 600);
        $this->assertFalse(DeviceAvailability::supervisionReliable());

        $summary = DevicePresenceFilter::summary();
        $this->assertSame([null, null, null, false], [$summary['online'], $summary['unstable'], $summary['offline'], $summary['reliable']]);
        $v = $this->values($op, ['devices.online', 'devices.suspended']);
        $this->assertSame(['unavailable', 'device_supervision_unreliable', null], [$v['devices.online']['quality'], $v['devices.online']['reason'], $v['devices.online']['value']]);
        $this->assertSame(['canonical', 0], [$v['devices.suspended']['quality'], $v['devices.suspended']['value']], 'statuses stay exact');
    }

    public function test_the_api_limits_the_number_of_metrics_and_the_module_can_be_switched_off(): void
    {
        $op = $this->operator(['view_live_cockpit', 'view_companies']);
        $this->actingAs($op, 'platform')->getJson('/api/platform/cockpit/metrics?'.http_build_query(['keys' => array_map(fn ($i) => "k$i", range(1, 51))]))->assertStatus(422);
        $this->assertStringContainsString('no-store', $this->actingAs($op, 'platform')->getJson('/api/platform/cockpit/metrics')->assertOk()->headers->get('Cache-Control'));

        \App\Core\Modules\PlatformModule::where('key', 'platform.live_cockpit')->update(['is_enabled_globally' => false]);
        $this->assertContains($this->actingAs($op, 'platform')->getJson('/api/platform/cockpit/metrics')->status(), [403, 404]);
    }
}
