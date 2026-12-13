<?php

namespace Tests\Feature;

use App\Core\Workforce\TimesheetPeriod;
use App\Modules\Workforce\UseCases\GenerateTimesheetUseCase;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BuildsPresenceCompany;
use Tests\TestCase;

/**
 * Anomaly H (P1c-6 survey) — regenerating a SUBMITTED sheet (ADR-910 R7) whose week goes beyond the contract hours.
 */
class WfR7RegenerateSubmittedOvertimeTest extends TestCase
{
    use BuildsPresenceCompany, RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_a_submitted_sheet_with_weekly_overtime_is_regenerated_in_place(): void
    {
        $this->presenceCompany();
        Carbon::setTestNow('2026-12-15 12:00:00');
        $e = $this->presenceEmployee('Hebdo');
        foreach (['2026-12-07', '2026-12-08', '2026-12-09', '2026-12-10', '2026-12-11'] as $d) { // 5 × 8 h = 40 h > 35 h
            $this->presenceShift($e, $d, '08:00', '16:00');
            $this->presencePunch($e, $d, "$d 08:00:00", "$d 16:00:00");
        }
        $gen = fn () => app(GenerateTimesheetUseCase::class)->execute($this->co->id, $e->id, '2026-12-07', '2026-12-13');
        $ts = $gen();
        $this->assertSame(300, (int) collect($ts->lines()->get())->sum(fn ($l) => $l->metadata['weekly_overtime_minutes'] ?? 0), 'a draft sheet : 5 h of weekly overtime recorded');
        $ts->forceFill(['status' => TimesheetPeriod::STATUS_SUBMITTED])->saveQuietly();
        $this->presencePunch($e, '2026-12-12', '2026-12-12 09:00:00', '2026-12-12 11:00:00'); // a punch recorded since

        $again = $gen();
        $this->assertSame([$ts->id, 'submitted'], [$again->id, $again->status], 'one action, still waiting for its approver');
        $this->assertSame(420, (int) collect($again->lines()->get())->sum(fn ($l) => $l->metadata['weekly_overtime_minutes'] ?? 0), 'the new data is read : 7 h of weekly overtime');

        // nothing weakened : a line of a submitted sheet is still refused to any other path, an approved sheet is never regenerated
        try {
            $again->lines()->first()->forceFill(['worked_minutes' => 1])->save();
            $this->fail('a line of a submitted sheet was edited');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString("'submitted'", $e->getMessage());
        }
        $again->forceFill(['status' => TimesheetPeriod::STATUS_APPROVED])->saveQuietly();
        $before = $again->lines()->orderBy('id')->get(['id', 'metadata'])->toArray();
        try {
            $gen();
            $this->fail('an approved sheet was regenerated');
        } catch (\DomainException) {
        }
        $this->assertSame($before, $again->lines()->orderBy('id')->get(['id', 'metadata'])->toArray());
    }
}
