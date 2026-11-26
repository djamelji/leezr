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

/**
 * ADR-892 — HR cockpit (Lot 2): wall-clock time of the company's market (shifts are stored in wall-clock time), expected
 * count, team filter always inside the reader's perimeter, dated deadlines.
 */
class Adr892HrCockpitWorkspaceTest extends TestCase
{
    use \Tests\Support\SeedsMarketWorkforceRules;

    use RefreshDatabase, SetsUpCompanyRbac, ActivatesCompanyModules;

    public function test_wall_clock_day_filters_inside_the_perimeter_and_deadlines(): void
    {
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        $this->seedMarketWorkforceRules(); // C2.2.1 — a configured Market (values to review) : no critical unknown at publication
        Notification::fake();
        Carbon::setTestNow('2026-09-28 08:30:00'); // UTC = 10:30 in Paris
        \App\Core\Jobdomains\Jobdomain::where('key', 'logistique')->update(['default_modules' => ['workforce', 'workforce_planning']]);
        \App\Core\Markets\Market::firstOrCreate(['key' => 'FR'], ['name' => 'France', 'currency' => 'EUR', 'locale' => 'fr-FR', 'timezone' => 'Europe/Paris', 'vat_rate_bps' => 2000, 'dial_code' => '+33', 'flag_code' => 'fr', 'flag_svg' => '']);
        $c = Company::create(['name' => 'A', 'slug' => 'ck-'.uniqid(), 'jobdomain_key' => 'logistique', 'plan_key' => 'business', 'market_key' => 'FR']);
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
        TimeEntry::create(['company_id' => $c->id, 'employee_id' => $ana->id, 'date' => '2026-09-28', 'clock_in' => '2026-09-28 05:58:00', 'status' => 'working', 'source' => 'mobile']);
        TimeEntry::create(['company_id' => $c->id, 'employee_id' => $zoe->id, 'date' => '2026-09-25', 'clock_in' => '2026-09-25 08:00:00', 'status' => 'working', 'source' => 'manual']);

        $dept = \App\Core\Workforce\Department::create(['company_id' => $c->id, 'name' => 'Quai']);
        $zoe->update(['department_id' => $dept->id]);
        $contract = \App\Core\Workforce\EmploymentContract::withoutGlobalScopes()->where('company_id', $c->id)->where('employee_id', $omar->id)->first();
        $contract->forceFill(['end_date' => '2026-10-15'])->save();
        $api = fn (User $u, array $q = []) => $this->actingAs($u)->withHeaders(['X-Company-Id' => $c->id])->getJson('/api/workforce/cockpit?'.http_build_query($q))->assertOk()->json();

        // 08:30 UTC = 10:30 in Paris : Omar (09:00) and Zoe (09:00) are 90 min late — in server UTC they would not be late at all
        $all = $api($owner);
        $this->assertSame('Europe/Paris', $all['timezone']);
        $this->assertEqualsCanonicalizing([$omar->id, $zoe->id], array_column($all['late'], 'employee_id'));
        $this->assertSame([90, 90], array_column($all['late'], 'minutes'));
        $this->assertSame('2026-09-28T08:00:00', $all['today'][0]['start'], 'shift times are wall-clock, as in the planning');
        $this->assertSame(3, $all['expected']);
        $this->assertSame([['employee_id' => $omar->id, 'name' => 'Omar T', 'kind' => 'contract_end', 'date' => '2026-10-15']], $all['deadlines']);

        // team filter
        $quai = $api($owner, ['department_id' => $dept->id]);
        $this->assertSame([$zoe->id], array_column($quai['today'], 'employee_id'));
        $this->assertSame(1, $quai['headcount']);

        // a manager filtering on a team outside his perimeter sees nothing of it
        $mgr = $api($managerUser, ['department_id' => $dept->id]);
        $this->assertSame([], array_column($mgr['today'], 'employee_id'));
        $this->assertSame(0, $mgr['headcount']);
        Carbon::setTestNow();
    }
}
