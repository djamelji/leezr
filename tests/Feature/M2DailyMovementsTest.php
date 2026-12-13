<?php

namespace Tests\Feature;

use App\Core\Audit\AuditAction;
use App\Core\Billing\Subscription;
use App\Core\Markets\Market;
use App\Core\Models\Company;
use App\Platform\Models\PlatformPermission;
use App\Platform\Models\PlatformRole;
use App\Platform\Models\PlatformUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * ChatGPT closing mandate, lot 2 — the day's movements under the stock counters : an EVENT count by kind (created,
 * activated, suspended, signed up, subscribed), from canonical sources only, from midnight in the reporting time zone ;
 * an unreadable source says nothing (never a zero).
 */
class M2DailyMovementsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        Market::create(['key' => 'FR', 'name' => 'France', 'currency' => 'EUR', 'locale' => 'fr-FR', 'timezone' => 'Europe/Paris', 'is_default' => true,
            'vat_rate_bps' => 2000, 'dial_code' => '+33', 'flag_code' => 'fr', 'flag_svg' => '']);
        Cache::flush();
    }

    private function operator(): PlatformUser
    {
        $op = PlatformUser::create(['first_name' => 'Op', 'last_name' => 'Lc', 'email' => Str::lower(Str::random(8)).'@platform.test', 'password' => 'P@ssw0rd!Strong']);
        $role = PlatformRole::create(['key' => 'r_'.Str::lower(Str::random(6)), 'name' => 'R '.Str::random(4)]);
        $role->permissions()->sync(PlatformPermission::whereIn('key', ['view_live_cockpit', 'view_companies', 'view_billing', 'view_company_users'])->pluck('id')->all());
        $op->roles()->attach($role);

        return $op;
    }

    private function today(PlatformUser $op, array $keys, bool $fresh = true): array
    {
        if ($fresh) {
            Cache::flush();
        }

        return collect($this->actingAs($op, 'platform')->getJson('/api/platform/cockpit/metrics?'.http_build_query(['keys' => $keys]))->assertOk()->json('metrics'))
            ->mapWithKeys(fn ($m) => [$m['key'] => $m['today'] ? array_diff_key($m['today'], ['day' => 1]) : null])->all();
    }

    private function company(string $slug, string $status, string $createdAt): Company
    {
        $c = Company::create(['name' => $slug, 'slug' => $slug, 'plan_key' => 'pro', 'jobdomain_key' => 'logistique', 'status' => $status]);
        $c->forceFill(['created_at' => $createdAt])->saveQuietly();

        return $c;
    }

    private function audit(string $action, Company $c, string $at): void
    {
        DB::table('platform_audit_logs')->insert(['id' => (string) Str::ulid(), 'actor_type' => 'admin', 'action' => $action, 'target_type' => 'company',
            'target_id' => (string) $c->id, 'severity' => 'info', 'created_at' => $at]);
    }

    public function test_each_counter_says_what_happened_today_by_kind_never_a_net_variation(): void
    {
        $this->travelTo('2026-12-14 10:00:00'); // 11:00 in Paris
        $op = $this->operator();

        $this->company('old-active', 'active', '2026-12-10 09:00:00');
        $suspendedToday = $this->company('old-suspended', 'suspended', '2026-12-10 09:00:00');
        $this->audit(AuditAction::COMPANY_SUSPENDED, $suspendedToday, '2026-12-14 08:00:00');
        $reactivated = $this->company('old-reactivated', 'active', '2026-12-10 09:00:00');
        $this->audit(AuditAction::COMPANY_REACTIVATED, $reactivated, '2026-12-14 08:30:00');
        $this->company('new-a', 'active', '2026-12-14 07:00:00');
        $newThenSuspended = $this->company('new-b', 'suspended', '2026-12-14 07:30:00');
        $this->audit(AuditAction::COMPANY_SUSPENDED, $newThenSuspended, '2026-12-14 09:00:00');
        // suspended YESTERDAY, still suspended : not a suspension of today
        $yesterday = $this->company('old-suspended-yesterday', 'suspended', '2026-12-10 09:00:00');
        $this->audit(AuditAction::COMPANY_SUSPENDED, $yesterday, '2026-12-13 12:00:00');

        $t = $this->today($op, ['companies.total', 'companies.active', 'companies.suspended', 'companies.new_7d']);

        $this->assertSame(['count' => 2, 'kind' => 'created'], $t['companies.total']);
        $this->assertSame(['count' => 2, 'kind' => 'created'], $t['companies.new_7d']);
        // active NOW and became so today : the reactivated one and the new active one (not the new one suspended since)
        $this->assertSame(['count' => 2, 'kind' => 'activated'], $t['companies.active']);
        // suspended NOW and suspended today
        $this->assertSame(['count' => 2, 'kind' => 'suspended'], $t['companies.suspended']);
    }

    public function test_today_starts_at_midnight_in_the_reporting_time_zone(): void
    {
        $this->travelTo('2026-12-13 23:30:00'); // 00:30 on the 14th in Paris
        $op = $this->operator();
        $this->company('before-midnight-paris', 'active', '2026-12-13 22:50:00'); // 23:50 on the 13th in Paris
        $this->company('after-midnight-paris', 'active', '2026-12-13 23:10:00'); // 00:10 on the 14th in Paris

        $this->assertSame(['count' => 1, 'kind' => 'created'], $this->today($op, ['companies.total'])['companies.total']);
    }

    public function test_new_paying_subscriptions_come_from_the_lifecycle_journal_and_an_unreadable_source_says_nothing(): void
    {
        $op = $this->operator();
        $c = $this->company('payer', 'active', now()->subDays(3)->toDateTimeString());
        $sub = Subscription::create(['company_id' => $c->id, 'plan_key' => 'pro', 'interval' => 'monthly', 'status' => 'pending', 'provider' => 'internal',
            'is_current' => true, 'current_period_start' => now(), 'current_period_end' => now()->addMonth()]);
        $sub->update(['status' => 'active']); // journal : « activated »

        $this->assertSame(['count' => 1, 'kind' => 'subscribed'], $this->today($op, ['subscriptions.active'])['subscriptions.active']);

        Schema::drop('subscription_lifecycle_events');
        $this->assertNull($this->today($op, ['subscriptions.active'])['subscriptions.active']);
    }

    public function test_at_midnight_in_the_reporting_zone_yesterday_s_movements_are_never_shown_as_today_s(): void
    {
        $this->travelTo('2026-12-13 22:59:30'); // 23:59:30 in Paris
        $op = $this->operator();
        $this->company('late-evening', 'active', '2026-12-13 22:40:00');
        $this->assertSame(['count' => 1, 'kind' => 'created'], $this->today($op, ['companies.total'])['companies.total']);

        // forty seconds later it is the 14th in Paris : the value of the 13th, still cached, says nothing (not « +1 »)
        $this->travelTo('2026-12-13 23:00:10');
        $this->assertNull($this->today($op, ['companies.total'], false)['companies.total']);
    }

    public function test_terminations_are_counted_apart_from_abandoned_trials(): void
    {
        $c = $this->company('leaver', 'active', now()->subDays(3)->toDateTimeString());
        $sub = Subscription::create(['company_id' => $c->id, 'plan_key' => 'pro', 'interval' => 'monthly', 'status' => 'active', 'provider' => 'internal',
            'is_current' => true, 'current_period_start' => now(), 'current_period_end' => now()->addMonth()]);
        $sub->update(['status' => 'cancelled']);
        // a trial abandoned is not a termination
        $trial = Subscription::create(['company_id' => $c->id, 'plan_key' => 'pro', 'interval' => 'monthly', 'status' => 'trialing', 'provider' => 'internal',
            'is_current' => null, 'current_period_start' => now(), 'current_period_end' => now()->addMonth()]);
        $trial->update(['status' => 'cancelled']);
        Cache::flush();

        $this->assertSame(1, \App\Modules\Platform\LiveCockpit\Metrics\CockpitDailyMovements::of('cancelled')['count']);
    }
}
