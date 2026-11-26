<?php

namespace Tests\Feature;

use App\Core\Workforce\TimeEntry;
use App\Core\Workforce\TimesheetPeriod;
use App\Modules\Workforce\UseCases\ApproveTimesheetUseCase;
use App\Modules\Workforce\UseCases\GenerateTimesheetUseCase;
use App\Modules\Workforce\UseCases\SubmitTimesheetUseCase;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BuildsPresenceCompany;
use Tests\TestCase;

/**
 * ADR-910 R3 / R0 — paid time is traceable and decided on facts :
 *  GA-13 a manual period of work needs a reason, records who / when, is audited, never for oneself, never in a locked sheet ;
 *  GA-37 a time typed without offset is the place's wall clock (was stored as UTC : one hour off in France) ;
 *  GA-14 a timesheet is approved only once its period is over (no planned day still to come) ;
 *  GA-03 a late arrival not qualified blocks the approval like a whole missing day.
 */
class WfR3TimeTraceabilityTest extends TestCase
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

    public function test_a_manual_period_is_traced_in_the_place_zone_and_never_in_a_locked_sheet(): void
    {
        $this->presenceCompany();
        Carbon::setTestNow('2026-11-26 18:00:00');
        $e = $this->presenceEmployee('Manu');
        $body = ['employee_id' => $e->id, 'date' => '2026-11-24', 'clock_in' => '2026-11-24 10:00', 'clock_out' => '2026-11-24 14:00'];
        $this->api()->postJson('/api/workforce/time-entries', $body)->assertStatus(422); // no reason
        $id = $this->api()->postJson('/api/workforce/time-entries', $body + ['reason' => 'Badge oublié, vu par le chef'])->assertCreated()->json('id');
        $t = TimeEntry::find($id);
        $this->assertSame(['2026-11-24 09:00:00', '2026-11-24 13:00:00'], [$t->clock_in->utc()->format('Y-m-d H:i:s'), $t->clock_out->utc()->format('Y-m-d H:i:s')], '10:00 Paris = 09:00 UTC (was stored 10:00 UTC)');
        $this->assertSame([$this->owner->id, 'Badge oublié, vu par le chef'], [$t->metadata['recorded_by'], $t->metadata['reason']]);
        $this->assertDatabaseHas('company_audit_logs', ['action' => 'time_entry.manual_recorded', 'target_id' => (string) $id]);

        TimesheetPeriod::withoutGlobalScopes()->create(['company_id' => $this->co->id, 'employee_id' => $e->id, 'period_start' => '2026-11-16', 'period_end' => '2026-11-22', 'status' => 'locked']);
        $this->api()->postJson('/api/workforce/time-entries', ['employee_id' => $e->id, 'date' => '2026-11-20', 'clock_in' => '2026-11-20 08:00', 'clock_out' => '2026-11-20 12:00', 'reason' => 'Après verrouillage'])
            ->assertStatus(422)->assertJsonFragment(['message' => __('time.manual_locked')]);
    }

    public function test_nobody_records_paid_time_for_himself_except_the_owner(): void
    {
        $this->presenceCompany();
        Carbon::setTestNow('2026-11-26 18:00:00');
        $boss = \App\Core\Models\User::factory()->create();
        $role = \App\Company\RBAC\CompanyRole::create(['company_id' => $this->co->id, 'key' => 'chef', 'name' => 'Chef', 'is_system' => false, 'is_administrative' => true]);
        $role->permissions()->sync(\App\Company\RBAC\CompanyPermission::whereIn('key', ['workforce.view', 'workforce.time_manage', 'workforce.timesheet_view'])->pluck('id'));
        $this->co->memberships()->create(['user_id' => $boss->id, 'role' => 'member', 'company_role_id' => $role->id]);
        $self = $this->presenceEmployee('Chef', null, true, $boss);
        $this->actingAs($boss)->withHeaders(['X-Company-Id' => $this->co->id])->postJson('/api/workforce/time-entries',
            ['employee_id' => $self->id, 'date' => '2026-11-24', 'clock_in' => '2026-11-24 06:00', 'clock_out' => '2026-11-24 07:00', 'reason' => 'Heure en plus pour moi'])
            ->assertStatus(422)->assertJsonFragment(['message' => __('time.manual_not_self')]);
    }

    public function test_a_timesheet_is_approved_only_after_its_period_and_never_over_unqualified_lateness(): void
    {
        $this->presenceCompany();
        $e = $this->presenceEmployee('Feuille');
        foreach (['2026-11-23', '2026-11-24', '2026-11-25', '2026-11-26', '2026-11-27'] as $d) {
            $this->presenceShift($e, $d, '08:00', '16:00');
        }
        Carbon::setTestNow('2026-11-26 18:00:00'); // Thursday : Friday the 27th is still planned
        foreach (['2026-11-23', '2026-11-24', '2026-11-25', '2026-11-26'] as $d) {
            $this->presencePunch($e, $d, "$d 07:00:00", "$d 15:00:00");
        }
        $ts = app(GenerateTimesheetUseCase::class)->execute($this->co->id, $e->id, '2026-11-23', '2026-11-29');
        app(SubmitTimesheetUseCase::class)->execute($ts, $this->owner->id);
        try {
            app(ApproveTimesheetUseCase::class)->execute($ts->fresh(), $this->owner->id);
            $this->fail('approved with Friday still planned');
        } catch (\DomainException $x) {
            $this->assertStringContainsString('27', $x->getMessage());
        }

        // the week is over ; a colleague arrived two hours late on Friday and nobody qualified it
        $f = $this->presenceEmployee('Retard');
        foreach (['2026-11-23', '2026-11-24', '2026-11-25', '2026-11-26', '2026-11-27'] as $d) {
            $this->presenceShift($f, $d, '08:00', '16:00');
            $this->presencePunch($f, $d, $d === '2026-11-27' ? "$d 09:00:00" : "$d 07:00:00", "$d 15:00:00");
        }
        Carbon::setTestNow('2026-11-30 09:00:00');
        $ts = app(GenerateTimesheetUseCase::class)->execute($this->co->id, $f->id, '2026-11-23', '2026-11-29');
        app(SubmitTimesheetUseCase::class)->execute($ts, $this->owner->id);
        $this->expectException(\App\Modules\Workforce\Presence\TimesheetBlockedByPresence::class);
        app(ApproveTimesheetUseCase::class)->execute($ts->fresh(), $this->owner->id);
    }
}
