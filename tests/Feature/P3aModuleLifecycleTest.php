<?php

namespace Tests\Feature;

use App\Core\Billing\CompanyAddonSubscription;
use App\Core\Billing\PlatformBillingPolicy;
use App\Core\Billing\RenewalQuote;
use App\Core\Billing\Subscription;
use App\Core\Billing\WalletLedger;
use App\Core\Models\Company;
use App\Core\Models\User;
use App\Core\Modules\CompanyModule;
use App\Core\Modules\CompanyModuleActivationReason;
use App\Core\Modules\ModuleGate;
use App\Core\Modules\ModuleLifecycleIntent;
use App\Core\Modules\ModuleRegistry;
use App\Core\Modules\PlatformModule;
use App\Core\Plans\PlanRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Tests\TestCase;

/**
 * P3-a — the universal module lifecycle : scheduled deactivation (end of the paid period, chosen date), scheduled
 * activation, cancellation, execution at the due date, re-checked and idempotent. Nothing is deleted.
 */
class P3aModuleLifecycleTest extends TestCase
{
    use \Tests\Support\AcceptsQuotedTerms;
    use RefreshDatabase;

    private Company $company;

    private User $owner;

    private Subscription $subscription;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        ModuleRegistry::sync();
        PlanRegistry::sync();

        $this->owner = User::factory()->create();
        $this->company = Company::create(['name' => 'P3a Co', 'slug' => 'p3a-co', 'plan_key' => 'pro', 'status' => 'active', 'jobdomain_key' => 'logistique']);
        $this->company->memberships()->create(['user_id' => $this->owner->id, 'role' => 'owner']);
        $this->subscription = Subscription::create(['company_id' => $this->company->id, 'plan_key' => 'pro', 'interval' => 'monthly',
            'status' => 'active', 'provider' => 'internal', 'is_current' => 1,
            'current_period_start' => now()->subDays(40), 'current_period_end' => now()->addDays(20)]);
        WalletLedger::ensureWallet($this->company);
        PlatformBillingPolicy::instance()->update(['addon_deactivation_timing' => 'end_of_period']);
        PlatformBillingPolicy::clearCache();
    }

    private function actAs()
    {
        return $this->actingAs($this->owner)->withHeaders(['X-Company-Id' => $this->company->id]);
    }

    /** a module active by a direct reason ; billed : with its add-on, activated 70 days ago (past its first own month) */
    private function active(string $key, bool $billed = false): void
    {
        CompanyModuleActivationReason::create(['company_id' => $this->company->id, 'module_key' => $key, 'reason' => CompanyModuleActivationReason::REASON_DIRECT]);
        CompanyModule::updateOrCreate(['company_id' => $this->company->id, 'module_key' => $key], ['is_enabled_for_company' => true]);
        if ($billed) {
            PlatformModule::where('key', $key)->update(['addon_pricing' => ['pricing_model' => 'flat', 'pricing_params' => ['price_monthly' => 29]]]);
            CompanyAddonSubscription::create(['company_id' => $this->company->id, 'module_key' => $key, 'amount_cents' => 2900,
                'currency' => 'EUR', 'interval' => 'monthly', 'activated_at' => now()->subDays(70)]);
        }
    }

    private function addon(string $key): CompanyAddonSubscription
    {
        return CompanyAddonSubscription::where('company_id', $this->company->id)->where('module_key', $key)->firstOrFail();
    }

    private function renewalModules(): array
    {
        return array_values(array_filter(array_map(fn ($l) => $l->moduleKey,
            RenewalQuote::lines($this->company, 'pro', 'monthly', 4900))));
    }

    public function test_a_paid_addon_keeps_its_access_until_the_end_of_the_paid_period_then_ends(): void
    {
        $this->active('logistics_shipments', billed: true);
        $end = $this->subscription->current_period_end;
        // what the dialog announces before confirming : the end of the period paid (not activated_at + 1 month, past here)
        $this->assertSame($end->toDateString(), $this->actAs()->getJson('/api/modules/logistics_shipments/deactivation-preview')->json('active_until'));

        $r = $this->actAs()->putJson('/api/modules/logistics_shipments/disable')->assertOk();
        $this->assertSame('deactivate', $r->json('scheduled.action'));
        $this->assertSame('end_of_period', $r->json('scheduled.timing'));
        $this->assertSame($end->toDateString(), substr($r->json('scheduled.effective_at'), 0, 10));

        // before P3 : the reason was removed at once — paid, cut off. Now : still available, and the page says so
        $this->assertTrue(ModuleGate::isActive($this->company->fresh(), 'logistics_shipments'));
        $this->assertSame($end->toDateString(), $this->addon('logistics_shipments')->deactivated_at->toDateString());
        $mod = collect($this->actAs()->getJson('/api/modules')->json('modules'))->firstWhere('key', 'logistics_shipments');
        $this->assertTrue($mod['is_active']);
        $this->assertSame('deactivate', $mod['lifecycle']['action']);

        // the date reached : the add-on is no longer renewed ; the scheduler ends the activation
        $this->travelTo($end->copy()->addMinute());
        $this->assertNotContains('logistics_shipments', $this->renewalModules());

        $this->artisan('modules:execute-due')->assertSuccessful();
        $this->assertFalse(ModuleGate::isActive($this->company->fresh(), 'logistics_shipments'));
        $this->assertFalse(CompanyModuleActivationReason::where('company_id', $this->company->id)->where('module_key', 'logistics_shipments')->exists());
        $this->assertSame('executed', ModuleLifecycleIntent::withoutGlobalScopes()->first()->status);
        // nothing is deleted : the add-on row stays, dated
        $this->assertNotNull($this->addon('logistics_shipments')->deactivated_at);

        // idempotent : a second pass changes nothing
        $this->artisan('modules:execute-due')->assertSuccessful();
        $this->assertSame(1, ModuleLifecycleIntent::withoutGlobalScopes()->count());
    }

    public function test_cancelling_or_reenabling_keeps_the_module_and_renews_it_again(): void
    {
        $this->active('logistics_shipments', billed: true);
        $this->actAs()->putJson('/api/modules/logistics_shipments/disable')->assertOk();

        $this->actAs()->postJson('/api/modules/logistics_shipments/lifecycle/cancel')->assertOk()->assertJsonPath('cancelled.action', 'deactivate');
        $this->assertNull($this->addon('logistics_shipments')->deactivated_at);
        $this->assertContains('logistics_shipments', $this->renewalModules());
        $this->actAs()->postJson('/api/modules/logistics_shipments/lifecycle/cancel')->assertNotFound()->assertJsonPath('reason', 'no_pending_lifecycle');

        // « Réactiver » during the scheduled period = cancelling it, nothing billed again
        $this->actAs()->putJson('/api/modules/logistics_shipments/disable')->assertOk();
        $this->actAs()->putJson('/api/modules/logistics_shipments/enable')->assertOk();
        $this->assertNull($this->addon('logistics_shipments')->deactivated_at);
        $this->assertSame(['cancelled', 'cancelled'], ModuleLifecycleIntent::withoutGlobalScopes()->orderBy('id')->pluck('status')->all());
        $this->assertSame(1, CompanyAddonSubscription::where('company_id', $this->company->id)->count());
    }

    public function test_the_immediate_policy_and_an_unbilled_module_are_unchanged(): void
    {
        $this->active('logistics_shipments');
        $this->actAs()->putJson('/api/modules/logistics_shipments/disable')->assertOk()->assertJsonMissingPath('scheduled');
        $this->assertFalse(ModuleGate::isActive($this->company->fresh(), 'logistics_shipments'));

        CompanyModuleActivationReason::where('company_id', $this->company->id)->delete();
        CompanyAddonSubscription::where('company_id', $this->company->id)->delete();
        PlatformBillingPolicy::instance()->update(['addon_deactivation_timing' => 'immediate']);
        PlatformBillingPolicy::clearCache();
        $this->active('logistics_shipments', billed: true);
        $this->actAs()->putJson('/api/modules/logistics_shipments/disable')->assertOk()->assertJsonMissingPath('scheduled');
        $this->assertFalse(CompanyModuleActivationReason::where('company_id', $this->company->id)->exists());
        $this->assertSame(0, ModuleLifecycleIntent::withoutGlobalScopes()->count());
    }

    public function test_a_chosen_date_only_for_a_module_not_billed_individually(): void
    {
        $this->active('logistics_shipments');
        $at = now()->addDays(5)->startOfMinute();
        $this->actAs()->putJson('/api/modules/logistics_shipments/disable', ['effective_at' => now()->subDay()->toIso8601String()])
            ->assertUnprocessable()->assertJsonPath('reason', 'date_in_past');
        $this->actAs()->putJson('/api/modules/logistics_shipments/disable', ['effective_at' => $at->toIso8601String()])
            ->assertOk()->assertJsonPath('scheduled.timing', 'chosen_date');
        $this->actAs()->putJson('/api/modules/logistics_shipments/disable', ['effective_at' => $at->toIso8601String()])
            ->assertStatus(409)->assertJsonPath('reason', 'lifecycle_pending');
        $this->assertTrue(ModuleGate::isActive($this->company->fresh(), 'logistics_shipments'));

        $this->travelTo($at->copy()->addMinute());
        $this->artisan('modules:execute-due')->assertSuccessful();
        $this->assertFalse(ModuleGate::isActive($this->company->fresh(), 'logistics_shipments'));

        // a billed module follows its billing : never a chosen date (D-P3-2)
        $this->travelBack();
        CompanyModuleActivationReason::where('company_id', $this->company->id)->delete();
        $this->active('logistics_shipments', billed: true);
        $this->actAs()->putJson('/api/modules/logistics_shipments/disable', ['effective_at' => now()->addDays(3)->toIso8601String()])
            ->assertUnprocessable()->assertJsonPath('reason', 'billed_follows_billing');
    }

    public function test_dependents_changed_at_the_due_date_fail_the_intent_nothing_is_cascaded_implicitly(): void
    {
        $this->active('logistics_shipments', billed: true);
        $this->actAs()->putJson('/api/modules/logistics_shipments/disable')->assertOk(); // no dependent : no cascade confirmed

        // a module depending on it was activated meanwhile
        $this->active('logistics_tracking');
        $this->travelTo($this->subscription->current_period_end->copy()->addMinute());
        $this->artisan('modules:execute-due')->assertSuccessful();

        $intent = ModuleLifecycleIntent::withoutGlobalScopes()->first();
        $this->assertSame('failed', $intent->status);
        $this->assertSame('dependents_changed', $intent->failure_reason);
        // P3-d — never silent : the feature managers are told (once), the Platform sees an alert on that company
        $this->assertSame(1, \App\Core\Notifications\NotificationEvent::where('topic_key', 'modules.lifecycle_failed')->where('entity_key', "module-lifecycle-failed:{$intent->id}")->count());
        $alert = \App\Core\Alerts\PlatformAlert::where('type', 'module_lifecycle_failed')->sole();
        $this->assertSame($this->company->id, (int) $alert->company_id);
        $this->artisan('modules:execute-due')->assertSuccessful(); // nothing re-run, nothing re-notified
        $this->assertSame(1, \App\Core\Notifications\NotificationEvent::where('topic_key', 'modules.lifecycle_failed')->count());
        $this->assertTrue(CompanyModuleActivationReason::where('company_id', $this->company->id)->where('module_key', 'logistics_tracking')->exists());
        $this->assertTrue(CompanyModuleActivationReason::where('company_id', $this->company->id)->where('module_key', 'logistics_shipments')->exists());
    }

    public function test_a_confirmed_cascade_is_scheduled_and_executed_with_its_dependents(): void
    {
        $this->active('logistics_shipments', billed: true);
        $this->active('logistics_tracking');
        $this->actAs()->putJson('/api/modules/logistics_shipments/disable')->assertStatus(409)->assertJsonPath('reason', 'has_dependents');
        $this->actAs()->putJson('/api/modules/logistics_shipments/disable', ['cascade' => true])->assertOk()
            ->assertJsonPath('scheduled.dependents', ['logistics_tracking']);
        $this->assertTrue(CompanyModuleActivationReason::where('company_id', $this->company->id)->where('module_key', 'logistics_tracking')->exists());

        $this->travelTo($this->subscription->current_period_end->copy()->addMinute());
        $this->artisan('modules:execute-due')->assertSuccessful();
        $this->assertSame('executed', ModuleLifecycleIntent::withoutGlobalScopes()->first()->status);
        $this->assertFalse(CompanyModuleActivationReason::where('company_id', $this->company->id)->exists());
    }

    public function test_a_scheduled_activation_runs_at_its_date_and_never_at_another_price(): void
    {
        $at = now()->addDays(3)->startOfMinute();
        $this->actAs()->postJson('/api/modules/logistics_shipments/schedule-activation', ['effective_at' => $at->toIso8601String()])
            ->assertOk()->assertJsonPath('scheduled.action', 'activate');
        $this->assertFalse(ModuleGate::isActive($this->company->fresh(), 'logistics_shipments'));
        $this->artisan('modules:execute-due')->assertSuccessful(); // not due yet
        $this->assertFalse(ModuleGate::isActive($this->company->fresh(), 'logistics_shipments'));

        $this->travelTo($at->copy()->addMinute());
        $this->artisan('modules:execute-due')->assertSuccessful();
        $this->assertTrue(ModuleGate::isActive($this->company->fresh(), 'logistics_shipments'));
        $this->assertSame('executed', ModuleLifecycleIntent::withoutGlobalScopes()->first()->status);
    }

    public function test_a_scheduled_paid_activation_fails_when_the_price_changed(): void
    {
        PlatformModule::where('key', 'logistics_shipments')->update(['addon_pricing' => ['pricing_model' => 'flat', 'pricing_params' => ['price_monthly' => 29]]]);
        $at = now()->addDays(3)->startOfMinute();
        $r = $this->actAs()->postJson('/api/modules/logistics_shipments/schedule-activation', ['effective_at' => $at->toIso8601String(),
            'quote_hash' => $this->termsHash($this->company, 'logistics_shipments', $at)]); // MF-3A : the scheduled terms, consented
        $r->assertOk();
        $this->assertNotEmpty(ModuleLifecycleIntent::withoutGlobalScopes()->first()->price_snapshot);

        PlatformModule::where('key', 'logistics_shipments')->update(['addon_pricing' => ['pricing_model' => 'flat', 'pricing_params' => ['price_monthly' => 39]]]);
        $this->travelTo($at->copy()->addMinute());
        $this->artisan('modules:execute-due')->assertSuccessful();

        $intent = ModuleLifecycleIntent::withoutGlobalScopes()->first();
        $this->assertSame('failed', $intent->status);
        $this->assertSame('price_changed', $intent->failure_reason);
        $this->assertFalse(ModuleGate::isActive($this->company->fresh(), 'logistics_shipments'));
        $this->assertSame(0, CompanyAddonSubscription::where('company_id', $this->company->id)->count());
    }

    public function test_the_platform_follows_the_same_lifecycle(): void
    {
        $this->active('logistics_shipments', billed: true);
        $admin = \App\Platform\Models\PlatformUser::factory()->create();
        $admin->roles()->attach(\App\Platform\Models\PlatformRole::where('key', 'super_admin')->first());
        $this->actingAs($admin, 'platform')->putJson("/api/platform/companies/{$this->company->id}/modules/logistics_shipments/disable")
            ->assertOk()->assertJsonPath('scheduled.timing', 'end_of_period');
        $this->assertTrue(ModuleGate::isActive($this->company->fresh(), 'logistics_shipments'));
        $this->assertSame((string) $admin->id, (string) ModuleLifecycleIntent::withoutGlobalScopes()->first()->requested_by_platform_user_id);
    }

    private function platformAdmin(string $role = 'super_admin')
    {
        $admin = \App\Platform\Models\PlatformUser::factory()->create();
        $admin->roles()->attach(\App\Platform\Models\PlatformRole::where('key', $role)->first());

        return $this->actingAs($admin, 'platform');
    }

    /** P3-c — Platform : the impact before acting, a chosen date for an unbilled module, cancellation, a scheduled activation, all audited */
    public function test_the_platform_offers_the_same_choices_with_its_own_audit(): void
    {
        $this->active('logistics_shipments');
        $base = "/api/platform/companies/{$this->company->id}/modules";

        $impact = $this->platformAdmin()->getJson("{$base}/logistics_shipments/deactivation-impact")->assertOk()->json();
        $this->assertSame('logistics_shipments', $impact['modules'][0]);
        $this->assertFalse($impact['billed']);
        $this->assertNull($impact['lifecycle']);

        $date = now()->addDays(10)->toDateString();
        $this->platformAdmin()->putJson("{$base}/logistics_shipments/disable", ['effective_at' => $date])
            ->assertOk()->assertJsonPath('scheduled.timing', ModuleLifecycleIntent::CHOSEN_DATE);
        $this->assertTrue(ModuleGate::isActive($this->company->fresh(), 'logistics_shipments'));
        $row = collect($this->platformAdmin()->getJson("{$base}/logistics_shipments/deactivation-impact")->json());
        $this->assertSame('deactivate', $row['lifecycle']['action']);

        $this->platformAdmin()->postJson("{$base}/logistics_shipments/lifecycle/cancel")->assertOk();
        $this->assertSame(0, ModuleLifecycleIntent::withoutGlobalScopes()->scheduled()->count());

        // a past date is refused ; a module already active cannot be scheduled for activation
        $this->platformAdmin()->putJson("{$base}/logistics_shipments/disable", ['effective_at' => now()->subDay()->toDateString()])->assertStatus(422);
        $this->platformAdmin()->postJson("{$base}/logistics_shipments/schedule-activation", ['effective_at' => $date])->assertStatus(422);

        $this->assertTrue(\App\Core\Audit\PlatformAuditLog::where('action', \App\Core\Audit\AuditAction::MODULE_LIFECYCLE_SCHEDULED)->exists());
        $this->assertTrue(\App\Core\Audit\PlatformAuditLog::where('action', \App\Core\Audit\AuditAction::MODULE_LIFECYCLE_CANCELLED)->exists());
    }

    /** P3 recipe — a dependent activated but not in service (not on sale) is announced, as the engine counts it */
    public function test_the_impact_announces_every_dependent_the_engine_counts(): void
    {
        $this->active('logistics_shipments');
        CompanyModule::updateOrCreate(['company_id' => $this->company->id, 'module_key' => 'logistics_tracking'], ['is_enabled_for_company' => true]);
        $base = "/api/platform/companies/{$this->company->id}/modules";

        $impact = $this->platformAdmin()->getJson("{$base}/logistics_shipments/deactivation-impact")->assertOk()->json();
        $this->assertContains('logistics_tracking', $impact['dependents']);
        $this->platformAdmin()->putJson("{$base}/logistics_shipments/disable")->assertStatus(409)->assertJsonPath('reason', 'has_dependents');
        // confirmed together, as the dialog then asks : scheduled for a date, cancelled, nothing changed
        $this->platformAdmin()->putJson("{$base}/logistics_shipments/disable", ['cascade' => true, 'effective_at' => now()->addDays(7)->toDateString()])
            ->assertOk()->assertJsonPath('scheduled.timing', ModuleLifecycleIntent::CHOSEN_DATE);
        $this->platformAdmin()->postJson("{$base}/logistics_shipments/lifecycle/cancel")->assertOk();
        $this->assertTrue(CompanyModule::where('company_id', $this->company->id)->where('module_key', 'logistics_tracking')->value('is_enabled_for_company'));
    }
}
