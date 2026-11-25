<?php

namespace Tests\Feature;

use App\Core\Markets\PublicHolidays;
use App\Core\Workforce\CoverageRequirement;
use App\Core\Workforce\Shift;
use App\Core\Workforce\TimesheetLine;
use App\Core\Workforce\TimePolicy;
use App\Modules\Workforce\Exceptions\OverstaffingConfirmationRequired;
use App\Modules\Workforce\Presence\PresenceRules;
use App\Modules\Workforce\Presence\PunchAnomalies;
use App\Modules\Workforce\UseCases\CreateReplacementShiftUseCase;
use App\Modules\Workforce\UseCases\GenerateTimesheetUseCase;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BuildsPresenceCompany;
use Tests\TestCase;

/**
 * P1 (Workforce) — one tolerance and one « punch to correct » everywhere, a no-show really replaceable, night / Sunday /
 * public-holiday hours measured and visible (no pay rule), « Copier la semaine » explicit (see WorkforceCopyShiftsLot4B3Test).
 */
class P1WorkforceTest extends TestCase
{
    use BuildsPresenceCompany, RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        PresenceRules::flush();
        PublicHolidays::flush();
        parent::tearDown();
    }

    private function api()
    {
        return $this->actingAs($this->owner)->withHeaders(['X-Company-Id' => $this->co->id]);
    }

    public function test_one_definition_of_a_punch_to_correct_on_every_screen(): void
    {
        $this->presenceCompany();
        $atWork = $this->presenceEmployee('AuTravail');
        $noShift = $this->presenceEmployee('SansCreneau');
        $this->presenceShift($atWork, '2026-11-26', '09:00', '17:00');
        $this->presencePunch($atWork, '2026-11-26', '2026-11-26 08:00:00');      // 09:00 Paris, still open
        $this->presencePunch($noShift, '2026-11-26', '2026-11-26 08:00:00');     // no shift : 12 h rule

        // 12:00 UTC : one at work within her shift, one open for 4 h without shift → nothing to correct
        Carbon::setTestNow('2026-11-26 12:00:00');
        $this->assertCount(0, PunchAnomalies::open($this->co->id));
        $this->assertSame(0, $this->api()->getJson('/api/workforce/time-entries/cockpit/summary?date=2026-11-26')->assertOk()->json('anomalies'));
        $this->assertCount(0, $this->api()->getJson('/api/workforce/cockpit')->assertOk()->json('anomalies'));

        // 18:30 UTC : the shift ended at 16:00 UTC + 120 min grace → hers is to correct ; the other one not yet (12 h)
        Carbon::setTestNow('2026-11-26 18:30:00');
        $this->assertSame([$atWork->id], PunchAnomalies::open($this->co->id)->pluck('entry.employee_id')->all());

        // 20:30 UTC : both — and the same number on the Vue RH, Temps & pointages and the requests inbox
        Carbon::setTestNow('2026-11-26 20:30:00');
        $this->assertCount(2, PunchAnomalies::open($this->co->id));
        $this->assertSame(2, $this->api()->getJson('/api/workforce/time-entries/cockpit/summary?date=2026-11-26')->json('anomalies'));
        $this->assertCount(2, $this->api()->getJson('/api/workforce/cockpit')->json('anomalies'));
        $inbox = collect($this->api()->getJson('/api/workforce/requests')->assertOk()->json('items'));
        $this->assertSame(2, $inbox->filter(fn ($i) => $i['type'] === 'time_correction'
            || ($i['type'] === 'presence_incident' && ($i['summary']['kind'] ?? null) === 'missing_clock_out'))->count());
    }

    public function test_the_tolerance_set_in_settings_reaches_the_timesheets(): void
    {
        $this->presenceCompany();
        $e = $this->presenceEmployee('Lea');
        TimePolicy::create(['company_id' => $this->co->id, 'name' => 'Pointage horaire (par défaut)', 'mode' => 'A', 'is_default' => true,
            'presence_rules' => ['arrival_tolerance_minutes' => 5]]);
        PresenceRules::flush();
        $this->presenceShift($e, '2026-11-23', '09:00', '17:00');
        $this->presencePunch($e, '2026-11-23', '2026-11-23 08:07:00', '2026-11-23 16:00:00'); // 09:07 Paris : 7 min

        Carbon::setTestNow('2026-11-24 10:00:00');
        $ts = app(GenerateTimesheetUseCase::class)->execute($this->co->id, $e->id, '2026-11-23', '2026-11-24');
        $line = TimesheetLine::where('timesheet_period_id', $ts->id)->first();
        $this->assertContains(TimesheetLine::ANOMALY_LATE_ARRIVAL, collect($line->anomalies)->pluck('type')->all(),
            '7 min late with a 5 min tolerance set in Réglages : late on the timesheet too (was : 15 min, the company rule only)');
    }

    public function test_a_no_show_can_be_replaced_without_counting_the_absent_holder(): void
    {
        $this->presenceCompany();
        $holder = $this->presenceEmployee('Titulaire');
        $other = $this->presenceEmployee('Collegue');
        $replacement = $this->presenceEmployee('Remplacant');
        CoverageRequirement::create(['company_id' => $this->co->id, 'date' => '2026-11-26', 'start_time' => '09:00', 'end_time' => '17:00', 'headcount' => 2, 'enabled' => true]);
        $s = $this->presenceShift($holder, '2026-11-26', '09:00', '17:00');
        $this->presenceShift($other, '2026-11-26', '09:00', '17:00');

        // need 2 : the colleague + the replacement (the absent holder is not staffing the post) → no overstaffing
        $r = app(CreateReplacementShiftUseCase::class)->execute(companyId: $this->co->id, originalShiftId: $s->id, replacementEmployeeId: $replacement->id,
            startAt: '2026-11-26 09:00:00', endAt: '2026-11-26 17:00:00', reviewerId: $this->owner->id);
        $this->assertSame($s->id, (int) $r->replaces_shift_id);
        $this->assertSame(Shift::STATUS_PUBLISHED, $r->fresh()->status);
    }

    /**
     * C3.1 (ADR-907) — a replacement is measured against the HOLDER's planned contribution (was : the holder ignored).
     * Here the day is already planned beyond its need (holder + A + B = 3 for 2) : replacing the holder adds nobody to
     * that plan, so no new confirmation ; the pre-existing excess stays visible in the coverage (never hidden). A real
     * excess (a person added to the plan) still asks for confirmation (C31WorkDayFollowUpTest).
     */
    public function test_a_replacement_is_measured_against_the_holders_planned_contribution(): void
    {
        $this->presenceCompany();
        [$holder, $a, $b, $repl] = [$this->presenceEmployee('T'), $this->presenceEmployee('A'), $this->presenceEmployee('B'), $this->presenceEmployee('R')];
        CoverageRequirement::create(['company_id' => $this->co->id, 'date' => '2026-11-26', 'start_time' => '09:00', 'end_time' => '17:00', 'headcount' => 2, 'enabled' => true]);
        $s = $this->presenceShift($holder, '2026-11-26', '09:00', '17:00');
        $this->presenceShift($a, '2026-11-26', '09:00', '17:00');
        $this->presenceShift($b, '2026-11-26', '09:00', '17:00');

        $this->api()->postJson("/api/workforce/planning/shifts/{$s->id}/replace", ['employee_id' => $repl->id, 'start_at' => '2026-11-26 09:00', 'end_at' => '2026-11-26 17:00'])
            ->assertCreated();
        $req = collect(\App\Modules\Workforce\ReadModels\CoverageReadModel::forRange($this->co->id, '2026-11-26', '2026-11-26')['requirements'])->first();
        $this->assertSame('over', $req['status'], 'the excess planned for that day stays visible in the coverage');
    }

    public function test_night_sunday_and_public_holiday_hours_are_measured_never_guessed(): void
    {
        $this->presenceCompany();
        $e = $this->presenceEmployee('SansCalendrier');
        $f = $this->presenceEmployee('AvecCalendrier');
        // 11 Nov (Armistice) 09:00–13:00 Paris ; Sunday 22 Nov 21:00–24:00 Paris
        foreach ([$e, $f] as $x) {
            $this->presencePunch($x, '2026-11-11', '2026-11-11 08:00:00', '2026-11-11 12:00:00');
        }
        $this->presencePunch($f, '2026-11-22', '2026-11-22 20:00:00', '2026-11-22 23:00:00');
        Carbon::setTestNow('2026-11-24 10:00:00');

        // no public-holiday calendar for the Market yet → said (missing), no holiday hours invented
        $ts = app(GenerateTimesheetUseCase::class)->execute($this->co->id, $e->id, '2026-11-10', '2026-11-12');
        $l11 = TimesheetLine::where('timesheet_period_id', $ts->id)->whereDate('date', '2026-11-11')->first();
        $this->assertSame([0, 'missing'], [$l11->metadata['holiday_minutes'], $l11->metadata['holiday_calendar']]);

        // the Market's calendar (data) → the holiday is named and its hours measured ; no night window → unknown (null)
        $this->seed(\Database\Seeders\MarketPublicHolidaySeeder::class);
        PublicHolidays::flush();
        $ts2 = app(GenerateTimesheetUseCase::class)->execute($this->co->id, $f->id, '2026-11-10', '2026-11-12');
        $l = TimesheetLine::where('timesheet_period_id', $ts2->id)->whereDate('date', '2026-11-11')->first();
        $this->assertSame([240, 'Armistice 1918', 'market', null], [$l->metadata['holiday_minutes'], $l->metadata['holiday_name'], $l->metadata['holiday_calendar'], $l->metadata['night_window']]);

        // (period to the 23rd : SQLite's whereBetween on a datetime-stored date drops the last day — known test artefact)
        $ts3 = app(GenerateTimesheetUseCase::class)->execute($this->co->id, $f->id, '2026-11-16', '2026-11-23');
        $sun = TimesheetLine::where('timesheet_period_id', $ts3->id)->whereDate('date', '2026-11-22')->first();
        $this->assertSame(180, $sun->metadata['sunday_minutes']);
        $this->assertSame(0, $sun->metadata['holiday_minutes']);
    }

    public function test_the_night_window_applies_from_its_effective_date_day_by_day(): void
    {
        $this->presenceCompany();
        $e = $this->presenceEmployee('Veilleur');
        Carbon::setTestNow('2026-11-26 10:00:00');
        app(\App\Core\Policies\CompanyPolicyResolver::class)->set($this->co->id, 'workforce', 'night_work_start', '21:00', 'admin_manual', Carbon::parse('2026-11-26'));
        app(\App\Core\Policies\CompanyPolicyResolver::class)->set($this->co->id, 'workforce', 'night_work_end', '06:00', 'admin_manual', Carbon::parse('2026-11-26'));
        $this->presencePunch($e, '2026-11-25', '2026-11-25 20:00:00', '2026-11-25 22:00:00'); // 21:00–23:00 Paris, BEFORE the window exists
        $this->presencePunch($e, '2026-11-27', '2026-11-27 20:00:00', '2026-11-27 22:00:00'); // 21:00–23:00 Paris, after
        Carbon::setTestNow('2026-11-30 10:00:00');

        $ts = app(GenerateTimesheetUseCase::class)->execute($this->co->id, $e->id, '2026-11-24', '2026-11-29');
        $line = fn ($d) => TimesheetLine::where('timesheet_period_id', $ts->id)->whereDate('date', $d)->first()->metadata;
        $this->assertSame([0, null], [$line('2026-11-25')['night_minutes'], $line('2026-11-25')['night_window']], 'never applied backwards');
        $this->assertSame([120, '21:00–06:00'], [$line('2026-11-27')['night_minutes'], $line('2026-11-27')['night_window']], 'applied from its date, inside the same period');
    }

    public function test_a_night_across_midnight_is_counted_once_split_on_its_two_days(): void
    {
        $this->presenceCompany();
        $e = $this->presenceEmployee('Minuit');
        app(\App\Core\Policies\CompanyPolicyResolver::class)->set($this->co->id, 'workforce', 'night_work_start', '21:00', 'admin_manual', Carbon::parse('2026-01-01'));
        app(\App\Core\Policies\CompanyPolicyResolver::class)->set($this->co->id, 'workforce', 'night_work_end', '06:00', 'admin_manual', Carbon::parse('2026-01-01'));
        $this->presencePunch($e, '2026-11-27', '2026-11-27 20:00:00', '2026-11-28 01:00:00'); // Fri 21:00 → Sat 02:00 Paris
        Carbon::setTestNow('2026-11-30 10:00:00');

        $ts = app(GenerateTimesheetUseCase::class)->execute($this->co->id, $e->id, '2026-11-27', '2026-11-29');
        $lines = TimesheetLine::where('timesheet_period_id', $ts->id)->get()->keyBy(fn ($l) => $l->date->toDateString());
        $this->assertSame(180, $lines['2026-11-27']->metadata['night_minutes'], 'Friday 21:00–24:00');
        $this->assertSame(120, $lines['2026-11-28']->metadata['night_minutes'], 'Saturday 00:00–02:00');
        $this->assertSame(300, $lines->sum(fn ($l) => $l->metadata['night_minutes']), 'five hours of night, counted once (was ten)');
    }

    public function test_the_holiday_seeder_is_idempotent_and_never_rewrites_a_row(): void
    {
        $this->seed(\Database\Seeders\MarketPublicHolidaySeeder::class);
        \Illuminate\Support\Facades\DB::table('market_public_holidays')->where('date', '2026-12-25')->update(['name' => 'Noël (renommé par la Platform)']);
        $this->seed(\Database\Seeders\MarketPublicHolidaySeeder::class);
        $this->assertSame(33, \Illuminate\Support\Facades\DB::table('market_public_holidays')->count());
        $this->assertSame('Noël (renommé par la Platform)', PublicHolidays::calendarFor('FR', 2026)['2026-12-25']);
        $this->assertNull(PublicHolidays::calendarFor('XX', 2026), 'a Market without calendar : null, never guessed');
    }
}
