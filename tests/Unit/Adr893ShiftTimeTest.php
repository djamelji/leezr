<?php

namespace Tests\Unit;

use App\Core\Workforce\Shift;
use App\Core\Workforce\ShiftTime;
use App\Core\Workforce\Services\AccountingDayAllocator;
use App\Core\Workforce\TimeEntry;
use Carbon\Carbon;
use Tests\TestCase;

/** ADR-893 — the wall-clock / instant convention, across markets, night shifts and daylight-saving changes. */
class Adr893ShiftTimeTest extends TestCase
{
    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function shift(string $start, string $end, ?string $tz): Shift
    {
        $s = new Shift;
        $s->start_at = $start;
        $s->end_at = $end;
        $s->timezone = $tz;

        return $s;
    }

    public function test_wall_clock_becomes_the_right_instant_per_market(): void
    {
        $this->assertSame('2026-11-23T07:00:00+00:00', ShiftTime::instant('2026-11-23 08:00:00', 'Europe/Paris')->toIso8601String());
        $this->assertSame('2026-07-01T06:00:00+00:00', ShiftTime::instant('2026-07-01 08:00:00', 'Europe/Paris')->toIso8601String());
        $this->assertSame('2026-11-23T13:00:00+00:00', ShiftTime::instant('2026-11-23 08:00:00', 'America/New_York')->toIso8601String());
        $this->assertSame('2026-11-23T08:00:00+00:00', ShiftTime::instant('2026-11-23 08:00:00', null)->toIso8601String()); // app zone UTC
    }

    public function test_night_shift_duration_is_real_elapsed_time_across_dst(): void
    {
        $this->assertSame(480, ShiftTime::durationMinutes($this->shift('2026-11-23 22:00:00', '2026-11-24 06:00:00', 'Europe/Paris')));
        // 2026-03-29 : clocks go 02:00 → 03:00 in Paris → the night lasts 7 h
        $this->assertSame(420, ShiftTime::durationMinutes($this->shift('2026-03-28 22:00:00', '2026-03-29 06:00:00', 'Europe/Paris')));
        // 2026-10-25 : clocks go 03:00 → 02:00 → the night lasts 9 h
        $this->assertSame(540, ShiftTime::durationMinutes($this->shift('2026-10-24 22:00:00', '2026-10-25 06:00:00', 'Europe/Paris')));
        $this->assertSame(540, $this->shift('2026-10-24 22:00:00', '2026-10-25 06:00:00', 'Europe/Paris')->plannedDurationMinutes());
    }

    public function test_started_and_ended_compare_instants_not_wall_digits(): void
    {
        $shift = $this->shift('2026-11-23 08:00:00', '2026-11-23 12:00:00', 'Europe/Paris');
        Carbon::setTestNow('2026-11-23 07:30:00'); // 08:30 in Paris
        $this->assertTrue(ShiftTime::hasStarted($shift));
        Carbon::setTestNow('2026-11-23 06:59:00'); // 07:59 in Paris (the wall digits « 07:59 < 08:00 » would agree, UTC digits too)
        $this->assertFalse(ShiftTime::hasStarted($shift));
        Carbon::setTestNow('2026-11-23 11:30:00'); // 12:30 Paris : ended, although UTC digits say 11:30 < 12:00
        $this->assertTrue(ShiftTime::hasEnded($shift));
        $this->assertSame('2026-11-23 12:30:00', ShiftTime::wallNow('Europe/Paris')->format('Y-m-d H:i:s'));
    }

    public function test_a_punch_belongs_to_its_local_day_and_splits_at_local_midnight(): void
    {
        $this->assertSame('2026-11-24', ShiftTime::localDate(Carbon::parse('2026-11-23 23:30:00', 'UTC'), 'Europe/Paris'));
        $e = new TimeEntry;
        $e->clock_in = Carbon::parse('2026-11-23 21:00:00', 'UTC'); // 22:00 Paris
        $e->clock_out = Carbon::parse('2026-11-24 05:00:00', 'UTC'); // 06:00 Paris
        $paris = (new AccountingDayAllocator)->allocate($e, 'Europe/Paris');
        $this->assertSame([['date' => '2026-11-23', 'minutes' => 120, 'break_minutes' => 0], ['date' => '2026-11-24', 'minutes' => 360, 'break_minutes' => 0]], $paris);
        // without a zone : the historical UTC split is unchanged
        $this->assertSame([['date' => '2026-11-23', 'minutes' => 180, 'break_minutes' => 0], ['date' => '2026-11-24', 'minutes' => 300, 'break_minutes' => 0]], (new AccountingDayAllocator)->allocate($e));
        // DST night (fall back) : 9 real hours, split at local midnight
        $e->clock_in = Carbon::parse('2026-10-24 20:00:00', 'UTC'); // 22:00 CEST
        $e->clock_out = Carbon::parse('2026-10-25 05:00:00', 'UTC'); // 06:00 CET
        $this->assertSame([['date' => '2026-10-24', 'minutes' => 120, 'break_minutes' => 0], ['date' => '2026-10-25', 'minutes' => 420, 'break_minutes' => 0]], (new AccountingDayAllocator)->allocate($e, 'Europe/Paris'));
    }
}
