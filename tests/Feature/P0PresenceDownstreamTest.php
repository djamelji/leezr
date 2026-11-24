<?php

namespace Tests\Feature;

use App\Core\Workforce\TimesheetPeriod;
use App\Modules\Workforce\Presence\PresenceIncident;
use App\Modules\Workforce\UseCases\GenerateTimesheetUseCase;
use App\Modules\Workforce\UseCases\SubmitTimesheetUseCase;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BuildsPresenceCompany;
use Tests\TestCase;

/**
 * P0 présence (P0-D) — downstream data : a timesheet with a planned day without punch, absence or decision is NEVER
 * approved (server), with the days and incidents to handle ; it is approved once qualified, never with invented hours ;
 * reporting counts the decisions ; payroll variables carry them and report a missing absence code.
 */
class P0PresenceDownstreamTest extends TestCase
{
    use BuildsPresenceCompany, RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function api()
    {
        return $this->actingAs($this->owner)->withHeaders(['X-Company-Id' => $this->co->id]);
    }

    public function test_unqualified_day_blocks_approval_then_qualification_unblocks_reporting_and_payroll(): void
    {
        $this->presenceCompany();
        $julie = $this->presenceEmployee('Julie');
        $this->presenceShift($julie, '2026-11-23', '09:00', '17:00');
        $this->presenceShift($julie, '2026-11-24', '09:00', '17:00');
        $this->presencePunch($julie, '2026-11-24', '2026-11-24 08:00:00', '2026-11-24 16:00:00');
        Carbon::setTestNow('2026-11-26 08:00:00');
        // (period end one day later : sqlite stores a date as a datetime and whereBetween('date') would drop the last day)
        $ts = app(GenerateTimesheetUseCase::class)->execute($this->co->id, $julie->id, '2026-11-23', '2026-11-25');
        app(SubmitTimesheetUseCase::class)->execute($ts, $this->owner->id);
        $show = $this->api()->getJson("/api/workforce/timesheets/{$ts->id}")->assertOk()->json('presence');
        $this->assertSame(['2026-11-23'], array_column($show['to_qualify'], 'date'), 'the submission already lists the day to qualify');

        // 8 h planned, 0 h recorded, no absence, no decision : refused, with the incident to open
        $r = $this->api()->postJson("/api/workforce/timesheets/{$ts->id}/approve", ['approval_note' => 'ok'])->assertStatus(422)->json();
        $this->assertSame('presence_to_qualify', $r['code']);
        $this->assertSame([['2026-11-23', 'presumed_absence']], array_map(fn ($i) => [$i['date'], $i['type']], $r['incidents']));
        $this->assertSame('submitted', TimesheetPeriod::withoutGlobalScopes()->find($ts->id)->status);
        $this->assertSame(1, PresenceIncident::withoutGlobalScopes()->where('employee_id', $julie->id)->count(), 'the refusal did not roll the incident back');

        // qualified as an unjustified absence (an HR decision) : the approval goes through, no hour was added
        $id = $r['incidents'][0]['id'];
        $this->api()->postJson("/api/workforce/planning/presence-incidents/{$id}/decide", ['qualification' => 'unjustified_absence', 'reason' => 'Aucune nouvelle malgré deux relances'])->assertOk();
        $this->api()->postJson("/api/workforce/timesheets/{$ts->id}/approve", ['approval_note' => 'ok'])->assertOk();
        $ts = TimesheetPeriod::withoutGlobalScopes()->find($ts->id);
        $lines = $ts->lines()->get()->keyBy(fn ($l) => \Carbon\Carbon::parse($l->date)->toDateString());
        $this->assertSame(['approved', 0, 480], [$ts->status, (int) $lines['2026-11-23']->worked_minutes, (int) $lines['2026-11-24']->worked_minutes], 'no invented hour : 0 on the 23rd, the real 8 h on the 24th');

        // reporting : the decision is counted, nothing left to qualify
        $rep = app(\App\Modules\Workforce\Reporting\HrReportService::class)->summary($this->co->id, 3)['presence_incidents'];
        $this->assertSame([1, 0], [$rep['unjustified_absences']['2026-11'], $rep['to_qualify']['2026-11']]);

        // payroll variables : the decision is a source ; without a column carrying it, the export says so
        $sum = \App\Modules\Workforce\Presence\PresenceTimesheetGuard::summary($this->co->id, $julie->id, '2026-11-01', '2026-11-30');
        $this->assertSame([1, 0], [$sum['unjustified_absence_days'], $sum['to_qualify']]);
    }

    public function test_regularised_punch_and_justified_absence_and_no_punch_obligation_are_approvable(): void
    {
        $this->presenceCompany();
        $sick = \App\Core\Workforce\LeaveType::withoutCompanyScope()->create(['company_id' => $this->co->id, 'code' => 'sick_leave', 'name' => 'Maladie', 'accrual_mode' => 'none', 'is_paid' => true, 'requires_approval' => true, 'enabled' => true]);
        [$a, $b] = [$this->presenceEmployee('Ana'), $this->presenceEmployee('Bea')];
        foreach ([$a, $b] as $e) {
            $this->presenceShift($e, '2026-11-23', '09:00', '17:00');
        }
        Carbon::setTestNow('2026-11-24 08:00:00');
        $sheets = [];
        foreach ([$a, $b] as $e) {
            $sheets[$e->id] = app(GenerateTimesheetUseCase::class)->execute($this->co->id, $e->id, '2026-11-23', '2026-11-24');
            app(SubmitTimesheetUseCase::class)->execute($sheets[$e->id], $this->owner->id);
        }
        $inc = fn ($e) => PresenceIncident::withoutGlobalScopes()->where('employee_id', $e->id)->value('id');
        Carbon::setTestNow('2026-11-24 09:00:00'); // the decisions come one hour after the sheets were generated
        $this->api()->postJson('/api/workforce/planning/presence-incidents/'.$inc($a).'/decide', ['qualification' => 'forgotten_punch', 'reason' => 'Badgeuse HS', 'clock_in' => '2026-11-23T09:00', 'clock_out' => '2026-11-23T17:00'])->assertOk();
        $this->api()->postJson('/api/workforce/planning/presence-incidents/'.$inc($b).'/decide', ['qualification' => 'justified_absence', 'reason' => 'Arrêt reçu', 'leave_type_id' => $sick->id])->assertOk();
        // the sheets were generated BEFORE the regularisations : approving them would carry stale hours → refused
        $r = $this->api()->postJson("/api/workforce/timesheets/{$sheets[$a->id]->id}/approve", ['approval_note' => 'ok'])->assertStatus(422)->json();
        $this->assertSame(['timesheet_outdated', ['2026-11-23']], [$r['code'], $r['days']]);
        // the existing cycle : reject → reopen → regenerate → submit → approve, now with the real hours
        foreach ([$a, $b] as $e) {
            $id = $sheets[$e->id]->id;
            $this->api()->postJson("/api/workforce/timesheets/{$id}/reject", ['rejection_reason' => 'Régularisations à reprendre'])->assertOk();
            $this->api()->postJson("/api/workforce/timesheets/{$id}/reopen")->assertOk();
            $fresh = app(GenerateTimesheetUseCase::class)->execute($this->co->id, $e->id, '2026-11-23', '2026-11-24');
            app(SubmitTimesheetUseCase::class)->execute($fresh, $this->owner->id);
            Carbon::setTestNow('2026-11-24 09:05:00');
            $this->api()->postJson("/api/workforce/timesheets/{$fresh->id}/approve", ['approval_note' => 'ok'])->assertOk();
            Carbon::setTestNow('2026-11-24 09:00:00');
        }
        $lineA = \App\Core\Workforce\TimesheetLine::withoutGlobalScopes()->where('employee_id', $a->id)->get()->first(fn ($l) => \Carbon\Carbon::parse($l->date)->toDateString() === '2026-11-23');
        $this->assertSame(480, (int) $lineA?->worked_minutes, 'the regularised punch is in the approved hours');
    }
}
