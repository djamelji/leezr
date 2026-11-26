<?php

namespace Tests\Feature;

use App\Core\Workforce\TimesheetPeriod;
use App\Modules\Workforce\UseCases\GenerateTimesheetUseCase;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BuildsPresenceCompany;
use Tests\TestCase;

/**
 * ADR-910 R7 — fewer manipulations : a SUBMITTED timesheet made stale by a decision is regenerated in place in one action
 * and stays submitted for its approver (said and audited) ; an approved or locked sheet is never regenerated.
 */
class WfR7RegenerateSubmittedTest extends TestCase
{
    use BuildsPresenceCompany, RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_a_submitted_sheet_is_regenerated_in_place_an_approved_one_never(): void
    {
        $this->presenceCompany();
        Carbon::setTestNow('2026-12-15 12:00:00');
        $e = $this->presenceEmployee('Regen');
        $this->presenceShift($e, '2026-12-08', '09:00', '17:00');
        $gen = fn () => app(GenerateTimesheetUseCase::class)->execute($this->co->id, $e->id, '2026-12-07', '2026-12-13');
        $ts = $gen();
        $ts->forceFill(['status' => TimesheetPeriod::STATUS_SUBMITTED])->saveQuietly();
        $this->presencePunch($e, '2026-12-08', '2026-12-08 08:00:00', '2026-12-08 16:00:00'); // a punch recorded since

        $again = $gen();
        $this->assertSame([$ts->id, 'submitted'], [$again->id, $again->status], 'one action, still waiting for its approver');
        $this->assertSame(480, (int) $again->fresh()->total_worked_minutes, 'the new data is read');
        $this->assertArrayHasKey('regenerated_after_submission', $again->fresh()->metadata);
        $this->assertDatabaseHas('company_audit_logs', ['action' => 'timesheet.regenerated_after_submission', 'target_id' => (string) $ts->id]);

        $ts->forceFill(['status' => TimesheetPeriod::STATUS_APPROVED])->saveQuietly();
        $this->expectException(\DomainException::class);
        $gen();
    }

    public function test_the_timesheet_list_finds_one_person_by_name(): void
    {
        $this->presenceCompany();
        Carbon::setTestNow('2026-12-15 12:00:00');
        foreach (['Alice', 'Bruno', 'Chloé'] as $n) {
            app(GenerateTimesheetUseCase::class)->execute($this->co->id, $this->presenceEmployee($n)->id, '2026-12-07', '2026-12-13');
        }
        $found = \App\Modules\Workforce\ReadModels\TimesheetPeriodReadModel::forCompany($this->co->id, search: 'bruno p0');
        $this->assertSame(['Bruno'], collect($found->items())->map(fn ($p) => $p->employee->first_name)->all());
        $this->assertSame(3, \App\Modules\Workforce\ReadModels\TimesheetPeriodReadModel::forCompany($this->co->id, search: '  ')->total());
    }
}
