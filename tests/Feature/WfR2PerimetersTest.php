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
use App\Core\Workforce\LeaveLedgerEntry;
use App\Core\Workforce\LeaveRequest;
use App\Core\Workforce\LeaveType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * ADR-910 R2 (GA-05, GA-20, GA-31) — perimeters are enforced by the SERVER : approving an absence is an action, never
 * a company-wide perimeter (only « see all absences » is) ; a team approver acts on his direct reports only (read,
 * approve, reject, cancel), never on himself ; the type's « validated by » is applied ; a team publisher publishes
 * only his team's shifts.
 */
class WfR2PerimetersTest extends TestCase
{
    use \Tests\Support\ActivatesCompanyModules, RefreshDatabase;

    private Company $company;
    private Employee $manager;
    private Employee $report;
    private Employee $stranger;
    private LeaveType $cp;

    protected function setUp(): void
    {
        parent::setUp();
        Model::unguard();

        Jobdomain::create(['key' => 'logistique', 'label' => 'Logistique', 'default_modules' => ['workforce', 'workforce_leave', 'workforce_planning']]);
        Market::create(['key' => 'FR', 'name' => 'France', 'currency' => 'EUR', 'locale' => 'fr-FR', 'timezone' => 'Europe/Paris', 'vat_rate_bps' => 2000, 'dial_code' => '+33', 'flag_code' => 'fr', 'flag_svg' => '']);
        PlatformModule::create(['key' => 'workforce', 'name' => 'Workforce', 'is_enabled_globally' => true]);
        PlatformModule::create(['key' => 'workforce_leave', 'name' => 'Workforce Leave', 'is_enabled_globally' => true]);
        PlatformModule::create(['key' => 'workforce_planning', 'name' => 'Workforce Planning', 'is_enabled_globally' => true]);
        CompanyPermissionCatalog::sync();
        $this->seed(\Database\Seeders\MarketRuleSetSeeder::class); // FR referential : the Workforce market readiness

        $this->company = Company::create(['name' => 'R2 Co', 'slug' => 'r2-co', 'jobdomain_key' => 'logistique', 'market_key' => 'FR', 'plan_key' => 'business']);
        $this->activateCompanyModules($this->company);
        foreach (['workforce', 'workforce_leave', 'workforce_planning'] as $m) {
            CompanyModuleActivationReason::create(['company_id' => $this->company->id, 'module_key' => $m, 'reason' => CompanyModuleActivationReason::REASON_DIRECT]);
        }

        $this->manager = $this->emp('Mona', 'Manager', null);
        $this->report = $this->emp('Remy', 'Report', $this->manager->id);
        $this->stranger = $this->emp('Sam', 'Stranger', null);

        $this->cp = LeaveType::withoutGlobalScopes()->create(['company_id' => $this->company->id, 'code' => 'CP', 'name' => 'Congés payés', 'accrual_mode' => 'monthly', 'annual_entitlement_hundredths' => 2500]);

        // Solde pour report (permet l'approbation) : accrual 2500.
        LeaveLedgerEntry::withoutGlobalScopes()->create([
            'company_id' => $this->company->id, 'employee_id' => $this->report->id, 'leave_type_id' => $this->cp->id,
            'entry_type' => 'accrual', 'credit' => 2500, 'debit' => 0, 'balance_after' => 2500,
            'correlation_id' => Str::uuid()->toString(), 'period_key' => '2026-01', 'recorded_at' => now(),
        ]);
    }

    private function emp(string $f, string $l, ?int $mgr): Employee
    {
        return Employee::withoutGlobalScopes()->create([
            'company_id' => $this->company->id, 'first_name' => $f, 'last_name' => $l, 'status' => 'active',
            'hire_date' => '2026-01-01', 'manager_id' => $mgr, 'employee_number' => 'E-'.uniqid(),
        ]);
    }

    private function leave(Employee $e, string $status, string $from = '2026-06-01', string $to = '2026-06-05', string $reason = 'Vacances'): LeaveRequest
    {
        return LeaveRequest::withoutGlobalScopes()->create([
            'company_id' => $this->company->id, 'employee_id' => $e->id, 'leave_type_id' => $this->cp->id,
            'date_from' => $from, 'date_to' => $to, 'days_count_hundredths' => 500, 'status' => $status, 'reason' => $reason,
        ]);
    }

    private function userWith(array $perms, ?Employee $asEmployee = null): User
    {
        $user = User::factory()->create();
        $role = CompanyRole::create(['company_id' => $this->company->id, 'key' => 'r-'.uniqid(), 'name' => 'R', 'is_system' => false, 'is_administrative' => true]);
        $role->permissions()->sync(CompanyPermission::whereIn('key', $perms)->pluck('id')->toArray());
        Membership::create(['user_id' => $user->id, 'company_id' => $this->company->id, 'role' => 'user', 'company_role_id' => $role->id]);
        if ($asEmployee) {
            $asEmployee->update(['user_id' => $user->id]);
        }

        return $user;
    }

    private function as(User $u, string $m, string $url, array $body = [])
    {
        return $this->actingAs($u)->json($m, $url, $body, ['X-Company-Id' => $this->company->id]);
    }

    public function test_a_team_approver_acts_on_his_direct_reports_only_never_on_himself(): void
    {
        $mona = $this->userWith(['workforce.view', 'workforce.leave_request', 'workforce.leave_approve'], $this->manager);
        $team = $this->leave($this->report, 'pending');
        $other = $this->leave($this->stranger, 'pending', '2026-06-10', '2026-06-12');
        $own = $this->leave($this->manager, 'pending', '2026-06-20', '2026-06-21');

        $ids = collect($this->as($mona, 'GET', '/api/workforce/leaves?per_page=100')->assertOk()->json('data'))->pluck('employee_id')->unique()->sort()->values()->all();
        $this->assertNotContains($this->stranger->id, $ids, 'approving never opens the company');
        $this->as($mona, 'POST', "/api/workforce/leaves/{$other->id}/approve")->assertForbidden();
        $this->as($mona, 'POST', "/api/workforce/leaves/{$other->id}/reject")->assertForbidden();
        $this->as($mona, 'POST', "/api/workforce/leaves/{$other->id}/cancel")->assertForbidden(); // was open to any id
        $this->as($mona, 'POST', "/api/workforce/leaves/{$own->id}/approve")->assertForbidden(); // never oneself
        $ok = $this->as($mona, 'POST', "/api/workforce/leaves/{$team->id}/approve");
        $this->assertSame(200, $ok->status(), $ok->getContent());
        $this->assertSame(['pending', 'pending'], [$other->fresh()->status, $own->fresh()->status]);

        LeaveLedgerEntry::withoutGlobalScopes()->create(['company_id' => $this->company->id, 'employee_id' => $this->stranger->id, 'leave_type_id' => $this->cp->id,
            'entry_type' => 'accrual', 'credit' => 2500, 'debit' => 0, 'balance_after' => 2500, 'correlation_id' => Str::uuid()->toString(), 'period_key' => '2026-01', 'recorded_at' => now()]);
        $hr = $this->userWith(['workforce.view', 'workforce.leave_request', 'workforce.leave_approve', 'workforce.leave_view_all']);
        $this->as($hr, 'POST', "/api/workforce/leaves/{$other->id}/approve")->assertOk(); // the explicit company perimeter
    }

    public function test_the_type_validated_by_hr_is_never_decided_by_a_manager(): void
    {
        $this->cp->forceFill(['validated_by' => ['hr']])->save();
        $mona = $this->userWith(['workforce.view', 'workforce.leave_request', 'workforce.leave_approve'], $this->manager);
        $lr = $this->leave($this->report, 'pending');
        $this->as($mona, 'POST', "/api/workforce/leaves/{$lr->id}/approve")->assertForbidden();
        $this->assertSame('pending', $lr->fresh()->status);
        $hr = $this->userWith(['workforce.view', 'workforce.leave_request', 'workforce.leave_approve', 'workforce.leave_view_all', 'workforce.leave_manage']);
        $this->as($hr, 'POST', "/api/workforce/leaves/{$lr->id}/approve")->assertOk();
    }

    public function test_a_team_publisher_never_publishes_someone_outside_his_team(): void
    {
        $mona = $this->userWith(['workforce.view', 'workforce.planning_view', 'workforce.planning_manage', 'workforce.planning_publish_team'], $this->manager);
        $mk = fn (Employee $e) => \App\Core\Workforce\Shift::withoutGlobalScopes()->create(['company_id' => $this->company->id, 'employee_id' => $e->id,
            'date' => '2026-06-02', 'start_at' => '2026-06-02 08:00:00', 'end_at' => '2026-06-02 12:00:00', 'timezone' => 'Europe/Paris', 'status' => 'draft']);
        $theirs = $mk($this->stranger);
        $mine = $mk($this->report);
        $this->as($mona, 'POST', '/api/workforce/planning/shifts/publish', ['shift_ids' => [$theirs->id]])->assertForbidden();
        $this->as($mona, 'POST', '/api/workforce/planning/shifts/publish', ['shift_ids' => [$mine->id, $theirs->id]])->assertForbidden(); // never partially
        $this->assertSame('draft', $theirs->fresh()->status);
        $r = $this->as($mona, 'POST', '/api/workforce/planning/shifts/publish', ['shift_ids' => [$mine->id]]);
        $this->assertNotSame(403, $r->status(), 'his team : the compliance engine decides — '.$r->getContent());
    }

    public function test_the_planning_calendar_shows_a_team_manager_their_team_only(): void
    {
        $mona = $this->userWith(['workforce.view', 'workforce.planning_view'], $this->manager);
        $mk = fn (Employee $e) => \App\Core\Workforce\Shift::withoutGlobalScopes()->create(['company_id' => $this->company->id, 'employee_id' => $e->id,
            'date' => '2026-06-02', 'start_at' => '2026-06-02 08:00:00', 'end_at' => '2026-06-02 12:00:00', 'timezone' => 'Europe/Paris', 'status' => 'published']);
        $theirs = $mk($this->stranger);
        $mine = $mk($this->report);
        $ids = collect($this->as($mona, 'GET', '/api/workforce/planning/shifts/calendar?from=2026-06-01&to=2026-06-07')->assertOk()->json())->pluck('id')->all();
        $this->assertContains($mine->id, $ids);
        $this->assertNotContains($theirs->id, $ids, 'outside the team : not on the calendar (as on the board)');
    }
}
