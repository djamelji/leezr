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
        Membership::create(['user_id' => $u->id, 'company_id' => $this->company->id, 'role' => 'user', 'company_role_id' => $role->id]);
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

    public function test_a_run_with_a_residual_header_does_not_advertise_or_calculate_old_amounts(): void
    {
        $run = \App\Core\Workforce\PayrollRun::withoutGlobalScopes()->create([
            'company_id' => $this->company->id, 'period_start' => '2026-11-01', 'period_end' => '2026-11-30',
            'status' => 'computed', 'currency' => 'EUR', 'computed_at' => now(), 'employee_count' => 11, 'total_gross_cents' => 123456,
        ]);
        $user = $this->user(['workforce.payroll_prepare', 'workforce.compensation_read']);
        $headers = ['X-Company-Id' => $this->company->id];
        $url = "/api/workforce/payroll/{$run->id}";
        $this->actingAs($user)->getJson($url, $headers)->assertOk()
            ->assertJsonPath('staleness.reasons.lines', 1)
            ->assertJsonPath('run.employee_count', 0)
            ->assertJsonPath('run.total_gross_cents', null)
            ->assertJsonPath('calculation_totals.net_payable_cents', null);
        $this->getJson('/api/workforce/payroll', $headers)->assertOk()
            ->assertJsonPath('data.0.employee_count', 0)->assertJsonPath('data.0.total_gross_cents', null);
        $this->getJson($url.'/calculations', $headers)->assertOk()->assertJsonPath('totals.net_payable_cents', null);
        $this->getJson('/api/workforce/payroll/statistics', $headers)->assertOk()
            ->assertJsonPath('by_status.computed.total_employees', 0)->assertJsonPath('by_status.computed.total_gross_cents', null);
        $this->postJson($url.'/compute-calculations', [], $headers)->assertUnprocessable();
        $this->assertSame(11, $run->fresh()->employee_count);
        $this->assertSame(123456, $run->fresh()->total_gross_cents);
    }

    public function test_current_pending_sheets_replace_old_navigation_targets_only_in_the_allowed_scope(): void
    {
        $run = \App\Core\Workforce\PayrollRun::withoutGlobalScopes()->create([
            'company_id' => $this->company->id, 'period_start' => self::START, 'period_end' => self::END,
            'status' => 'computed', 'currency' => 'EUR', 'computed_at' => now(),
        ]);
        $sheet = $this->sheet($this->report);
        $sheet->forceFill(['status' => 'approved'])->save();
        $this->sheet($this->stranger);
        $url = "/api/workforce/payroll/{$run->id}/population";
        $headers = ['X-Company-Id' => $this->company->id];
        $manager = $this->user(['workforce.payroll_prepare', 'workforce.timesheet_view', 'workforce.timesheet_approve_team'], $this->manager);
        $people = collect($this->actingAs($manager)->getJson($url, $headers)->assertOk()->json('people'))->keyBy('employee_id');
        $this->assertSame($sheet->id, $people[$this->report->id]['pending_sheets'][0]['id']);
        $this->assertSame('approved', $people[$this->report->id]['pending_sheets'][0]['status']);
        $this->assertArrayNotHasKey('id', $people[$this->stranger->id]['pending_sheets'][0]);
        $pay = $this->user(['workforce.payroll_prepare']);
        $people = collect($this->actingAs($pay)->getJson($url, $headers)->assertOk()->json('people'))->keyBy('employee_id');
        $this->assertArrayNotHasKey('id', $people[$this->report->id]['pending_sheets'][0]);
        $run->forceFill(['anomalies' => [['type' => 'missing_timesheet', 'employee_id' => $this->report->id, 'pending' => [['id' => $sheet->id]]]]])->save();
        $this->getJson("/api/workforce/payroll/{$run->id}", $headers)->assertOk()->assertJsonMissingPath('run.anomalies.0.pending');
        $this->getJson('/api/workforce/payroll', $headers)->assertOk()->assertJsonMissingPath('data.0.anomalies.0.pending')
            ->assertJsonPath('data.0.population_complete', false);
        $this->assertSame($sheet->id, $run->fresh()->anomalies[0]['pending'][0]['id']);
        $this->postJson("/api/workforce/payroll/{$run->id}/prepare-timesheets", [], $headers)->assertForbidden();
        $this->postJson("/api/workforce/payroll/{$run->id}/lock-timesheets", [], $headers)->assertForbidden();
        $this->assertSame('approved', $sheet->fresh()->status);
    }

    /** ADR-913 (step 0) — a preview never runs the presence detection : no incident is created by reading. */
    public function test_hours_require_the_validator_and_the_displayed_quantity_on_each_decision(): void
    {
        $sheet = $this->sheet($this->report);
        $run = \App\Core\Workforce\PayrollRun::withoutGlobalScopes()->create([
            'company_id' => $this->company->id, 'period_start' => self::START, 'period_end' => self::END,
            'status' => 'computed', 'currency' => 'EUR', 'computed_at' => now(), 'employee_count' => 1, 'total_gross_cents' => 10000,
        ]);
        \App\Core\Workforce\PayrollLine::withoutGlobalScopes()->create([
            'company_id' => $this->company->id, 'employee_id' => $this->report->id, 'payroll_run_id' => $run->id,
            'timesheet_period_id' => $sheet->id, 'base_salary_cents' => 10000, 'gross_basis_cents' => 10000,
            'gross_breakdown' => [], 'compensation_snapshot' => [], 'timesheet_snapshot' => [],
            'anomalies' => [['type' => 'overtime_unqualified', 'minutes' => 27]],
        ]);
        $url = "/api/workforce/payroll/{$run->id}/hours-decisions";
        $headers = ['X-Company-Id' => $this->company->id];
        $input = ['employee_id' => $this->report->id, 'decision' => 'transmit_for_valuation', 'note' => 'Pour valorisation'];
        $this->actingAs($this->user(['workforce.payroll_prepare']))->postJson($url, $input + ['minutes' => 27], $headers)->assertForbidden();
        $this->actingAs($this->user(['workforce.payroll_prepare', 'workforce.payroll_validate']));
        $this->postJson($url, $input, $headers)->assertJsonValidationErrors('minutes');
        $this->postJson($url, $input + ['minutes' => 651], $headers)->assertUnprocessable();
        $this->assertEmpty($run->fresh()->metadata['hours_decisions'] ?? []);
        $this->postJson($url, $input + ['minutes' => 27], $headers)->assertOk()
            ->assertJsonPath('hours_decisions', ['transmit_for_valuation', 'carry_over']);
        $this->assertSame(27, $run->fresh()->metadata['hours_decisions'][$this->report->id]['minutes']);
    }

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
