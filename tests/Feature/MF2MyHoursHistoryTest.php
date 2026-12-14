<?php

namespace Tests\Feature;

use App\Company\RBAC\CompanyPermission;
use App\Company\RBAC\CompanyRole;
use App\Core\Models\Company;
use App\Core\Models\Membership;
use App\Core\Models\User;
use App\Core\Workforce\Employee;
use App\Core\Workforce\PayrollRun;
use App\Core\Workforce\Shift;
use App\Core\Workforce\TimeEntry;
use App\Core\Workforce\TimesheetLine;
use App\Core\Workforce\TimesheetPeriod;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\Support\ActivatesCompanyModules;
use Tests\Support\SetsUpCompanyRbac;
use Tests\TestCase;

/**
 * MF-2 (M-E J-09) — GET /workforce/me/hours/history : my time day by day (planned, worked, clockings, breaks,
 * variance, absence, validation status) and ONLY the overtime / complementary hours an engine has established.
 * Ownership only : no parameter reaches another person, another company, or a person without an employee record.
 */
class MF2MyHoursHistoryTest extends TestCase
{
    use ActivatesCompanyModules, RefreshDatabase, SetsUpCompanyRbac;

    private const MODULES = ['workforce', 'workforce_documents', 'workforce_planning', 'workforce_leave'];

    private Company $a;

    private Company $b;

    private User $me;

    private Employee $mine;

    private Employee $colleague;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        \App\Core\Markets\Market::firstOrCreate(['key' => 'FR'], ['name' => 'France', 'locale' => 'fr-FR', 'timezone' => 'Europe/Paris', 'currency' => 'EUR', 'dial_code' => '+33', 'flag_code' => 'fr', 'flag_svg' => '', 'vat_rate_bps' => 2000]);
        Notification::fake();
        \App\Core\Jobdomains\Jobdomain::where('key', 'logistique')->update(['default_modules' => self::MODULES]);
        $this->a = Company::create(['name' => 'A', 'slug' => 'a-'.uniqid(), 'jobdomain_key' => 'logistique', 'plan_key' => 'pro', 'market_key' => 'FR']);
        $this->b = Company::create(['name' => 'B', 'slug' => 'b-'.uniqid(), 'jobdomain_key' => 'logistique', 'plan_key' => 'pro', 'market_key' => 'FR']);
        foreach ([$this->a, $this->b] as $c) {
            $this->activateCompanyModules($c);
            foreach (self::MODULES as $m) {
                \App\Core\Modules\CompanyModuleActivationReason::firstOrCreate(['company_id' => $c->id, 'module_key' => $m], ['reason' => \App\Core\Modules\CompanyModuleActivationReason::REASON_DIRECT]);
            }
            $this->setUpCompanyRbac($c);
        }
        $role = CompanyRole::create(['company_id' => $this->a->id, 'key' => 'employee-'.uniqid(), 'name' => 'Employee']);
        $role->permissions()->sync(CompanyPermission::whereIn('key', ['documents.view'])->pluck('id')->all());
        $this->me = User::factory()->create();
        Membership::create(['user_id' => $this->me->id, 'company_id' => $this->a->id, 'role' => 'user', 'company_role_id' => $role->id]);
        $this->mine = $this->employee($this->a, $this->me, 'EMP-000001');
        $this->colleague = $this->employee($this->a, User::factory()->create(), 'EMP-000002');
    }

    private function employee(Company $c, User $u, string $number): Employee
    {
        return Employee::withoutGlobalScopes()->create(['company_id' => $c->id, 'user_id' => $u->id, 'first_name' => 'X', 'last_name' => 'Y', 'status' => 'active', 'hire_date' => '2026-01-01', 'employee_number' => $number]);
    }

    private function history(string $from, string $to, ?User $u = null, ?Company $c = null)
    {
        return $this->actingAs($u ?? $this->me)->withHeaders(['X-Company-Id' => ($c ?? $this->a)->id])
            ->getJson("/api/workforce/me/hours/history?from={$from}&to={$to}");
    }

    private function shift(Employee $e, string $date, string $from, string $to, string $status = Shift::STATUS_PUBLISHED): Shift
    {
        return Shift::withoutGlobalScopes()->create(['company_id' => $e->company_id, 'employee_id' => $e->id, 'date' => $date,
            'start_at' => "{$date} {$from}:00", 'end_at' => "{$date} {$to}:00", 'timezone' => 'Europe/Paris', 'status' => $status]);
    }

    private function entry(Employee $e, string $date, int $worked, string $status = 'completed'): void
    {
        TimeEntry::withoutGlobalScopes()->create(['company_id' => $e->company_id, 'employee_id' => $e->id, 'date' => $date,
            'clock_in' => "{$date} 08:00:00", 'clock_out' => $status === 'completed' ? "{$date} 17:00:00" : null,
            'status' => $status, 'total_worked_minutes' => $status === 'completed' ? $worked : null, 'total_break_minutes' => 60, 'source' => 'manual']);
    }

    private function day(array $res, string $date): array
    {
        return collect($res['days'])->firstWhere('date', $date);
    }

    public function test_my_days_show_planned_worked_breaks_clockings_and_variance(): void
    {
        $this->shift($this->mine, '2026-06-02', '09:00', '17:00');
        $this->shift($this->mine, '2026-06-03', '09:00', '17:00', Shift::STATUS_DRAFT); // a draft is not my planning
        $this->entry($this->mine, '2026-06-02', 450);
        $this->entry($this->mine, '2026-06-04', 0, 'working'); // running : listed, never counted

        $res = $this->history('2026-06-01', '2026-06-07')->assertOk()->json();

        $this->assertCount(7, $res['days']);
        $d2 = $this->day($res, '2026-06-02');
        $planned = $d2['planned_minutes'];
        $this->assertGreaterThan(0, $planned);
        $this->assertSame(450, $d2['worked_minutes']);
        $this->assertSame(60, $d2['break_minutes']);
        $this->assertSame(450 - $planned, $d2['variance_minutes']);
        $this->assertCount(1, $d2['clockings']);
        $this->assertSame('live', $d2['source']);
        $this->assertSame(0, $this->day($res, '2026-06-03')['planned_minutes'], 'draft shift excluded');
        $d4 = $this->day($res, '2026-06-04');
        $this->assertSame(0, $d4['worked_minutes']);
        $this->assertTrue($d4['clockings'][0]['running']);
        $this->assertNull($this->day($res, '2026-06-05')['variance_minutes'], 'no plan, no work : no variance');
        $this->assertSame('none', $d2['validation']);
        $this->assertSame(450, $res['totals']['worked_minutes']);
    }

    public function test_a_timesheet_day_shows_the_timesheet_figures_and_its_validation_status(): void
    {
        Model::unguard();
        $p = TimesheetPeriod::withoutGlobalScopes()->create(['company_id' => $this->a->id, 'employee_id' => $this->mine->id, 'period_start' => '2026-06-01', 'period_end' => '2026-06-30',
            'status' => TimesheetPeriod::STATUS_SUBMITTED, 'total_worked_minutes' => 500, 'total_overtime_minutes' => 20]);
        TimesheetLine::withoutGlobalScopes()->create(['company_id' => $this->a->id, 'timesheet_period_id' => $p->id, 'employee_id' => $this->mine->id, 'date' => '2026-06-02',
            'planned_minutes' => 420, 'worked_minutes' => 500, 'break_minutes' => 30, 'daily_overtime_minutes' => 20, 'source_snapshot' => []]);
        Model::reguard();
        $this->entry($this->mine, '2026-06-02', 450); // the live entry before correction : the timesheet holds 500

        $res = $this->history('2026-06-01', '2026-06-07')->assertOk()->json();
        $d2 = $this->day($res, '2026-06-02');

        $this->assertSame('timesheet', $d2['source']);
        $this->assertSame(500, $d2['worked_minutes']);
        $this->assertSame(80, $d2['variance_minutes']);
        $this->assertSame('submitted', $d2['validation']);
        $this->assertNull($d2['established_overtime_minutes'], 'a submitted timesheet has not established overtime yet');
        $this->assertNull($res['periods'][0]['established_overtime_minutes']);

        $p->update(['status' => TimesheetPeriod::STATUS_APPROVED]);
        $res = $this->history('2026-06-01', '2026-06-07')->assertOk()->json();
        $this->assertSame(20, $this->day($res, '2026-06-02')['established_overtime_minutes']);
        $this->assertSame(20, $res['periods'][0]['established_overtime_minutes']);
    }

    public function test_complementary_hours_only_when_the_counting_engine_established_them(): void
    {
        Model::unguard();
        $ts = fn ($from, $to) => TimesheetPeriod::withoutGlobalScopes()->create(['company_id' => $this->a->id, 'employee_id' => $this->mine->id, 'period_start' => $from, 'period_end' => $to, 'status' => TimesheetPeriod::STATUS_LOCKED])->id;
        foreach ([['legacy', '2026-04-01', '2026-04-30'], ['c4', '2026-05-01', '2026-05-31']] as [$engine, $from, $to]) {
            $run = PayrollRun::withoutGlobalScopes()->create(['company_id' => $this->a->id, 'period_start' => $from, 'period_end' => $to, 'status' => PayrollRun::STATUS_COMPUTED, 'currency' => 'EUR']);
            \App\Core\Workforce\PayrollLine::withoutGlobalScopes()->create(['company_id' => $this->a->id, 'payroll_run_id' => $run->id, 'employee_id' => $this->mine->id, 'timesheet_period_id' => $ts($from, $to), 'gross_breakdown' => [], 'compensation_snapshot' => [], 'timesheet_snapshot' => [],
                'total_overtime_minutes' => 30, 'metadata' => ['counting_engine' => $engine, 'complementary_minutes' => 90, 'overtime_qualified' => $engine === 'c4']]);
        }
        $draft = PayrollRun::withoutGlobalScopes()->create(['company_id' => $this->a->id, 'period_start' => '2026-06-01', 'period_end' => '2026-06-30', 'status' => PayrollRun::STATUS_DRAFT, 'currency' => 'EUR']);
        \App\Core\Workforce\PayrollLine::withoutGlobalScopes()->create(['company_id' => $this->a->id, 'payroll_run_id' => $draft->id, 'employee_id' => $this->mine->id, 'timesheet_period_id' => $ts('2026-06-01', '2026-06-30'), 'gross_breakdown' => [], 'compensation_snapshot' => [], 'timesheet_snapshot' => [], 'total_overtime_minutes' => 99, 'metadata' => []]);
        Model::reguard();

        $legacy = $this->history('2026-04-01', '2026-04-30')->assertOk()->json('payroll');
        $this->assertSame([['legacy', 30, null]], array_map(fn ($p) => [$p['engine'], $p['overtime_minutes'], $p['complementary_minutes']], $legacy));
        $c4 = $this->history('2026-05-01', '2026-05-31')->assertOk()->json('payroll');
        $this->assertSame(90, $c4[0]['complementary_minutes']);
        $this->assertSame([], $this->history('2026-06-01', '2026-06-30')->assertOk()->json('payroll'), 'a draft run establishes nothing');
    }

    public function test_only_my_own_time_another_company_or_no_record_reach_nothing(): void
    {
        $this->entry($this->colleague, '2026-06-02', 480);
        $this->entry($this->mine, '2026-06-02', 300);

        $res = $this->history('2026-06-01', '2026-06-07')->assertOk()->json();
        $this->assertSame(300, $res['totals']['worked_minutes'], 'never the colleague');
        $this->assertNotContains(480, array_column($res['days'], 'worked_minutes'), 'the colleague\'s day never appears');

        $this->actingAs($this->me)->withHeaders(['X-Company-Id' => $this->a->id])
            ->getJson("/api/workforce/me/hours/history?from=2026-06-01&to=2026-06-07&employee_id={$this->colleague->id}")
            ->assertOk()->assertJsonPath('totals.worked_minutes', 300); // no parameter targets someone else

        $this->history('2026-06-01', '2026-06-07', $this->me, $this->b)->assertStatus(403); // not a member of B
        $outsider = User::factory()->create();
        Membership::create(['user_id' => $outsider->id, 'company_id' => $this->a->id, 'role' => 'user', 'company_role_id' => Membership::where('user_id', $this->me->id)->value('company_role_id')]);
        $this->history('2026-06-01', '2026-06-07', $outsider)->assertNotFound(); // member without an employee record
    }

    public function test_the_range_is_bounded_and_validated(): void
    {
        $this->history('2026-06-07', '2026-06-01')->assertStatus(422);
        $this->history('2026-01-01', '2026-06-30')->assertStatus(422);
        $this->history('2026-05-01', '2026-06-30')->assertOk();
    }

    public function test_team_time_says_whether_the_person_follows_others_time(): void
    {
        $space = fn (User $u) => $this->actingAs($u)->withHeaders(['X-Company-Id' => $this->a->id])->getJson('/api/profile/space')->assertOk()->json('capabilities');

        $this->assertTrue($space($this->me)['employment']);
        $this->assertFalse($space($this->me)['team_time'], 'only my own time : « Mes heures »');

        $this->colleague->update(['manager_id' => $this->mine->id]); // a direct report : the team page is theirs
        $this->assertTrue($space($this->me)['team_time']);

        $approver = User::factory()->create();
        $role = CompanyRole::create(['company_id' => $this->a->id, 'key' => 'approver-'.uniqid(), 'name' => 'Approver']);
        $role->permissions()->sync(CompanyPermission::whereIn('key', ['workforce.timesheet_view', 'workforce.timesheet_approve'])->pluck('id')->all());
        Membership::create(['user_id' => $approver->id, 'company_id' => $this->a->id, 'role' => 'user', 'company_role_id' => $role->id]);
        $this->assertTrue($space($approver)['team_time'], '« see all » in the time domain');
    }

    public function test_a_finished_sheet_to_send_is_listed_whatever_the_range(): void
    {
        $old = TimesheetPeriod::withoutGlobalScopes()->create(['company_id' => $this->a->id, 'employee_id' => $this->mine->id,
            'period_start' => now()->subMonths(3)->startOfMonth()->toDateString(), 'period_end' => now()->subMonths(3)->endOfMonth()->toDateString(), 'status' => 'draft']);
        $theirs = TimesheetPeriod::withoutGlobalScopes()->create(['company_id' => $this->a->id, 'employee_id' => $this->colleague->id,
            'period_start' => now()->subMonths(3)->startOfMonth()->toDateString(), 'period_end' => now()->subMonths(3)->endOfMonth()->toDateString(), 'status' => 'draft']);

        $ids = array_column($this->history(now()->startOfWeek()->toDateString(), now()->endOfWeek()->toDateString())->assertOk()->json('periods'), 'id');
        $this->assertContains($old->id, $ids, 'to send : shown even outside the week');
        $this->assertNotContains($theirs->id, $ids, 'never a colleague\'s');

        // an EMPTY draft (no line yet) is not sendable : no « send » button, not counted « to send » on the home
        $row = fn () => collect($this->history(now()->startOfWeek()->toDateString(), now()->endOfWeek()->toDateString())->json('periods'))->firstWhere('id', $old->id);
        $toSend = fn () => $this->actingAs($this->me)->withHeaders(['X-Company-Id' => $this->a->id])->getJson('/api/profile/space')->json('counts.timesheets_to_send');
        $this->assertFalse($row()['submittable']);
        $this->assertSame(0, $toSend());
        Model::unguard();
        TimesheetLine::withoutGlobalScopes()->create(['company_id' => $this->a->id, 'timesheet_period_id' => $old->id, 'employee_id' => $this->mine->id,
            'date' => $old->period_start, 'planned_minutes' => 420, 'worked_minutes' => 420, 'break_minutes' => 0, 'daily_overtime_minutes' => 0, 'source_snapshot' => []]);
        Model::reguard();
        $this->assertTrue($row()['submittable']);
        $this->assertSame(1, $toSend());
    }
}
