<?php

namespace Tests\Feature;

use App\Core\Workforce\LeaveType;
use App\Core\Workforce\TimesheetLine;
use App\Modules\Workforce\Presence\PresenceEvaluator;
use App\Modules\Workforce\Presence\PresenceRules;
use App\Modules\Workforce\UseCases\GenerateTimesheetUseCase;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BuildsPresenceCompany;
use Tests\TestCase;

/**
 * ADR-962.77 (D3) — one rule for late arrival / early departure (ShiftDeviation) : the presence engine (incidents) and the
 * timesheet generation (anomalies snapshot) give the SAME verdict, per shift, with absences at hours and mode B.
 */
class Adr96277ShiftDeviationTest extends TestCase
{
    use BuildsPresenceCompany, RefreshDatabase;

    /** @return array{0: list<array>, 1: list<array>} [engine facts late/early, timesheet anomalies late/early] as [type, minutes] */
    private function both(int $employeeId, string $date): array
    {
        PresenceRules::flush();
        $facts = PresenceEvaluator::day($this->co->id, $date, null, CarbonImmutable::parse($date.' 23:00:00', 'UTC'))['employees'][$employeeId]['facts'] ?? [];
        $engine = collect($facts)->whereIn('type', ['late_arrival', 'early_departure'])->map(fn ($f) => [$f['type'], $f['minutes']])->values()->all();

        Carbon::setTestNow(Carbon::parse($date)->addDays(2));
        PresenceRules::flush();
        $ts = app(GenerateTimesheetUseCase::class)->execute($this->co->id, $employeeId, $date, Carbon::parse($date)->addDay()->toDateString());
        $line = TimesheetLine::where('timesheet_period_id', $ts->id)->whereDate('date', $date)->first();
        $sheet = collect($line?->anomalies ?? [])->whereIn('type', [TimesheetLine::ANOMALY_LATE_ARRIVAL, TimesheetLine::ANOMALY_EARLY_DEPARTURE])
            ->map(fn ($a) => [$a['type'], $a['details']['delay_minutes'] ?? $a['details']['early_minutes']])->values()->all();
        Carbon::setTestNow();

        return [$engine, $sheet];
    }

    public function test_simple_day_and_tolerance_boundary_are_unchanged(): void
    {
        $this->presenceCompany();
        $a = $this->presenceEmployee('Simple');
        $this->presenceShift($a, '2026-11-24', '09:00', '17:00'); // Paris : 08:00 → 16:00 UTC
        $this->presencePunch($a, '2026-11-24', '2026-11-24 08:20:00', '2026-11-24 15:30:00');
        [$engine, $sheet] = $this->both($a->id, '2026-11-24');
        $this->assertSame([['late_arrival', 20], ['early_departure', 30]], $engine);
        $this->assertSame($engine, $sheet, 'same verdict, same minutes');

        $b = $this->presenceEmployee('Limite');
        $this->presenceShift($b, '2026-11-24', '09:00', '17:00');
        $this->presencePunch($b, '2026-11-24', '2026-11-24 08:15:00', '2026-11-24 15:45:00'); // exactly the 15 min tolerances
        $this->assertSame([[], []], $this->both($b->id, '2026-11-24'), 'at the tolerance : no fact on either side');
    }

    public function test_late_return_on_the_second_shift_is_seen_by_both(): void
    {
        $this->presenceCompany();
        $e = $this->presenceEmployee('Coupure');
        $this->presenceShift($e, '2026-11-24', '08:00', '12:00'); // 07:00 → 11:00 UTC
        $this->presenceShift($e, '2026-11-24', '14:00', '18:00'); // 13:00 → 17:00 UTC
        $this->presencePunch($e, '2026-11-24', '2026-11-24 07:00:00', '2026-11-24 11:00:00');
        $this->presencePunch($e, '2026-11-24', '2026-11-24 13:40:00', '2026-11-24 16:30:00'); // back 40 min late, left 30 min early
        [$engine, $sheet] = $this->both($e->id, '2026-11-24');
        $this->assertSame([['late_arrival', 40], ['early_departure', 30]], $engine);
        $this->assertSame($engine, $sheet, 'was : only the first and the last shift were compared — the afternoon lateness was invisible');
    }

    public function test_slots_one_hour_apart_each_keep_their_own_punch(): void
    {
        // final recipe R03/R07 — slots closer than the attach margin : a punch belongs to ONE slot (it was kept with every
        // slot within reach : the 2nd and 3rd slots read the 1st punch as their arrival, their lateness was invisible)
        $this->presenceCompany();
        $e = $this->presenceEmployee('Creneaux');
        $this->presenceShift($e, '2026-11-24', '07:00', '09:00'); // 06:00 → 08:00 UTC
        $this->presenceShift($e, '2026-11-24', '10:00', '12:00'); // 09:00 → 11:00 UTC
        $this->presenceShift($e, '2026-11-24', '13:00', '15:00'); // 12:00 → 14:00 UTC
        $this->presencePunch($e, '2026-11-24', '2026-11-24 06:25:00', '2026-11-24 08:00:00');
        $this->presencePunch($e, '2026-11-24', '2026-11-24 09:30:00', '2026-11-24 11:00:00');
        $this->presencePunch($e, '2026-11-24', '2026-11-24 12:20:00', '2026-11-24 13:30:00'); // 20 late, 30 early
        [$engine, $sheet] = $this->both($e->id, '2026-11-24');
        $this->assertSame([['late_arrival', 25], ['late_arrival', 30], ['late_arrival', 20], ['early_departure', 30]], $engine);
        $this->assertSame($engine, $sheet, 'same verdict, same minutes');
        $facts = PresenceEvaluator::day($this->co->id, '2026-11-24', null, CarbonImmutable::parse('2026-11-24 23:00:00', 'UTC'))['employees'][$e->id]['facts'];
        $this->assertNotContains('unplanned_work', array_column($facts, 'type'), 'every punch stays attached to one slot');
    }

    public function test_a_morning_absence_at_hours_moves_the_expected_start(): void
    {
        $this->presenceCompany();
        $e = $this->presenceEmployee('Matin');
        $this->presenceShift($e, '2026-11-24', '09:00', '17:00');
        $type = LeaveType::withoutCompanyScope()->create(['company_id' => $this->co->id, 'code' => 'authorized', 'name' => 'Absence autorisée', 'accrual_mode' => 'none', 'is_paid' => true, 'requires_approval' => true, 'enabled' => true]);
        $l = app(\App\Modules\Workforce\UseCases\RequestLeaveUseCase::class)->execute(employee: $e, leaveTypeId: $type->id, dateFrom: '2026-11-24', dateTo: '2026-11-24',
            daysCountHundredths: 50, startTime: '09:00', endTime: '13:00', hoursCountHundredths: 400);
        app(\App\Modules\Workforce\UseCases\ApproveLeaveRequestUseCase::class)->execute(request: $l->fresh(), reviewerId: $this->owner->id);
        $this->presencePunch($e, '2026-11-24', '2026-11-24 12:05:00', '2026-11-24 16:00:00'); // 13:05 Paris, expected 13:00
        $this->assertSame([[], []], $this->both($e->id, '2026-11-24'), 'was : a false « late 245 min » on the timesheet');
    }

    public function test_mode_b_is_never_late_on_either_side(): void
    {
        $this->presenceCompany();
        $e = $this->presenceEmployee('Jour');
        $this->presenceShift($e, '2026-11-24', '09:00', '17:00');
        $policy = \App\Core\Workforce\TimePolicy::withoutGlobalScopes()->create(['company_id' => $this->co->id, 'name' => 'Journée', 'mode' => 'B', 'is_default' => false, 'channels' => ['web'], 'geolocation' => 'off', 'validation' => 'manager', 'half_day_allowed' => true, 'geo_radius_m' => 200, 'lock_version' => 0]);
        \App\Core\Workforce\TimePolicyAssignment::withoutGlobalScopes()->create(['company_id' => $this->co->id, 'scope' => 'employee', 'scope_id' => $e->id, 'policy_id' => $policy->id, 'effective_from' => '2026-01-01']);
        $this->presencePunch($e, '2026-11-24', '2026-11-24 09:00:00', '2026-11-24 15:00:00');
        $this->assertSame([[], []], $this->both($e->id, '2026-11-24'), 'mode B is not punched : was a late anomaly on the timesheet');
    }

    public function test_night_shift_across_midnight(): void
    {
        $this->presenceCompany();
        $e = $this->presenceEmployee('Nuit');
        $this->presenceShift($e, '2026-11-24', '22:00', '06:00', 'Europe/Paris', '2026-11-25'); // 21:00 → 05:00 UTC
        $this->presencePunch($e, '2026-11-24', '2026-11-24 21:30:00', '2026-11-25 05:00:00');
        [$engine, $sheet] = $this->both($e->id, '2026-11-24');
        $this->assertSame([['late_arrival', 30]], $engine);
        $this->assertSame($engine, $sheet);
    }

    public function test_night_slot_planned_and_worked_share_the_civil_days_and_no_negative_rest(): void
    {
        // final recipe F01 — 22:00 → 06:00 punched 22:02 → 06:00 : each civil day compares what is planned ON it with what
        // is worked ON it (was : 8 h planned / 1 h 58 worked « −6 h 02 » the first day, 6 h « unplanned » the next), and
        // the night carried over midnight is never read as a negative daily rest
        $this->presenceCompany();
        $e = $this->presenceEmployee('Nuit2');
        $this->presenceShift($e, '2026-11-24', '22:00', '06:00', 'Europe/Paris', '2026-11-25');
        $this->presencePunch($e, '2026-11-24', '2026-11-24 21:02:00', '2026-11-25 05:00:00');
        Carbon::setTestNow(Carbon::parse('2026-11-27'));
        PresenceRules::flush();
        $ts = app(GenerateTimesheetUseCase::class)->execute($this->co->id, $e->id, '2026-11-24', '2026-11-25');
        Carbon::setTestNow();
        $lines = TimesheetLine::where('timesheet_period_id', $ts->id)->orderBy('date')->get();
        $this->assertSame([[120, 118], [360, 360]], $lines->map(fn ($l) => [(int) $l->planned_minutes, (int) $l->worked_minutes])->all());
        $this->assertSame(480, (int) $lines->sum('planned_minutes'), 'the slot is planned once in all');
        $rest = collect(app(\App\Modules\Workforce\Services\WorkTimeComplianceChecker::class)->check($ts->fresh()))
            ->filter(fn ($r) => ($r['rule_key'] ?? null) === 'daily_rest_min_hours' && ($r['observed_minutes'] ?? 0) < 0);
        $this->assertCount(0, $rest, 'no negative daily rest');
    }

}
