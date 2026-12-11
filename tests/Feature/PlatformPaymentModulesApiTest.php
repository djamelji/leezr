<?php

namespace Tests\Feature;

use App\Core\Billing\PaymentRegistry;
use App\Core\Billing\PlatformPaymentModule;
use App\Core\Modules\ModuleRegistry;
use App\Platform\Models\PlatformRole;
use App\Platform\Models\PlatformUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PlatformPaymentModulesApiTest extends TestCase
{
    use RefreshDatabase;

    protected PlatformUser $platformAdmin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(\Database\Seeders\PlatformSeeder::class);
        ModuleRegistry::sync();
        PaymentRegistry::boot();

        $this->platformAdmin = PlatformUser::create([
            'first_name' => 'Test',
            'last_name' => 'Admin',
            'email' => 'testadmin@test.com',
            'password' => 'P@ssw0rd!Strong',
        ]);

        $superAdmin = PlatformRole::where('key', 'super_admin')->first();
        $this->platformAdmin->roles()->attach($superAdmin);
    }

    public function test_unauthenticated_blocked(): void
    {
        $response = $this->getJson('/api/platform/billing/payment-modules');

        $response->assertStatus(401);
    }

    public function test_list_modules(): void
    {
        $response = $this->actingAs($this->platformAdmin, 'platform')
            ->getJson('/api/platform/billing/payment-modules');

        $response->assertOk()
            ->assertJsonStructure(['modules']);

        $this->assertIsArray($response->json('modules'));
    }

    public function test_install_known_provider(): void
    {
        $response = $this->actingAs($this->platformAdmin, 'platform')
            ->putJson('/api/platform/billing/payment-modules/internal/install');

        $response->assertOk()
            ->assertJsonPath('message', 'Payment module installed.')
            ->assertJsonPath('module.is_installed', true);
    }

    public function test_activate_requires_installed(): void
    {
        // Create a module row that is NOT installed
        PlatformPaymentModule::create([
            'provider_key' => 'internal',
            'name' => 'Internal (No Payment)',
            'is_installed' => false,
            'is_active' => false,
        ]);

        $response = $this->actingAs($this->platformAdmin, 'platform')
            ->putJson('/api/platform/billing/payment-modules/internal/activate');

        $response->assertStatus(422)
            ->assertJsonPath('message', 'Module must be installed before activation.');
    }

    public function test_activate_installed_module(): void
    {
        // Install first
        $this->actingAs($this->platformAdmin, 'platform')
            ->putJson('/api/platform/billing/payment-modules/internal/install');

        // Then activate
        $response = $this->actingAs($this->platformAdmin, 'platform')
            ->putJson('/api/platform/billing/payment-modules/internal/activate');

        $response->assertOk()
            ->assertJsonPath('message', 'Payment module activated.')
            ->assertJsonPath('module.is_active', true);
    }

    public function test_deactivate_module(): void
    {
        // Install and activate first
        $this->actingAs($this->platformAdmin, 'platform')
            ->putJson('/api/platform/billing/payment-modules/internal/install');

        $this->actingAs($this->platformAdmin, 'platform')
            ->putJson('/api/platform/billing/payment-modules/internal/activate');

        // Deactivate
        $response = $this->actingAs($this->platformAdmin, 'platform')
            ->putJson('/api/platform/billing/payment-modules/internal/deactivate');

        $response->assertOk()
            ->assertJsonPath('message', 'Payment module deactivated.')
            ->assertJsonPath('module.is_active', false);
    }

    public function test_credentials_update_encrypted(): void
    {
        // Install first
        $this->actingAs($this->platformAdmin, 'platform')
            ->putJson('/api/platform/billing/payment-modules/internal/install');

        // Update credentials
        $response = $this->actingAs($this->platformAdmin, 'platform')
            ->putJson('/api/platform/billing/payment-modules/internal/credentials', [
                'credentials' => ['secret_key' => 'sk_test_123'],
            ]);

        $response->assertOk()
            ->assertJsonPath('message', 'Credentials updated.')
            ->assertJsonPath('has_credentials', true);

        // Verify credentials are stored (encrypted column has a non-null value)
        $module = PlatformPaymentModule::where('provider_key', 'internal')->first();
        $this->assertNotNull($module->getRawOriginal('credentials'));
        $this->assertEquals(['secret_key' => 'sk_test_123'], $module->credentials);
    }

    public function test_health_check_internal(): void
    {
        // Install first so the module row exists
        $this->actingAs($this->platformAdmin, 'platform')
            ->putJson('/api/platform/billing/payment-modules/internal/install');

        $response = $this->actingAs($this->platformAdmin, 'platform')
            ->getJson('/api/platform/billing/payment-modules/internal/health');

        $response->assertOk()
            ->assertJsonPath('health.status', 'healthy')
            ->assertJsonStructure(['health', 'checked_at']);
    }

    public function test_install_unknown_provider_404(): void
    {
        $response = $this->actingAs($this->platformAdmin, 'platform')
            ->putJson('/api/platform/billing/payment-modules/nonexistent/install');

        $response->assertStatus(404)
            ->assertJsonPath('message', 'Unknown payment provider.');
    }

    /** Billing audit C5 (2026-12-11) — LIVE Stripe keys are refused outside production, server-side. */
    public function test_live_stripe_keys_refused_outside_production(): void
    {
        $this->actingAs($this->platformAdmin, 'platform')->putJson('/api/platform/billing/payment-modules/stripe/install');
        $fake = fn (string $p) => $p.str_repeat('x', 24); // fake values, never real keys

        foreach ([
            ['mode' => 'live', 'live_publishable_key' => $fake('pk_live_'), 'live_secret_key' => $fake('sk_live_')],
            ['mode' => 'test', 'test_publishable_key' => $fake('pk_live_'), 'test_secret_key' => $fake('sk_live_')],
            ['mode' => 'test', 'test_publishable_key' => $fake('pk_test_'), 'test_secret_key' => $fake('sk_test_'), 'live_secret_key' => $fake('sk_live_')],
        ] as $credentials) {
            $this->actingAs($this->platformAdmin, 'platform')
                ->putJson('/api/platform/billing/payment-modules/stripe/credentials', ['credentials' => $credentials])
                ->assertStatus(422)->assertJsonFragment(['message' => 'Stripe LIVE keys are refused outside production : use TEST keys (pk_test_ / sk_test_).']);
        }
        $this->assertEmpty(PlatformPaymentModule::where('provider_key', 'stripe')->first()->credentials['live_secret_key'] ?? null);

        $this->actingAs($this->platformAdmin, 'platform')
            ->putJson('/api/platform/billing/payment-modules/stripe/credentials', ['credentials' => ['mode' => 'test', 'test_publishable_key' => $fake('pk_test_'), 'test_secret_key' => $fake('sk_test_')]])
            ->assertOk();
    }

    /** Billing audit C5 — keys without a webhook signing secret are not « Actif » : Stripe events would all be refused. */
    public function test_stripe_without_webhook_secret_is_not_active(): void
    {
        config(['billing.stripe.webhook_secret' => null]);
        $fake = fn (string $p) => $p.str_repeat('x', 24);
        $module = PlatformPaymentModule::updateOrCreate(['provider_key' => 'stripe'], ['name' => 'Stripe', 'is_installed' => true, 'is_active' => true,
            'credentials' => ['mode' => 'test', 'test_publishable_key' => $fake('pk_test_'), 'test_secret_key' => $fake('sk_test_')]]);
        $this->assertSame('webhook_missing', $module->fresh()->getConfigurationStatus());

        $module->update(['credentials' => $module->credentials + ['webhook_secret' => $fake('whsec_')]]);
        $this->assertSame('active', $module->fresh()->getConfigurationStatus());
    }
}
