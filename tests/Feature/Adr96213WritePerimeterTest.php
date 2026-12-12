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
use App\Core\Workforce\EmploymentContract;
use App\Core\Workforce\Shift;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * ADR-962.13 — security sweep : the remaining Workforce WRITE routes check the PERIMETER of the target person, not
 * only the action right. Employee writes (custom fields, historical termination, account link) carry the same
 * `EnsureEmployeeInScope` as the employee reads ; shift writes (create, bulk, edit, delete, cancel, duplicate, copy
 * week) carry the planning write perimeter (`PlanningScope`, owner AND target). HR / publishers stay company-wide,
 * another company's data stays 404.
 */
class Adr96213WritePerimeterTest extends TestCase
{
    use \Tests\Support\ActivatesCompanyModules, RefreshDatabase;

    private Company $company;
    private Company $other;
    private Employee $manager;
    private Employee $report;
    private Employee $outsider;
    private Employee $foreign;

    protected function setUp(): void
    {
        parent::setUp();
        Model::unguard();

        Jobdomain::create(['key' => 'logistique', 'label' => 'Logistique', 'default_modules' => ['workforce', 'workforce_planning']]);
        Market::create(['key' => 'FR', 'name' => 'France', 'currency' => 'EUR', 'locale' => 'fr-FR', 'timezone' => 'Europe/Paris', 'vat_rate_bps' => 2000, 'dial_code' => '+33', 'flag_code' => 'fr', 'flag_svg' => '']);
        PlatformModule::create(['key' => 'workforce', 'name' => 'Workforce', 'is_enabled_globally' => true]);
        PlatformModule::create(['key' => 'workforce_planning', 'name' => 'Workforce Planning', 'is_enabled_globally' => true]);
        CompanyPermissionCatalog::sync();
        $this->seed(\Database\Seeders\MarketRuleSetSeeder::class);

        $this->company = $this->company('a');
        $this->other = $this->company('b');
        $this->manager = $this->emp($this->company, 'Mona', null);
        $this->report = $this->emp($this->company, 'Remy', $this->manager->id);
        $this->outsider = $this->emp($this->company, 'Oscar', null);
        $this->foreign = $this->emp($this->other, 'Fanny', null);
    }

    private function company(string $slug): Company
    {
        $c = Company::create(['name' => strtoupper($slug).' Co', 'slug' => $slug.'-'.uniqid(), 'jobdomain_key' => 'logistique', 'market_key' => 'FR', 'plan_key' => 'business']);
        $this->activateCompanyModules($c);
        foreach (['workforce', 'workforce_planning'] as $m) {
            CompanyModuleActivationReason::create(['company_id' => $c->id, 'module_key' => $m, 'reason' => CompanyModuleActivationReason::REASON_DIRECT]);
        }

        return $c;
    }

    private function emp(Company $c, string $first, ?int $mgr): Employee
    {
        $e = Employee::withoutGlobalScopes()->create(['company_id' => $c->id, 'first_name' => $first, 'last_name' => 'Test', 'status' => 'active',
            'hire_date' => '2026-01-01', 'manager_id' => $mgr, 'employee_number' => 'E-'.uniqid(), 'email' => uniqid().'@co.test']);
        // an active contract : without the perimeter the shift writes below would really succeed (ADR-950.1)
        EmploymentContract::withoutGlobalScopes()->create(['company_id' => $c->id, 'employee_id' => $e->id, 'contract_type' => 'cdi', 'work_model_key' => 'horaire',
            'weekly_hours' => 35, 'start_date' => '2026-01-01', 'status' => 'active', 'is_current' => true]);

        return $e;
    }

    /** an administrative role (admin permissions such as workforce.manage are only granted to those) */
    private function userWith(array $perms, ?Employee $asEmployee = null): User
    {
        $user = User::factory()->create();
        $role = CompanyRole::create(['company_id' => $this->company->id, 'key' => 'r-'.uniqid(), 'name' => 'R', 'is_system' => false, 'is_administrative' => true]);
        $role->permissions()->sync(CompanyPermission::whereIn('key', $perms)->pluck('id')->toArray());
        Membership::create(['user_id' => $user->id, 'company_id' => $this->company->id, 'role' => 'user', 'company_role_id' => $role->id]);
        $asEmployee?->update(['user_id' => $user->id]);

        return $user;
    }

    private function as(User $u, string $m, string $url, array $body = [])
    {
        return $this->actingAs($u)->json($m, $url, $body, ['X-Company-Id' => $this->company->id]);
    }

    private function shift(Employee $e, string $date = '2026-06-02', string $status = 'draft'): Shift
    {
        return Shift::withoutGlobalScopes()->create(['company_id' => $e->company_id, 'employee_id' => $e->id, 'date' => $date,
            'start_at' => "$date 08:00:00", 'end_at' => "$date 12:00:00", 'timezone' => 'Europe/Paris', 'status' => $status]);
    }

    // ═══ Employee writes : EnsureEmployeeInScope (same perimeter as the employee reads) ═══════════

    public function test_a_team_manager_never_terminates_or_edits_someone_outside_his_team(): void
    {
        $hr = $this->userWith(['workforce.view', 'workforce.manage', 'members.manage']);
        // workforce.view + workforce.manage = HR (company-wide) ; workforce.manage without view = oneself + direct reports
        $team = $this->userWith(['workforce.manage', 'members.manage'], $this->manager);

        $target = User::factory()->create(); // a member of the company without a file : linkable
        Membership::create(['user_id' => $target->id, 'company_id' => $this->company->id, 'role' => 'user', 'company_role_id' => \Tests\Support\TestRoles::withoutPermissions($this->company->id)]);
        $statuses = [
            'terminate' => $this->as($team, 'POST', "/api/workforce/employees/{$this->outsider->id}/terminate", ['reason' => 'Out of perimeter'])->status(),
            'fields' => $this->as($team, 'PUT', "/api/workforce/employees/{$this->outsider->id}/fields", ['fields' => ['zz_unknown' => 'x']])->status(),
            'link-account' => $this->as($team, 'POST', "/api/workforce/employees/{$this->outsider->id}/link-account", ['user_id' => $target->id])->status(),
        ];
        $this->assertSame(['terminate' => 403, 'fields' => 403, 'link-account' => 403], $statuses);

        $fresh = $this->outsider->fresh();
        $this->assertNull($fresh->termination_date, 'no departure was recorded');
        $this->assertNull($fresh->user_id, 'no account was linked');
        $this->assertSame('active', $fresh->status);

        // his own team : the perimeter lets the request through (the business rules decide)
        $this->assertNotSame(403, $this->as($team, 'PUT', "/api/workforce/employees/{$this->report->id}/fields", ['fields' => ['zz_unknown' => 'x']])->status());
        // HR keeps the company
        $this->assertNotSame(403, $this->as($hr, 'PUT', "/api/workforce/employees/{$this->outsider->id}/fields", ['fields' => ['zz_unknown' => 'x']])->status());
    }

    public function test_hr_keeps_company_wide_employee_writes_and_another_company_stays_404(): void
    {
        $hr = $this->userWith(['workforce.view', 'workforce.manage', 'members.manage']);
        $r = $this->as($hr, 'POST', "/api/workforce/employees/{$this->outsider->id}/terminate", ['reason' => 'Fin de mission', 'termination_date' => now()->addDays(10)->toDateString()]);
        $this->assertNotSame(403, $r->status(), $r->getContent());

        $this->as($hr, 'POST', "/api/workforce/employees/{$this->foreign->id}/terminate", ['reason' => 'Cross tenant'])->assertNotFound();
        $this->as($hr, 'PUT', "/api/workforce/employees/{$this->foreign->id}/fields", ['fields' => ['zz_unknown' => 'x']])->assertNotFound();
        $this->as($hr, 'POST', "/api/workforce/employees/{$this->foreign->id}/link-account", ['user_id' => User::factory()->create()->id])->assertNotFound();
        $this->assertNull($this->foreign->fresh()->termination_date);
    }

    // ═══ Shift writes : the planning write perimeter (owner AND target) ═════════════════════════

    private function teamPlanner(): User
    {
        return $this->userWith(['workforce.view', 'workforce.planning_view', 'workforce.planning_manage'], $this->manager);
    }

    public function test_a_team_planner_never_touches_a_shift_outside_his_team(): void
    {
        $mona = $this->teamPlanner();
        $theirs = $this->shift($this->outsider);
        $before = Shift::withoutGlobalScopes()->count();

        $statuses = [
            'update' => $this->as($mona, 'PUT', "/api/workforce/planning/shifts/{$theirs->id}", ['notes' => 'hacked'])->status(),
            // duplicating an outsider's shift onto his own report : the SOURCE is out of perimeter
            'duplicate' => $this->as($mona, 'POST', "/api/workforce/planning/shifts/{$theirs->id}/duplicate", ['target_employee_id' => $this->report->id, 'target_date' => '2026-06-03'])->status(),
            'cancel' => $this->as($mona, 'POST', "/api/workforce/planning/shifts/{$theirs->id}/cancel")->status(),
            'destroy' => $this->as($mona, 'DELETE', "/api/workforce/planning/shifts/{$theirs->id}")->status(),
        ];
        $this->assertSame(['update' => 403, 'duplicate' => 403, 'cancel' => 403, 'destroy' => 403], $statuses);

        $fresh = $theirs->fresh();
        $this->assertNotNull($fresh, 'not deleted');
        $this->assertSame('draft', $fresh->status, 'not cancelled');
        $this->assertNull($fresh->notes, 'not edited');
        $this->assertSame($before, Shift::withoutGlobalScopes()->count(), 'nothing duplicated');
    }

    public function test_a_team_planner_never_creates_a_shift_for_someone_outside_his_team(): void
    {
        $mona = $this->teamPlanner();

        $template = \App\Core\Workforce\ScheduleTemplate::withoutGlobalScopes()->create(['company_id' => $this->company->id, 'name' => 'Matin', 'start_time' => '08:00', 'end_time' => '12:00']);
        $statuses = [
            'store' => $this->as($mona, 'POST', '/api/workforce/planning/shifts', ['employee_id' => $this->outsider->id, 'date' => '2026-06-04',
                'start_at' => '2026-06-04 08:00:00', 'end_at' => '2026-06-04 12:00:00', 'timezone' => 'Europe/Paris'])->status(),
            'bulk' => $this->as($mona, 'POST', '/api/workforce/planning/shifts/bulk', ['schedule_template_id' => $template->id, 'employee_ids' => [$this->report->id, $this->outsider->id],
                'date_from' => '2026-06-08', 'date_to' => '2026-06-09'])->status(), // never partially
        ];
        $this->assertSame(['store' => 403, 'bulk' => 403], $statuses);
        $this->assertSame(0, Shift::withoutGlobalScopes()->where('employee_id', $this->report->id)->count(), 'the bulk is refused as a whole');

        $this->assertSame(0, Shift::withoutGlobalScopes()->where('employee_id', $this->outsider->id)->count());
    }

    public function test_copy_week_copies_only_the_planner_perimeter(): void
    {
        $mona = $this->teamPlanner();
        $this->shift($this->outsider, '2026-06-02', 'published');
        $this->shift($this->report, '2026-06-02', 'published');

        $this->as($mona, 'POST', '/api/workforce/planning/shifts/copy-week', ['from_week_start' => '2026-06-01', 'to_week_start' => '2026-06-08']);

        $this->assertSame(0, Shift::withoutGlobalScopes()->where('employee_id', $this->outsider->id)->whereDate('date', '2026-06-09')->count(), 'the outsider is never planned by a team planner');
    }

    public function test_a_team_planner_still_manages_his_team_and_hr_the_company(): void
    {
        $mona = $this->teamPlanner();
        $mine = $this->shift($this->report);
        $this->as($mona, 'DELETE', "/api/workforce/planning/shifts/{$mine->id}")->assertOk();
        $this->assertNull($mine->fresh());

        $hr = $this->userWith(['workforce.view', 'workforce.manage', 'workforce.planning_view', 'workforce.planning_manage']);
        $theirs = $this->shift($this->outsider);
        $this->as($hr, 'DELETE', "/api/workforce/planning/shifts/{$theirs->id}")->assertOk();
        $this->assertNull($theirs->fresh());

        // another company's shift : 404, never a 403 that would confirm it exists, never a deletion
        $foreign = $this->shift($this->foreign);
        $this->as($mona, 'DELETE', "/api/workforce/planning/shifts/{$foreign->id}")->assertNotFound();
        $this->as($hr, 'DELETE', "/api/workforce/planning/shifts/{$foreign->id}")->assertNotFound();
        $this->assertNotNull($foreign->fresh());
    }

    // ═══ Reads of one person without `$employeeScope` on the route : the controller applies the same perimeter ═══

    // ═══ ADR-962.15 — undo / redo re-check the CURRENT perimeter (it may have shrunk since the operation) ═══

    private function operation(User $u, string $status, array $intent, array $created = []): \App\Core\Workforce\PlanningOperation
    {
        return \App\Core\Workforce\PlanningOperation::withoutGlobalScopes()->create(['company_id' => $this->company->id, 'user_id' => $u->id,
            'type' => 'create_shift', 'intent' => $intent, 'created_shift_ids' => $created, 'status' => $status]);
    }

    public function test_undo_and_redo_are_refused_once_the_person_left_the_planner_perimeter(): void
    {
        $mona = $this->teamPlanner();
        $intent = ['employee_id' => $this->report->id, 'date' => '2026-06-10', 'start_at' => '2026-06-10 08:00:00', 'end_at' => '2026-06-10 12:00:00', 'timezone' => 'Europe/Paris'];
        $toRedo = $this->operation($mona, \App\Core\Workforce\PlanningOperation::STATUS_UNDONE, $intent);
        $shift = $this->shift($this->report, '2026-06-11');
        $toUndo = $this->operation($mona, \App\Core\Workforce\PlanningOperation::STATUS_ACTIVE, $intent, [$shift->id]);

        // the access is withdrawn between the operation and its undo / redo : Remy no longer reports to Mona
        $this->report->update(['manager_id' => null]);

        $this->as($mona, 'POST', "/api/workforce/planning/operations/{$toRedo->id}/redo")->assertStatus(403);
        $this->as($mona, 'POST', "/api/workforce/planning/operations/{$toUndo->id}/undo")->assertStatus(403);
        $this->assertSame(0, Shift::withoutGlobalScopes()->whereDate('date', '2026-06-10')->count(), 'nothing re-created');
        $this->assertNotNull($shift->fresh(), 'nothing undone');
    }

    public function test_redo_still_works_inside_the_perimeter(): void
    {
        $mona = $this->teamPlanner();
        $op = $this->operation($mona, \App\Core\Workforce\PlanningOperation::STATUS_UNDONE, ['employee_id' => $this->report->id, 'date' => '2026-06-10',
            'start_at' => '2026-06-10 08:00:00', 'end_at' => '2026-06-10 12:00:00', 'timezone' => 'Europe/Paris']);
        $this->as($mona, 'POST', "/api/workforce/planning/operations/{$op->id}/redo")->assertOk();
        $this->assertSame(1, Shift::withoutGlobalScopes()->where('employee_id', $this->report->id)->whereDate('date', '2026-06-10')->count());
    }

    /** ADR-962.16 (C-024 P2) — « Aujourd'hui » is offered exactly when the person's day may be read. */
    public function test_person_file_offers_the_day_only_when_its_read_is_allowed(): void
    {
        $file = fn (User $u, Employee $e) => $this->as($u, 'GET', "/api/company/people/employee-{$e->id}");
        $mona = $this->userWith(['workforce.view', 'workforce.timesheet_approve'], $this->manager);
        $this->assertTrue($file($mona, $this->report)->assertOk()->json('can.view_day'), 'a team manager reads the day of his report');

        $hrNoTime = $this->userWith(['workforce.view', 'workforce.manage']);
        $noTime = $file($hrNoTime, $this->outsider)->assertOk();
        $this->assertFalse($noTime->json('can.view_day'), 'time data need a time right');
        $this->assertNotContains('time', $noTime->json('available_sections'), 'ADR-962.17 : no « Pointage » section that would only answer 403');
        $this->as($hrNoTime, 'GET', "/api/workforce/employees/{$this->outsider->id}/workday?date=2026-06-02")->assertForbidden();

        $hrTime = $this->userWith(['workforce.view', 'workforce.manage', 'workforce.time_manage']);
        $this->assertTrue($file($hrTime, $this->outsider)->assertOk()->json('can.view_day'));
        $this->as($hrTime, 'GET', "/api/workforce/employees/{$this->outsider->id}/workday?date=2026-06-02")->assertOk();
    }

    public function test_reads_of_one_person_stay_in_the_perimeter_even_without_the_route_middleware(): void
    {
        // coordinator follow-up : `time-policy` (and its siblings) carry only `workforce.view` on the route ; the
        // controllers bound them (404 / 403) — pinned here so the perimeter can never silently disappear.
        $team = $this->userWith(['workforce.view'], $this->manager);
        // counting / workday are TIME data : company-wide needs a company time right (viewAllWith('time')), not HR alone
        $hr = $this->userWith(['workforce.view', 'workforce.manage', 'workforce.time_manage']);
        $reads = fn (Employee $e) => [
            'time-policy' => "/api/workforce/employees/{$e->id}/time-policy",
            'tracking' => "/api/workforce/employees/{$e->id}/tracking",
            'acts' => "/api/workforce/employees/{$e->id}/acts",
            'functions' => "/api/workforce/employees/{$e->id}/functions",
            'counting' => "/api/workforce/employees/{$e->id}/counting?from=2026-06-01&to=2026-06-30",
            'workday' => "/api/workforce/employees/{$e->id}/workday",
            'file' => "/api/workforce/employees/{$e->id}/file",
        ];

        foreach ($reads($this->outsider) as $name => $url) {
            $r = $this->as($team, 'GET', $url);
            $this->assertContains($r->status(), [403, 404], "$name : an outsider is out of a team manager's perimeter");
            $this->assertStringNotContainsString('Oscar', (string) $r->getContent(), "$name leaks nothing");
        }
        foreach ($reads($this->report) as $name => $url) {
            $this->assertNotContains($this->as($team, 'GET', $url)->status(), [403, 404], "$name : his direct report is readable");
        }
        foreach ($reads($this->outsider) as $name => $url) {
            $this->assertNotContains($this->as($hr, 'GET', $url)->status(), [403, 404], "$name : HR reads the company");
        }
        foreach ($reads($this->foreign) as $name => $url) {
            $this->assertContains($this->as($hr, 'GET', $url)->status(), [403, 404], "$name : another company is never readable");
        }
    }
}
