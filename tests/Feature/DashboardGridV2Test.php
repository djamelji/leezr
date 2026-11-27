<?php

namespace Tests\Feature;

use App\Company\RBAC\CompanyPermission;
use App\Company\RBAC\CompanyPermissionCatalog;
use App\Company\RBAC\CompanyRole;
use App\Core\Billing\PaymentRegistry;
use App\Core\Jobdomains\Jobdomain;
use App\Core\Jobdomains\JobdomainRegistry;
use App\Core\Models\Company;
use App\Core\Models\User;
use App\Core\Modules\CompanyModule;
use App\Core\Modules\ModuleRegistry;
use App\Modules\Dashboard\DashboardWidgetRegistry;
use App\Platform\Models\PlatformRole;
use App\Platform\Models\PlatformUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * ADR-149 D4e.3: Dashboard Grid V2 feature tests.
 */
class DashboardGridV2Test extends TestCase
{
    use RefreshDatabase;

    private PlatformUser $platformAdmin;
    private User $owner;
    private User $member;
    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(\Database\Seeders\PlatformSeeder::class);
        ModuleRegistry::sync();
        PaymentRegistry::boot();
        CompanyPermissionCatalog::sync();
        DashboardWidgetRegistry::clearCache();
        DashboardWidgetRegistry::boot();
        JobdomainRegistry::sync();

        // Platform admin
        $this->platformAdmin = PlatformUser::create([
            'first_name' => 'Admin',
            'last_name' => 'Test',
            'email' => 'admin-v2@test.com',
            'password' => 'P@ssw0rd!Strong',
        ]);

        $superAdmin = PlatformRole::where('key', 'super_admin')->first();
        $this->platformAdmin->roles()->attach($superAdmin);

        // Company setup
        $this->owner = User::factory()->create();
        $this->member = User::factory()->create();

        $this->company = Company::create(['name' => 'Grid Co', 'slug' => 'grid-co', 'jobdomain_key' => 'logistique']);

        $jobdomain = Jobdomain::where('key', 'logistique')->first();
        $this->company->jobdomains()->attach($jobdomain->id);

        // Enable core.billing module
        CompanyModule::create([
            'company_id' => $this->company->id,
            'module_key' => 'core.billing',
            'is_enabled_for_company' => true,
        ]);

        // Owner membership
        $this->company->memberships()->create([
            'user_id' => $this->owner->id,
            'role' => 'owner',
        ]);

        // Member with limited role (no manage-structure)
        $viewerRole = CompanyRole::create([
            'company_id' => $this->company->id,
            'key' => 'viewer',
            'name' => 'Viewer',
            'is_system' => true,
        ]);

        $viewerRole->permissions()->sync(
            CompanyPermission::whereIn('key', ['members.view'])
                ->pluck('id')->toArray(),
        );

        $this->company->memberships()->create([
            'user_id' => $this->member->id,
            'role' => 'user',
            'company_role_id' => $viewerRole->id,
        ]);
    }

    private function actAsPlatform(PlatformUser $user)
    {
        return $this->actingAs($user, 'platform');
    }

    private function actAsCompany(User $user)
    {
        return $this->actingAs($user)->withHeaders(['X-Company-Id' => $this->company->id]);
    }

    // ── Platform: layout GET returns x/y/w/h ──

    public function test_platform_layout_get_returns_grid_format(): void
    {
        // ADR-746 : le défaut backend est désormais vide (le frontend compose la
        // disposition éditoriale). On enregistre d'abord un layout pour vérifier le
        // format x/y/w/h réellement renvoyé par l'API.
        $this->actAsPlatform($this->platformAdmin)
            ->putJson('/api/platform/dashboard/layout', [
                'layout' => [
                    ['key' => 'billing.revenue_trend', 'x' => 0, 'y' => 0, 'w' => 8, 'h' => 4, 'scope' => 'global', 'config' => ['period' => '30d']],
                ],
            ])->assertOk();

        $response = $this->actAsPlatform($this->platformAdmin)
            ->getJson('/api/platform/dashboard/layout');

        $response->assertOk();
        $layout = $response->json('layout');

        $this->assertIsArray($layout);
        $this->assertNotEmpty($layout);

        // Verify x/y/w/h fields
        $first = $layout[0];
        $this->assertArrayHasKey('x', $first);
        $this->assertArrayHasKey('y', $first);
        $this->assertArrayHasKey('w', $first);
        $this->assertArrayHasKey('h', $first);
    }

    // ── Platform: layout PUT validates and rejects overlap ──

    public function test_platform_layout_put_rejects_overlap(): void
    {
        $response = $this->actAsPlatform($this->platformAdmin)
            ->putJson('/api/platform/dashboard/layout', [
                'layout' => [
                    ['key' => 'billing.revenue_trend', 'x' => 0, 'y' => 0, 'w' => 8, 'h' => 4, 'scope' => 'global', 'config' => []],
                    ['key' => 'billing.refund_ratio', 'x' => 4, 'y' => 0, 'w' => 4, 'h' => 3, 'scope' => 'global', 'config' => []],
                ],
            ]);

        $response->assertStatus(422);
        $this->assertStringContainsString('overlap', $response->json('errors.0'));
    }

    // ── Platform: presets endpoint ──

    public function test_platform_presets_endpoint(): void
    {
        $response = $this->actAsPlatform($this->platformAdmin)
            ->getJson('/api/platform/dashboard/layout/presets');

        $response->assertOk();
        $this->assertArrayHasKey('presets', $response->json());
    }

    // ── Company: catalog filtered by audience (ADR-152) ──

    public function test_company_catalog_excludes_platform_audience_widgets(): void
    {
        $response = $this->actAsCompany($this->owner)
            ->getJson('/api/dashboard/widgets/catalog');

        $response->assertOk();

        $widgets = $response->json('widgets');
        $platformWidgets = array_filter($widgets, fn ($w) => $w['audience'] === 'platform');
        $this->assertEmpty($platformWidgets, 'Company catalog must exclude platform-audience widgets.');
        $companyWidgets = array_filter($widgets, fn ($w) => $w['audience'] === 'company');
        $this->assertCount(8, $companyWidgets, 'Company catalog must include company-audience widgets: 5 compliance + documents.detail + onboarding + plan badge (ADR-327, ADR-372, ADR-745).');
    }

    // ── Company: batch resolve forces company scope ──

    public function test_company_batch_resolve_rejects_platform_only_widgets(): void
    {
        // ADR-371: batchResolve now filters through user's catalog.
        // Platform-only widgets are not in the company catalog.
        $response = $this->actAsCompany($this->owner)
            ->postJson('/api/dashboard/widgets/data', [
                'widgets' => [
                    ['key' => 'billing.revenue_trend', 'period' => '30d'],
                ],
            ]);

        $response->assertOk();

        $result = $response->json('results.0');
        $this->assertEquals('not_found', $result['error']);
    }

    // ── Company: layout CRUD ──

    public function test_company_layout_get_returns_empty_by_default(): void
    {
        $response = $this->actAsCompany($this->owner)
            ->getJson('/api/dashboard/layout');

        $response->assertOk();
        $this->assertEquals([], $response->json('layout'));
    }

    public function test_company_layout_put_saves(): void
    {
        $layout = [
            ['key' => 'compliance.rate', 'x' => 0, 'y' => 0, 'w' => 6, 'h' => 4, 'scope' => 'company', 'config' => []],
        ];

        $response = $this->actAsCompany($this->owner)
            ->putJson('/api/dashboard/layout', ['layout' => $layout]);

        $response->assertOk();
        $this->assertCount(1, $response->json('layout'));

        // Verify GET returns saved layout
        $response = $this->actAsCompany($this->owner)
            ->getJson('/api/dashboard/layout');

        $response->assertOk();
        $this->assertEquals('compliance.rate', $response->json('layout.0.key'));
    }

    // ── Company: manage-structure guard ──

    // ADR-914 A (FA-23) — the layout is PERSONAL : any member may arrange his own home, but a widget outside his
    // permissioned catalogue is never stored (the « administrative » flag no longer gates it).
    public function test_company_layout_put_requires_manage_structure(): void
    {
        $layout = [
            ['key' => 'billing.revenue_trend', 'x' => 0, 'y' => 0, 'w' => 8, 'h' => 4, 'scope' => 'company', 'config' => []],
        ];

        $response = $this->actAsCompany($this->member)
            ->putJson('/api/dashboard/layout', ['layout' => $layout]);

        $response->assertOk();
        $this->assertNotContains('billing.revenue_trend', array_column($response->json('layout'), 'key'), 'a widget outside the catalogue is never stored');
    }

    // ── Company: suggestions endpoint ──

    public function test_company_suggestions_returns_empty_by_default(): void
    {
        $response = $this->actAsCompany($this->owner)
            ->getJson('/api/dashboard/suggestions');

        $response->assertOk();
        $this->assertEquals([], $response->json('suggestions'));
    }

    // ── Company: layout PUT rejects overlap ──

    public function test_company_layout_put_rejects_overlap(): void
    {
        $response = $this->actAsCompany($this->owner)
            ->putJson('/api/dashboard/layout', [
                'layout' => [
                    ['key' => 'billing.revenue_trend', 'x' => 0, 'y' => 0, 'w' => 8, 'h' => 4, 'scope' => 'company', 'config' => []],
                    ['key' => 'billing.refund_ratio', 'x' => 4, 'y' => 0, 'w' => 4, 'h' => 3, 'scope' => 'company', 'config' => []],
                ],
            ]);

        $response->assertStatus(422);
    }

    // ── ADR-150/151: Company dashboard API loads correctly ──

    public function test_company_dashboard_layout_roundtrip(): void
    {
        // 1. Catalog returns company-audience widgets (platform billing are excluded, ADR-327 + ADR-372)
        $catalog = $this->actAsCompany($this->owner)
            ->getJson('/api/dashboard/widgets/catalog');

        $catalog->assertOk();
        $this->assertCount(8, $catalog->json('widgets'), 'Company catalog must include 8 company-audience widgets (5 compliance + documents.detail + onboarding + plan badge). ADR-745.');

        // 2. Layout CRUD still works. ADR-816 : GET only returns widgets of the user's AUTHORISED company
        // catalogue (a platform widget stored in a company layout could never resolve there anyway).
        $layout = [
            ['key' => 'compliance.rate', 'x' => 0, 'y' => 0, 'w' => 6, 'h' => 4, 'scope' => 'company', 'config' => ['period' => '30d']],
            ['key' => 'billing.plan_badge', 'x' => 0, 'y' => 4, 'w' => 12, 'h' => 3, 'scope' => 'company', 'config' => []],
            ['key' => 'billing.refund_ratio', 'x' => 6, 'y' => 0, 'w' => 4, 'h' => 3, 'scope' => 'company', 'config' => []],
        ];

        $this->actAsCompany($this->owner)
            ->putJson('/api/dashboard/layout', ['layout' => $layout])
            ->assertOk();

        // 3. Layout persisted
        $get = $this->actAsCompany($this->owner)
            ->getJson('/api/dashboard/layout');

        $get->assertOk();
        $this->assertCount(2, $get->json('layout'));
    }

    public function test_company_empty_state_returns_empty_layout(): void
    {
        // New company with no saved layout returns empty array
        $response = $this->actAsCompany($this->owner)
            ->getJson('/api/dashboard/layout');

        $response->assertOk();
        $this->assertIsArray($response->json('layout'));
        $this->assertEmpty($response->json('layout'));
    }
}
