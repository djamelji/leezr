<?php

namespace Tests\Feature;

use App\Core\Workforce\EmploymentContract;
use App\Core\Workforce\LeaveRequest;
use App\Core\Workforce\LeaveType;
use App\Core\Workforce\Shift;
use App\Core\Workforce\TimeEntry;
use App\Core\Workforce\TimeEntryBreak;
use App\Core\Workforce\TimeRegularization;
use App\Modules\Workforce\Presence\PresenceIncident;
use App\Modules\Workforce\Presence\PresenceIncidentDetector;
use App\Modules\Workforce\UseCases\ApproveTimesheetUseCase;
use App\Modules\Workforce\UseCases\GenerateTimesheetUseCase;
use App\Modules\Workforce\UseCases\SubmitTimesheetUseCase;
use App\Modules\Workforce\WorkDay\WorkDayBuilder;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BuildsPresenceCompany;
use Tests\TestCase;

/**
 * C3 (ADR-907, doc 04) — the canonical day and its eight reference cases : early departure kept as worked time with
 * the rest qualified as a partial absence (I1, I3) ; absence declared before the shift ; replacement that keeps the
 * absence (I2) ; late arrival ; work during an approved absence (conflict, one fact kept, I8) ; several periods,
 * breaks and partial absences ; a night across midnight and a DST change ; a correction after validation is a dated
 * regularisation (I6). Plus RBAC and tenant isolation.
 */
class C3WorkDayTest extends TestCase
{
    use BuildsPresenceCompany, RefreshDatabase;

    private LeaveType $sick;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function api()
    {
        return $this->actingAs($this->owner)->withHeaders(['X-Company-Id' => $this->co->id]);
    }

    private function setUpCompany(): void
    {
        $this->presenceCompany();
        \App\Core\Jobdomains\Jobdomain::where('key', 'logistique')->update(['default_modules' => ['workforce', 'workforce_planning', 'workforce_leave']]);
        foreach (['workforce_leave'] as $m) {
            \App\Core\Modules\CompanyModule::query()->updateOrCreate(['company_id' => $this->co->id, 'module_key' => $m], ['is_enabled_for_company' => true]);
            \App\Core\Modules\CompanyModuleActivationReason::firstOrCreate(['company_id' => $this->co->id, 'module_key' => $m], ['reason' => \App\Core\Modules\CompanyModuleActivationReason::REASON_DIRECT]);
        }
        \App\Core\Modules\ModuleRegistry::clearCache();
        $this->sick = LeaveType::withoutCompanyScope()->create(['company_id' => $this->co->id, 'code' => 'sick_leave', 'name' => 'Maladie', 'accrual_mode' => 'none', 'is_paid' => true, 'requires_approval' => true, 'enabled' => true]);
    }

    private function day(int $employeeId, string $date): array
    {
        return app(WorkDayBuilder::class)->build($this->co->id, $employeeId, $date, CarbonImmutable::now('UTC'));
    }

    private function detect(int $employeeId, string $date): void
    {
        app(PresenceIncidentDetector::class)->evaluateDay($this->co->id, $date, [$employeeId], CarbonImmutable::now('UTC'), false);
    }

    public function test_1_early_departure_keeps_the_worked_hours_and_the_rest_is_qualified_as_a_partial_absence(): void
    {
        $this->setUpCompany();
        $e = $this->presenceEmployee('Lea');
        $this->presenceShift($e, '2026-11-23', '09:00', '17:00');
        $this->presencePunch($e, '2026-11-23', '2026-11-23 08:00:00', '2026-11-23 11:00:00'); // 09:00–12:00 Paris
        Carbon::setTestNow('2026-11-23 17:30:00');
        $this->detect($e->id, '2026-11-23');

        $d = $this->day($e->id, '2026-11-23');
        $this->assertSame([480, 180, 300, 0], [$d['totals']['planned'], $d['totals']['worked'], $d['totals']['missing_to_qualify'], $d['totals']['absences']]);
        $missing = collect($d['segments'])->firstWhere('kind', 'missing');
        $this->assertSame(['12:00', '17:00', 'early_departure'], [$missing['from'], $missing['to'], $missing['cause']]);

        $this->api()->postJson("/api/workforce/planning/presence-incidents/{$missing['incident_id']}/decide",
            ['qualification' => 'partial_absence', 'leave_type_id' => $this->sick->id, 'reason' => 'Malaise, rentré chez lui'])->assertOk();
        $d = $this->day($e->id, '2026-11-23');
        $this->assertSame([180, 300, 0], [$d['totals']['worked'], $d['totals']['absences'], $d['totals']['missing_to_qualify']], 'I1 : 3 h worked kept, 5 h qualified');
        $leave = LeaveRequest::withoutGlobalScopes()->where('employee_id', $e->id)->firstOrFail();
        $this->assertSame(['12:00', '17:00', 500, 'approved'], [substr($leave->start_time, 0, 5), substr($leave->end_time, 0, 5), $leave->hours_count_hundredths, $leave->status]);
        $this->assertSame('partial_absence', PresenceIncident::withoutGlobalScopes()->find($missing['incident_id'])->qualification, 'I3 : the fact stays, qualified');
        $this->assertSame(1, TimeEntry::withoutGlobalScopes()->where('employee_id', $e->id)->count(), 'the punch is untouched');
    }

    public function test_2_an_absence_announced_before_the_shift_is_recorded_by_the_manager(): void
    {
        $this->setUpCompany();
        $e = $this->presenceEmployee('Bob');
        $this->presenceShift($e, '2026-11-24', '09:00', '17:00');
        Carbon::setTestNow('2026-11-24 06:30:00'); // 07:30 Paris, before the shift
        $r = $this->api()->postJson("/api/workforce/employees/{$e->id}/workday/absence", ['date' => '2026-11-24', 'leave_type_id' => $this->sick->id, 'reason' => 'Appel à 7 h, fièvre']);
        $r->assertCreated();
        $this->assertSame(480, $r->json('day.totals.absences'));
        Carbon::setTestNow('2026-11-24 15:00:00');
        $this->detect($e->id, '2026-11-24');
        $this->assertSame(0, PresenceIncident::withoutGlobalScopes()->where('employee_id', $e->id)->whereIn('type', ['not_arrived', 'presumed_absence'])->count(), 'no incident to wait for');
        $this->assertDatabaseHas('company_audit_logs', ['action' => 'workforce.absence_declared']);

        // never on worked time (I1)
        $w = $this->presenceEmployee('Wanda');
        $this->presenceShift($w, '2026-11-24', '09:00', '17:00');
        $this->presencePunch($w, '2026-11-24', '2026-11-24 08:00:00', '2026-11-24 11:00:00');
        $this->api()->postJson("/api/workforce/employees/{$w->id}/workday/absence", ['date' => '2026-11-24', 'leave_type_id' => $this->sick->id, 'from' => '10:00', 'to' => '17:00', 'reason' => 'x x x'])->assertStatus(422);
        $this->api()->postJson("/api/workforce/employees/{$w->id}/workday/absence", ['date' => '2026-11-24', 'leave_type_id' => $this->sick->id, 'reason' => 'x x x'])->assertStatus(422);
        $this->api()->postJson("/api/workforce/employees/{$w->id}/workday/absence", ['date' => '2026-11-24', 'leave_type_id' => $this->sick->id, 'from' => '12:00', 'to' => '17:00', 'reason' => 'Rendez-vous'])->assertCreated();
    }

    public function test_3_a_replacement_keeps_the_absence_and_gives_the_replacement_his_own_shift(): void
    {
        $this->setUpCompany();
        [$bob, $nadia] = [$this->presenceEmployee('Bob'), $this->presenceEmployee('Nadia')];
        $shift = $this->presenceShift($bob, '2026-11-25', '09:00', '17:00');
        Carbon::setTestNow('2026-11-25 06:00:00');
        $this->api()->postJson("/api/workforce/employees/{$bob->id}/workday/absence", ['date' => '2026-11-25', 'leave_type_id' => $this->sick->id, 'reason' => 'Arrêt maladie'])->assertCreated();
        $this->api()->postJson("/api/workforce/planning/shifts/{$shift->id}/replace", ['employee_id' => $nadia->id, 'start_at' => '2026-11-25 10:00:00', 'end_at' => '2026-11-25 17:00:00'])->assertSuccessful();

        $b = $this->day($bob->id, '2026-11-25');
        $this->assertSame(480, $b['totals']['absences'], 'I2 : the absence stays');
        $this->assertSame(['Nadia P0', '10:00', '17:00'], [$b['planned'][0]['replaced_by'][0]['name'], $b['planned'][0]['replaced_by'][0]['from'], $b['planned'][0]['replaced_by'][0]['to']]);
        $n = $this->day($nadia->id, '2026-11-25');
        $this->assertSame([420, $shift->id], [$n['totals']['planned'], $n['planned'][0]['replaces_shift_id']]);
        $this->assertSame(Shift::STATUS_PUBLISHED, Shift::withoutGlobalScopes()->find($shift->id)->status, 'the holder\'s historical assignment is kept');
    }

    public function test_4_late_arrival_distinguishes_lateness_worked_and_missing_time(): void
    {
        $this->setUpCompany();
        $e = $this->presenceEmployee('Tom');
        $this->presenceShift($e, '2026-11-23', '09:00', '17:00');
        $this->presencePunch($e, '2026-11-23', '2026-11-23 08:40:00', '2026-11-23 16:00:00'); // 09:40–17:00
        Carbon::setTestNow('2026-11-23 18:00:00');
        $this->detect($e->id, '2026-11-23');
        $d = $this->day($e->id, '2026-11-23');
        $late = collect($d['segments'])->firstWhere('kind', 'missing');
        $this->assertSame(['09:00', '09:40', 'late', 40], [$late['from'], $late['to'], $late['cause'], $late['minutes']]);
        $this->assertSame([440, 40], [$d['totals']['worked'], $d['totals']['missing_to_qualify']]);
        $this->assertNotNull($late['incident_id'], 'linked to the late-arrival fact');
    }

    public function test_5_work_during_an_approved_absence_is_a_conflict_resolved_by_keeping_one_fact(): void
    {
        $this->setUpCompany();
        $e = $this->presenceEmployee('Ines');
        $this->presenceShift($e, '2026-11-26', '09:00', '17:00');
        Carbon::setTestNow('2026-11-25 10:00:00');
        $this->api()->postJson("/api/workforce/employees/{$e->id}/workday/absence", ['date' => '2026-11-26', 'leave_type_id' => $this->sick->id, 'reason' => 'Arrêt'])->assertCreated();
        $this->presencePunch($e, '2026-11-26', '2026-11-26 08:00:00', '2026-11-26 11:00:00');
        Carbon::setTestNow('2026-11-26 18:00:00');
        $this->detect($e->id, '2026-11-26');
        $d = $this->day($e->id, '2026-11-26');
        $this->assertSame([180, 180, 300], [$d['totals']['worked'], $d['totals']['conflicts'], $d['totals']['absences']], 'I8 : the overlap is counted once (worked), shown as a conflict');
        $incident = $d['conflicts'][0]['incident_id'];
        $this->assertNotNull($incident);

        $this->api()->postJson("/api/workforce/planning/presence-incidents/{$incident}/decide", ['qualification' => 'presence_confirmed', 'reason' => 'Est venu malgré son arrêt, arrêt levé'])->assertOk();
        $this->assertSame('cancelled', LeaveRequest::withoutGlobalScopes()->where('employee_id', $e->id)->value('status'));
        $d = $this->day($e->id, '2026-11-26');
        $this->assertSame([0, 0, 180], [$d['totals']['conflicts'], $d['totals']['absences'], $d['totals']['worked']]);
    }

    public function test_6_several_periods_breaks_and_partial_absences_in_one_day(): void
    {
        $this->setUpCompany();
        $e = $this->presenceEmployee('Max');
        $this->presenceShift($e, '2026-11-23', '08:00', '12:00');
        $this->presenceShift($e, '2026-11-23', '14:00', '18:00');
        $a = $this->presencePunch($e, '2026-11-23', '2026-11-23 07:00:00', '2026-11-23 11:00:00');    // 08:00–12:00
        TimeEntryBreak::withoutGlobalScopes()->create(['company_id' => $this->co->id, 'time_entry_id' => $a->id, 'start_at' => '2026-11-23 09:00:00', 'end_at' => '2026-11-23 09:15:00', 'type' => 'break', 'duration_minutes' => 15]);
        $this->presencePunch($e, '2026-11-23', '2026-11-23 13:30:00', '2026-11-23 15:00:00');          // 14:30–16:00
        Carbon::setTestNow('2026-11-23 20:00:00');
        $api = $this->api();
        $api->postJson("/api/workforce/employees/{$e->id}/workday/absence", ['date' => '2026-11-23', 'leave_type_id' => $this->sick->id, 'from' => '16:00', 'to' => '18:00', 'reason' => 'Rendez-vous médical'])->assertCreated();
        $api->postJson("/api/workforce/employees/{$e->id}/workday/absence", ['date' => '2026-11-23', 'leave_type_id' => $this->sick->id, 'from' => '14:00', 'to' => '14:30', 'reason' => 'Retard justifié'])->assertCreated();
        $d = $this->day($e->id, '2026-11-23');
        $this->assertSame([480, 315, 15, 150, 0], [$d['totals']['planned'], $d['totals']['worked'], $d['totals']['breaks'], $d['totals']['absences'], $d['totals']['missing_to_qualify']]);
        $this->assertSame($d['totals']['planned'], $d['totals']['worked_in_planning'] + $d['totals']['breaks'] + $d['totals']['absences'] + $d['totals']['missing_to_qualify'] + $d['totals']['missing_qualified'],
            'partition : every planned minute is exactly one nature');
    }

    public function test_7_a_night_across_midnight_and_a_dst_change_are_counted_as_lived(): void
    {
        $this->setUpCompany();
        $e = $this->presenceEmployee('Nuit');
        $this->presenceShift($e, '2026-10-24', '22:00', '06:00', 'Europe/Paris', '2026-10-25');
        $this->presencePunch($e, '2026-10-24', '2026-10-24 20:00:00', '2026-10-25 05:00:00');
        Carbon::setTestNow('2026-10-25 08:00:00');
        $d = $this->day($e->id, '2026-10-24');
        $this->assertSame([540, 540, 0, 'Europe/Paris'], [$d['totals']['planned'], $d['totals']['worked'], $d['totals']['missing_to_qualify'], $d['timezone']], '22:00 → 06:00 on the DST night = 9 h');
    }

    public function test_8_a_correction_after_validation_is_a_dated_regularisation_never_a_rewrite(): void
    {
        $this->setUpCompany();
        $e = $this->presenceEmployee('Val');
        $this->presenceShift($e, '2026-11-23', '09:00', '17:00');
        $this->presencePunch($e, '2026-11-23', '2026-11-23 08:00:00', '2026-11-23 16:00:00');
        Carbon::setTestNow('2026-11-26 08:00:00');
        $this->api()->postJson("/api/workforce/employees/{$e->id}/workday/regularizations", ['date' => '2026-11-23', 'kind' => 'worked_added', 'from' => '17:00', 'to' => '18:00', 'reason' => 'pas encore validée'])
            ->assertStatus(422);
        $ts = app(GenerateTimesheetUseCase::class)->execute($this->co->id, $e->id, '2026-11-23', '2026-11-25');
        app(SubmitTimesheetUseCase::class)->execute($ts, $this->owner->id);
        $this->api()->postJson("/api/workforce/timesheets/{$ts->id}/approve", ['approval_note' => 'ok'])->assertOk();
        $before = [$ts->fresh()->total_worked_minutes, TimeEntry::withoutGlobalScopes()->where('employee_id', $e->id)->get(['clock_in', 'clock_out'])->toArray()];

        $this->api()->postJson("/api/workforce/employees/{$e->id}/workday/regularizations", ['date' => '2026-11-23', 'kind' => 'worked_added', 'from' => '17:00', 'to' => '18:00', 'reason' => 'Inventaire non pointé'])
            ->assertCreated()->assertJsonPath('day.totals.regularized', 60);
        $this->assertSame($before, [$ts->fresh()->total_worked_minutes, TimeEntry::withoutGlobalScopes()->where('employee_id', $e->id)->get(['clock_in', 'clock_out'])->toArray()], 'I6 : nothing validated is rewritten');
        $r = TimeRegularization::withoutGlobalScopes()->firstOrFail();
        $this->assertSame([60, '2026-11-26', $ts->id], [$r->minutes, $r->booked_on->toDateString(), $r->timesheet_period_id]);
        $this->assertDatabaseHas('company_audit_logs', ['action' => 'workforce.time_regularized']);
    }

    public function test_rbac_self_service_and_tenant_isolation(): void
    {
        $this->setUpCompany();
        $user = \App\Core\Models\User::factory()->create();
        $staff = \App\Company\RBAC\CompanyRole::create(['company_id' => $this->co->id, 'key' => 'staff', 'name' => 'Salarié']); // self-service only
        $this->co->memberships()->create(['user_id' => $user->id, 'role' => 'user', 'company_role_id' => $staff->id]);
        $self = $this->presenceEmployee('Moi', null, true, $user);
        $other = $this->presenceEmployee('Autre');
        $this->presenceShift($self, '2026-11-23', '09:00', '17:00');
        Carbon::setTestNow('2026-11-23 18:00:00');
        $me = $this->actingAs($user)->withHeaders(['X-Company-Id' => $this->co->id]);
        $me->getJson('/api/workforce/me/workday?date=2026-11-23')->assertOk()->assertJsonPath('totals.planned', 480);
        $me->getJson("/api/workforce/employees/{$other->id}/workday?date=2026-11-23")->assertForbidden();
        $me->postJson("/api/workforce/employees/{$self->id}/workday/absence", ['date' => '2026-11-23', 'leave_type_id' => $this->sick->id, 'reason' => 'moi-même'])->assertForbidden();

        $co1 = $this->co;
        $this->setUpCompany();
        $this->api()->getJson("/api/workforce/employees/{$other->id}/workday?date=2026-11-23")->assertNotFound();
        $this->assertNotSame($co1->id, $this->co->id);
    }
}
