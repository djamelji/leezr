<?php

namespace Tests\Feature;

use App\Company\RBAC\CompanyPermission;
use App\Company\RBAC\CompanyRole;
use App\Core\Models\Company;
use App\Core\Models\Membership;
use App\Core\Models\Shipment;
use App\Core\Models\User;
use App\Core\Modules\CompanyModule;
use App\Core\Workforce\Employee;
use App\Core\Workforce\EmploymentContract;
use App\Core\Workforce\JobRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\ActivatesCompanyModules;
use Tests\Support\SetsUpCompanyRbac;
use Tests\TestCase;

/**
 * ADR-935 — Company global search : entries = the menu's own filters (+ search-only entries), data = sources of the
 * active modules, each applying its endpoint's rule. A user without the right learns neither title, existence nor count.
 */
class Adr935GlobalSearchTest extends TestCase
{
    use ActivatesCompanyModules, RefreshDatabase, SetsUpCompanyRbac;

    private Company $a;

    private Company $b;

    private User $owner;

    private User $hr;

    private User $driver;

    private User $otherDriver;

    private User $finance;

    private CompanyRole $hrRole;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        $this->a = Company::create(['name' => 'A', 'slug' => 'a-'.uniqid(), 'jobdomain_key' => 'logistique', 'plan_key' => 'pro']);
        $this->b = Company::create(['name' => 'B', 'slug' => 'b-'.uniqid(), 'jobdomain_key' => 'logistique', 'plan_key' => 'pro']);
        // entitlement = the trade's modules ; activation = per company (same set-up as the M7 tests)
        $mods = ['workforce', 'workforce_planning', 'workforce_leave', 'workforce_payroll', 'workforce_contract', 'logistics_shipments'];
        \App\Core\Jobdomains\Jobdomain::where('key', 'logistique')->update(['default_modules' => $mods]);
        foreach ([$this->a, $this->b] as $c) {
            $this->activateCompanyModules($c);
            foreach ($mods as $m) {
                \App\Core\Modules\CompanyModuleActivationReason::firstOrCreate(['company_id' => $c->id, 'module_key' => $m], ['reason' => \App\Core\Modules\CompanyModuleActivationReason::REASON_DIRECT]);
            }
        }
        $admin = $this->setUpCompanyRbac($this->a);
        $this->owner = $this->member($this->a, $admin, 'owner');
        $this->hrRole = $this->role($this->a, 'hr', ['workforce.view', 'workforce.view_all', 'workforce.manage', 'workforce.contracts', 'members.view'], true);
        $this->hr = $this->member($this->a, $this->hrRole);
        $driverRole = $this->role($this->a, 'driver', ['shipments.view_own', 'shipments.manage_status'], false);
        $this->driver = $this->member($this->a, $driverRole);
        $this->otherDriver = $this->member($this->a, $driverRole);
        $this->finance = $this->member($this->a, $this->role($this->a, 'finance', ['billing.manage'], true));

        $job = JobRole::withoutGlobalScopes()->create(['company_id' => $this->a->id, 'title' => 'Chauffeur-livreur']);
        $e = Employee::withoutGlobalScopes()->create(['company_id' => $this->a->id, 'first_name' => 'Zéphyrine', 'last_name' => 'Quartz', 'status' => 'active', 'hire_date' => '2026-01-05', 'job_role_id' => $job->id]);
        EmploymentContract::withoutGlobalScopes()->create(['company_id' => $this->a->id, 'employee_id' => $e->id, 'contract_type' => 'cdi', 'work_model_key' => 'horaire', 'status' => 'active', 'is_current' => true, 'start_date' => '2026-01-05']);
        Employee::withoutGlobalScopes()->create(['company_id' => $this->b->id, 'first_name' => 'Barnabé', 'last_name' => 'Onlyinb', 'status' => 'active', 'hire_date' => '2026-01-05']);
        foreach ([[$this->driver, 'SHP-MINE-001'], [$this->otherDriver, 'SHP-OTHER-002']] as [$u, $ref]) {
            Shipment::create(['company_id' => $this->a->id, 'created_by_user_id' => $this->owner->id, 'assigned_to_user_id' => $u->id, 'reference' => $ref, 'status' => 'planned', 'origin_address' => 'Lyon', 'destination_address' => 'Paris']);
        }
    }

    private function role(Company $c, string $key, array $perms, bool $administrative): CompanyRole
    {
        $r = CompanyRole::create(['company_id' => $c->id, 'key' => $key, 'name' => $key, 'is_system' => false, 'is_administrative' => $administrative]);
        $r->permissions()->sync(CompanyPermission::whereIn('key', $perms)->pluck('id')->all());

        return $r;
    }

    private function member(Company $c, ?CompanyRole $role, string $base = 'user'): User
    {
        $u = User::factory()->create();
        Membership::create(['user_id' => $u->id, 'company_id' => $c->id, 'role' => $base, 'company_role_id' => $role?->id]);

        return $u;
    }

    private function req(User $u, string $uri, ?Company $c = null)
    {
        return $this->actingAs($u)->withHeaders(['X-Company-Id' => ($c ?? $this->a)->id])->getJson('/api/'.$uri);
    }

    private function entryKeys(User $u): array
    {
        return array_column($this->req($u, 'company/search/entries')->assertOk()->json('entries'), 'key');
    }

    private function found(User $u, string $q, ?Company $c = null): array
    {
        $res = $this->req($u, 'company/search?q='.urlencode($q), $c)->assertOk();

        return collect($res->json('groups'))->mapWithKeys(fn ($g) => [$g['key'] => array_column($g['rows'], 'title')])->all();
    }

    public function test_owner_finds_pages_actions_and_authorised_data(): void
    {
        $keys = $this->entryKeys($this->owner);
        foreach (['people', 'workforce-planning', 'workforce-payroll', 'billing', 'search-hire', 'search-dsn', 'search-billing-invoices', 'team.add-person', 'search-shipment-create'] as $k) {
            $this->assertContains($k, $keys, $k);
        }
        $this->assertNotContains('team.generate-contract', $keys, 'a person-context action needs its subject');
        $g = $this->found($this->owner, 'quartz');
        $this->assertContains('Zéphyrine Quartz', $g['people']);
        $this->assertContains('Zéphyrine Quartz', $g['contracts']);
        $this->assertContains('Chauffeur-livreur', $this->found($this->owner, 'chauffeur')['functions']);
        $this->assertEqualsCanonicalizing(['SHP-MINE-001', 'SHP-OTHER-002'], $this->found($this->owner, 'SHP')['shipments']);
        // accent-insensitive (MySQL *_ci, folded in memory for people)
        $this->assertContains('Zéphyrine Quartz', $this->found($this->owner, 'zephyrine')['people']);
    }

    public function test_hr_manager_gets_hr_results_but_no_finance_nor_collective_shipments(): void
    {
        $keys = $this->entryKeys($this->hr);
        $this->assertContains('search-hire', $keys);
        $this->assertNotContains('billing', $keys);
        $this->assertNotContains('search-billing-invoices', $keys);
        $this->assertNotContains('shipments', $keys);
        $g = $this->found($this->hr, 'quartz');
        $this->assertArrayHasKey('people', $g);
        $this->assertArrayHasKey('contracts', $g);
        $this->assertArrayNotHasKey('shipments', $this->found($this->hr, 'SHP'));
    }

    public function test_driver_sees_only_own_deliveries_and_nothing_confidential(): void
    {
        $keys = $this->entryKeys($this->driver);
        $this->assertContains('my-deliveries', $keys);
        $this->assertNotContains('people', $keys);
        $this->assertNotContains('search-hire', $keys);
        $res = $this->req($this->driver, 'company/search?q=SHP')->assertOk();
        $this->assertSame([['SHP-MINE-001']], collect($res->json('groups'))->pluck('rows')->map(fn ($r) => array_column($r, 'title'))->all());
        $this->assertSame('company-my-deliveries-id', $res->json('groups.0.rows.0.to.name'));
        $this->assertStringNotContainsString('SHP-OTHER', $res->getContent());
        $none = $this->req($this->driver, 'company/search?q=quartz')->assertOk();
        $this->assertSame([], $none->json('groups'));
        $this->assertStringNotContainsString('Quartz', $none->getContent());
    }

    public function test_finance_without_hr_rights_gets_no_employee_data(): void
    {
        $keys = $this->entryKeys($this->finance);
        $this->assertContains('search-billing-invoices', $keys);
        $this->assertNotContains('people', $keys);
        $this->assertNotContains('workforce-payroll', $keys);
        $res = $this->req($this->finance, 'company/search?q=quartz')->assertOk();
        $this->assertSame([], $res->json('groups'));
        $this->assertStringNotContainsString('Quartz', $this->req($this->finance, 'company/search?q=chauffeur')->getContent());
    }

    public function test_companies_are_isolated(): void
    {
        $this->assertSame([], $this->req($this->owner, 'company/search?q=onlyinb')->assertOk()->json('groups'));
        $this->req($this->owner, 'company/search?q=onlyinb', $this->b)->assertForbidden();
        $this->req($this->owner, 'company/search/entries', $this->b)->assertForbidden();
    }

    public function test_a_disabled_module_yields_neither_entries_nor_data(): void
    {
        \App\Core\Modules\CompanyModuleActivationReason::where('company_id', $this->a->id)->whereIn('module_key', ['workforce', 'workforce_planning', 'workforce_leave', 'workforce_payroll', 'workforce_contract', 'logistics_shipments'])->delete();
        CompanyModule::where('company_id', $this->a->id)->whereIn('module_key', ['workforce', 'workforce_planning', 'workforce_leave', 'workforce_payroll', 'workforce_contract', 'logistics_shipments'])->update(['is_enabled_for_company' => false]);
        $this->assertFalse(\App\Core\Modules\ModuleGate::isActive($this->a, 'workforce'));
        $keys = $this->entryKeys($this->owner);
        foreach (['search-hire', 'workforce-planning', 'search-dsn', 'shipments', 'search-shipment-create'] as $k) {
            $this->assertNotContains($k, $keys, $k);
        }
        $g = $this->found($this->owner, 'quartz');
        $this->assertArrayNotHasKey('contracts', $g);
        $this->assertArrayNotHasKey('functions', $this->found($this->owner, 'chauffeur'));
        $this->assertArrayNotHasKey('shipments', $this->found($this->owner, 'SHP'));
    }

    public function test_a_permission_removed_during_the_session_disappears_at_the_next_request(): void
    {
        $this->assertArrayHasKey('contracts', $this->found($this->hr, 'quartz'));
        $this->assertContains('search-hire', $this->entryKeys($this->hr));
        $this->hrRole->permissions()->sync(CompanyPermission::whereIn('key', ['members.view'])->pluck('id')->all());
        $this->assertArrayNotHasKey('contracts', $this->found($this->hr, 'quartz'));
        $this->assertNotContains('search-hire', $this->entryKeys($this->hr));
    }

    public function test_query_bounds_and_throttle(): void
    {
        $this->req($this->owner, 'company/search')->assertStatus(422);
        $this->req($this->owner, 'company/search?q='.str_repeat('a', 81))->assertStatus(422);
        $this->assertSame([], $this->req($this->owner, 'company/search?q=q')->assertOk()->json('groups'));
        $this->assertSame([], $this->req($this->owner, 'company/search?q=%25%25')->assertOk()->json('groups'), 'LIKE wildcards are literal');
        $route = collect(app('router')->getRoutes())->first(fn ($r) => $r->uri() === 'api/company/search');
        $this->assertTrue(collect($route->gatherMiddleware())->contains(fn ($m) => str_starts_with($m, 'throttle:')));
        $this->postJson('/api/logout');
        auth()->forgetGuards();
        $this->withHeaders(['X-Company-Id' => $this->a->id])->getJson('/api/company/search?q=quartz')->assertUnauthorized();
    }
}
