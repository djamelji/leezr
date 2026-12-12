<?php

namespace Tests\Feature;

use App\Company\RBAC\CompanyPermission;
use App\Company\RBAC\CompanyPermissionCatalog;
use App\Company\RBAC\CompanyRole;
use App\Core\Models\Company;
use App\Core\Models\User;
use App\Core\Modules\CompanyModule;
use App\Core\Modules\ModuleRegistry;
use App\Modules\Dashboard\DashboardWidgetRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * ADR-966.26 — the home is the minimal state every signed-in member of a company may land on : its route declares no
 * module, permission nor surface (home.vue has no definePage), and every request it makes is either ungated or decided by
 * the server's personal capabilities (ADR-769). Proven here for the cases that could make it refuse.
 */
class Adr96626HomeLandingTest extends TestCase
{
    use RefreshDatabase;

    private Company $a;

    private Company $b;

    private User $user;

    private CompanyRole $role;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        ModuleRegistry::sync();
        $this->seed(\Database\Seeders\ModuleProductConfigSeeder::class);
        CompanyPermissionCatalog::sync();
        \App\Core\Jobdomains\JobdomainRegistry::sync();
        DashboardWidgetRegistry::clearCache();
        DashboardWidgetRegistry::boot();
        $this->a = $this->company('Alpha');
        $this->b = $this->company('Beta');
        $this->user = User::factory()->create();
        $this->role = CompanyRole::create(['company_id' => $this->a->id, 'key' => 'staff', 'name' => 'Staff', 'is_administrative' => false]);
        $this->role->permissions()->sync(CompanyPermission::whereIn('key', ['workforce.view', 'workforce.leave_request'])->pluck('id'));
        $this->a->memberships()->create(['user_id' => $this->user->id, 'role' => 'user', 'company_role_id' => $this->role->id]);
        $roleB = CompanyRole::create(['company_id' => $this->b->id, 'key' => 'none', 'name' => 'None', 'is_administrative' => false]);
        $this->b->memberships()->create(['user_id' => $this->user->id, 'role' => 'user', 'company_role_id' => $roleB->id]);
    }

    private function company(string $name): Company
    {
        $c = Company::create(['name' => $name, 'slug' => 'c-'.uniqid(), 'plan_key' => 'pro', 'jobdomain_key' => 'logistique']);
        $c->jobdomains()->attach(\App\Core\Jobdomains\Jobdomain::where('key', 'logistique')->value('id'));
        foreach (ModuleRegistry::forScope('company') as $key => $def) {
            CompanyModule::updateOrCreate(['company_id' => $c->id, 'module_key' => $key], ['is_enabled_for_company' => true]);
            if ($def->type !== 'core') {
                \App\Core\Modules\CompanyModuleActivationReason::create(['company_id' => $c->id, 'module_key' => $key, 'reason' => \App\Core\Modules\CompanyModuleActivationReason::REASON_DIRECT]);
            }
        }

        return $c;
    }

    /** every request the home makes, for this company : none may be refused */
    private function assertHomeServes(Company $c, string $why): void
    {
        $as = fn () => $this->actingAs($this->user)->withHeaders(['X-Company-Id' => $c->id]);
        foreach (['/api/profile/space', '/api/dashboard/layout', '/api/dashboard/widgets/catalog', '/api/dashboard/suggestions', '/api/dashboard/priorities', '/api/decisions'] as $url) {
            $this->assertSame(200, $as()->getJson($url)->status(), "$why : GET $url");
        }
        $keys = collect($as()->getJson('/api/dashboard/widgets/catalog')->json('widgets'))->pluck('key')->all();
        if ($keys !== []) { // the home asks only when it has widgets (dashboard.store : `if (missing.length)`)
            $r = $as()->postJson('/api/dashboard/widgets/data', ['widgets' => array_map(fn ($k) => ['key' => $k, 'period' => '30d'], $keys)]);
            $this->assertSame(200, $r->status(), "$why : widgets of its catalogue ".$r->getContent());
        }
    }

    public function test_the_home_is_served_without_any_business_right(): void
    {
        $this->assertHomeServes($this->b, 'role without any permission');
    }

    public function test_the_home_is_served_after_permissions_were_withdrawn_between_two_sign_ins(): void
    {
        $this->assertHomeServes($this->a, 'with rights');
        $this->role->permissions()->sync([]);
        $this->assertHomeServes($this->a, 'rights withdrawn');
    }

    public function test_the_home_is_served_after_the_module_previously_used_was_deactivated(): void
    {
        \App\Core\Workforce\Employee::withoutGlobalScopes()->create(['company_id' => $this->a->id, 'user_id' => $this->user->id, 'first_name' => 'Ana', 'last_name' => 'Test', 'status' => 'active', 'hire_date' => '2025-01-01']);
        $space = fn () => $this->actingAs($this->user)->withHeaders(['X-Company-Id' => $this->a->id])->getJson('/api/profile/space')->assertOk()->json('capabilities.time_clock');
        $this->assertTrue($space(), 'before : the home loads the employee clock');
        $off = \App\Core\Modules\ModuleActivationEngine::disable($this->a, 'workforce', true); // the real deactivation, dependants included
        $this->assertTrue($off['success'], json_encode($off));
        $this->assertHomeServes($this->a, 'workforce deactivated');
        $this->assertFalse($space(), 'after : the server announces no clock, so the home calls no Workforce API (ADR-769)');
        $this->assertSame(403, $this->actingAs($this->user)->withHeaders(['X-Company-Id' => $this->a->id])->getJson('/api/workforce/me')->status(), 'the module is really off');
    }

    public function test_the_home_is_served_in_the_company_switched_to_and_never_in_a_company_left(): void
    {
        $this->assertHomeServes($this->a, 'company A');
        $this->assertHomeServes($this->b, 'switched to company B');
        $this->a->memberships()->where('user_id', $this->user->id)->delete();
        $this->assertHomeServes($this->b, 'company B after leaving A');
        $this->assertContains($this->actingAs($this->user)->withHeaders(['X-Company-Id' => $this->a->id])->getJson('/api/dashboard/layout')->status(), [403, 404], 'a previous context is never served');
    }
}
