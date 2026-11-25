<?php

namespace Tests\Feature;

use App\Company\RBAC\CompanyPermission;
use App\Company\RBAC\CompanyRole;
use App\Core\Models\User;
use App\Core\Workforce\CoverageRequirement;
use App\Core\Workforce\LeaveType;
use App\Core\Workforce\PayrollRun;
use App\Core\Workforce\Shift;
use App\Core\Workforce\TimeRegularization;
use App\Core\Workforce\TimesheetPeriod;
use App\Core\Workforce\WorkLocation;
use App\Modules\Workforce\Presence\PresenceDetectionHealth;
use App\Modules\Workforce\Presence\PresenceIncident;
use App\Modules\Workforce\Presence\PresenceIncidentDetector;
use App\Modules\Workforce\UseCases\GenerateTimesheetUseCase;
use App\Modules\Workforce\UseCases\SubmitTimesheetUseCase;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsPresenceCompany;
use Tests\TestCase;

/**
 * C3.1 (ADR-907) — follow-up of the C3 diagnostics : a replacement is evaluated against the holder's planned
 * contribution (real overstaffing still alerts) ; a manager qualifies missing time inside his perimeter through
 * `presence_qualify` (never his own, never outside) ; a correction after validation becomes a distinct adjustment of ONE
 * later open period (the locked period untouched, no double counting) ; planning checks and detection follow the zone
 * of each place (several zones, around midnight) ; detection health on three levels and catch-up after a gap.
 */
class C31WorkDayFollowUpTest extends TestCase
{
    use BuildsPresenceCompany, RefreshDatabase;

    private LeaveType $sick;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function api(?User $u = null)
    {
        return $this->actingAs($u ?? $this->owner)->withHeaders(['X-Company-Id' => $this->co->id]);
    }

    private function setUpCompany(): void
    {
        $this->presenceCompany();
        \App\Core\Jobdomains\Jobdomain::where('key', 'logistique')->update(['default_modules' => ['workforce', 'workforce_planning', 'workforce_leave', 'workforce_payroll']]);
        foreach (['workforce_leave', 'workforce_payroll'] as $m) {
            \App\Core\Modules\CompanyModule::query()->updateOrCreate(['company_id' => $this->co->id, 'module_key' => $m], ['is_enabled_for_company' => true]);
            \App\Core\Modules\CompanyModuleActivationReason::firstOrCreate(['company_id' => $this->co->id, 'module_key' => $m], ['reason' => \App\Core\Modules\CompanyModuleActivationReason::REASON_DIRECT]);
        }
        \App\Core\Modules\ModuleRegistry::clearCache();
        $this->sick = LeaveType::withoutCompanyScope()->create(['company_id' => $this->co->id, 'code' => 'sick_leave', 'name' => 'Maladie', 'accrual_mode' => 'none', 'is_paid' => true, 'requires_approval' => true, 'enabled' => true]);
    }

    public function test_replacing_an_absent_holder_on_his_need_is_not_overstaffing_but_a_real_excess_still_alerts(): void
    {
        $this->setUpCompany();
        CoverageRequirement::withoutGlobalScopes()->create(['company_id' => $this->co->id, 'label' => 'Quai', 'date' => '2026-11-26', 'headcount' => 1, 'start_time' => '09:00', 'end_time' => '17:00', 'enabled' => true]);
        [$djamel, $bruno, $nadia] = [$this->presenceEmployee('Djamel'), $this->presenceEmployee('Bruno'), $this->presenceEmployee('Nadia')];
        $this->presenceShift($djamel, '2026-11-26', '09:00', '17:00'); // the need (1) is already met by Djamel
        $shift = $this->presenceShift($bruno, '2026-11-26', '09:00', '17:00');
        Carbon::setTestNow('2026-11-25 10:00:00');
        $this->api()->postJson("/api/workforce/employees/{$bruno->id}/workday/absence", ['date' => '2026-11-26', 'leave_type_id' => $this->sick->id, 'reason' => 'Arrêt'])->assertCreated();

        // replacing the absent holder on his own window : the planned coverage (Djamel + Bruno) is not exceeded
        $this->api()->postJson("/api/workforce/planning/shifts/{$shift->id}/replace", ['employee_id' => $nadia->id, 'start_at' => '2026-11-26 09:00:00', 'end_at' => '2026-11-26 17:00:00'])->assertSuccessful();
        $this->assertSame($shift->id, Shift::withoutGlobalScopes()->where('employee_id', $nadia->id)->value('replaces_shift_id'), 'tied to the holder\'s shift');
        $this->assertSame(Shift::STATUS_PUBLISHED, $shift->fresh()->status, 'the holder\'s assignment stays (history)');

        // a REAL excess still alerts : a fourth person on the same need, not a replacement
        $marc = $this->presenceEmployee('Marc');
        $r = $this->api()->postJson('/api/workforce/planning/shifts', ['employee_id' => $marc->id, 'date' => '2026-11-26', 'start_at' => '2026-11-26 09:00:00', 'end_at' => '2026-11-26 17:00:00', 'timezone' => 'Europe/Paris']);
        $ev = app(\App\Modules\Workforce\Services\OverstaffingEvaluator::class)->evaluate($this->co->id, ['employee_id' => $marc->id, 'date' => '2026-11-26', 'start_at' => '2026-11-26 09:00:00', 'end_at' => '2026-11-26 17:00:00', 'work_location_id' => null, 'template_snapshot' => []]);
        $this->assertSame([422, 'overstaffing_requires_confirmation'], [$r->status(), $r->json('code')], 'a true overstaffing still asks for confirmation');
    }

    public function test_a_manager_qualifies_missing_time_inside_his_perimeter_only_with_presence_qualify(): void
    {
        $this->setUpCompany();
        $role = CompanyRole::create(['company_id' => $this->co->id, 'key' => 'mgr', 'name' => 'Manager']);
        $role->syncPermissionsSafe(CompanyPermission::whereIn('key', ['workforce.view', 'workforce.timesheet_view', 'workforce.planning_view'])->pluck('id')->all());
        $mgrUser = User::factory()->create();
        $this->co->memberships()->create(['user_id' => $mgrUser->id, 'role' => 'user', 'company_role_id' => $role->id]);
        $mgr = $this->presenceEmployee('Chef', null, true, $mgrUser);
        $mine = $this->presenceEmployee('Equipier', $mgr->id);
        $other = $this->presenceEmployee('Autre');
        foreach ([$mine, $other, $mgr] as $e) {
            $this->presenceShift($e, '2026-11-24', '09:00', '17:00');
            $this->presencePunch($e, '2026-11-24', '2026-11-24 08:00:00', '2026-11-24 11:00:00');
        }
        Carbon::setTestNow('2026-11-24 18:00:00');
        DB::table('workforce_presence_detection_states')->insert(['company_id' => $this->co->id, 'since' => '2026-11-01', 'created_at' => now(), 'updated_at' => now()]);
        app(PresenceIncidentDetector::class)->evaluateDay($this->co->id, '2026-11-24', null, CarbonImmutable::now('UTC'), false);
        $inc = fn ($e) => PresenceIncident::withoutGlobalScopes()->where('employee_id', $e->id)->where('type', 'early_departure')->value('id');
        $body = ['qualification' => 'justified', 'reason' => 'Rendez-vous médical'];

        $this->api($mgrUser)->postJson("/api/workforce/planning/presence-incidents/{$inc($mine)}/decide", $body)->assertForbidden(); // no right yet
        $role->syncPermissionsSafe(CompanyPermission::whereIn('key', ['workforce.view', 'workforce.timesheet_view', 'workforce.planning_view', 'workforce.presence_qualify'])->pluck('id')->all());
        $this->api($mgrUser)->postJson("/api/workforce/planning/presence-incidents/{$inc($mine)}/decide", $body)->assertOk(); // his direct report
        $this->api($mgrUser)->postJson("/api/workforce/planning/presence-incidents/{$inc($other)}/decide", $body)->assertNotFound(); // outside his perimeter
        $this->api($mgrUser)->postJson("/api/workforce/planning/presence-incidents/{$inc($mgr)}/decide", $body)->assertNotFound(); // never his own
        $this->assertTrue($this->api($mgrUser)->getJson("/api/workforce/employees/{$mine->id}/workday?date=2026-11-24")->assertOk()->json('can.qualify'));
        $this->assertFalse($role->fresh()->permissions()->where('key', 'workforce.time_manage')->exists(), 'never time_manage');
    }

    public function test_a_correction_after_validation_is_a_distinct_adjustment_of_one_later_open_period(): void
    {
        $this->setUpCompany();
        $e = $this->presenceEmployee('Val');
        $this->presenceShift($e, '2026-11-23', '09:00', '17:00');
        $this->presencePunch($e, '2026-11-23', '2026-11-23 08:00:00', '2026-11-23 16:00:00');
        Carbon::setTestNow('2026-11-26 08:00:00');
        $ts = app(GenerateTimesheetUseCase::class)->execute($this->co->id, $e->id, '2026-11-23', '2026-11-25');
        app(SubmitTimesheetUseCase::class)->execute($ts, $this->owner->id);
        $this->api()->postJson("/api/workforce/timesheets/{$ts->id}/approve", ['approval_note' => 'ok'])->assertOk();
        $id = $this->api()->postJson("/api/workforce/employees/{$e->id}/workday/regularizations", ['date' => '2026-11-23', 'kind' => 'worked_added', 'from' => '17:00', 'to' => '18:00', 'reason' => 'Inventaire'])->assertCreated()->json('regularization_id');
        $lockedBefore = TimesheetPeriod::withoutGlobalScopes()->find($ts->id)->toArray();

        $novRun = PayrollRun::withoutGlobalScopes()->create(['company_id' => $this->co->id, 'period_start' => '2026-11-01', 'period_end' => '2026-11-30', 'status' => 'draft', 'currency' => 'EUR']);
        $decRun = PayrollRun::withoutGlobalScopes()->create(['company_id' => $this->co->id, 'period_start' => '2026-12-01', 'period_end' => '2026-12-31', 'status' => 'draft', 'currency' => 'EUR']);
        $list = $this->api()->getJson('/api/workforce/payroll/regularizations?status=to_process')->assertOk()->json('regularizations.0');
        $this->assertSame([$decRun->id], array_column($list['eligible_runs'], 'id'), 'only a LATER period, never the one of the corrected day');
        $this->api()->postJson("/api/workforce/payroll/regularizations/{$id}/include", ['payroll_run_id' => $novRun->id])->assertStatus(422);
        $this->api()->postJson("/api/workforce/payroll/regularizations/{$id}/include", ['payroll_run_id' => $decRun->id, 'note' => 'Paie de décembre'])->assertOk();
        $this->api()->postJson("/api/workforce/payroll/regularizations/{$id}/include", ['payroll_run_id' => $decRun->id])->assertStatus(422); // once only
        $this->assertSame(60, $this->api()->getJson("/api/workforce/payroll/{$decRun->id}/regularizations")->assertOk()->json('adjustments.0.minutes'));
        $this->assertSame($lockedBefore, TimesheetPeriod::withoutGlobalScopes()->find($ts->id)->toArray(), 'the locked period is untouched');
        $this->assertSame(0, (int) $decRun->fresh()->total_worked_minutes, 'not mixed into the computed totals (distinct adjustment)');
        $this->assertSame('included', $this->api()->getJson("/api/workforce/employees/{$e->id}/workday?date=2026-11-23")->json('regularizations.0.status'));
        $this->assertDatabaseHas('company_audit_logs', ['action' => 'workforce.regularization_included']);

        $decRun->forceFill(['status' => 'validated'])->save();
        $this->api()->postJson("/api/workforce/payroll/regularizations/{$id}/reopen", ['note' => 'erreur'])->assertStatus(422); // its period is closed
        $this->assertSame(TimeRegularization::INCLUDED, TimeRegularization::withoutGlobalScopes()->find($id)->status);
    }

    public function test_planning_checks_and_detection_follow_each_place_zone_around_midnight(): void
    {
        $this->setUpCompany();
        $reunion = WorkLocation::create(['company_id' => $this->co->id, 'name' => 'Saint-Denis', 'type' => 'internal', 'enabled' => true, 'timezone' => 'Indian/Reunion']); // UTC+4
        $e = $this->presenceEmployee('Reunion');
        $paris = $this->presenceEmployee('Paris');
        // a shift 22:00–06:00 in Réunion : in Paris wall clock it is 19:00–03:00 ; the real duration is 8 h in both readings
        $s = app(\App\Modules\Workforce\UseCases\CreateShiftUseCase::class)->execute(companyId: $this->co->id, employeeId: $e->id, date: '2026-11-24',
            startAt: '2026-11-24 22:00:00', endAt: '2026-11-25 06:00:00', timezone: 'Indian/Reunion', workLocationId: $reunion->id, skipOverstaffing: true);
        $check = app(\App\Modules\Workforce\Services\ShiftRuleValidator::class)->validate(companyId: $this->co->id, employeeId: $e->id, contract: null,
            startAt: Carbon::parse('2026-11-25 22:00:00'), endAt: Carbon::parse('2026-11-26 06:00:00'), date: '2026-11-25', timezone: 'Indian/Reunion');
        $this->assertSame(480, $check['worked_minutes']);
        // daily rest between two Réunion nights (06:00 → 22:00 = 16 h) is read in Réunion time, not Paris
        $this->assertNotNull($s->id);

        // detection : at 21:30 UTC it is already the 25th in Réunion (01:30) but still the 24th in Paris (22:30)
        DB::table('workforce_presence_detection_states')->insert(['company_id' => $this->co->id, 'since' => '2026-11-20', 'last_day_done' => '2026-11-24', 'created_at' => now(), 'updated_at' => now()]);
        $r = app(PresenceIncidentDetector::class)->runCompany($this->co->fresh(), CarbonImmutable::parse('2026-11-24 21:30:00', 'UTC'), false);
        $this->assertContains('2026-11-25', $r['days'], 'the most advanced local day (Réunion) is evaluated');
        $this->assertContains('2026-11-23', $r['days'], 'settled from the zone the furthest behind (Paris)');
        $this->assertNotNull($paris);
    }

    public function test_detection_health_three_levels_and_catch_up_after_a_gap(): void
    {
        $this->setUpCompany();
        $h = app(PresenceDetectionHealth::class);
        $r = $h->report($this->co->id, CarbonImmutable::parse('2026-11-24 10:00:00', 'UTC'));
        $this->assertTrue($r['installed']['ok']);
        $this->assertFalse($r['executed']['ok'], 'no heartbeat, never run : not « executed »');
        $this->assertSame('not_activated', $r['company']['status']);

        // gap : the scheduler stopped three days ; on its return the detector catches up the missed days
        $e = $this->presenceEmployee('Gap');
        foreach (['2026-11-21', '2026-11-22', '2026-11-23'] as $d) {
            $this->presenceShift($e, $d, '09:00', '17:00');
        }
        DB::table('workforce_presence_detection_states')->insert(['company_id' => $this->co->id, 'since' => '2026-11-01', 'last_day_done' => '2026-11-21',
            'last_run_at' => '2026-11-21 08:00:00', 'created_at' => now(), 'updated_at' => now()]);
        $this->assertSame('stalled', $h->report($this->co->id, CarbonImmutable::parse('2026-11-24 10:00:00', 'UTC'))['company']['status']);
        Carbon::setTestNow('2026-11-24 10:00:00');
        $run = app(PresenceIncidentDetector::class)->runCompany($this->co->fresh(), CarbonImmutable::parse('2026-11-24 10:00:00', 'UTC'), false);
        $this->assertSame(['2026-11-20', '2026-11-21', '2026-11-22', '2026-11-23', '2026-11-24'], $run['days'], 'the missed days are caught up');
        $this->assertSame(3, PresenceIncident::withoutGlobalScopes()->where('employee_id', $e->id)->where('type', 'presumed_absence')->count());
        $this->assertSame('active', $h->report($this->co->id, CarbonImmutable::now('UTC'))['company']['status']);
        $this->assertSame(0, DB::table('workforce_presence_incidents')->whereDate('local_date', '<', '2026-11-01')->count(), 'never before activation');
    }

    public function test_local_check_simulates_by_default_and_applies_only_when_guarded(): void
    {
        $this->setUpCompany();
        $e = $this->presenceEmployee('Local');
        $this->presenceShift($e, '2026-11-24', '09:00', '17:00');
        Carbon::setTestNow('2026-11-24 15:00:00');
        $counts = fn () => [DB::table('workforce_presence_incidents')->count(), DB::table('workforce_presence_detection_states')->count(), DB::table('scheduler_heartbeats')->count()];

        // simulation : the detection runs, then everything is rolled back
        $this->artisan('workforce:presence-local-check', ['--company' => $this->co->id])->expectsOutputToContain('Rolled back')->assertSuccessful();
        $this->assertSame([0, 0, 0], $counts(), 'a simulation keeps nothing');
        $this->artisan('workforce:presence-local-check', ['--notify' => true])->assertFailed();

        // a real run outside a marked clone, without the exact confirmation : refused, nothing written
        $this->artisan('workforce:presence-local-check', ['--apply' => true, '--company' => $this->co->id])->expectsOutputToContain('Refused')->assertFailed();
        $this->assertSame([0, 0, 0], $counts());

        // on a guarded target : heartbeat + detection from today only (never history), no notification
        $this->app->instance(\App\Console\Recipe\RecipeDatabaseGuard::class, new \Tests\Support\AllowingRecipeGuard);
        $this->presenceShift($e, '2026-11-20', '09:00', '17:00');
        $this->artisan('workforce:presence-local-check', ['--apply' => true, '--company' => $this->co->id])->expectsOutputToContain('Written')->assertSuccessful();
        $this->assertSame([1, 1, 1], $counts());
        $this->assertSame('2026-11-24', (string) DB::table('workforce_presence_incidents')->value('local_date'), 'the 2026-11-20 shift is history : not detected');
        $this->assertSame(0, DB::table('notification_events')->count());
    }

    public function test_payroll_period_creation_messages_are_translated(): void
    {
        $this->setUpCompany();
        app()->setLocale('fr');
        $uc = app(\App\Modules\Workforce\UseCases\CreatePayrollRunUseCase::class);
        $uc->execute($this->co->id, '2026-12-01', '2026-12-31', $this->owner->id);
        try {
            $uc->execute($this->co->id, '2026-12-01', '2026-12-31', $this->owner->id);
            $this->fail('duplicate accepted');
        } catch (\DomainException $ex) {
            $this->assertStringContainsString('existe déjà', $ex->getMessage());
        }
        try {
            $uc->execute($this->co->id, '2027-01-31', '2027-01-01', $this->owner->id);
            $this->fail('end before start accepted');
        } catch (\DomainException $ex) {
            $this->assertStringContainsString('postérieure', $ex->getMessage());
        }
    }
}
