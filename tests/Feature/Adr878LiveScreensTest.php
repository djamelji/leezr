<?php

namespace Tests\Feature;

use App\Company\RBAC\CompanyPermission;
use App\Company\RBAC\CompanyRole;
use App\Core\Live\DomainEvent;
use App\Core\Models\Company;
use App\Core\Models\User;
use App\Core\Workforce\Employee;
use App\Core\Workforce\LeaveRequest;
use App\Core\Workforce\LeaveType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\Support\ActivatesCompanyModules;
use Tests\Support\SetsUpCompanyRbac;
use Tests\TestCase;

/** ADR-878 — a decided leave reaches the planning managers (absences change the planning), not only leave managers. */
class Adr878LiveScreensTest extends TestCase
{
    use RefreshDatabase, SetsUpCompanyRbac, ActivatesCompanyModules;

    public function test_a_decided_leave_is_announced_to_planning_managers(): void
    {
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        Notification::fake();
        $c = Company::create(['name' => 'A', 'slug' => 'lv-'.uniqid(), 'jobdomain_key' => 'logistique', 'plan_key' => 'business']);
        $this->activateCompanyModules($c);
        $this->setUpCompanyRbac($c);
        $planner = User::factory()->create();
        $role = CompanyRole::create(['company_id' => $c->id, 'key' => 'pl', 'name' => 'Planner', 'is_administrative' => true]);
        $role->syncPermissionsSafe(CompanyPermission::whereIn('key', ['workforce.view', 'workforce.planning_view', 'workforce.planning_manage', 'workforce.planning_publish'])->pluck('id')->all());
        $c->memberships()->create(['user_id' => $planner->id, 'role' => 'user', 'company_role_id' => $role->id]);
        $e = Employee::create(['company_id' => $c->id, 'first_name' => 'Ana', 'last_name' => 'T', 'email' => uniqid().'@co.test', 'status' => 'active', 'hire_date' => '2026-01-01']);
        $type = LeaveType::create(['company_id' => $c->id, 'code' => 'cp', 'name' => 'CP', 'is_active' => true]);
        $l = LeaveRequest::create(['company_id' => $c->id, 'employee_id' => $e->id, 'leave_type_id' => $type->id, 'date_from' => '2026-10-01', 'date_to' => '2026-10-01', 'days_count_hundredths' => 100, 'status' => 'pending']);
        $this->assertNotContains($planner->id, DomainEvent::where('type', 'leave.requested')->first()->audience['users'] ?? [], 'a request is the leave managers\' business');
        $l->update(['status' => 'approved']);
        $this->assertContains($planner->id, DomainEvent::where('type', 'leave.approved')->first()->audience['users'], 'the decision changes the planning');
    }
}
