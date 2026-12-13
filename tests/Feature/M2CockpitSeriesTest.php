<?php

namespace Tests\Feature;

use App\Core\Audit\AuditAction;
use App\Core\Billing\LedgerEntry;
use App\Core\Models\Company;
use App\Modules\Platform\LiveCockpit\Metrics\CockpitMetricRegistry;
use App\Modules\Platform\LiveCockpit\Metrics\CockpitSeries;
use App\Platform\Models\PlatformPermission;
use App\Platform\Models\PlatformRole;
use App\Platform\Models\PlatformUser;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Mission 2 (strict reproduction of the mock-up, ChatGPT D2) — the two real series of the Command Center's graph and
 * activity scenes : billing.collected_daily_30d (cash per local day, one currency, comparison with the 30 days before)
 * and users.logins_hourly_24h (successful company sign-ins per hour, counts only, an uncovered hour is null).
 */
class M2CockpitSeriesTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        Cache::flush();
        config(['billing.reporting_timezone' => 'Europe/Paris']);
        $this->company = Company::create(['name' => 'Co', 'slug' => 'co-'.Str::random(5), 'plan_key' => 'pro', 'jobdomain_key' => 'logistique']);
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        \Illuminate\Support\Carbon::setTestNow();
        parent::tearDown();
    }

    private function cash(int $cents, string $utc, string $currency = 'EUR', string $type = 'payment_received', string $account = 'CASH'): void
    {
        LedgerEntry::create(['company_id' => $this->company->id, 'entry_type' => $type, 'account_code' => $account, 'debit' => $cents, 'credit' => 0,
            'currency' => $currency, 'reference_type' => 'payment', 'reference_id' => random_int(1, 999999), 'correlation_id' => (string) Str::uuid(), 'recorded_at' => $utc]);
    }

    private function login(string $utc, string $action = AuditAction::LOGIN): void
    {
        DB::table('company_audit_logs')->insert(['id' => (string) Str::ulid(), 'company_id' => $this->company->id, 'actor_id' => 7, 'actor_type' => 'user',
            'action' => $action, 'severity' => 'info', 'ip_address' => '203.0.113.9', 'created_at' => $utc]);
    }

    private function operator(array $permissions): PlatformUser
    {
        $op = PlatformUser::create(['first_name' => 'Op', 'last_name' => 'Series', 'email' => Str::lower(Str::random(8)).'@platform.test', 'password' => 'P@ssw0rd!Strong']);
        $role = PlatformRole::create(['key' => 'r_'.Str::lower(Str::random(6)), 'name' => 'R '.Str::random(4)]);
        $role->permissions()->sync(PlatformPermission::whereIn('key', $permissions)->pluck('id')->all());
        $op->roles()->attach($role);

        return $op;
    }

    public function test_collected_daily_counts_each_payment_on_its_local_day_over_30_calendar_days(): void
    {
        $now = CarbonImmutable::parse('2026-12-13 10:00:00', 'UTC');
        $this->cash(1000, '2026-12-12 23:30:00');  // 00:30 on the 13th in Paris : today
        $this->cash(2500, '2026-12-12 10:00:00');  // the 12th
        $this->cash(700, '2026-11-14 09:00:00');   // day 1 of the window (14 Nov → 13 Dec)
        $this->cash(400, '2026-11-13 09:00:00');   // the day before : previous window
        $this->cash(999, '2026-12-12 11:00:00', 'EUR', 'invoice_issued', 'REVENUE'); // not cash

        $v = CockpitSeries::collectedDaily30d($now)['value'];

        $this->assertCount(30, $v['labels']);
        $this->assertSame('2026-11-14', $v['labels'][0]);
        $this->assertSame('2026-12-13', $v['labels'][29]);
        $this->assertSame(1000, $v['series'][29]);
        $this->assertSame(2500, $v['series'][28]);
        $this->assertSame(700, $v['series'][0]);
        $this->assertSame(4200, $v['total']);
        $this->assertSame(array_sum($v['series']), $v['total']);
        $this->assertSame(400, $v['previous_total']);
        $this->assertSame(950.0, $v['variation']);
        $this->assertSame('EUR', $v['currency']);
        $this->assertTrue($v['partial_last']);
    }

    public function test_no_variation_without_a_previous_total_and_zero_days_are_real_zeros(): void
    {
        $v = CockpitSeries::collectedDaily30d(CarbonImmutable::parse('2026-12-13 10:00:00', 'UTC'))['value'];

        $this->assertSame(array_fill(0, 30, 0), $v['series']);
        $this->assertNull($v['variation']);
        $this->assertSame('EUR', $v['currency']); // the platform currency, no payment yet
    }

    public function test_several_currencies_each_have_their_own_series_never_summed_nor_converted(): void
    {
        $this->cash(1000, now()->subDays(2)->toDateTimeString(), 'EUR');
        $this->cash(2500, now()->subDays(3)->toDateTimeString(), 'EUR');
        $this->cash(700, now()->subDays(3)->toDateTimeString(), 'USD');
        $this->cash(400, now()->subDays(40)->toDateTimeString(), 'USD'); // the window before : USD's own comparison

        $v = CockpitSeries::collectedDaily30d()['value'];

        // one series per currency (owner arbitration, option A) : its own total, its own comparison — never a sum
        $this->assertArrayNotHasKey('series', $v);
        $this->assertArrayNotHasKey('currency', $v);
        $this->assertSame(['EUR', 'USD'], array_keys($v['by_currency']));
        $this->assertCount(CockpitSeries::DAYS, $v['labels']);
        $this->assertSame(3500, $v['by_currency']['EUR']['total']);
        $this->assertSame(3500, array_sum($v['by_currency']['EUR']['series']));
        $this->assertNull($v['by_currency']['EUR']['variation']); // nothing the 30 days before in EUR
        $this->assertSame(700, $v['by_currency']['USD']['total']);
        $this->assertSame(400, $v['by_currency']['USD']['previous_total']);
        $this->assertSame(75.0, $v['by_currency']['USD']['variation']);
        $this->assertSame('USD', $v['by_currency']['USD']['currency']);
        $this->assertCount(CockpitSeries::DAYS, $v['by_currency']['USD']['series']);
    }

    public function test_logins_hourly_counts_successful_sign_ins_only_and_leaves_uncovered_hours_null(): void
    {
        $now = CarbonImmutable::parse('2026-12-13 10:20:00', 'UTC');
        $this->login('2026-12-13 05:10:00');          // the first sign-in ever recorded : coverage starts at 05:00
        $this->login('2026-12-13 10:05:00');
        $this->login('2026-12-13 10:15:00');
        $this->login('2026-12-13 09:59:59');
        $this->login('2026-12-13 08:00:00', AuditAction::LOGIN_FAILED); // a failure is not a connection

        $v = CockpitSeries::loginsHourly24h($now)['value'];

        $this->assertCount(24, $v['series']);
        $this->assertSame('2026-12-13T11:00', $v['labels'][23]); // 10:00 UTC = 11:00 in Paris
        $this->assertSame(2, $v['series'][23]);
        $this->assertSame(1, $v['series'][22]);
        $this->assertSame(0, $v['series'][21]);          // 08:00 UTC : covered, a real zero
        $this->assertSame(1, $v['series'][18]);          // 05:00 UTC
        $this->assertNull($v['series'][17]);             // before the first record : not measured
        $this->assertSame(['labels', 'series', 'timezone'], array_keys($v)); // counts only, no identifier
    }

    public function test_the_series_are_registered_guarded_and_served_without_identifiers(): void
    {
        $this->login(now()->subHour()->toDateTimeString());
        $this->cash(4900, now()->subDay()->toDateTimeString());
        $all = app(CockpitMetricRegistry::class)->all();

        $this->assertSame('view_billing', $all['billing.collected_daily_30d']->permission);
        $this->assertSame('view_usage_monitoring', $all['users.logins_hourly_24h']->permission);

        $billing = $this->operator(['view_live_cockpit', 'view_billing']);
        $values = collect($this->actingAs($billing, 'platform')->getJson('/api/platform/cockpit/metrics?'.http_build_query(['keys' => ['billing.collected_daily_30d', 'users.logins_hourly_24h']]))
            ->assertOk()->json('metrics'))->keyBy('key');
        $this->assertSame(4900, $values['billing.collected_daily_30d']['value']['total']);
        $this->assertArrayNotHasKey('users.logins_hourly_24h', $values->all(), 'not permitted : absent');

        $usage = $this->operator(['view_live_cockpit', 'view_usage_monitoring']);
        $body = $this->actingAs($usage, 'platform')->getJson('/api/platform/cockpit/metrics?'.http_build_query(['keys' => ['users.logins_hourly_24h']]))->assertOk();
        $this->assertSame(1, array_sum(array_filter($body->json('metrics.0.value.series'), 'is_int')));
        $this->assertStringNotContainsString('203.0.113.9', $body->getContent());
    }
}
