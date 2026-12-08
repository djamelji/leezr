<?php

namespace Tests\Feature;

use App\Company\RBAC\CompanyPermission;
use App\Company\RBAC\CompanyRole;
use App\Core\Models\Company;
use App\Core\Models\User;
use App\Core\Workforce\Employee;
use App\Core\Workforce\LeaveRequest;
use App\Core\Workforce\LeaveType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\ActivatesCompanyModules;
use Tests\Support\SetsUpCompanyRbac;
use Tests\TestCase;

/**
 * ADR-912 (U1) — « À décider » : ONE read-model (DecisionInboxBuilder) behind the menu badge, the home and the inbox
 * page. Same number everywhere for the same viewer, nothing outside the perimeter, nothing counted twice, nothing
 * for a viewer who decides nothing.
 */
class Adr912DecisionInboxTest extends TestCase
{
    use RefreshDatabase, SetsUpCompanyRbac, ActivatesCompanyModules;

    private Company $c;

    private User $owner;

    private User $manager;

    private User $worker;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        \App\Core\Jobdomains\Jobdomain::where('key', 'logistique')->update(['default_modules' => ['workforce', 'workforce_leave']]);
        $this->c = Company::create(['name' => 'D', 'slug' => 'dec-'.uniqid(), 'jobdomain_key' => 'logistique', 'plan_key' => 'business']);
        $this->activateCompanyModules($this->c);
        foreach (['workforce', 'workforce_leave'] as $m) {
            \App\Core\Modules\CompanyModuleActivationReason::firstOrCreate(['company_id' => $this->c->id, 'module_key' => $m], ['reason' => \App\Core\Modules\CompanyModuleActivationReason::REASON_DIRECT]);
        }
        $this->setUpCompanyRbac($this->c);

        $this->owner = User::factory()->create();
        $this->c->memberships()->create(['user_id' => $this->owner->id, 'role' => 'owner']);
        $this->manager = $this->member('mgr', ['workforce.view', 'workforce.leave_approve']);
        $this->worker = $this->member('wrk', ['workforce.view']);

        $mgrEmp = $this->employee('Max', $this->manager->id);
        $report = $this->employee('Rita', null, $mgrEmp->id);
        $other = $this->employee('Omar');
        $this->employee('Wanda', $this->worker->id);

        $type = LeaveType::create(['company_id' => $this->c->id, 'code' => 'CP', 'name' => 'CP', 'enabled' => true]);
        foreach ([$mgrEmp, $report, $other] as $e) {
            LeaveRequest::create(['company_id' => $this->c->id, 'employee_id' => $e->id, 'status' => LeaveRequest::STATUS_PENDING,
                'date_from' => '2026-12-07', 'date_to' => '2026-12-08', 'leave_type_id' => $type->id, 'days_count_hundredths' => 200]);
        }

        $doc = \App\Core\Documents\DocumentType::first();
        foreach ([$this->worker, $this->manager] as $u) {
            $r = \App\Core\Documents\DocumentRequest::create(['company_id' => $this->c->id, 'user_id' => $u->id, 'document_type_id' => $doc->id,
                'status' => 'requested', 'requested_at' => now()]);
            // fixture : the « submitted » state without going through the upload flow (guarded by ADR-810.1)
            \Illuminate\Support\Facades\DB::table('document_requests')->where('id', $r->id)->update(['status' => \App\Core\Documents\DocumentRequest::STATUS_SUBMITTED]);
        }
    }

    private function member(string $key, array $permissions): User
    {
        $u = User::factory()->create();
        $role = CompanyRole::create(['company_id' => $this->c->id, 'key' => $key, 'name' => strtoupper($key), 'is_administrative' => $key === 'mgr']);
        $role->syncPermissionsSafe(CompanyPermission::whereIn('key', $permissions)->pluck('id')->all());
        $this->c->memberships()->create(['user_id' => $u->id, 'role' => 'user', 'company_role_id' => $role->id]);

        return $u;
    }

    private function employee(string $first, ?int $userId = null, ?int $managerId = null): Employee
    {
        return Employee::create(['company_id' => $this->c->id, 'first_name' => $first, 'last_name' => 'T', 'email' => uniqid().'@co.test',
            'status' => 'active', 'hire_date' => '2026-01-01', 'user_id' => $userId, 'manager_id' => $managerId]);
    }

    private function read(User $u, string $url): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($u)->withHeaders(['X-Company-Id' => $this->c->id])->getJson($url)->assertOk();
    }

    public function test_one_number_for_the_menu_the_home_and_the_inbox(): void
    {
        $decisions = $this->read($this->owner, '/api/decisions')->json();
        $inbox = $this->read($this->owner, '/api/workforce/requests')->json();

        $this->assertSame($decisions['total'], $inbox['total']);
        $this->assertSame($decisions['counts'], $inbox['counts']);
        $this->assertSame(3, $decisions['counts']['leave']);
        // the grouped documents row counts the documents it stands for
        $this->assertSame(2, $decisions['counts']['document']);
        // ADR-914 A (FA-32 foundation) — the « CP » type of the fixture has no confirmed policy : one more decision for the owner
        $this->assertSame(1, $decisions['counts']['absence_policy']);
        $this->assertSame(6, $decisions['total']);
        $this->assertSame([], $decisions['unavailable']);
    }

    public function test_a_manager_sees_only_the_decisions_of_his_team_never_his_own(): void
    {
        $d = $this->read($this->manager, '/api/decisions')->json();
        $this->assertSame(['leave' => 1], $d['counts']);
        $this->assertSame('Rita T', $d['items'][0]['employee']['name']);
        $this->assertSame(1, $d['total']);
    }

    public function test_a_viewer_who_decides_nothing_has_an_empty_inbox(): void
    {
        $d = $this->read($this->worker, '/api/decisions')->json();
        $this->assertSame(0, $d['total']);
        $this->assertSame([], $d['items']);
    }

    public function test_the_home_no_longer_counts_decisions_a_second_time(): void
    {
        $keys = collect($this->read($this->owner, '/api/dashboard/priorities')->json('priorities'))->pluck('key')->all();
        foreach (['leave_to_approve', 'timesheets_to_approve', 'time_anomalies', 'documents_to_review', 'access_to_confirm'] as $k) {
            $this->assertNotContains($k, $keys);
        }
    }

    public function test_home_figures_stay_inside_the_manager_perimeter(): void
    {
        $owner = collect($this->read($this->owner, '/api/dashboard/priorities')->json('priorities'))->firstWhere('key', 'onboarding_incomplete');
        $mgr = collect($this->read($this->manager, '/api/dashboard/priorities')->json('priorities'))->firstWhere('key', 'onboarding_incomplete');

        $this->assertSame(4, $owner['count'], 'the whole company (4 people without an active contract)');
        $this->assertSame(2, $mgr['count'], 'the manager and his report only');
    }

    /** ADR-953.4 (P1-9) — a leave row carries what one needs to decide : kind, days, balance (short or not), others off */
    public function test_a_leave_row_says_kind_days_balance_and_who_else_is_off(): void
    {
        $type = LeaveType::where('company_id', $this->c->id)->where('code', 'CP')->first();
        $type->forceFill(['accrual_mode' => LeaveType::ACCRUAL_MONTHLY, 'name' => 'Congés payés'])->save();
        $omar = \App\Core\Workforce\Employee::where('company_id', $this->c->id)->where('first_name', 'Omar')->first();
        $wanda = \App\Core\Workforce\Employee::where('company_id', $this->c->id)->where('first_name', 'Wanda')->first();
        LeaveRequest::create(['company_id' => $this->c->id, 'employee_id' => $wanda->id, 'status' => LeaveRequest::STATUS_APPROVED,
            'date_from' => '2026-12-08', 'date_to' => '2026-12-10', 'leave_type_id' => $type->id, 'days_count_hundredths' => 300]);

        $row = collect($this->read($this->owner, '/api/decisions')->json('items'))->first(fn ($i) => $i['type'] === 'leave' && $i['employee']['id'] === $omar->id);
        $this->assertSame(['Congés payés', 2, 0, true, 1], [$row['summary']['leave_type'], $row['summary']['days'], $row['summary']['available'], $row['summary']['short'], $row['summary']['others_off']],
            'Omar asks 2 days with no balance ; Wanda is already off on the 8th');
        $this->assertTrue($row['summary']['none_acquired'], 'nothing ever credited : said as such');

        \App\Core\Workforce\Services\LeaveLedger::credit(companyId: $this->c->id, employeeId: $omar->id, leaveTypeId: $type->id, amount: 100,
            entryType: \App\Core\Workforce\LeaveLedgerEntry::TYPE_ACCRUAL, periodKey: '2026-11', correlationId: (string) \Illuminate\Support\Str::uuid());
        $row = collect($this->read($this->owner, '/api/decisions')->json('items'))->first(fn ($i) => $i['type'] === 'leave' && $i['employee']['id'] === $omar->id);
        $this->assertSame([1, true, false], [$row['summary']['available'], $row['summary']['short'], $row['summary']['none_acquired']], '1 day acquired for 2 asked : short');
    }

    /** ADR-953.4 (P1-9) — a timesheet row carries its hours, the planned hours, overtime and anomalies */
    public function test_a_timesheet_row_carries_its_figures(): void
    {
        $omar = \App\Core\Workforce\Employee::where('company_id', $this->c->id)->where('first_name', 'Omar')->first();
        $t = \App\Core\Workforce\TimesheetPeriod::withoutGlobalScopes()->forceCreate(['company_id' => $this->c->id, 'employee_id' => $omar->id, 'period_start' => '2026-11-30', 'period_end' => '2026-12-06',
            'status' => \App\Core\Workforce\TimesheetPeriod::STATUS_SUBMITTED, 'total_worked_minutes' => 2280, 'total_planned_minutes' => 2100, 'total_overtime_minutes' => 180, 'anomaly_count' => 1]);
        $row = collect($this->read($this->owner, '/api/decisions')->json('items'))->first(fn ($i) => $i['type'] === 'timesheet' && $i['id'] === $t->id);
        $this->assertSame([2280, 2100, 180, 1], [$row['summary']['worked_minutes'], $row['summary']['planned_minutes'], $row['summary']['overtime_minutes'], $row['summary']['anomalies']]);
    }
}
