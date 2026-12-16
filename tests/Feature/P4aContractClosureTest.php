<?php

namespace Tests\Feature;

use App\Core\Billing\Closure\ContractClosure;
use App\Core\Billing\Closure\ContractClosureService;
use App\Core\Billing\Subscription;
use App\Core\DataExport\CompanyDataExport;
use App\Core\Fields\FieldDefinitionCatalog;
use App\Core\Markets\Market;
use App\Core\Markets\MarketRegistry;
use App\Core\Models\Company;
use App\Core\Models\User;
use App\Core\Modules\ModuleRegistry;
use App\Core\Notifications\NotificationEvent;
use App\Core\Plans\PlanRegistry;
use App\Platform\RBAC\PlatformPermissionCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ActivatesCompanyModules;
use Tests\Support\DownloadsCompanyExports;
use Tests\Support\SetsUpCompanyRbac;
use Tests\TestCase;

/**
 * P4 — end of contract and reversibility (D-P4-1 .. D-P4-4) : the recovery window opens when a cancelled contract
 * ends (never on a non-payment suspension), its deadline is frozen, access is decided live, only invoices / payments /
 * support / the handover of archives requested in time survive the window, a valid subscription reopens everything,
 * the notices are sent once and become obsolete when they no longer apply. Nothing is deleted.
 */
class P4aContractClosureTest extends TestCase
{
    use ActivatesCompanyModules, DownloadsCompanyExports, RefreshDatabase, SetsUpCompanyRbac;

    private Company $company;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        ModuleRegistry::sync();
        MarketRegistry::sync();
        PlanRegistry::sync();
        FieldDefinitionCatalog::sync();
        PlatformPermissionCatalog::sync();
        Storage::fake('local');
        Notification::fake();
        Carbon::setTestNow(Carbon::parse('2026-03-16 10:00:00'));
        $this->company = Company::create(['name' => 'Fin De Contrat', 'slug' => 'p4-fin', 'plan_key' => 'pro', 'jobdomain_key' => 'logistique', 'market_key' => 'FR', 'siret' => '12345678900011']);
        $this->activateCompanyModules($this->company);
        $this->setUpCompanyRbac($this->company);
        $this->owner = User::factory()->create(['password' => bcrypt('password'), 'first_name' => 'Olga']);
        $this->company->memberships()->create(['user_id' => $this->owner->id, 'role' => 'owner']);
        Subscription::create(['company_id' => $this->company->id, 'plan_key' => 'pro', 'interval' => 'monthly', 'status' => 'active', 'plan_price_cents' => 2900,
            'plan_price_source' => 'catalog', 'is_current' => 1, 'current_period_start' => '2026-03-01', 'current_period_end' => '2026-04-01']);
    }

    private function as(User $u)
    {
        $this->leaveBrowser();
        $this->app['auth']->forgetGuards();

        return $this->actingAs($u, 'web')->withHeaders(['X-Company-Id' => $this->company->id, 'X-Locale' => 'fr']);
    }

    /** the owner cancels, the paid period ends, the renewal ends the contract */
    private function endContract(): ContractClosure
    {
        $this->as($this->owner)->putJson('/api/billing/subscription/cancel', ['idempotency_key' => 'p4-cancel'])->assertOk();
        Subscription::where('company_id', $this->company->id)->update(['current_period_start' => now()->subMonth(), 'current_period_end' => now()->subMinute()]);
        $this->artisan('billing:renew')->assertSuccessful();

        return ContractClosure::where('company_id', $this->company->id)->firstOrFail();
    }

    private function notices(string $topic): int
    {
        return NotificationEvent::where('topic_key', $topic)->where('company_id', $this->company->id)->count();
    }

    public function test_the_end_of_a_cancelled_contract_opens_a_frozen_recovery_window(): void
    {
        $closure = $this->endContract();
        $this->assertSame(30, $closure->window_days, 'D-P4-1 : 30 days by default');
        $this->assertTrue($closure->recovery_until->equalTo($closure->ended_at->copy()->addDays(30)));
        $this->assertSame(ContractClosure::RECOVERY, $closure->state);
        $this->assertTrue($this->company->fresh()->contract_recovery_until->equalTo($closure->recovery_until));

        // the Market's window changes afterwards : the rights granted are not shortened
        Market::where('key', 'FR')->update(['recovery_window_days' => 5]);
        $this->artisan('company-closures:run')->assertSuccessful();
        $this->assertSame(30, $closure->fresh()->window_days);
        $this->assertTrue($closure->fresh()->recovery_until->equalTo($closure->recovery_until));

        // idempotent : a second renewal or run opens nothing more
        $this->artisan('billing:renew')->assertSuccessful();
        $this->assertSame(1, ContractClosure::where('company_id', $this->company->id)->count());

        $l = $this->as($this->owner)->getJson('/api/company/lifecycle')->assertOk();
        $this->assertSame('recovery', $l->json('closure.phase'));
        $this->assertSame(30, $l->json('closure.days_left'));
        $this->assertTrue($l->json('can_export'));
    }

    public function test_a_market_sets_its_own_window(): void
    {
        Market::where('key', 'FR')->update(['recovery_window_days' => 45]);
        $closure = $this->endContract();
        $this->assertSame(45, $closure->window_days);
        $this->assertTrue($closure->recovery_until->equalTo($closure->ended_at->copy()->addDays(45)));
    }

    public function test_a_suspension_for_non_payment_never_opens_a_closure(): void
    {
        $sub = Subscription::where('company_id', $this->company->id)->firstOrFail();
        \App\Core\Billing\SubscriptionLifecycle::because('dunning', fn () => $sub->update(['status' => 'suspended', 'is_current' => null]));
        $this->company->update(['status' => 'suspended', 'suspension_reason' => 'billing']);
        $this->artisan('company-closures:run')->assertSuccessful();
        $this->assertSame(0, ContractClosure::count());
        $this->assertNull($this->company->fresh()->contract_recovery_until);
        $this->assertFalse(ContractClosureService::pausesOperations($this->company->fresh()));
    }

    public function test_during_the_window_history_stays_readable_and_operations_are_paused(): void
    {
        $this->endContract();
        $this->as($this->owner)->getJson('/api/company/members')->assertOk();
        $this->as($this->owner)->postJson('/api/workforce/departments', ['name' => 'X'])->assertStatus(402); // business writes : the existing restricted mode
        $this->assertTrue(ContractClosureService::pausesOperations($this->company->fresh()), 'D-P4-2 : automations suspended from the end of the contract');
    }

    public function test_after_the_window_only_invoices_payments_support_and_the_handover_remain(): void
    {
        $this->endContract();
        $export = CompanyDataExport::create(['company_id' => $this->company->id, 'requested_by_user_id' => $this->owner->id, 'status' => CompanyDataExport::READY,
            'disk' => 'local', 'path' => 'company-exports/x.zip', 'expires_at' => now()->addDays(40)]);
        Carbon::setTestNow(now()->addDays(31));

        $members = $this->as($this->owner)->getJson('/api/company/members')->assertForbidden();
        $this->assertSame('contract_closed', $members->json('code'));
        $this->as($this->owner)->getJson('/api/workforce/employees')->assertForbidden();
        $this->as($this->owner)->getJson('/api/billing/invoices')->assertOk();
        $this->as($this->owner)->getJson('/api/billing/overview')->assertOk();
        $this->as($this->owner)->getJson('/api/support/tickets')->assertOk();
        $this->as($this->owner)->getJson('/api/notifications')->assertOk();
        $this->as($this->owner)->getJson('/api/company')->assertOk();
        $l = $this->as($this->owner)->getJson('/api/company/lifecycle')->assertOk();
        $this->assertSame('closed', $l->json('closure.phase'));
        $this->assertSame(0, $l->json('closure.days_left'));
        $this->assertFalse($l->json('can_export'), 'no new extraction after the window');
        $this->assertSame('contract_closed', $this->as($this->owner)->postJson('/api/company/data-exports', ['password' => 'password'])->assertStatus(409)->json('code'));
        $this->assertSame('contract_closed', $this->as($this->owner)->postJson('/api/company/data-extracts')->assertStatus(409)->json('code'));

        // the handover : an archive requested BEFORE the deadline is still admitted ; one created after is not
        $company = $this->company->fresh();
        $admission = fn (CompanyDataExport $e) => \App\Modules\Core\DataExport\Download\DownloadAdmission::check($company, $this->owner, $e, null, null, audit: false, stepUp: false, documents: false);
        $this->assertNotSame('contract_closed', $admission($export)['reason'] ?? null);
        $late = CompanyDataExport::create(['company_id' => $this->company->id, 'requested_by_user_id' => $this->owner->id, 'status' => CompanyDataExport::READY,
            'disk' => 'local', 'path' => 'company-exports/y.zip', 'expires_at' => now()->addDays(7)]);
        $this->assertSame('contract_closed', $admission($late)['reason']);

        // the application shell switches to its restricted mode, with its own words (not a suspension)
        $mine = collect($this->as($this->owner)->getJson('/api/my-companies')->assertOk()->json('companies'))->firstWhere('id', $this->company->id);
        $this->assertTrue($mine['contract_closed']);
        $this->assertFalse($mine['suspended']);

        $this->artisan('company-closures:run')->assertSuccessful();
        $this->assertSame(ContractClosure::CLOSED, ContractClosure::firstOrFail()->state);
        $this->assertNotNull(Company::find($this->company->id));
    }

    public function test_a_valid_new_subscription_reopens_everything_on_the_spot(): void
    {
        $this->endContract();
        Carbon::setTestNow(now()->addDays(40));
        $this->as($this->owner)->getJson('/api/company/members')->assertForbidden();

        Subscription::create(['company_id' => $this->company->id, 'plan_key' => 'pro', 'interval' => 'monthly', 'status' => 'active', 'plan_price_cents' => 2900,
            'plan_price_source' => 'catalog', 'is_current' => 1, 'current_period_start' => now(), 'current_period_end' => now()->addMonth()]);
        $this->as($this->owner)->getJson('/api/company/members')->assertOk();
        $this->assertNull($this->company->fresh()->contract_recovery_until);
        $this->assertSame(ContractClosure::REOPENED, ContractClosure::firstOrFail()->state);
        $this->assertFalse(ContractClosureService::pausesOperations($this->company->fresh()));
        $this->assertNull($this->as($this->owner)->getJson('/api/company/lifecycle')->json('closure'));
    }

    public function test_platform_sets_the_market_window_and_sees_the_deadline(): void
    {
        $role = \App\Platform\Models\PlatformRole::firstOrCreate(['key' => 'p4-manager'], ['name' => 'P4']);
        $role->permissions()->sync(\App\Platform\Models\PlatformPermission::whereIn('key', ['manage_markets', 'view_companies'])->pluck('id')->all());
        $op = \App\Platform\Models\PlatformUser::create(['first_name' => 'P4', 'last_name' => 'Op', 'email' => 'p4@test.com', 'password' => 'P@ssw0rd!Strong']);
        $op->roles()->attach($role->id);
        $fr = Market::where('key', 'FR')->firstOrFail();
        $base = ['key' => 'FR', 'name' => $fr->name, 'currency' => $fr->currency, 'locale' => $fr->locale, 'timezone' => $fr->timezone, 'dial_code' => $fr->dial_code];

        $this->actingAs($op, 'platform')->putJson("/api/platform/markets/{$fr->id}", $base + ['recovery_window_days' => 60])->assertOk();
        $this->assertSame(60, $fr->fresh()->recovery_window_days);
        $this->actingAs($op, 'platform')->putJson("/api/platform/markets/{$fr->id}", $base)->assertOk();
        $this->assertSame(60, $fr->fresh()->recovery_window_days, 'a form without the field leaves it as it is');
        $this->actingAs($op, 'platform')->putJson("/api/platform/markets/{$fr->id}", $base + ['recovery_window_days' => 0])->assertStatus(422);
        $this->actingAs($op, 'platform')->putJson("/api/platform/markets/{$fr->id}", $base + ['recovery_window_days' => null])->assertOk();
        $this->assertNull($fr->fresh()->recovery_window_days);

        $closure = $this->endContract();
        $this->app['auth']->forgetGuards();
        $life = $this->actingAs($op, 'platform')->getJson("/api/platform/companies/{$this->company->id}/lifecycle")->assertOk();
        $this->assertSame('recovery', $life->json('closure.phase'));
        $this->assertSame($closure->recovery_until->toIso8601String(), $life->json('closure.recovery_until'));
    }

    public function test_the_notices_are_sent_once_and_the_obsolete_ones_are_resolved(): void
    {
        // J-30 / J-7 / J-1 before the end : a cancellation ending in 7 days sends only the nearest reminder, once
        $this->as($this->owner)->putJson('/api/billing/subscription/cancel', ['idempotency_key' => 'p4-cancel'])->assertOk();
        Subscription::where('company_id', $this->company->id)->update(['current_period_end' => now()->addDays(7)]);
        $this->artisan('company-closures:run')->assertSuccessful();
        $this->artisan('company-closures:run')->assertSuccessful();
        $this->assertSame(1, $this->notices('billing.contract_ending'));

        // undone : the notice is resolved, a new cancellation reminds again from scratch
        $this->as($this->owner)->postJson('/api/billing/subscription/undo-cancel')->assertOk();
        $this->assertSame(0, NotificationEvent::where('topic_key', 'billing.contract_ending')->whereNull('read_at')->count());
        $this->assertArrayNotHasKey('closure_reminders', Subscription::where('company_id', $this->company->id)->first()->metadata ?? []);
        $this->artisan('company-closures:run')->assertSuccessful();
        $this->assertSame(1, $this->notices('billing.contract_ending'), 'no reminder for a contract that no longer ends');

        // at the end : the end notice (deadline + final extraction offer), once
        $this->as($this->owner)->putJson('/api/billing/subscription/cancel', ['idempotency_key' => 'p4-cancel-2'])->assertOk();
        Subscription::where('company_id', $this->company->id)->update(['current_period_end' => now()->subMinute()]);
        $this->artisan('billing:renew')->assertSuccessful();
        $this->artisan('company-closures:run')->assertSuccessful();
        $this->artisan('company-closures:run')->assertSuccessful();
        $this->assertSame(1, $this->notices('billing.contract_ended'));
        $this->assertStringContainsString('/company/billing/closure', (string) NotificationEvent::where('topic_key', 'billing.contract_ended')->first()->link);

        // J-7 and J-1 before the window closes, once each
        Carbon::setTestNow(now()->addDays(24));
        $this->artisan('company-closures:run')->assertSuccessful();
        $this->artisan('company-closures:run')->assertSuccessful();
        $this->assertSame(1, $this->notices('billing.recovery_ending'));
        Carbon::setTestNow(now()->addDays(5)->addHours(12));
        $this->artisan('company-closures:run')->assertSuccessful();
        $this->assertSame(2, $this->notices('billing.recovery_ending'));
        Notification::assertSentTimes(\App\Notifications\Billing\ContractClosureNotice::class, 4);
    }
}
