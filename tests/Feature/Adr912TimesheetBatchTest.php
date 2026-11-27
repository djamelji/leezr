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
use App\Core\Workforce\TimeEntry;
use App\Core\Workforce\TimesheetLine;
use App\Core\Workforce\TimesheetPeriod;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * ADR-912 (U4) — batch approval of the ready sheets : the single-sheet use case per sheet, the perimeter per sheet,
 * a refusal per sheet with its reason, never one's own sheet, never an anomaly acknowledged automatically, and the
 * preview (`dry_run`) approves nothing.
 */
class Adr912TimesheetBatchTest extends TestCase
{
    use RefreshDatabase;

    private const MODULES = ['workforce', 'workforce_planning', 'workforce_leave', 'workforce_payroll'];
    private const START = '2026-11-02'; // lundi
    private const END = '2026-11-08';   // dimanche

    private Company $company;
    private Employee $manager;
    private Employee $report;
    private Employee $stranger;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-20 09:00:00'); // après la période → déterministe
        Model::unguard();

        Jobdomain::create(['key' => 'logistique', 'label' => 'L', 'default_modules' => self::MODULES]);
        Market::create(['key' => 'FR', 'name' => 'FR', 'currency' => 'EUR', 'locale' => 'fr-FR', 'timezone' => 'Europe/Paris', 'vat_rate_bps' => 2000, 'dial_code' => '+33', 'flag_code' => 'fr', 'flag_svg' => '']);
        foreach (self::MODULES as $m) {
            PlatformModule::create(['key' => $m, 'name' => $m, 'is_enabled_globally' => true]);
        }
        CompanyPermissionCatalog::sync();

        $this->company = Company::create(['name' => 'TS B3', 'slug' => 'ts-b3', 'jobdomain_key' => 'logistique', 'market_key' => 'FR']);
        foreach (self::MODULES as $m) {
            CompanyModuleActivationReason::create(['company_id' => $this->company->id, 'module_key' => $m, 'reason' => CompanyModuleActivationReason::REASON_DIRECT]);
        }
        $this->manager = $this->emp('Mona', null);
        $this->report = $this->emp('Remy', $this->manager->id);
        $this->stranger = $this->emp('Sam', null);
        Model::reguard();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function emp(string $f, ?int $mgr): Employee
    {
        $e = Employee::withoutGlobalScopes()->create(['company_id' => $this->company->id, 'first_name' => $f, 'last_name' => 'X', 'status' => 'active', 'hire_date' => '2026-01-01', 'manager_id' => $mgr, 'employee_number' => 'E-'.uniqid()]);
        EmploymentContract::withoutGlobalScopes()->create(['company_id' => $this->company->id, 'employee_id' => $e->id, 'contract_type' => 'cdi', 'work_model_key' => 'horaire', 'weekly_hours' => 35, 'start_date' => '2026-01-01', 'status' => 'active', 'is_current' => true]);

        return $e;
    }

    private function user(array $perms, ?Employee $asEmployee = null): User
    {
        $u = User::factory()->create();
        $role = CompanyRole::create(['company_id' => $this->company->id, 'key' => 'r-'.uniqid(), 'name' => 'R', 'is_system' => false, 'is_administrative' => true]);
        $role->permissions()->sync(CompanyPermission::whereIn('key', $perms)->pluck('id')->toArray());
        Membership::create(['user_id' => $u->id, 'company_id' => $this->company->id, 'role' => 'member', 'company_role_id' => $role->id]);
        if ($asEmployee) {
            $asEmployee->update(['user_id' => $u->id]);
        }

        return $u;
    }

    private function entry(Employee $e, string $date): TimeEntry
    {
        return TimeEntry::withoutGlobalScopes()->create([
            'company_id' => $this->company->id, 'employee_id' => $e->id, 'date' => $date,
            'clock_in' => "{$date} 09:00:00", 'clock_out' => "{$date} 17:00:00",
            'status' => 'completed', 'total_worked_minutes' => 420, 'total_break_minutes' => 60, 'source' => 'manual',
        ]);
    }

    private function sheet(Employee $e, array $anomalies = []): TimesheetPeriod
    {
        $p = TimesheetPeriod::withoutGlobalScopes()->create(['company_id' => $this->company->id, 'employee_id' => $e->id, 'period_start' => self::START, 'period_end' => self::END, 'status' => 'submitted']);
        TimesheetLine::withoutGlobalScopes()->create(['company_id' => $this->company->id, 'timesheet_period_id' => $p->id, 'employee_id' => $e->id,
            'date' => self::START, 'worked_minutes' => 420, 'break_minutes' => 60, 'anomalies' => $anomalies, 'source_snapshot' => ['clock_in' => '09:00', 'clock_out' => '17:00']]);

        return $p;
    }

    private function batch(User $u, array $body): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($u)->postJson('/api/workforce/timesheets/approve-batch', $body, ['X-Company-Id' => $this->company->id]);
    }

    public function test_team_approver_batch_is_checked_sheet_by_sheet(): void
    {
        $mgr = $this->user(['workforce.view', 'workforce.timesheet_view', 'workforce.timesheet_approve_team'], $this->manager);
        $report = $this->sheet($this->report);
        $stranger = $this->sheet($this->stranger);
        $own = $this->sheet($this->manager);

        $res = $this->batch($mgr, ['ids' => [$report->id, $stranger->id, $own->id]])->assertOk()->json();

        $this->assertSame([$report->id], array_column($res['approved'], 'id'));
        $refused = collect($res['refused'])->keyBy('id');
        $this->assertSame('out_of_scope', $refused[$stranger->id]['code']);
        $this->assertNull($refused[$stranger->id]['employee'], 'nothing revealed about a sheet outside the perimeter');
        $this->assertSame('own', $refused[$own->id]['code']);
        $this->assertSame('approved', $report->fresh()->status);
        $this->assertSame('submitted', $stranger->fresh()->status);
        $this->assertSame('submitted', $own->fresh()->status);
        $this->assertDatabaseHas('company_audit_logs', ['company_id' => $this->company->id, 'action' => 'timesheet.approved', 'target_id' => (string) $report->id]);
    }

    public function test_an_error_anomaly_is_never_acknowledged_by_the_batch_and_the_preview_approves_nothing(): void
    {
        $hr = $this->user(['workforce.view', 'workforce.timesheet_view', 'workforce.timesheet_approve']);
        $clean = $this->sheet($this->report);
        $flagged = $this->sheet($this->stranger, [['code' => 'overtime_exceeded', 'severity' => TimesheetLine::SEVERITY_ERROR]]);

        $preview = $this->batch($hr, ['dry_run' => true])->assertOk()->json();
        $this->assertSame([$clean->id], array_column($preview['ready'], 'id'));
        $this->assertSame('anomalies', collect($preview['refused'])->firstWhere('id', $flagged->id)['code']);
        $this->assertSame('submitted', $clean->fresh()->status, 'the preview approves nothing');

        $res = $this->batch($hr, [])->assertOk()->json();
        $this->assertSame([$clean->id], array_column($res['approved'], 'id'));
        $this->assertSame('anomalies', collect($res['refused'])->firstWhere('id', $flagged->id)['code']);
        $this->assertSame('submitted', $flagged->fresh()->status);

        // an id that is no longer waiting is refused by name, not silently dropped
        $again = $this->batch($hr, ['ids' => [$clean->id]])->assertOk()->json();
        $this->assertSame('not_submitted', $again['refused'][0]['code']);
    }

    public function test_reading_right_alone_cannot_batch_and_tenants_are_isolated(): void
    {
        $viewer = $this->user(['workforce.view', 'workforce.timesheet_view']);
        $this->batch($viewer, ['dry_run' => true])->assertForbidden();

        $hr = $this->user(['workforce.view', 'workforce.timesheet_view', 'workforce.timesheet_approve']);
        Model::unguard();
        $other = Company::create(['name' => 'Other', 'slug' => 'other-'.uniqid(), 'jobdomain_key' => 'logistique', 'market_key' => 'FR']);
        $foreign = TimesheetPeriod::withoutGlobalScopes()->create(['company_id' => $other->id, 'employee_id' => $this->report->id, 'period_start' => self::START, 'period_end' => self::END, 'status' => 'submitted']);
        Model::reguard();
        $res = $this->batch($hr, ['ids' => [$foreign->id]])->assertOk()->json();
        $this->assertSame([], $res['approved']);
        $this->assertSame('not_submitted', $res['refused'][0]['code']);
        $this->assertSame('submitted', $foreign->fresh()->status);
    }

    /** ADR-912 (U5, UX-21) — a computed period whose timesheets changed after its computation reads « à recalculer ». */
    public function test_a_computed_period_becomes_stale_when_a_source_changes_after_computation(): void
    {
        $run = \App\Core\Workforce\PayrollRun::withoutGlobalScopes()->create(['company_id' => $this->company->id, 'period_start' => '2026-11-01', 'period_end' => '2026-11-30',
            'status' => \App\Core\Workforce\PayrollRun::STATUS_COMPUTED, 'currency' => 'EUR', 'computed_at' => now()]);
        $this->assertFalse(\App\Modules\Workforce\Payroll\PayrollStaleness::of($run)['stale']);

        Carbon::setTestNow('2026-11-21 09:00:00');
        $sheet = $this->sheet($this->report);
        $state = \App\Modules\Workforce\Payroll\PayrollStaleness::of($run->fresh());
        $this->assertTrue($state['stale']);
        $this->assertSame(1, $state['reasons']['timesheets']);

        $pay = $this->user(['workforce.payroll_prepare']);
        $this->actingAs($pay)->getJson("/api/workforce/payroll/{$run->id}", ['X-Company-Id' => $this->company->id])->assertOk()->assertJsonPath('staleness.stale', true);
        $this->assertNotNull($sheet);
    }

    /** ADR-913 (step 0) — a preview never runs the presence detection : no incident is created by reading. */
    public function test_the_preview_never_runs_the_presence_detection(): void
    {
        $hr = $this->user(['workforce.view', 'workforce.timesheet_view', 'workforce.timesheet_approve']);
        $this->sheet($this->report);
        $before = \App\Modules\Workforce\Presence\PresenceIncident::withoutGlobalScopes()->count();
        $this->batch($hr, ['dry_run' => true])->assertOk();
        $this->batch($hr, ['dry_run' => true])->assertOk();
        $this->assertSame($before, \App\Modules\Workforce\Presence\PresenceIncident::withoutGlobalScopes()->count());
        // an evaluation would have opened the company's detection state : the preview wrote nothing
        $this->assertSame(0, \Illuminate\Support\Facades\DB::table('workforce_presence_detection_states')->where('company_id', $this->company->id)->count());
        // the explicit act (the batch approval) still evaluates the days first
        $this->batch($hr, [])->assertOk();
        $this->assertSame(1, \Illuminate\Support\Facades\DB::table('workforce_presence_detection_states')->where('company_id', $this->company->id)->count());
    }
}
