<?php

namespace Tests\Feature;

use App\Company\RBAC\CompanyPermission;
use App\Company\RBAC\CompanyRole;
use App\Core\Models\Company;
use App\Core\Models\User;
use App\Core\Workforce\Employee;
use App\Core\Workforce\TimeEntry;
use App\Modules\Workforce\UseCases\ActivateContractUseCase;
use App\Modules\Workforce\UseCases\CreateContractUseCase;
use App\Modules\Workforce\UseCases\CreateShiftUseCase;
use App\Modules\Workforce\UseCases\PublishShiftsUseCase;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\Support\ActivatesCompanyModules;
use Tests\Support\SetsUpCompanyRbac;
use Tests\TestCase;

/** ADR-874 — HR cockpit: real « now » (present / late / absent / anomalies / today), perimeter, tenant. */
class Adr874HrCockpitTest extends TestCase
{
    use \Tests\Support\SeedsMarketWorkforceRules;

    use \Tests\Support\EnsuresDefaultMarket;

    use RefreshDatabase, SetsUpCompanyRbac, ActivatesCompanyModules;

    public function test_the_cockpit_reflects_the_real_day_within_the_readers_perimeter(): void
    {
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        $this->seedMarketWorkforceRules(); // C2.2.1 — a configured Market (values to review) : no critical unknown at publication
        Notification::fake();
        Carbon::setTestNow('2026-09-28 10:00:00');
        \App\Core\Jobdomains\Jobdomain::where('key', 'logistique')->update(['default_modules' => ['workforce', 'workforce_planning']]);
        $this->ensureDefaultMarket(); // CU (ADR-907) : the declared default Market
        $c = Company::create(['name' => 'A', 'slug' => 'ck-'.uniqid(), 'jobdomain_key' => 'logistique', 'plan_key' => 'business', 'market_key' => 'FR']); // C2.2.1 : a configured Market
        $this->activateCompanyModules($c);
        foreach (['workforce', 'workforce_planning'] as $m) {
            \App\Core\Modules\CompanyModuleActivationReason::firstOrCreate(['company_id' => $c->id, 'module_key' => $m], ['reason' => \App\Core\Modules\CompanyModuleActivationReason::REASON_DIRECT]);
        }
        $this->setUpCompanyRbac($c);
        $owner = User::factory()->create();
        $c->memberships()->create(['user_id' => $owner->id, 'role' => 'owner']);
        $this->actingAs($owner);
        $emp = function (string $n, ?int $manager = null) use ($c) {
            $e = Employee::create(['company_id' => $c->id, 'first_name' => $n, 'last_name' => 'T', 'email' => uniqid().'@co.test', 'status' => 'active', 'hire_date' => '2026-01-01', 'manager_id' => $manager]);
            app(ActivateContractUseCase::class)->execute(app(CreateContractUseCase::class)->execute(employee: $e, contractType: 'cdi', workModelKey: 'horaire', startDate: '2026-01-01', weeklyHours: 35.0));

            return $e;
        };
        $managerUser = User::factory()->create();
        $role = CompanyRole::create(['company_id' => $c->id, 'key' => 'mgr', 'name' => 'Manager']);
        $role->syncPermissionsSafe(CompanyPermission::whereIn('key', ['workforce.view'])->pluck('id')->all());
        $c->memberships()->create(['user_id' => $managerUser->id, 'role' => 'user', 'company_role_id' => $role->id]);
        $boss = $emp('Chef');
        $boss->update(['user_id' => $managerUser->id]);
        $ana = $emp('Ana', $boss->id);
        $omar = $emp('Omar', $boss->id);
        $zoe = $emp('Zoe');
        foreach ([[$ana, '08:00', '16:00'], [$omar, '09:00', '17:00'], [$zoe, '09:00', '17:00']] as [$e, $a, $b]) {
            $s = app(CreateShiftUseCase::class)->execute(companyId: $c->id, employeeId: $e->id, date: '2026-09-28', startAt: "2026-09-28 $a:00", endAt: "2026-09-28 $b:00", timezone: 'Europe/Paris', skipOverstaffing: true);
            app(PublishShiftsUseCase::class)->execute($c->id, [$s->id]);
        }
        TimeEntry::create(['company_id' => $c->id, 'employee_id' => $ana->id, 'date' => '2026-09-28', 'clock_in' => '2026-09-28 07:58:00', 'status' => 'working', 'source' => 'mobile']);
        TimeEntry::create(['company_id' => $c->id, 'employee_id' => $zoe->id, 'date' => '2026-09-25', 'clock_in' => '2026-09-25 08:00:00', 'status' => 'working', 'source' => 'manual']);

        $all = $this->withHeaders(['X-Company-Id' => $c->id])->getJson('/api/workforce/cockpit')->assertOk()->json();
        $this->assertSame('company', $all['scope']);
        $this->assertSame([$ana->id], array_column($all['present'], 'employee_id'));
        $this->assertEqualsCanonicalizing([$omar->id, $zoe->id], array_column($all['late'], 'employee_id'), 'Omar and Zoe have no punch today, shift started 1 h ago');
        $this->assertSame([$zoe->id], array_column($all['anomalies'], 'employee_id'), 'punch open since 3 days');
        $this->assertSame(['present', 'late', 'late'], array_column($all['today'], 'state'));

        $team = $this->actingAs($managerUser)->withHeaders(['X-Company-Id' => $c->id])->getJson('/api/workforce/cockpit')->assertOk()->json();
        $this->assertSame('team', $team['scope']);
        $this->assertNotContains($zoe->id, array_column($team['late'], 'employee_id'), 'Zoe is outside the manager perimeter');
        $this->assertArrayNotHasKey('integrations', $team, 'ADR-962.27 : integration health left the HR cockpit (integrations not offered to companies)');
        Carbon::setTestNow();
    }
}
