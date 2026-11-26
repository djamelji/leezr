<?php

namespace Tests\Feature;

use App\Core\Markets\MarketRuleSet;
use App\Company\RBAC\CompanyPermission;
use App\Company\RBAC\CompanyRole;
use App\Core\Models\User;
use App\Core\Workforce\DayDeclaration;
use App\Core\Workforce\Employee;
use App\Core\Workforce\EmploymentContract;
use App\Core\Workforce\JobRole;
use App\Core\Workforce\LeaveRequest;
use App\Core\Workforce\LeaveType;
use App\Core\Workforce\TimeEntry;
use App\Modules\Workforce\Time\Policies\TimePolicyResolver;
use App\Modules\Workforce\Time\Tracking\ForfaitDaysCounter;
use App\Modules\Workforce\UseCases\GenerateTimesheetUseCase;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BuildsPresenceCompany;
use Tests\TestCase;

/**
 * C2.3 (ADR-907) — individual work tracking modes. Transport company : a driver who punches, an HR manager at 35 h who
 * punches, an operations manager on a days package who declares his days, an employee who declares his weekly hours.
 * The Market data are the seeded ones (FR, « to review ») ; nothing legal is created here.
 */
class C23TrackingModesTest extends TestCase
{
    use BuildsPresenceCompany, RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function api(?User $u = null)
    {
        return $this->actingAs($u ?? $this->owner)->withHeaders(['X-Company-Id' => $this->co->id, 'X-Locale' => 'fr']);
    }

    private function setUpCompany(): void
    {
        $this->presenceCompany();
        Carbon::setTestNow('2026-11-16 09:00:00'); // the policies are set up on Monday 16 (never retroactive) …
        app()->setLocale('fr');
    }

    /** An employee with an account (role without any permission) and an active contract. */
    private function person(string $name, array $terms = [], ?int $jobRoleId = null): Employee
    {
        $u = User::factory()->create();
        $none = CompanyRole::create(['company_id' => $this->co->id, 'key' => 'emp'.uniqid(), 'name' => 'Salarié']); // no permission at all
        $this->co->memberships()->create(['user_id' => $u->id, 'role' => 'user', 'company_role_id' => $none->id]);
        $e = Employee::create(['company_id' => $this->co->id, 'first_name' => $name, 'last_name' => 'C23', 'email' => uniqid().'@co.test', 'status' => 'active',
            'hire_date' => '2026-01-01', 'user_id' => $u->id, 'job_role_id' => $jobRoleId]);
        $c = $this->api()->postJson("/api/workforce/employees/{$e->id}/contracts", $terms + ['contract_type' => 'cdi', 'start_date' => '2026-01-01', 'work_model_key' => 'horaire', 'weekly_hours' => 35])->assertCreated()->json();
        $this->api()->postJson("/api/workforce/employees/{$e->id}/contracts/{$c['id']}/activate")->assertSuccessful();

        return $e->fresh();
    }

    /** A manager (team perimeter : the people they manage) with exactly these permissions. */
    private function manager(array $permissions, array $team = []): User
    {
        $u = User::factory()->create();
        $role = CompanyRole::create(['company_id' => $this->co->id, 'key' => 'mgr'.uniqid(), 'name' => 'Manager']);
        $role->syncPermissionsSafe(CompanyPermission::whereIn('key', $permissions)->pluck('id')->all());
        $this->co->memberships()->create(['user_id' => $u->id, 'role' => 'user', 'company_role_id' => $role->id]);
        $me = Employee::create(['company_id' => $this->co->id, 'first_name' => 'Chef', 'last_name' => 'C23', 'email' => uniqid().'@co.test', 'status' => 'active', 'hire_date' => '2026-01-01', 'user_id' => $u->id]);
        foreach ($team as $e) {
            $e->forceFill(['manager_id' => $me->id])->save();
        }

        return $u;
    }

    private function policy(array $p): int
    {
        return $this->api()->postJson('/api/workforce/time-policies', $p + ['validation' => 'manager'])->assertCreated()->json('policy.id');
    }

    private function assign(array $body): void
    {
        $this->api()->postJson('/api/workforce/time-policies/assign', $body + ['effective_from' => now()->toDateString()])->assertSuccessful();
    }

    /** Driver (hourly, punch), HR at 35 h (punch), operations (days package, days tracking), office (hourly, declares hours). */
    private function transport(): array
    {
        $this->policy(['name' => 'Pointage', 'mode' => 'A', 'as_default' => true]);
        $declare = $this->policy(['name' => 'Déclaration', 'mode' => 'B']);
        $this->assign(['scope' => 'work_model', 'scope_key' => 'forfait_jours', 'policy_id' => $declare]);
        $people = [
            'driver' => $this->person('Livreur'),
            'hr' => $this->person('RH', ['professional_category' => 'Cadre']),
            'ops' => $this->person('Exploitation', ['work_model_key' => 'forfait_jours', 'forfait_days' => 218, 'time_basis' => 'full_time', 'weekly_hours' => null]),
            'office' => $this->person('Bureau'),
        ];
        $this->assign(['scope' => 'employee', 'scope_id' => $people['office']->id, 'policy_id' => $declare, 'reason' => 'Travail à distance, déclaration hebdomadaire']);
        Carbon::setTestNow('2026-11-25 10:00:00'); // … and the week is lived until Wednesday 25

        return $people + ['declare' => $declare];
    }

    public function test_the_effective_mode_follows_the_policy_and_the_contract_regime_never_a_role_or_a_position(): void
    {
        $this->setUpCompany();
        $p = $this->transport();
        $at = fn (Employee $e) => TimePolicyResolver::at($e->fresh());
        $this->assertSame(['clock', 'hours'], [$at($p['driver'])['tracking'], $at($p['driver'])['counting']]);
        $this->assertSame(['clock', 'hours'], [$at($p['hr'])['tracking'], $at($p['hr'])['counting']], 'a « Cadre » at 35 h punches normally');
        $this->assertSame(['days', 'days', 'work_model'], [$at($p['ops'])['tracking'], $at($p['ops'])['counting'], $at($p['ops'])['origin']], 'days package : declares days (regime policy)');
        $this->assertSame(['hours', 'hours', 'employee'], [$at($p['office'])['tracking'], $at($p['office'])['counting'], $at($p['office'])['origin']], 'declares hours, hourly tracking kept');

        // a position « Cadre » in declaration mode never exempts an hourly contract from hourly tracking
        $cadre = JobRole::query()->create(['company_id' => $this->co->id, 'title' => 'Cadre']);
        $this->api()->postJson('/api/workforce/time-policies/assign', ['scope' => 'job_role', 'scope_id' => $cadre->id, 'policy_id' => $p['declare'], 'effective_from' => now()->toDateString()])->assertCreated();
        $p['hr']->forceFill(['job_role_id' => $cadre->id])->save();
        $this->assertSame(['hours', 'hours', false], [$at($p['hr'])['tracking'], $at($p['hr'])['counting'], $at($p['hr'])['eligible_days']]);

        // punching on a days package : counted in DAYS, said ; the contract is never changed by a mode
        $before = EmploymentContract::query()->where('employee_id', $p['ops']->id)->first()->only(['work_model_key', 'forfait_days', 'weekly_hours']);
        $clock = $this->policy(['name' => 'Pointage exploitation', 'mode' => 'A']);
        $this->assign(['scope' => 'employee', 'scope_id' => $p['ops']->id, 'policy_id' => $clock, 'reason' => 'Présence sur site']);
        $o = $at($p['ops']);
        $this->assertSame(['clock', 'days'], [$o['tracking'], $o['counting']]);
        $this->assertContains('clock_on_days_contract', $o['warnings']);
        $this->assertSame($before, EmploymentContract::query()->where('employee_id', $p['ops']->id)->first()->only(['work_model_key', 'forfait_days', 'weekly_hours']));

        // no Market data on the regimes counted in days : nothing is counted in days (no coded fallback), said — and
        // C2.3.1 : the declared days package is NOT counted in hours either (counting unknown, regime kept)
        MarketRuleSet::query()->where('rule_key', 'time.days_counting')->delete();
        $this->assign(['scope' => 'employee', 'scope_id' => $p['ops']->id, 'policy_id' => null]);
        $n = $at($p['ops']);
        $this->assertSame(['days', 'unknown', 'unverifiable', true], [$n['tracking'], $n['counting'], $n['days_eligibility']['status'], $n['days_eligibility']['declared_days']]);
        $this->assertContains('days_counting_not_published', $n['warnings']);
        $this->assertContains('days_eligibility_unverifiable', $n['warnings']);
        $this->assertSame(['hours', 'not_days'], [$at($p['driver'])['counting'], $at($p['driver'])['days_eligibility']['status']], 'an hourly contract is unchanged');
        $this->assertSame($before, EmploymentContract::query()->where('employee_id', $p['ops']->id)->first()->only(['work_model_key', 'forfait_days', 'weekly_hours']));
    }

    public function test_c231_a_days_package_without_market_eligibility_is_never_computed_on_a_guess(): void
    {
        $this->setUpCompany();
        $p = $this->transport();
        MarketRuleSet::query()->where('rule_key', 'time.days_counting')->delete();
        $before = EmploymentContract::query()->where('employee_id', $p['ops']->id)->first()->only(['work_model_key', 'forfait_days', 'weekly_hours', 'status']);
        $opsU = User::query()->find($p['ops']->user_id);
        // the person still declares days (a fact), never hours
        $this->api($opsU)->postJson('/api/workforce/me/day-declarations/week', ['days' => [['date' => '2026-11-23', 'kind' => 'worked'], ['date' => '2026-11-24', 'kind' => 'half_am']]])->assertCreated();
        TimeEntry::create(['company_id' => $this->co->id, 'employee_id' => $p['ops']->id, 'date' => '2026-11-25', 'clock_in' => '2026-11-25 06:00:00', 'clock_out' => '2026-11-25 19:30:00',
            'status' => TimeEntry::STATUS_COMPLETED, 'source' => 'web', 'total_worked_minutes' => 810, 'total_break_minutes' => 0]);

        $ts = app(GenerateTimesheetUseCase::class)->execute($this->co->id, $p['ops']->id, '2026-11-23', '2026-11-29');
        $this->assertSame(['unknown', 0], [$ts->counting, (int) $ts->total_overtime_minutes], 'no hourly overtime on an unknown counting');
        $types = $ts->lines()->get()->flatMap(fn ($l) => array_column($l->anomalies ?? [], 'type'));
        $this->assertSame(1, $types->filter(fn ($t) => $t === 'counting_unknown')->count(), 'reported once, as an error');

        // the forfait counter shows the declared days, never a balance nor an overrun against a calendar year
        $c = ForfaitDaysCounter::for($p['ops']->fresh(), 2026);
        $this->assertSame([218, null, null, 'unverifiable', 'not_computed'], [$c['cap'], $c['remaining_days'], $c['over_cap'], $c['eligibility']['status'], $c['cap_comparison']]);

        // the planning cannot be published : a missing ESSENTIAL referential, no checkbox lifts it
        $shift = app(\App\Modules\Workforce\UseCases\CreateShiftUseCase::class)->execute(companyId: $this->co->id, employeeId: $p['ops']->id, date: '2026-11-27',
            startAt: '2026-11-27 09:00:00', endAt: '2026-11-27 17:00:00', timezone: 'Europe/Paris', skipOverstaffing: true);
        try {
            app(\App\Modules\Workforce\UseCases\PublishShiftsUseCase::class)->execute($this->co->id, [$shift->id], acknowledgeUnverifiable: true, complianceReason: 'Je publie quand même');
            $this->fail('published without the Market referential');
        } catch (\App\Modules\Workforce\Exceptions\PlanningComplianceRefused $x) {
            $this->assertSame('planning_compliance_referential_incomplete', $x->refusal);
            $this->assertContains('days_eligibility', array_column($x->report['referential_missing'], 'key'));
        }
        $this->assertSame('draft', $shift->fresh()->status);
        $this->assertSame($before, EmploymentContract::query()->where('employee_id', $p['ops']->id)->first()->only(['work_model_key', 'forfait_days', 'weekly_hours', 'status']), 'the contract is never changed');
    }

    public function test_c231_hours_beyond_the_daily_threshold_carry_their_provenance_and_are_never_qualified(): void
    {
        $this->setUpCompany();
        $p = $this->transport();
        TimeEntry::create(['company_id' => $this->co->id, 'employee_id' => $p['driver']->id, 'date' => '2026-11-23', 'clock_in' => '2026-11-23 06:00:00', 'clock_out' => '2026-11-23 17:00:00',
            'status' => TimeEntry::STATUS_COMPLETED, 'source' => 'web', 'total_worked_minutes' => 660, 'total_break_minutes' => 0]);
        $ts = app(GenerateTimesheetUseCase::class)->execute($this->co->id, $p['driver']->id, '2026-11-23', '2026-11-29');
        $l = $ts->lines()->get()->keyBy(fn ($l) => $l->date->toDateString())['2026-11-23'];
        $this->assertGreaterThan(0, (int) $l->daily_overtime_minutes, 'the finding is kept (data preserved)');
        $basis = $l->metadata['overtime_basis'];
        $this->assertFalse($basis['qualified']);
        $this->assertContains(explode(':', $basis['daily_source'])[0], ['rule', 'company_policy', 'derived_weekly_over_5']);
        $this->assertSame((int) $basis['daily_threshold_minutes'], 660 - (int) $l->daily_overtime_minutes);
    }

    public function test_c231_a_day_confirmed_in_the_former_mode_without_hours_is_kept_and_reported_never_read_as_zero(): void
    {
        $this->setUpCompany();
        $p = $this->transport();
        // a declaration written before C2.3 (« journée confirmée », no hours) on the office employee's hourly contract
        $legacy = DayDeclaration::withoutGlobalScopes()->forceCreate(['company_id' => $this->co->id, 'employee_id' => $p['office']->id, 'date' => '2026-11-23',
            'kind' => 'worked', 'status' => 'approved']);
        $ts = app(GenerateTimesheetUseCase::class)->execute($this->co->id, $p['office']->id, '2026-11-23', '2026-11-29');
        $line = $ts->lines()->get()->keyBy(fn ($l) => $l->date->toDateString())['2026-11-23'];
        $this->assertContains('declaration_without_hours', array_column($line->anomalies ?? [], 'type'), 'said, never a silent zero');
        $this->assertNotNull(DayDeclaration::withoutGlobalScopes()->find($legacy->id), 'never deleted');
        $this->assertNull(DayDeclaration::withoutGlobalScopes()->find($legacy->id)->worked_minutes, 'no hours invented');

        // the person completes it with hours : the same declaration, back to « declared »
        $u = User::query()->find($p['office']->user_id);
        $this->api($u)->postJson('/api/workforce/me/day-declarations/week', ['days' => [['date' => '2026-11-23', 'kind' => 'worked', 'start_time' => '09:00', 'end_time' => '17:00', 'break_minutes' => 60]]])->assertCreated();
        $d = DayDeclaration::withoutGlobalScopes()->find($legacy->id);
        $this->assertSame([420, 'declared'], [(int) $d->worked_minutes, $d->status]);
        $this->assertSame(1, DayDeclaration::withoutGlobalScopes()->where('employee_id', $p['office']->id)->whereDate('date', '2026-11-23')->count());
    }

    public function test_a_mode_changed_at_a_future_date_keeps_its_history_and_is_shown_before_it_applies(): void
    {
        $this->setUpCompany();
        $p = $this->transport();
        $this->api()->postJson('/api/workforce/time-policies/assign', ['scope' => 'employee', 'scope_id' => $p['driver']->id, 'policy_id' => $p['declare'],
            'effective_from' => '2026-12-07', 'reason' => 'Passage en tournées longues déclarées'])->assertCreated();
        $this->assertSame('clock', TimePolicyResolver::at($p['driver'], '2026-12-06')['tracking']);
        $this->assertSame('hours', TimePolicyResolver::at($p['driver'], '2026-12-07')['tracking']);
        $t = $this->api()->getJson("/api/workforce/employees/{$p['driver']->id}/tracking")->assertOk();
        $h = collect($t->json('history'));
        $this->assertSame(['clock', 'current'], [$h->firstWhere('state', 'current')['tracking'], $h->firstWhere('state', 'current')['state']]);
        $sched = $h->firstWhere('state', 'scheduled');
        $this->assertSame(['2026-12-07', 'hours', 'employee'], [$sched['from'], $sched['tracking'], $sched['origin']]);
        $this->assertSame('2026-12-06', $h->firstWhere('state', 'current')['to']);
    }

    public function test_declared_hours_by_the_week_and_for_a_colleague_with_rights_and_trace(): void
    {
        $this->setUpCompany();
        $p = $this->transport();
        $me = User::query()->find($p['office']->user_id);
        $week = fn (array $days) => $this->api($me)->postJson('/api/workforce/me/day-declarations/week', ['days' => $days]);
        $week([['date' => '2026-11-23', 'kind' => 'worked']])->assertStatus(422); // hours required on an hourly contract
        $week([['date' => '2026-11-26', 'kind' => 'worked', 'start_time' => '08:00', 'end_time' => '16:00']])->assertStatus(422); // future day
        $ok = $week([
            ['date' => '2026-11-23', 'kind' => 'worked', 'start_time' => '08:30', 'end_time' => '17:00', 'break_minutes' => 60],
            ['date' => '2026-11-24', 'kind' => 'worked', 'start_time' => '09:00', 'end_time' => '12:30', 'break_minutes' => 0],
            ['date' => '2026-11-25', 'kind' => 'rest'],
        ])->assertCreated();
        $this->assertSame([450, 210, null], array_column($ok->json('declarations'), 'worked_minutes'));
        $this->assertSame(['declared', 'declared', 'declared'], array_column($ok->json('declarations'), 'status'));

        // a manager with time_manage declares for a colleague (traced) ; never for himself ; without the right : refused
        $plain = $this->manager(['workforce.view'], [$p['office']]); // sees the person, may not declare
        $this->api($plain)->postJson("/api/workforce/employees/{$p['office']->id}/day-declarations", ['days' => [['date' => '2026-11-19', 'kind' => 'rest']]])->assertForbidden();
        $mgr = $this->manager(['workforce.view', 'workforce.time_manage'], [$p['office']]);
        $this->api($mgr)->postJson("/api/workforce/employees/{$p['office']->id}/day-declarations", ['days' => [['date' => '2026-11-20', 'kind' => 'worked', 'start_time' => '08:00', 'end_time' => '15:00', 'break_minutes' => 30]]])
            ->assertCreated()->assertJsonPath('declarations.0.declared_by', $mgr->id);
        $this->api($me)->postJson("/api/workforce/employees/{$p['office']->id}/day-declarations", ['days' => [['date' => '2026-11-19', 'kind' => 'rest']]])->assertForbidden();
        $this->assertSame($mgr->id, (int) DayDeclaration::query()->where('employee_id', $p['office']->id)->whereDate('date', '2026-11-20')->value('declared_by'), 'traced on the declaration');
        $this->assertTrue(\App\Core\Audit\CompanyAuditLog::query()->where('action', 'workforce.day_declaration.declared')->exists());

        // the rights the reader has are said on the file (an owner sees everything, the employee is not shown the tools on himself)
        $rights = $this->api($mgr)->getJson("/api/workforce/employees/{$p['office']->id}/tracking")->assertOk()->json('rights');
        $this->assertSame(['declare_for' => true, 'review' => true, 'set_exception' => false, 'approve' => false], $rights);
    }

    public function test_the_timesheet_follows_each_days_mode_without_false_absences_and_without_hours_for_days(): void
    {
        $this->setUpCompany();
        $p = $this->transport();
        foreach (['office', 'ops', 'driver'] as $k) {
            foreach (['2026-11-23', '2026-11-24', '2026-11-25'] as $d) {
                $this->presenceShift($p[$k], $d, '08:30', '17:00');
            }
        }
        $officeU = User::query()->find($p['office']->user_id);
        $this->api($officeU)->postJson('/api/workforce/me/day-declarations/week', ['days' => [['date' => '2026-11-23', 'kind' => 'worked', 'start_time' => '08:30', 'end_time' => '17:00', 'break_minutes' => 60]]])->assertCreated();
        $opsU = User::query()->find($p['ops']->user_id);
        $this->api($opsU)->postJson('/api/workforce/me/day-declarations/week', ['days' => [['date' => '2026-11-23', 'kind' => 'worked'], ['date' => '2026-11-24', 'kind' => 'half_am']]])->assertCreated();
        // an approved leave on Tuesday for the office employee : reflected, nothing expected that day
        $type = LeaveType::query()->where('company_id', $this->co->id)->first() ?? LeaveType::query()->create(['company_id' => $this->co->id, 'code' => 'CP', 'name' => 'Congés payés', 'is_paid' => true]);
        LeaveRequest::withoutGlobalScopes()->forceCreate(['company_id' => $this->co->id, 'employee_id' => $p['office']->id, 'leave_type_id' => $type->id, 'date_from' => '2026-11-24', 'date_to' => '2026-11-24',
            'days_count_hundredths' => 100, 'status' => LeaveRequest::STATUS_APPROVED]);

        $gen = fn (Employee $e) => app(GenerateTimesheetUseCase::class)->execute($this->co->id, $e->id, '2026-11-23', '2026-11-29');
        $office = $gen($p['office']);
        $lines = $office->lines()->get()->keyBy(fn ($l) => $l->date->toDateString());
        $this->assertSame([450, 'hours'], [$lines['2026-11-23']->worked_minutes, $lines['2026-11-23']->tracking_mode]);
        $types = fn ($l) => array_column($l->anomalies ?? [], 'type');
        $this->assertNotContains('missing_time_entry', $types($lines['2026-11-23']));
        $this->assertSame([], $types($lines['2026-11-24']), 'leave day : nothing expected');
        $this->assertSame(['declaration_missing'], $types($lines['2026-11-25']), 'planned, not declared yet : to declare, never « missing punch »');
        $this->assertSame('hours', $office->counting);

        $ops = $gen($p['ops']);
        $this->assertSame(['days', 1.5, 0], [$ops->counting, (float) $ops->total_worked_days, (int) $ops->total_overtime_minutes]);
        $this->assertSame(0, (int) $ops->lines()->sum('worked_minutes'), 'days are never converted into hours');

        $driver = $gen($p['driver']);
        $dl = $driver->lines()->get()->keyBy(fn ($l) => $l->date->toDateString());
        $this->assertContains('missing_time_entry', $types($dl['2026-11-23']), 'the driver punches : a missing punch is an anomaly for him only');
        $this->assertNull($dl['2026-11-23']->day_fraction);
    }

    public function test_a_days_package_punched_in_mode_a_counts_days_and_no_hourly_overtime(): void
    {
        $this->setUpCompany();
        $p = $this->transport();
        $clock = $this->policy(['name' => 'Pointage site', 'mode' => 'A']);
        $this->assign(['scope' => 'employee', 'scope_id' => $p['ops']->id, 'policy_id' => $clock, 'reason' => 'Présence sur site']);
        foreach (['2026-11-23', '2026-11-24'] as $d) {
            TimeEntry::create(['company_id' => $this->co->id, 'employee_id' => $p['ops']->id, 'date' => $d, 'clock_in' => "$d 06:00:00", 'clock_out' => "$d 19:30:00",
                'status' => TimeEntry::STATUS_COMPLETED, 'source' => 'web', 'total_worked_minutes' => 810, 'total_break_minutes' => 0]);
        }
        $ts = app(GenerateTimesheetUseCase::class)->execute($this->co->id, $p['ops']->id, '2026-11-23', '2026-11-29');
        $this->assertSame(['days', 2.0, 0, 0], [$ts->counting, (float) $ts->total_worked_days, (int) $ts->total_overtime_minutes, (int) $ts->lines()->sum('daily_overtime_minutes')]);
    }

    public function test_the_c3_day_never_shows_a_declaring_person_as_missing(): void
    {
        $this->setUpCompany();
        $p = $this->transport();
        foreach (['office', 'ops', 'driver'] as $k) {
            $this->presenceShift($p[$k], '2026-11-24', '08:30', '17:00');
        }
        $day = fn (Employee $e) => $this->api()->getJson("/api/workforce/employees/{$e->id}/workday?date=2026-11-24")->assertOk()->json();
        $o = $day($p['office']);
        $this->assertSame('hours', $o['tracking']['mode']);
        $this->assertSame(0, $o['totals']['missing_to_qualify']);
        $this->assertSame(510, $o['totals']['to_declare'], 'not declared yet : the planned 8 h 30 are to declare');
        $this->assertNotContains('missing', array_column($o['segments'], 'kind'));

        $this->api(User::query()->find($p['office']->user_id))->postJson('/api/workforce/me/day-declarations', ['date' => '2026-11-24', 'kind' => 'worked', 'start_time' => '08:30', 'end_time' => '17:00', 'break_minutes' => 60])->assertCreated();
        $o = $day($p['office']);
        $this->assertSame([450, 60, 0], [$o['totals']['worked'], $o['totals']['breaks'], $o['totals']['to_declare']]);

        $this->api(User::query()->find($p['ops']->user_id))->postJson('/api/workforce/me/day-declarations', ['date' => '2026-11-24', 'kind' => 'worked'])->assertCreated();
        $d = $day($p['ops']);
        $this->assertEquals(['days', 1, 0], [$d['tracking']['mode'], $d['totals']['declared_days'], $d['totals']['missing_to_qualify']]);
        $this->assertContains('declared_day', array_column($d['segments'], 'kind'));

        $this->assertGreaterThan(0, $day($p['driver'])['totals']['missing_to_qualify'], 'the driver punches : no punch is missing time');
    }

    public function test_the_forfait_counter_reads_the_contract_cap_half_days_and_never_counts_a_leave(): void
    {
        $this->setUpCompany();
        $p = $this->transport();
        $u = User::query()->find($p['ops']->user_id);
        $this->api($u)->postJson('/api/workforce/me/day-declarations/week', ['days' => [
            ['date' => '2026-11-23', 'kind' => 'worked'], ['date' => '2026-11-24', 'kind' => 'half_pm'], ['date' => '2026-11-25', 'kind' => 'worked'],
        ]])->assertCreated();
        $type = LeaveType::query()->where('company_id', $this->co->id)->first() ?? LeaveType::query()->create(['company_id' => $this->co->id, 'code' => 'CP', 'name' => 'Congés payés', 'is_paid' => true]);
        LeaveRequest::withoutGlobalScopes()->forceCreate(['company_id' => $this->co->id, 'employee_id' => $p['ops']->id, 'leave_type_id' => $type->id, 'date_from' => '2026-11-25', 'date_to' => '2026-11-25',
            'days_count_hundredths' => 100, 'status' => LeaveRequest::STATUS_APPROVED]);
        $c = ForfaitDaysCounter::for($p['ops']->fresh(), 2026);
        // C2.3.1 — no balance against the calendar year : the reference period of the cap is recorded nowhere
        $this->assertSame([218, 1.5, null, null, ['2026-11-25'], 1, false], [$c['cap'], $c['worked_days'], $c['remaining_days'], $c['over_cap'], $c['conflicts'], $c['leave_days'], $c['reference_published']]);
        $this->assertSame(1.5, $this->api($u)->getJson('/api/workforce/me/tracking')->assertOk()->json('counter.worked_days'));
    }

    public function test_workload_reviews_are_recorded_by_a_manager_never_by_the_person_and_only_for_days(): void
    {
        $this->setUpCompany();
        $p = $this->transport();
        $body = ['review_date' => '2026-11-20', 'workload' => 'heavy', 'rest_respected' => true, 'balance_ok' => false, 'actions' => 'Répartir les astreintes'];
        $this->api(User::query()->find($p['ops']->user_id))->postJson("/api/workforce/employees/{$p['ops']->id}/workload-reviews", $body)->assertForbidden();
        $this->api()->postJson("/api/workforce/employees/{$p['ops']->id}/workload-reviews", $body)->assertCreated()->assertJsonPath('review.workload', 'heavy');
        $t = $this->api()->getJson("/api/workforce/employees/{$p['ops']->id}/tracking")->assertOk();
        $this->assertSame('heavy', $t->json('reviews.0.workload'));
        $this->assertSame(218, $t->json('counter.cap'));
        $this->assertNull($this->api()->getJson("/api/workforce/employees/{$p['driver']->id}/tracking")->assertOk()->json('counter'), 'no forfait counter for an hourly contract');
    }

    public function test_presence_detection_never_flags_a_person_who_declares(): void
    {
        $this->setUpCompany();
        $p = $this->transport();
        $this->assertSame('B', \App\Modules\Workforce\Presence\PresenceRules::for($p['office']->fresh(), '2026-11-24')['mode']);
        $this->assertSame('B', \App\Modules\Workforce\Presence\PresenceRules::for($p['ops']->fresh(), '2026-11-24')['mode']);
        $this->assertSame('A', \App\Modules\Workforce\Presence\PresenceRules::for($p['driver']->fresh(), '2026-11-24')['mode'], 'only mode A produces punch incidents (ADR-903)');
        $idx = $this->api()->getJson('/api/workforce/time-policies')->assertOk();
        $this->assertSame('forfait_jours', collect($idx->json('regimes'))->first(fn ($r) => count($r['assignments']))['key']);
    }

    public function test_a_schema_ready_state_cached_by_another_database_is_never_read(): void
    {
        // a migrated recipe clone and a non-migrated local site share the cache store : the answer is per database
        \App\Core\System\SchemaGate::flush();
        \Illuminate\Support\Facades\Cache::put('schema_gate:tracking_modes', false, 600);                 // the former shared key
        \Illuminate\Support\Facades\Cache::put('schema_gate:'.md5('another_database').':tracking_modes', false, 600);
        $this->assertTrue(\App\Core\System\SchemaGate::ready('tracking_modes'), 'this database is migrated : its own answer');
    }
}
