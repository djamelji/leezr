<?php

namespace Tests\Feature;

use App\Core\Workforce\LeaveType;
use App\Core\Workforce\TimeEntry;
use App\Modules\Workforce\UseCases\GenerateTimesheetUseCase;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BuildsPresenceCompany;
use Tests\TestCase;

/**
 * Finalisation 2 (ADR-908), step 3 — a PARTIAL absence (15 minutes) proven end to end : the worked time is kept, the
 * day is never an absence day, the coverage and the availability only miss the window, the timesheet counts 15 min,
 * a counter is debited in its unit (never 0, never a whole day), and the same holds on a night shift. Display errors
 * vs counting errors : every assertion reads the computed value, not a label.
 */
class WfPartialAbsenceTest extends TestCase
{
    use BuildsPresenceCompany, RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function api()
    {
        return $this->actingAs($this->owner)->withHeaders(['X-Company-Id' => $this->co->id, 'X-Locale' => 'fr']);
    }

    private function company(): void
    {
        $this->presenceCompany();
        \App\Core\Jobdomains\Jobdomain::where('key', 'logistique')->update(['default_modules' => ['workforce', 'workforce_planning', 'workforce_leave']]);
        \App\Core\Modules\CompanyModule::query()->updateOrCreate(['company_id' => $this->co->id, 'module_key' => 'workforce_leave'], ['is_enabled_for_company' => true]);
        \App\Core\Modules\CompanyModuleActivationReason::firstOrCreate(['company_id' => $this->co->id, 'module_key' => 'workforce_leave'], ['reason' => \App\Core\Modules\CompanyModuleActivationReason::REASON_DIRECT]);
        \App\Core\Modules\ModuleRegistry::clearCache();
        app()->setLocale('fr');
    }

    private function punch($e, string $in, string $out): void
    {
        TimeEntry::create(['company_id' => $this->co->id, 'employee_id' => $e->id, 'date' => substr($in, 0, 10), 'clock_in' => $in, 'clock_out' => $out, 'status' => TimeEntry::STATUS_COMPLETED,
            'source' => 'web', 'total_worked_minutes' => (int) ((strtotime($out) - strtotime($in)) / 60), 'total_break_minutes' => 0]);
    }

    public function test_a_15_minute_absence_never_turns_the_day_into_an_absence(): void
    {
        $this->company();
        Carbon::setTestNow('2026-11-25 10:00:00');
        $rdv = LeaveType::query()->create(['company_id' => $this->co->id, 'code' => 'RDV', 'name' => 'Rendez-vous médical', 'accrual_mode' => 'none', 'is_paid' => true, 'enabled' => true,
            'category' => 'medical_appointment', 'durations' => ['partial'], 'counting_unit' => 'minutes']);
        $e = $this->presenceEmployee('Lina');
        $this->presenceShift($e, '2026-11-24', '08:00', '16:00'); // Paris, UTC+1
        $this->punch($e, '2026-11-24 07:00:00', '2026-11-24 09:00:00'); // 08:00–10:00 Paris
        $this->punch($e, '2026-11-24 09:15:00', '2026-11-24 15:00:00'); // 10:15–16:00 Paris (back after 15 min)
        $r = $this->api()->postJson("/api/workforce/employees/{$e->id}/workday/absence", ['date' => '2026-11-24', 'from' => '10:00', 'to' => '10:15', 'leave_type_id' => $rdv->id, 'reason' => 'Rendez-vous'])->assertCreated();
        $day = $r->json('day');
        $this->assertSame([465, 15, 0], [$day['totals']['worked'], $day['totals']['absences'], collect($day['segments'])->where('kind', 'missing')->count()], 'worked time kept, 15 min absence, nothing to qualify');
        $this->assertTrue($day['absences'][0]['partial']);
        // availability (replacement) : absent only on the window
        $avail = fn ($from, $to) => collect(\App\Modules\Workforce\ReadModels\PlanningBoardReadModel::availability($this->co->id, Carbon::parse("2026-11-24 $from", 'Europe/Paris'), Carbon::parse("2026-11-24 $to", 'Europe/Paris'))) // ADR-910 R3 (GA-08) : instants (the place's zone), never wall times
            ->firstWhere('employee_id', $e->id)['availability'];
        $this->assertSame(['unavailable', 'busy'], [$avail('10:00', '10:15'), $avail('13:00', '15:00')], 'on leave only during the window ; the afternoon is her own shift, never « absent »');
        // timesheet : 15 min of absence, a working day
        $ts = app(GenerateTimesheetUseCase::class)->execute($this->co->id, $e->id, '2026-11-23', '2026-11-29');
        $line = $ts->lines()->get()->first(fn ($l) => $l->date->toDateString() === '2026-11-24');
        $this->assertSame([465, 15, false], [(int) $line->worked_minutes, (int) $line->leave_minutes, (bool) $line->is_leave_day]);
        // the board : a partial absence, with its window (never the whole day)
        $board = \App\Modules\Workforce\ReadModels\PlanningBoardReadModel::board($this->co->id, Carbon::parse('2026-11-23'), Carbon::parse('2026-11-29'));
        $abs = collect($board['absences'])->firstWhere('employee_id', $e->id);
        $this->assertSame(['10:00', '10:15'], [$abs['start_time'], $abs['end_time'] ?? null]);
    }

    public function test_a_counter_is_debited_in_its_unit_never_zero_nor_a_whole_day(): void
    {
        $this->company();
        Carbon::setTestNow('2026-11-20 10:00:00');
        $e = $this->presenceEmployee('Noa');
        $days = LeaveType::query()->create(['company_id' => $this->co->id, 'code' => 'CPJ', 'name' => 'Congés payés', 'accrual_mode' => 'monthly', 'is_paid' => true, 'enabled' => true, 'counting_unit' => 'days']);
        $hours = LeaveType::query()->create(['company_id' => $this->co->id, 'code' => 'CPH', 'name' => 'Crédit d\'heures', 'accrual_mode' => 'custom', 'is_paid' => true, 'enabled' => true, 'counting_unit' => 'hours', 'requires_approval' => false]);
        $req = fn ($t, array $h) => app(\App\Modules\Workforce\UseCases\RequestLeaveUseCase::class)->execute(employee: $e, leaveTypeId: $t->id, dateFrom: '2026-11-24', dateTo: '2026-11-24',
            daysCountHundredths: 0, reason: 'x', allowNegative: true, startTime: $h[0], endTime: $h[1], hoursCountHundredths: $h[2]);
        try {
            $req($days, ['10:00', '10:15', 25]);
            $this->fail('a days counter debited by 0 for a partial absence');
        } catch (\DomainException $x) {
            $this->assertStringContainsString('jours', $x->getMessage());
        }
        $l = $req($hours, ['10:00', '10:15', 25]);
        $this->assertSame(25, (int) $l->days_count_hundredths, '0.25 h debited in the type\'s unit');
    }

    public function test_a_partial_absence_on_a_night_shift(): void
    {
        $this->company();
        Carbon::setTestNow('2026-11-25 10:00:00');
        $t = LeaveType::query()->create(['company_id' => $this->co->id, 'code' => 'AUT', 'name' => 'Absence autorisée', 'accrual_mode' => 'none', 'is_paid' => false, 'enabled' => true]);
        $e = $this->presenceEmployee('Nuit');
        $this->presenceShift($e, '2026-11-23', '22:00', '06:00', 'Europe/Paris', '2026-11-24');
        $this->punch($e, '2026-11-23 21:00:00', '2026-11-23 22:00:00'); // 22:00–23:00 Paris
        $this->punch($e, '2026-11-23 22:30:00', '2026-11-24 05:00:00'); // 23:30–06:00 Paris
        $day = $this->api()->postJson("/api/workforce/employees/{$e->id}/workday/absence", ['date' => '2026-11-23', 'from' => '23:00', 'to' => '23:30', 'leave_type_id' => $t->id, 'reason' => 'Appel urgent'])->assertCreated()->json('day');
        $this->assertSame([450, 30, 0], [$day['totals']['worked'], $day['totals']['absences'], collect($day['segments'])->where('kind', 'missing')->count()]);
    }

    public function test_a_type_counted_in_days_refuses_15_minutes_and_says_why(): void
    {
        $this->company();
        Carbon::setTestNow('2026-11-25 10:00:00');
        $t = LeaveType::query()->create(['company_id' => $this->co->id, 'code' => 'FORM', 'name' => 'Formation', 'accrual_mode' => 'none', 'enabled' => true, 'counting_unit' => 'days']);
        $e = $this->presenceEmployee('Jour');
        $this->presenceShift($e, '2026-11-24', '08:00', '16:00');
        $r = $this->api()->postJson("/api/workforce/employees/{$e->id}/workday/absence", ['date' => '2026-11-24', 'from' => '10:00', 'to' => '10:15', 'leave_type_id' => $t->id, 'reason' => 'Quinze minutes']);
        $r->assertStatus(422);
        $this->assertStringContainsString('jours', json_encode($r->json(), JSON_UNESCAPED_UNICODE));
        $this->assertSame(0, \App\Core\Workforce\LeaveRequest::where('employee_id', $e->id)->count(), 'never converted into a day');
        $types = collect($this->api()->getJson("/api/workforce/employees/{$e->id}/workday?date=2026-11-24")->json('absence_types'));
        $this->assertSame('days', $types->firstWhere('id', $t->id)['counting_unit'], 'the dialog knows why');
    }
}
