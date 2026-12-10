<?php

namespace Tests\Feature;

use App\Company\RBAC\CompanyPermission;
use App\Company\RBAC\CompanyRole;
use App\Core\Models\User;
use App\Core\Workforce\LeaveRequest;
use App\Core\Workforce\TimeEntry;
use App\Modules\Workforce\Presence\PresenceIncident;
use App\Modules\Workforce\Presence\PresenceIncidentDetector;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BuildsPresenceCompany;
use Tests\TestCase;

/**
 * P0 présence (P0-C) — resolution : the work box lists the incident, the manager asks, the employee justifies from his
 * portal (never touching a punch), the manager decides with a reason ; the decision records the punch or the absence
 * through the existing flows and is never overridden ; perimeters are enforced.
 */
class P0PresenceResolutionTest extends TestCase
{
    use BuildsPresenceCompany, RefreshDatabase;

    private User $mgr;

    private User $salU;

    private function api(User $u)
    {
        return $this->actingAs($u)->withHeaders(['X-Company-Id' => $this->co->id]);
    }

    private function scene(): array
    {
        $this->presenceCompany();
        $role = CompanyRole::create(['company_id' => $this->co->id, 'key' => 'chef', 'name' => 'Chef d\'équipe']);
        $role->syncPermissionsSafe(CompanyPermission::whereIn('key', ['workforce.view', 'workforce.timesheet_approve_team', 'workforce.planning_view'])->pluck('id')->all());
        $this->mgr = User::factory()->create();
        $this->co->memberships()->create(['user_id' => $this->mgr->id, 'role' => 'user', 'company_role_id' => $role->id]);
        $boss = $this->presenceEmployee('Chef', null, true, $this->mgr);
        $this->salU = User::factory()->create();
        $staff = CompanyRole::create(['company_id' => $this->co->id, 'key' => 'staff', 'name' => 'Salarié']); // no right : self-service only
        $this->co->memberships()->create(['user_id' => $this->salU->id, 'role' => 'user', 'company_role_id' => $staff->id]);
        $sal = $this->presenceEmployee('Sal', $boss->id, true, $this->salU);
        $other = $this->presenceEmployee('Hors', null); // not in the manager's team
        $this->presenceShift($sal, '2026-11-23', '09:00', '17:00');
        $this->presenceShift($other, '2026-11-23', '09:00', '17:00');
        Carbon::setTestNow('2026-11-23 17:00:00');
        app(PresenceIncidentDetector::class)->runCompany($this->co, CarbonImmutable::parse('2026-11-23 17:00:00', 'UTC'), true, '2026-11-23');

        return [$sal, $other];
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** ADR-962.74 (D1) — the employee file reads ONE person's incidents, every status, never beyond the time perimeter */
    public function test_employee_file_history_is_bounded_by_the_time_perimeter(): void
    {
        [$sal, $other] = $this->scene();
        $url = fn ($e) => "/api/workforce/planning/presence-incidents?employee_id={$e->id}&status=all&from=2026-01-01";
        $this->assertSame([$sal->id], collect($this->api($this->mgr)->getJson($url($sal))->assertOk()->json('incidents'))->pluck('employee.id')->unique()->values()->all());
        $this->assertSame([], $this->api($this->mgr)->getJson($url($other))->assertOk()->json('incidents'), 'outside the team : nothing');
        $boss = \App\Core\Workforce\Employee::withoutGlobalScopes()->where('user_id', $this->mgr->id)->first();
        $this->assertSame([], $this->api($this->mgr)->getJson($url($boss))->assertOk()->json('incidents'), 'never one\'s own incidents');
        $this->api($this->salU)->getJson($url($sal))->assertForbidden();
    }

    /** ADR-962.76 (D2) — an optional supporting document : scanned, kept privately, readable by the person and who may qualify */
    public function test_a_justification_may_carry_a_scanned_document(): void
    {
        \Illuminate\Support\Facades\Storage::fake('local');
        \Illuminate\Support\Facades\Storage::fake('quarantine');
        config(['documents.scanner.driver' => 'simulated']);
        [$sal, $other] = $this->scene();
        $id = PresenceIncident::withoutGlobalScopes()->where('employee_id', $sal->id)->value('id');
        $url = "/api/workforce/me/presence-incidents/{$id}/justify";
        $infected = \Illuminate\Http\UploadedFile::fake()->createWithContent('x.pdf', \App\Core\Documents\Scanning\SimulatedScanner::EICAR);
        $this->api($this->salU)->post($url, ['kind' => 'other', 'text' => 'Train supprimé', 'document' => $infected], ['Accept' => 'application/json'])->assertStatus(422)->assertJsonValidationErrors('document');
        $this->assertNull(PresenceIncident::withoutGlobalScopes()->find($id)->justified_at, 'nothing recorded when the document is refused');
        $this->assertSame([], \Illuminate\Support\Facades\Storage::disk('local')->allFiles());

        $ok = \Illuminate\Http\UploadedFile::fake()->create('attestation-sncf.pdf', 20, 'application/pdf');
        $this->api($this->salU)->post($url, ['kind' => 'other', 'text' => 'Train supprimé', 'document' => $ok], ['Accept' => 'application/json'])->assertOk()
            ->assertJsonPath('incident.justification_document.name', 'attestation-sncf.pdf')->assertJsonMissingPath('incident.justification_document.path');
        $this->api($this->salU)->get("/api/workforce/me/presence-incidents/{$id}/document")->assertOk();
        $this->api($this->mgr)->get("/api/workforce/planning/presence-incidents/{$id}/document")->assertOk(); // the team manager may qualify
        $otherId = PresenceIncident::withoutGlobalScopes()->where('employee_id', $other->id)->value('id');
        $this->api($this->mgr)->get("/api/workforce/planning/presence-incidents/{$otherId}/document")->assertNotFound(); // outside the perimeter
        $this->api($this->salU)->get("/api/workforce/planning/presence-incidents/{$id}/document")->assertForbidden(); // no time right
    }

    /** ADR-962.76 — no antivirus : refused and said ; a recording that fails after the scan leaves no orphan file */
    public function test_no_antivirus_is_refused_and_a_failed_recording_leaves_no_file(): void
    {
        \Illuminate\Support\Facades\Storage::fake('local');
        \Illuminate\Support\Facades\Storage::fake('quarantine');
        [$sal] = $this->scene();
        $id = PresenceIncident::withoutGlobalScopes()->where('employee_id', $sal->id)->value('id');
        $url = "/api/workforce/me/presence-incidents/{$id}/justify";
        $doc = fn () => \Illuminate\Http\UploadedFile::fake()->create('a.pdf', 10, 'application/pdf');

        config(['documents.scanner.driver' => 'none']);
        $this->api($this->salU)->post($url, ['kind' => 'other', 'text' => 'x', 'document' => $doc()], ['Accept' => 'application/json'])->assertStatus(422)->assertJsonValidationErrors('document');
        $this->assertNull(PresenceIncident::withoutGlobalScopes()->find($id)->justified_at);

        config(['documents.scanner.driver' => 'simulated']);
        PresenceIncident::withoutGlobalScopes()->whereKey($id)->update(['status' => PresenceIncident::STATUS_DISMISSED]); // closed meanwhile
        $this->api($this->salU)->post($url, ['kind' => 'other', 'text' => 'x', 'document' => $doc()], ['Accept' => 'application/json'])->assertStatus(422);
        $this->assertSame([], \Illuminate\Support\Facades\Storage::disk('local')->allFiles(), 'no orphan file');
    }

    public function test_forgotten_punch_justified_by_the_employee_then_decided(): void
    {
        [$sal, $other] = $this->scene();
        $inbox = $this->api($this->mgr)->getJson('/api/workforce/requests')->assertOk()->json('items');
        $mine = collect($inbox)->where('type', 'presence_incident');
        $this->assertSame([$sal->id], $mine->pluck('employee.id')->values()->all(), 'only the manager\'s team');
        $id = $mine->first()['id'];
        $this->assertSame('presumed_absence', $mine->first()['summary']['kind']);

        // outside the perimeter : invisible
        $otherId = PresenceIncident::withoutGlobalScopes()->where('employee_id', $other->id)->value('id');
        $this->api($this->mgr)->getJson("/api/workforce/planning/presence-incidents/{$otherId}")->assertNotFound();

        $this->api($this->mgr)->postJson("/api/workforce/planning/presence-incidents/{$id}/request-justification", ['message' => 'Que s\'est-il passé ?'])->assertOk()
            ->assertJsonPath('incident.status', 'awaiting_justification');

        // the employee sees why, and justifies a forgotten punch with the real times (workplace time)
        $my = $this->api($this->salU)->getJson('/api/workforce/me/presence-incidents')->assertOk()->json('incidents.0');
        $this->assertSame(['presumed_absence', true, '2026-11-23T09:00:00'], [$my['type'], $my['can_justify'], $my['start']]);
        $this->api($this->salU)->postJson("/api/workforce/me/presence-incidents/{$id}/justify", ['kind' => 'forgotten_punch', 'text' => 'Badgeuse en panne', 'clock_in' => '2026-11-23T09:02', 'clock_out' => '2026-11-23T17:00'])
            ->assertOk()->assertJsonPath('incident.status', 'awaiting_decision');
        // he cannot justify someone else's, nor decide
        $this->api($this->salU)->postJson("/api/workforce/me/presence-incidents/{$otherId}/justify", ['kind' => 'other', 'text' => 'x'])->assertNotFound();
        $this->api($this->salU)->postJson("/api/workforce/planning/presence-incidents/{$id}/decide", ['qualification' => 'forgotten_punch', 'reason' => 'x'])->assertForbidden();
        $this->assertSame(0, TimeEntry::withoutGlobalScopes()->where('employee_id', $sal->id)->count(), 'the justification never writes a punch');

        // the manager decides : the proposed times are recorded as a punch through the existing flow, the decision holds
        $this->api($this->mgr)->postJson("/api/workforce/planning/presence-incidents/{$id}/decide", ['qualification' => 'unknown', 'reason' => 'x'])->assertStatus(422);
        $this->api($this->mgr)->postJson("/api/workforce/planning/presence-incidents/{$id}/decide", ['qualification' => 'forgotten_punch', 'reason' => 'Panne confirmée par le chef de quai'])
            ->assertOk()->assertJsonPath('incident.status', 'confirmed');
        $entry = TimeEntry::withoutGlobalScopes()->where('employee_id', $sal->id)->sole();
        $this->assertSame(['2026-11-23 08:02:00', '2026-11-23 16:00:00', 'manual'], [$entry->clock_in->toDateTimeString(), $entry->clock_out->toDateTimeString(), $entry->source]);
        $this->assertSame('Panne confirmée par le chef de quai', $entry->metadata['reason']);
        $i = PresenceIncident::withoutGlobalScopes()->find($id);
        $this->assertSame(['confirmed', 'forgotten_punch', false], [$i->status, $i->qualification, $i->fact_active], 'the re-evaluation after the punch did not override the decision');
        $this->assertSame(['detected', 'justification_requested', 'justified', 'decided', 'fact_withdrawn'], array_values(array_diff($i->events()->pluck('event')->all(), ['manager_alerted', 'absence_alerted', 'escalated', 'employee_reminded'])));
        $this->assertSame(1, \App\Core\Notifications\NotificationEvent::where('recipient_id', $this->salU->id)->where('topic_key', 'workforce.request_decided')->count(), 'the employee receives the motivated decision');
        $this->api($this->mgr)->postJson("/api/workforce/planning/presence-incidents/{$id}/decide", ['qualification' => 'no_follow_up', 'reason' => 'x'])->assertStatus(422);
        $this->assertEmpty(collect($this->api($this->mgr)->getJson('/api/workforce/requests')->json('items'))->where('type', 'presence_incident')->all(), 'resolved : out of the box');
    }

    public function test_justified_absence_records_an_absence_without_counter_and_unjustified_is_only_a_qualification(): void
    {
        [$sal, $other] = $this->scene();
        $sick = \App\Core\Workforce\LeaveType::withoutCompanyScope()->create(['company_id' => $this->co->id, 'code' => 'sick_leave', 'name' => 'Maladie', 'accrual_mode' => 'none', 'is_paid' => true, 'requires_approval' => true, 'enabled' => true]);
        $cp = \App\Core\Workforce\LeaveType::withoutCompanyScope()->create(['company_id' => $this->co->id, 'code' => 'annual_leave', 'name' => 'CP', 'accrual_mode' => 'monthly', 'is_paid' => true, 'requires_approval' => true, 'enabled' => true]);
        $id = PresenceIncident::withoutGlobalScopes()->where('employee_id', $sal->id)->value('id');
        // recording an absence needs the leave approval right on top of time_manage
        $this->api($this->mgr)->postJson("/api/workforce/planning/presence-incidents/{$id}/decide", ['qualification' => 'justified_absence', 'reason' => 'Arrêt reçu', 'leave_type_id' => $sick->id])->assertForbidden();
        $this->api($this->owner)->postJson("/api/workforce/planning/presence-incidents/{$id}/decide", ['qualification' => 'justified_absence', 'reason' => 'Congé', 'leave_type_id' => $cp->id])
            ->assertStatus(422)->assertJsonValidationErrors('leave_type_id');
        $this->api($this->owner)->postJson("/api/workforce/planning/presence-incidents/{$id}/decide", ['qualification' => 'justified_absence', 'reason' => 'Arrêt de travail reçu', 'leave_type_id' => $sick->id])->assertOk();
        $leave = LeaveRequest::withoutGlobalScopes()->where('employee_id', $sal->id)->sole();
        $this->assertSame(['approved', $sick->id], [$leave->status, $leave->leave_type_id]);
        $this->assertSame([$leave->id, 'confirmed'], [PresenceIncident::withoutGlobalScopes()->find($id)->leave_request_id, PresenceIncident::withoutGlobalScopes()->find($id)->status]);

        $oid = PresenceIncident::withoutGlobalScopes()->where('employee_id', $other->id)->value('id');
        $this->api($this->owner)->postJson("/api/workforce/planning/presence-incidents/{$oid}/decide", ['qualification' => 'unjustified_absence', 'reason' => 'Aucune nouvelle, relances sans réponse'])->assertOk();
        $this->assertSame(0, LeaveRequest::withoutGlobalScopes()->where('employee_id', $other->id)->count(), 'no leave, no pay consequence derived');
        $this->assertSame('unjustified_absence', PresenceIncident::withoutGlobalScopes()->find($oid)->qualification);
    }

    public function test_real_coverage_counts_only_people_really_there_and_replacement_offered(): void
    {
        [$sal, $other] = $this->scene(); // both planned 09:00–17:00 on the 23rd, nobody came
        \App\Core\Workforce\CoverageRequirement::create(['company_id' => $this->co->id, 'date' => '2026-11-23', 'start_time' => '09:00', 'end_time' => '17:00', 'headcount' => 2, 'enabled' => true]);
        $row = \App\Modules\Workforce\ReadModels\CoverageReadModel::forRange($this->co->id, '2026-11-23', '2026-11-23')['requirements'][0];
        $this->assertSame([2, 0, 2], [$row['assigned'], $row['observed_assigned'], $row['observed_gap']], 'planned 2, really there 0');
        // the incident offers the replacement to who may publish the planning, even without any approved absence
        $id = PresenceIncident::withoutGlobalScopes()->where('employee_id', $sal->id)->value('id');
        $this->assertTrue($this->api($this->owner)->getJson("/api/workforce/planning/presence-incidents/{$id}")->assertOk()->json('incident.can.replace'));
        $shiftId = PresenceIncident::withoutGlobalScopes()->find($id)->shift_id;
        $this->api($this->owner)->getJson("/api/workforce/planning/shifts/{$shiftId}/replacement-candidates")->assertOk();
        // a future day has no observed coverage (nothing to observe yet)
        $future = \App\Modules\Workforce\ReadModels\CoverageReadModel::forRange($this->co->id, '2026-11-30', '2026-11-30')['daily']['2026-11-30'];
        $this->assertNull($future['observed_assigned']);
    }
}
