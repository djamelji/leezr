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
use App\Core\Modules\CompanyModule;
use App\Core\Modules\CompanyModuleActivationReason;
use App\Core\Modules\ModuleActivationEngine;
use App\Core\Modules\ModuleGate;
use App\Core\Modules\ModuleHistoryAccess;
use App\Core\Modules\ModuleLifecycle;
use App\Core\Modules\PlatformModule;
use App\Core\Workforce\PayrollRun;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * P3-b — the history of a deactivated module is consulted read-only, through an EXPLICIT policy closed by default : only
 * the routes a module declares as historical reads (module.history), only for a module archived for this company, with
 * the route's own permission and the company isolation kept. Never a GET opened by its method ; nothing written.
 */
class P3bModuleHistoryTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        Model::unguard();
        Jobdomain::create(['key' => 'logistique', 'label' => 'Logistique', 'default_modules' => ['workforce', 'workforce_leave', 'workforce_payroll']]);
        Market::create(['key' => 'FR', 'name' => 'France', 'currency' => 'EUR', 'locale' => 'fr-FR', 'timezone' => 'Europe/Paris',
            'vat_rate_bps' => 2000, 'dial_code' => '+33', 'flag_code' => 'fr', 'flag_svg' => '']);
        foreach (['workforce', 'workforce_leave', 'workforce_payroll', 'workforce_documents'] as $m) {
            PlatformModule::create(['key' => $m, 'name' => $m, 'is_enabled_globally' => true]);
        }
        CompanyPermissionCatalog::sync();
        $this->company = $this->company('P3b Co');
        $this->owner = User::factory()->create();
        Membership::create(['user_id' => $this->owner->id, 'company_id' => $this->company->id, 'role' => 'owner']);
        Model::reguard();
    }

    private function company(string $name): Company
    {
        $c = Company::create(['name' => $name, 'slug' => 'p3b-'.uniqid(), 'jobdomain_key' => 'logistique', 'market_key' => 'FR']);
        foreach (['workforce', 'workforce_leave', 'workforce_payroll'] as $m) {
            CompanyModuleActivationReason::create(['company_id' => $c->id, 'module_key' => $m, 'reason' => CompanyModuleActivationReason::REASON_DIRECT]);
            CompanyModule::create(['company_id' => $c->id, 'module_key' => $m, 'is_enabled_for_company' => true]);
        }

        return $c;
    }

    private function payrollRun(Company $c, string $start = '2026-05-01'): PayrollRun
    {
        Model::unguard();
        $end = date('Y-m-t', strtotime($start));
        $run = PayrollRun::withoutGlobalScopes()->create(['company_id' => $c->id, 'period_start' => $start, 'period_end' => $end,
            'status' => 'validated', 'currency' => 'EUR', 'idempotency_key' => "payroll:{$c->id}:{$start}:{$end}"]);
        Model::reguard();

        return $run;
    }

    private function as(User $u, ?Company $c = null)
    {
        return $this->actingAs($u)->withHeaders(['X-Company-Id' => ($c ?? $this->company)->id]);
    }

    private function archive(Company $c, string $key = 'workforce_payroll'): void
    {
        ModuleActivationEngine::disable($c, $key);
        $this->assertSame(ModuleLifecycle::ARCHIVED, ModuleLifecycle::state($c, $key));
    }

    public function test_an_archived_module_is_readable_on_its_declared_routes_and_nothing_else(): void
    {
        $run = $this->payrollRun($this->company);
        $this->archive($this->company);

        $this->as($this->owner)->getJson('/api/workforce/payroll')->assertOk()
            ->assertHeader('X-Leezr-Module-State', 'archived')->assertJsonFragment(['id' => $run->id]);
        $this->as($this->owner)->getJson("/api/workforce/payroll/{$run->id}")->assertOk();
        $this->as($this->owner)->getJson('/api/workforce/dsn')->assertOk();

        // no write, whatever its method : creating, computing, reopening, exporting stay refused (module inactive)
        $this->as($this->owner)->postJson('/api/workforce/payroll', ['period_start' => '2026-06-01', 'period_end' => '2026-06-30'])->assertForbidden();
        $this->as($this->owner)->postJson("/api/workforce/payroll/{$run->id}/reopen", ['reason' => 'x'])->assertForbidden();
        $this->as($this->owner)->postJson("/api/workforce/payroll/{$run->id}/export")->assertForbidden();
        $this->as($this->owner)->deleteJson("/api/workforce/payroll/{$run->id}")->assertForbidden();
        $this->assertSame(1, PayrollRun::withoutGlobalScopes()->where('company_id', $this->company->id)->count());

        // the gate itself stays closed : operational automations stay paused (ModuleAutomationGuard reads it)
        $this->assertFalse(ModuleGate::isActive($this->company, 'workforce_payroll'));
    }

    public function test_a_module_never_used_has_no_history_to_open(): void
    {
        $other = Company::create(['name' => 'Never', 'slug' => 'never-'.uniqid(), 'jobdomain_key' => 'logistique', 'market_key' => 'FR']);
        Membership::create(['user_id' => $this->owner->id, 'company_id' => $other->id, 'role' => 'owner']);

        $this->assertSame(ModuleLifecycle::NEVER_USED, ModuleLifecycle::state($other, 'workforce_payroll'));
        $this->as($this->owner, $other)->getJson('/api/workforce/payroll')->assertForbidden();
    }

    public function test_the_route_permission_and_the_company_isolation_still_apply(): void
    {
        $run = $this->payrollRun($this->company);
        $this->archive($this->company);

        // a member without the payroll permission : refused, archived or not
        $member = User::factory()->create();
        $role = CompanyRole::create(['company_id' => $this->company->id, 'key' => 'r-'.uniqid(), 'name' => 'R', 'is_system' => false, 'is_administrative' => false]);
        $role->permissions()->sync(CompanyPermission::whereIn('key', ['workforce.view'])->pluck('id')->all());
        Membership::create(['user_id' => $member->id, 'company_id' => $this->company->id, 'role' => 'user', 'company_role_id' => $role->id]);
        $this->as($member)->getJson('/api/workforce/payroll')->assertForbidden();

        // another company (its own payroll archived too) never reads this one's run
        $b = $this->company('Other Co');
        $bOwner = User::factory()->create();
        Membership::create(['user_id' => $bOwner->id, 'company_id' => $b->id, 'role' => 'owner']);
        $this->archive($b);
        $this->as($bOwner, $b)->getJson("/api/workforce/payroll/{$run->id}")->assertNotFound();
        $this->as($bOwner, $b)->getJson('/api/workforce/payroll')->assertOk()->assertJsonMissing(['id' => $run->id]);
    }

    public function test_the_catalog_says_archived_and_readable_and_reactivation_loses_nothing(): void
    {
        $run = $this->payrollRun($this->company);
        $this->archive($this->company);
        $mod = collect(\App\Core\Modules\ModuleCatalogReadModel::forCompany($this->company))->firstWhere('key', 'workforce_payroll');
        $this->assertSame('archived', $mod['lifecycle_state']);
        $this->assertTrue($mod['history_readable']);

        $r = ModuleActivationEngine::enable($this->company, 'workforce_payroll');
        $this->assertTrue($r['success'], json_encode($r['data']));
        $this->as($this->owner)->getJson("/api/workforce/payroll/{$run->id}")->assertOk()->assertHeaderMissing('X-Leezr-Module-State');
        $this->assertSame(ModuleLifecycle::ACTIVE, ModuleLifecycle::state($this->company, 'workforce_payroll'));
    }

    /** the policy is explicit and closed : every declared historical route is a read, carries a permission, names its own module */
    public function test_every_declared_historical_route_is_a_permissioned_read_of_its_own_module(): void
    {
        $declared = 0;
        foreach (Route::getRoutes() as $route) {
            $mw = $route->gatherMiddleware();
            $marker = collect($mw)->first(fn ($m) => is_string($m) && str_starts_with($m, ModuleHistoryAccess::MARKER.':'));
            if (! $marker) {
                continue;
            }
            $declared++;
            $module = substr($marker, strlen(ModuleHistoryAccess::MARKER) + 1);
            $uri = $route->uri();
            $this->assertSame([], array_diff($route->methods(), ['GET', 'HEAD']), "{$uri} : a historical route is a read");
            $this->assertContains("company.access:use-module,{$module}", $mw, "{$uri} : declared for the module it belongs to");
            $this->assertNotEmpty(collect($mw)->filter(fn ($m) => is_string($m) && preg_match('/^company\.access:use-(any-)?permission,/', $m))->all(),
                "{$uri} : a historical route keeps its permission");
        }
        $this->assertGreaterThan(0, $declared);
    }
}
