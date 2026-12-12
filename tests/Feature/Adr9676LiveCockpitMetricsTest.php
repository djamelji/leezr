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
        // ChatGPT LC-1 review : a calculation bug is never an estimate
        foreach (['trials.in_progress', 'subscriptions.churn_30d', 'trials.conversion_rate', 'billing.unpaid', 'billing.collected_month', 'users.human_presence'] as $k) {
            $this->assertSame('unavailable', $metrics[$k]->quality, $k);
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

        foreach (['billing.unpaid', 'trials.in_progress', 'subscriptions.churn_30d', 'users.human_presence'] as $k) {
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

        $v = $this->values($op, ['billing.collected_30d', 'billing.invoiced_30d', 'billing.collected_month']);
        $this->assertSame(['EUR' => 3000], $v['billing.collected_30d']['by_currency']);
        $this->assertSame(['EUR' => 2500], $v['billing.invoiced_30d']['by_currency']);
        $this->assertSame('rolling_30d', $v['billing.collected_30d']['period'], 'never presented as this month');
        $this->assertSame('unavailable', $v['billing.collected_month']['quality']);

        $this->ledger('payment_received', 'CASH', 700, 0, 'USD');
        Cache::flush();
        $v = $this->values($op, ['billing.collected_30d', 'billing.invoiced_30d']);
        $this->assertSame('unavailable', $v['billing.collected_30d']['quality'], 'the source returns one amount for every currency : no sum');
        $this->assertSame('multi_currency_not_split', $v['billing.collected_30d']['reason']);
        $this->assertSame(['EUR' => 2500], $v['billing.invoiced_30d']['by_currency'], 'a per-currency source stays exact');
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
