<?php

namespace Tests\Feature;

use App\Company\RBAC\CompanyPermission;
use App\Company\RBAC\CompanyPermissionCatalog;
use App\Company\RBAC\CompanyRole;
use App\Core\Models\Company;
use App\Core\Models\User;
use App\Core\Modules\CompanyModule;
use App\Core\Modules\ModuleRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * ADR-383: Onboarding widget — owner-only, dismissible, 4 steps.
 */
class OnboardingFilteredTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;
    private User $dispatcher;
    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        ModuleRegistry::sync();
        CompanyPermissionCatalog::sync();

        $this->company = Company::create([
            'name' => 'Onboarding Co',
            'slug' => 'onboarding-co',
            'plan_key' => 'starter',
            'jobdomain_key' => 'logistique',
        ]);

        foreach (ModuleRegistry::forScope('company') as $key => $def) {
            CompanyModule::updateOrCreate(
                ['company_id' => $this->company->id, 'module_key' => $key],
                ['is_enabled_for_company' => true],
            );
        }

        $dispatcherRole = CompanyRole::create([
            'company_id' => $this->company->id,
            'key' => 'dispatcher',
            'name' => 'Dispatcher',
            'is_administrative' => true,
        ]);

        $dispatcherPerms = CompanyPermission::whereIn('key', [
            'theme.view', 'theme.manage',
            'members.view', 'members.invite',
            'settings.view',
        ])->pluck('id')->toArray();

        $dispatcherRole->permissions()->sync($dispatcherPerms);

        $this->owner = User::factory()->create();
        $this->dispatcher = User::factory()->create();

        $this->company->memberships()->create(['user_id' => $this->owner->id, 'role' => 'owner']);
        $this->company->memberships()->create(['user_id' => $this->dispatcher->id, 'role' => 'user', 'company_role_id' => $dispatcherRole->id]);
    }

    private function actAs(User $user): static
    {
        return $this->actingAs($user)->withHeaders(['X-Company-Id' => $this->company->id]);
    }

    public function test_owner_steps_end_on_real_work_without_padding(): void
    {
        // No Stripe subscription → adding a card is impossible → payment_method step is EXCLUDED
        // (audit post-prod: never leave the owner stuck at an unreachable step).
        // ADR-962.7 : no « account created » padding, no « activate a module » push to buy.
        $response = $this->actAs($this->owner)->getJson('/api/dashboard/onboarding');

        $response->assertOk();
        $keys = collect($response->json('steps'))->pluck('key')->all();
        $this->assertSame(count($keys), $response->json('total_count'));
        $this->assertNotContains('payment_method', $keys, 'payment_method not applicable without a card-capable provider');
        $this->assertNotContains('account_created', $keys);
        $this->assertNotContains('activate_module', $keys);
        $this->assertSame('company_profile', $keys[0]);
    }

    public function test_payment_method_step_appears_with_stripe_provider(): void
    {
        \App\Core\Billing\Subscription::create([
            'company_id' => $this->company->id, 'plan_key' => 'starter', 'interval' => 'monthly',
            'status' => 'active', 'provider' => 'stripe', 'is_current' => true, 'plan_price_cents' => 2900,
            'plan_price_source' => 'subscribed', 'current_period_start' => now(), 'current_period_end' => now()->addMonth(),
        ]);

        $response = $this->actAs($this->owner)->getJson('/api/dashboard/onboarding');

        $response->assertOk();
        $keys = collect($response->json('steps'))->pluck('key')->all();
        $this->assertContains('payment_method', $keys, 'payment_method applicable with Stripe provider');
    }

    public function test_free_plan_is_never_asked_for_a_card_even_with_stripe(): void
    {
        // ADR-962.7 : the card step only when something is actually charged
        \App\Core\Billing\Subscription::create([
            'company_id' => $this->company->id, 'plan_key' => 'starter', 'interval' => 'monthly',
            'status' => 'active', 'provider' => 'stripe', 'is_current' => true, 'plan_price_cents' => 0,
            'plan_price_source' => 'subscribed', 'current_period_start' => now(), 'current_period_end' => now()->addMonth(),
        ]);

        $keys = collect($this->actAs($this->owner)->getJson('/api/dashboard/onboarding')->assertOk()->json('steps'))->pluck('key')->all();
        $this->assertNotContains('payment_method', $keys);
    }

    public function test_non_owner_gets_403(): void
    {
        $response = $this->actAs($this->dispatcher)->getJson('/api/dashboard/onboarding');

        $response->assertForbidden();
    }

    public function test_dismiss_sets_timestamp(): void
    {
        $this->assertNull($this->company->fresh()->onboarding_dismissed_at);

        $response = $this->actAs($this->owner)->postJson('/api/dashboard/onboarding/dismiss');

        $response->assertOk();
        $response->assertJson(['dismissed' => true]);
        $this->assertNotNull($this->company->fresh()->onboarding_dismissed_at);
    }

    public function test_dismissed_returns_dismissed_flag_with_steps(): void
    {
        $this->company->update(['onboarding_dismissed_at' => now()]);

        $response = $this->actAs($this->owner)->getJson('/api/dashboard/onboarding');

        $response->assertOk();
        $response->assertJson(['dismissed' => true]);
        // Dismissed response now includes steps so frontend can determine if reopen is possible
        $this->assertArrayHasKey('steps', $response->json());
        $this->assertArrayHasKey('completed_count', $response->json());
        $this->assertArrayHasKey('total_count', $response->json());
    }

    public function test_non_owner_cannot_dismiss(): void
    {
        $response = $this->actAs($this->dispatcher)->postJson('/api/dashboard/onboarding/dismiss');

        $response->assertForbidden();
        $this->assertNull($this->company->fresh()->onboarding_dismissed_at);
    }

    public function test_reopen_clears_dismissed_timestamp(): void
    {
        $this->company->update(['onboarding_dismissed_at' => now()]);
        $this->assertNotNull($this->company->fresh()->onboarding_dismissed_at);

        $response = $this->actAs($this->owner)->postJson('/api/dashboard/onboarding/reopen');

        $response->assertOk();
        $this->assertNull($this->company->fresh()->onboarding_dismissed_at);
        $this->assertArrayHasKey('steps', $response->json());
        $this->assertNotContains('payment_method', collect($response->json('steps'))->pluck('key')->all()); // no card-capable provider
        $this->assertArrayNotHasKey('dismissed', $response->json());
    }

    public function test_non_owner_cannot_reopen(): void
    {
        $this->company->update(['onboarding_dismissed_at' => now()]);

        $response = $this->actAs($this->dispatcher)->postJson('/api/dashboard/onboarding/reopen');

        $response->assertForbidden();
        $this->assertNotNull($this->company->fresh()->onboarding_dismissed_at);
    }
}
