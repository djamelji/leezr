<?php

namespace Tests\Feature;

use App\Core\Billing\Invoice;
use App\Core\Billing\PlatformBillingPolicy;
use App\Core\Billing\Subscription;
use App\Core\Models\Company;
use App\Core\Models\User;
use App\Modules\Platform\Plans\UseCases\MigrateSubscriptionPriceUseCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * ADR-962.88 (billing audit lot 3C) — collective tariff migration : unconfirmed / concurrent / non-current excluded with
 * their reason, an increase waits for the commercial notice and its notification, the first eligible renewal applies
 * it, a cancellation before it applies, everything audited and idempotent.
 */
class Adr96288CollectiveTariffMigrationTest extends TestCase
{
    use RefreshDatabase;

    private MigrateSubscriptionPriceUseCase $uc;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        \App\Core\Markets\MarketRegistry::sync();
        \App\Core\Plans\PlanRegistry::sync();
        Notification::fake();
        Carbon::setTestNow('2026-12-11 10:00:00');
        $this->uc = app(MigrateSubscriptionPriceUseCase::class);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function sub(string $slug, int $cents = 2900, string $source = 'subscribed', array $attrs = []): Subscription
    {
        $c = Company::create(['name' => $slug, 'slug' => $slug, 'market_key' => 'FR', 'address_country_code' => 'FR', 'plan_key' => 'pro', 'jobdomain_key' => 'logistique']);
        $owner = User::factory()->create();
        $c->memberships()->create(['user_id' => $owner->id, 'role' => 'owner']);

        $id = DB::table('subscriptions')->insertGetId(array_merge([
            'company_id' => $c->id, 'plan_key' => 'pro', 'interval' => 'monthly', 'status' => 'active', 'is_current' => 1, 'provider' => 'internal',
            'current_period_start' => '2026-12-01 00:00:00', 'current_period_end' => '2027-01-01 00:00:00',
            'plan_price_cents' => $cents, 'plan_price_source' => $source, 'created_at' => '2026-11-01 00:00:00', 'updated_at' => now(),
        ], $attrs));

        return Subscription::find($id);
    }

    public function test_the_preview_excludes_with_reasons_and_dates_the_increase_after_the_notice(): void
    {
        $ok = $this->sub('co-ok');
        $unconfirmed = $this->sub('co-unconfirmed', 2900, 'provisional', ['created_at' => '2026-09-01 00:00:00']);
        \App\Core\Plans\Plan::where('key', 'pro')->update(['updated_at' => now()]);
        $ended = $this->sub('co-ended', 2900, 'subscribed', ['is_current' => null, 'status' => 'cancelled']);
        $target = $this->sub('co-target', 3900);

        $p = $this->uc->preview([$ok->id, $unconfirmed->id, $ended->id, $target->id], 3900);

        $this->assertCount(1, $p['lines']);
        $this->assertSame(1000, $p['lines'][0]['delta_cents']);
        $this->assertSame('2027-01-10', $p['lines'][0]['effective_at'], 'today + 30 days of notice');
        $this->assertSame('2027-02-01', $p['lines'][0]['first_applied_on'], 'the 01/01 renewal is inside the notice : 01/02');
        $this->assertSame(['price_not_confirmed' => 1, 'not_current' => 1, 'already_at_target' => 1], $p['excluded_by_reason']);
        $this->assertFalse($p['immediate_allowed'], 'an increase is never immediate');
        $this->assertSame(30, $p['notice_days']);
        $this->assertDatabaseMissing('platform_audit_logs', ['action' => 'subscription.price_migration_scheduled']);
    }

    public function test_the_notice_is_a_platform_setting(): void
    {
        PlatformBillingPolicy::instance()->update(['price_change_notice_days' => 45]);
        $p = $this->uc->preview([$this->sub('co-45')->id], 3900);
        $this->assertSame('2027-01-25', $p['lines'][0]['effective_at']);
        $this->assertSame('2027-02-01', $p['lines'][0]['first_applied_on']);
    }

    public function test_an_increase_is_scheduled_notified_kept_until_eligible_then_applied_once(): void
    {
        $sub = $this->sub('co-up');
        $r = $this->uc->apply([$sub->id], 3900, 'at_renewal');
        $this->assertSame(1, $r['scheduled']);
        $this->assertSame(1, $r['notified']);
        $scheduled = $sub->fresh()->metadata['scheduled_price_migration'];
        $this->assertNotNull($scheduled['notified_at']);
        $this->assertSame(2900, $scheduled['from_cents']);
        Notification::assertSentTo($sub->company->owner(), \App\Notifications\Billing\PriceChangeScheduled::class);

        // a second, concurrent migration on the same subscription is excluded
        $again = $this->uc->apply([$sub->id], 4900, 'at_renewal');
        $this->assertSame(['migration_already_scheduled' => 1], $again['excluded']);

        // 01/01 renewal : inside the notice → old price
        Carbon::setTestNow('2027-01-01 00:10:00');
        Artisan::call('billing:renew');
        $jan = Invoice::withoutGlobalScopes()->where('subscription_id', $sub->id)->latest('id')->first();
        $this->assertSame(2900, (int) $jan->lines()->where('type', 'plan')->value('unit_amount'));
        $this->assertSame(2900, (int) $sub->fresh()->plan_price_cents);

        // 01/02 renewal : notice over → new price, migration consumed
        Subscription::whereKey($sub->id)->update(['current_period_start' => '2027-01-01 00:00:00', 'current_period_end' => '2027-02-01 00:00:00']);
        Carbon::setTestNow('2027-02-01 00:10:00');
        Artisan::call('billing:renew');
        $feb = Invoice::withoutGlobalScopes()->where('subscription_id', $sub->id)->latest('id')->first();
        $this->assertSame(3900, (int) $feb->lines()->where('type', 'plan')->value('unit_amount'));
        $this->assertSame('migrated', $sub->fresh()->plan_price_source);
        $this->assertArrayNotHasKey('scheduled_price_migration', $sub->fresh()->metadata ?? []);
    }

    public function test_an_increase_is_never_immediate_but_a_decrease_may_be(): void
    {
        $sub = $this->sub('co-imm');
        try {
            $this->uc->apply([$sub->id], 3900, 'immediate');
            $this->fail('an immediate increase must be refused');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('30', $e->getMessage());
        }
        $this->assertSame(2900, (int) $sub->fresh()->plan_price_cents);

        $r = $this->uc->apply([$sub->id], 1900, 'immediate');
        $this->assertSame(1, $r['migrated']);
        $this->assertSame(1900, (int) $sub->fresh()->plan_price_cents);
    }

    public function test_an_unnotified_increase_is_held_and_the_notice_restarts_from_the_late_notification(): void
    {
        $sub = $this->sub('co-late');
        $meta = ['scheduled_price_migration' => ['new_price_cents' => 3900, 'from_cents' => 2900, 'effective_at' => '2026-12-20T00:00:00+00:00', 'notified_at' => null, 'notify_failed_at' => '2026-12-11T10:00:00+00:00']];
        Subscription::whereKey($sub->id)->update(['metadata' => json_encode($meta)]);

        Carbon::setTestNow('2027-01-01 00:10:00');
        Artisan::call('billing:renew');

        $inv = Invoice::withoutGlobalScopes()->where('subscription_id', $sub->id)->latest('id')->first();
        $this->assertSame(2900, (int) $inv->lines()->where('type', 'plan')->value('unit_amount'), 'never applied without notification');
        $scheduled = $sub->fresh()->metadata['scheduled_price_migration'];
        $this->assertNotNull($scheduled['notified_at'], 'the renewal retried the notification');
        $this->assertSame('2027-01-31', Carbon::parse($scheduled['effective_at'])->toDateString(), 'notice restarts from the notification');
        $this->assertDatabaseHas('platform_audit_logs', ['action' => 'subscription.price_migration_held', 'target_id' => (string) $sub->id]);
    }

    public function test_a_scheduled_migration_can_be_cancelled_before_it_applies(): void
    {
        $sub = $this->sub('co-cancel');
        $this->uc->apply([$sub->id], 3900, 'at_renewal');

        $this->assertSame(['cancelled' => 1, 'skipped' => 0], $this->uc->cancel([$sub->id]));
        $this->assertSame(['cancelled' => 0, 'skipped' => 1], $this->uc->cancel([$sub->id]), 'idempotent');
        $this->assertArrayNotHasKey('scheduled_price_migration', $sub->fresh()->metadata ?? []);
        $this->assertDatabaseHas('platform_audit_logs', ['action' => 'subscription.price_migration_cancelled', 'target_id' => (string) $sub->id]);
        Notification::assertSentToTimes($sub->company->owner(), \App\Notifications\Billing\PriceChangeScheduled::class, 2);
    }

    public function test_the_platform_api_previews_applies_and_cancels_with_the_billing_permission(): void
    {
        $sub = $this->sub('co-api');
        $admin = \App\Platform\Models\PlatformUser::factory()->create();
        $role = \App\Platform\Models\PlatformRole::where('key', 'super_admin')->first();
        $admin->roles()->attach($role);

        $this->actingAs($admin, 'platform')->postJson('/api/platform/pricing/migration/preview', ['subscription_ids' => [$sub->id], 'new_price_cents' => 3900])
            ->assertOk()->assertJsonPath('lines.0.first_applied_on', '2027-02-01');
        $this->actingAs($admin, 'platform')->postJson('/api/platform/pricing/migration/apply', ['subscription_ids' => [$sub->id], 'new_price_cents' => 3900, 'timing' => 'immediate'])
            ->assertStatus(422);
        $this->actingAs($admin, 'platform')->postJson('/api/platform/pricing/migration/apply', ['subscription_ids' => [$sub->id], 'new_price_cents' => 3900, 'timing' => 'at_renewal'])
            ->assertOk()->assertJsonPath('scheduled', 1);
        $this->actingAs($admin, 'platform')->postJson('/api/platform/pricing/migration/cancel', ['subscription_ids' => [$sub->id]])
            ->assertOk()->assertJsonPath('cancelled', 1);
    }
}
