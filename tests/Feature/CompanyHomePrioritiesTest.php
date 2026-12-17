<?php

namespace Tests\Feature;

use App\Company\RBAC\CompanyPermission;
use App\Company\RBAC\CompanyPermissionCatalog;
use App\Company\RBAC\CompanyRole;
use App\Core\Jobdomains\Jobdomain;
use App\Core\Markets\Market;
use App\Core\Models\Company;
use App\Core\Models\Membership;
use App\Core\Models\User;
use App\Core\Modules\CompanyModuleActivationReason;
use App\Core\Modules\PlatformModule;
use App\Core\Workforce\Employee;
use App\Core\Workforce\PayrollRun;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * PRODUCT-UX-3 / P2-A (ADR-682) — accueil orienté actions.
 * Garanties : RBAC, aucune donnée salariale, fix de la fuite paie du dashboard statistics,
 * scope label, et comptes de priorités réels.
 */
class CompanyHomePrioritiesTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();
        Model::unguard();
        Jobdomain::create(['key' => 'logistique', 'label' => 'L', 'default_modules' => ['workforce', 'workforce_payroll']]);
        Market::create(['key' => 'FR', 'name' => 'France', 'currency' => 'EUR', 'locale' => 'fr-FR', 'timezone' => 'Europe/Paris', 'vat_rate_bps' => 2000, 'dial_code' => '+33', 'flag_code' => 'fr', 'flag_svg' => '']);
        PlatformModule::create(['key' => 'workforce', 'name' => 'W', 'is_enabled_globally' => true]);
        PlatformModule::create(['key' => 'workforce_payroll', 'name' => 'P', 'is_enabled_globally' => true]);
        CompanyPermissionCatalog::sync();

        $this->company = Company::create(['name' => 'Home Co', 'slug' => 'home-co', 'jobdomain_key' => 'logistique', 'market_key' => 'FR']);
        foreach (['workforce', 'workforce_payroll'] as $m) {
            CompanyModuleActivationReason::create(['company_id' => $this->company->id, 'module_key' => $m, 'reason' => CompanyModuleActivationReason::REASON_DIRECT]);
        }
        \App\Core\Modules\ModuleRegistry::clearCache();

        // Active employee WITHOUT contract → onboarding_incomplete = 1.
        Employee::withoutGlobalScopes()->create(['company_id' => $this->company->id, 'first_name' => 'Sol', 'last_name' => 'Oh', 'employee_number' => 'E1', 'hire_date' => '2024-01-01', 'status' => Employee::STATUS_ACTIVE]);

        // Draft payroll run with gross → payroll_to_control = 1, and a gross to (not) leak.
        PayrollRun::withoutGlobalScopes()->create(['company_id' => $this->company->id, 'period_start' => '2026-01-01', 'period_end' => '2026-01-31', 'currency' => 'EUR', 'status' => PayrollRun::STATUS_DRAFT, 'employee_count' => 1, 'total_gross_cents' => 654321]);

        Model::reguard();
    }

    private function userWith(array $perms): User
    {
        $u = User::factory()->create();
        $role = CompanyRole::create(['company_id' => $this->company->id, 'key' => 'r-'.uniqid(), 'name' => 'R', 'is_system' => false, 'is_administrative' => true]);
        $role->permissions()->sync(CompanyPermission::whereIn('key', $perms)->pluck('id')->toArray());
        Membership::create(['user_id' => $u->id, 'company_id' => $this->company->id, 'role' => 'user', 'company_role_id' => $role->id]);

        return $u;
    }

    private function owner(): User
    {
        $u = User::factory()->create();
        Membership::create(['user_id' => $u->id, 'company_id' => $this->company->id, 'role' => 'owner']);

        return $u;
    }

    private function apiGet(User $u, string $path)
    {
        return $this->actingAs($u)->getJson('/api'.$path, ['X-Company-Id' => $this->company->id]);
    }

    public function test_priorities_require_workforce_view(): void
    {
        $this->apiGet($this->userWith(['workforce.leave_request']), '/workforce/dashboard/priorities')->assertForbidden();
    }

    public function test_priorities_expose_counts_without_any_salary(): void
    {
        $res = $this->apiGet($this->owner(), '/workforce/dashboard/priorities');
        $res->assertOk();
        // Onboarding + payroll priorities present with real counts.
        $res->assertJsonFragment(['key' => 'onboarding_incomplete']);
        $res->assertJsonFragment(['key' => 'payroll_to_control']);
        // NO salary field or amount anywhere.
        $body = $res->getContent();
        foreach (['_cents', 'total_gross', '654321', 'base_salary', 'net_payable'] as $leak) {
            $this->assertStringNotContainsString($leak, $body, "home priorities must not expose {$leak}");
        }
    }

    public function test_scope_label_is_team_for_non_view_all(): void
    {
        // workforce.view WITHOUT workforce.manage → hasViewAll('employee') = false → team.
        $res = $this->apiGet($this->userWith(['workforce.view']), '/workforce/dashboard/priorities');
        $res->assertOk()->assertJsonFragment(['scope' => 'team']);
        // Owner → global scope.
        $this->apiGet($this->owner(), '/workforce/dashboard/priorities')->assertJsonFragment(['scope' => 'all']);
    }

    public function test_dashboard_statistics_no_longer_leaks_payroll_gross_without_comp(): void
    {
        // Management user WITHOUT compensation_read must not receive payroll gross amounts.
        $noComp = $this->userWith(['workforce.view', 'workforce.payroll_prepare']);
        $res = $this->apiGet($noComp, '/workforce/dashboard/statistics');
        $res->assertOk();
        $this->assertStringNotContainsString('total_gross_cents', $res->getContent());
        $this->assertStringNotContainsString('654321', $res->getContent());
        // But the draft count is preserved (badge).
        $res->assertJsonPath('badges.draft_payrolls', 1);

        // Owner sees the gross.
        $this->apiGet($this->owner(), '/workforce/dashboard/statistics')->assertOk()->assertSee('total_gross_cents');
    }

    /** ADR-953.2 (P1-8) — contract deadlines reach the home with the HR cockpit's windows (end ≤ 30 d, probation ≤ 14 d) */
    public function test_contract_deadlines_reach_the_home(): void
    {
        \Carbon\Carbon::setTestNow('2026-12-09 09:00:00');
        Model::unguard();
        $mk = function (string $n, array $c) {
            $e = Employee::withoutGlobalScopes()->create(['company_id' => $this->company->id, 'first_name' => $n, 'last_name' => 'D', 'employee_number' => 'E-'.$n, 'hire_date' => '2026-01-01', 'status' => Employee::STATUS_ACTIVE]);
            \App\Core\Workforce\EmploymentContract::withoutGlobalScopes()->create($c + ['company_id' => $this->company->id, 'employee_id' => $e->id, 'contract_type' => 'cdd', 'work_model_key' => 'horaire',
                'weekly_hours' => 35, 'start_date' => '2026-06-01', 'status' => 'active', 'is_current' => true]);
        };
        $mk('Cdd', ['end_date' => '2026-12-18']);                                    // in 9 days : counted
        $mk('Essai', ['contract_type' => 'cdi', 'probation_end_date' => '2026-12-15']); // in 6 days : counted
        $mk('Loin', ['end_date' => '2027-03-01']);                                   // too far : not counted
        Model::reguard();

        $p = collect($this->apiGet($this->owner(), '/workforce/dashboard/priorities')->assertOk()->json('priorities'))->firstWhere('key', 'contract_deadlines');
        $this->assertSame(2, $p['count']);
        $this->assertSame('#cockpit-watch', $p['to']['hash'], 'opens the deadlines of the HR cockpit');
        \Carbon\Carbon::setTestNow();
    }

    /** R2.3 Q1 — the home says which priority / decision sources the reader holds, from each provider's OWN gate. */
    public function test_r23_q1_sources_follow_each_providers_own_gate(): void
    {
        $sources = fn (User $u) => $this->apiGet($u, '/dashboard/priorities')->assertOk()->json('sources');

        // payroll preparer : payroll_validate denied → no payroll decisions ; workforce.view denied → no workforce priorities
        $prep = $sources($this->userWith(['workforce.payroll_prepare', 'workforce.payroll_export', 'workforce.compensation_read']));
        $this->assertSame([], $prep, 'no source at all → no priorities block');

        // payroll validator : its decisions are its one source
        $val = $sources($this->userWith(['workforce.payroll_prepare', 'workforce.payroll_validate', 'workforce.payroll_export', 'workforce.compensation_read']));
        $this->assertContains('payroll_decisions', $val);
        $this->assertNotContains('workforce_home_priorities', $val);
        $this->assertNotContains('workforce_decisions', $val);

        // owner : every gate granted
        $own = $sources($this->owner());
        foreach (['payroll_decisions', 'workforce_home_priorities', 'workforce_decisions'] as $key) {
            $this->assertContains($key, $own);
        }
    }

    /** R2.3 Q1 — every registered provider declares its gate (no provider can be left out of `sources`). */
    public function test_r23_q1_every_provider_is_a_home_source(): void
    {
        foreach (\App\Core\Modules\ModuleRegistry::forScope('company') as $manifest) {
            foreach ([...$manifest->capabilities->priorityProviders, ...$manifest->capabilities->decisionProviders] as $class) {
                $this->assertTrue(is_subclass_of($class, \App\Core\Home\HomeSource::class), "{$class} implements HomeSource");
            }
        }
    }
}
