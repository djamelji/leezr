<?php

namespace Tests\Feature;

use App\Core\Workforce\LeaveType;
use App\Modules\Workforce\Planning\Compliance\PlanningComplianceEngine;
use App\Modules\Workforce\Presence\PresenceEvaluator;
use App\Modules\Workforce\UseCases\GenerateTimesheetUseCase;
use App\Modules\Workforce\WorkDay\WorkDayBuilder;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsPresenceCompany;
use Tests\TestCase;

/**
 * ADR-910 R4 — planning → punch → journée → timesheet stay coherent at night, and a planning is never « compliant » by
 * default :
 *  GA-39 a resumption after midnight inside the night shift (after a night absence) belongs to that shift's day : never
 *        « unplanned work » on the next day (presence, journée, timesheet) ; a real punch without shift still is ;
 *  GA-15 a shift on a public holiday of the Market's calendar is SAID (no legal effect derived) ; a year without calendar
 *        is said, never read as « no holiday » ; rules to review keep the planning « unverified », never compliant.
 */
class WfR4NightComplianceTest extends TestCase
{
    use BuildsPresenceCompany, RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_a_resumption_after_midnight_belongs_to_the_night_shift_everywhere(): void
    {
        $this->presenceCompany();
        Carbon::setTestNow('2026-12-15 12:00:00');
        $e = $this->presenceEmployee('Marc');
        $this->presenceShift($e, '2026-12-08', '22:00', '06:00', 'Europe/Paris', '2026-12-09');
        $t = LeaveType::query()->firstOrCreate(['company_id' => $this->co->id, 'code' => 'AUT'], ['name' => 'Absence autorisée', 'accrual_mode' => 'none', 'is_paid' => false, 'enabled' => true]);
        \App\Core\Workforce\LeaveRequest::query()->create(['company_id' => $this->co->id, 'employee_id' => $e->id, 'leave_type_id' => $t->id,
            'date_from' => '2026-12-08', 'date_to' => '2026-12-09', 'start_time' => '23:00', 'end_time' => '02:00', 'days_count_hundredths' => 0, 'hours_count_hundredths' => 300, 'status' => 'approved']);
        // Paris = UTC+1 in December : 22:00 → 23:00 (date 8th), then 02:00 → 06:00 punched after midnight (date 9th)
        $this->presencePunch($e, '2026-12-08', '2026-12-08 21:00:00', '2026-12-08 22:00:00');
        $this->presencePunch($e, '2026-12-09', '2026-12-09 01:00:00', '2026-12-09 05:00:00');

        $facts = collect(PresenceEvaluator::day($this->co->id, '2026-12-09')['employees'][$e->id]['facts'] ?? [])->pluck('type')->all();
        $this->assertNotContains('unplanned_work', $facts, 'GA-39 : the resumption is not work without shift on the 9th');
        $night = PresenceEvaluator::day($this->co->id, '2026-12-08')['employees'][$e->id];
        $this->assertSame([], collect($night['facts'])->whereIn('type', ['early_departure', 'presumed_absence', 'unplanned_work'])->all(), 'the night is complete with its absence');

        $d8 = app(WorkDayBuilder::class)->build($this->co->id, $e->id, '2026-12-08');
        $this->assertCount(2, $d8['punches'], 'the journée of the 8th shows both punches of its night shift');
        $this->assertSame([], app(WorkDayBuilder::class)->build($this->co->id, $e->id, '2026-12-09')['punches'], 'nothing reported again on the 9th');

        $ts = app(GenerateTimesheetUseCase::class)->execute($this->co->id, $e->id, '2026-12-07', '2026-12-13');
        $types = $ts->lines()->get()->flatMap(fn ($l) => collect($l->anomalies)->pluck('type'))->all();
        $this->assertNotContains('unplanned_work', $types, 'the timesheet does not call the night « unplanned »');

        // a REAL punch without shift is still reported
        $this->presencePunch($e, '2026-12-10', '2026-12-10 09:00:00', '2026-12-10 11:00:00');
        $this->assertContains('unplanned_work', collect(PresenceEvaluator::day($this->co->id, '2026-12-10')['employees'][$e->id]['facts'])->pluck('type')->all());
    }

    public function test_a_public_holiday_is_said_a_missing_calendar_is_not_verifiable_and_nothing_is_compliant_by_default(): void
    {
        $this->presenceCompany();
        Carbon::setTestNow('2026-12-01 09:00:00');
        DB::table('market_public_holidays')->insert(['market_key' => 'FR', 'date' => '2027-01-01', 'name' => 'Jour de l\'an', 'scope' => 'national', 'source' => 'test', 'created_at' => now(), 'updated_at' => now()]);
        \App\Core\Markets\PublicHolidays::flush();
        $e = $this->presenceEmployee('Ferie');
        $this->presenceShift($e, '2027-01-01', '09:00', '17:00');
        $r = app(PlanningComplianceEngine::class)->evaluate($this->co->id, [$e->id], '2027-01-01', '2027-01-01');
        $p = $r['employees'][0];
        $holiday = collect($p['findings'])->firstWhere('check', 'public_holiday');
        $this->assertNotNull($holiday, 'GA-15 : 1 January is signalled');
        $this->assertSame('info', $holiday['severity'], 'said, never a legal effect (no blocking, no premium)');
        $this->assertNotSame('compliant', $p['status'], 'rules to review : never « compliant »');

        // a year without calendar : not verifiable, never « no holiday »
        $this->presenceShift($e, '2028-05-01', '09:00', '17:00');
        $p = app(PlanningComplianceEngine::class)->evaluate($this->co->id, [$e->id], '2028-05-01', '2028-05-01')['employees'][0];
        $this->assertSame([__('planning_compliance.holidays_missing', ['year' => '2028'])], $p['calendar_missing'], 'said, never read as « no holiday »');
        $this->assertNull(collect($p['findings'])->firstWhere('check', 'public_holiday'));
    }
}
