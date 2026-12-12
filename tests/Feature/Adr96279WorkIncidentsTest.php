<?php

namespace Tests\Feature;

use App\Company\RBAC\CompanyPermission;
use App\Company\RBAC\CompanyRole;
use App\Core\Models\User;
use App\Core\Workforce\Employee;
use App\Core\Workforce\LeaveRequest;
use App\Core\Workforce\TimeEntry;
use App\Modules\Workforce\Discipline\DisciplineFact;
use App\Modules\Workforce\Discipline\DisciplineFactEvent;
use App\Modules\Workforce\Discipline\DisciplineFactRegistry;
use App\Modules\Workforce\Discipline\WorkIncident;
use App\Modules\Workforce\Presence\PresenceIncident;
use App\Modules\Workforce\Presence\PresenceIncidentDetector;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Support\BuildsPresenceCompany;
use Tests\TestCase;

/**
 * ADR-962.79 (D4) — professional incidents and the disciplinary facts registry : perimeters (declarer on his reports,
 * reviewer / file company-wide, never oneself), the employee told and heard (never witnesses nor confidential pieces),
 * human qualification, a projection registry (no backfill, never erased, contestation as an independent dimension),
 * the regulatory reading only from a validated Market rule (calendar units), nothing on pay or contract.
 */
class Adr96279WorkIncidentsTest extends TestCase
{
    use BuildsPresenceCompany, RefreshDatabase;

    private User $mgr;

    private User $salU;

    private User $hr;

    private Employee $sal;

    private Employee $other;

    private function api(User $u)
    {
        return $this->actingAs($u)->withHeaders(['X-Company-Id' => $this->co->id]);
    }

    private function role(string $key, array $perms, bool $admin = false): CompanyRole
    {
        $r = CompanyRole::create(['company_id' => $this->co->id, 'key' => $key, 'name' => $key, 'is_administrative' => $admin]);
        $r->syncPermissionsSafe(CompanyPermission::whereIn('key', $perms)->pluck('id')->all());

        return $r;
    }

    private function scene(): void
    {
        Storage::fake('local');
        Storage::fake('quarantine');
        config(['documents.scanner.driver' => 'simulated']);
        $this->presenceCompany();
        \App\Core\Jobdomains\Jobdomain::where('key', 'logistique')->update(['default_modules' => ['workforce', 'workforce_planning', 'workforce_incidents', 'workforce_discipline']]);
        foreach (['workforce_incidents', 'workforce_discipline'] as $m) { // ADR-962.80 — two add-on modules (entitled through the job domain here)
            \App\Core\Modules\CompanyModuleActivationReason::firstOrCreate(['company_id' => $this->co->id, 'module_key' => $m], ['reason' => \App\Core\Modules\CompanyModuleActivationReason::REASON_DIRECT]);
        }
        $this->mgr = User::factory()->create();
        $this->co->memberships()->create(['user_id' => $this->mgr->id, 'role' => 'user', 'company_role_id' => $this->role('chef', ['workforce.view', 'workforce_incidents.declare'])->id]);
        $boss = $this->presenceEmployee('Chef', null, true, $this->mgr);
        $this->salU = User::factory()->create();
        $this->co->memberships()->create(['user_id' => $this->salU->id, 'role' => 'user', 'company_role_id' => $this->role('staff', [])->id]);
        $this->sal = $this->presenceEmployee('Sal', $boss->id, true, $this->salU);
        $this->other = $this->presenceEmployee('Hors');
        $this->hr = User::factory()->create();
        $this->co->memberships()->create(['user_id' => $this->hr->id, 'role' => 'user', 'company_role_id' => $this->role('rh',
            ['workforce.view', 'workforce_incidents.declare', 'workforce_incidents.review', 'workforce_incidents.view', 'workforce_discipline.facts_review', 'workforce_discipline.view'], true)->id]);
        $this->presenceEmployee('RH', null, true, $this->hr);
    }

    private function declare(User $as, int $employeeId, array $extra = [])
    {
        return $this->api($as)->post('/api/workforce/work-incidents', array_merge(['employee_id' => $employeeId, 'category' => 'safety',
            'occurred_on' => '2026-11-20', 'known_on' => '2026-11-21', 'title' => 'Chariot sans ceinture', 'description' => 'Vu par le chef de quai, deuxième fois.',
            'employee_summary' => 'Conduite du chariot sans ceinture le 20 novembre.', 'witnesses' => ['Paul Témoin']], $extra), ['Accept' => 'application/json']);
    }

    public function test_perimeters_of_declaration_and_reading(): void
    {
        $this->scene();
        $this->declare($this->mgr, $this->other->id)->assertForbidden(); // not his report
        $this->declare($this->salU, $this->sal->id)->assertForbidden(); // no right ; and never oneself
        $this->declare($this->mgr, $this->sal->id, ['known_on' => '2026-11-19'])->assertStatus(422)->assertJsonValidationErrors('known_on'); // known before the facts
        $id = $this->declare($this->mgr, $this->sal->id)->assertCreated()->json('incident.id');
        $hrId = $this->declare($this->hr, $this->other->id, ['category' => 'conduct'])->assertCreated()->json('incident.id'); // HR : anyone

        // the declarer sees what HE declared only ; never the registry
        $list = $this->api($this->mgr)->getJson("/api/workforce/work-incidents?employee_id={$this->sal->id}")->assertOk();
        $this->assertSame([$id], array_column($list->json('incidents'), 'id'));
        $this->assertSame([], $list->json('facts'));
        $this->api($this->mgr)->getJson("/api/workforce/work-incidents?employee_id={$this->other->id}")->assertForbidden();
        $this->api($this->mgr)->getJson("/api/workforce/work-incidents/{$hrId}")->assertNotFound();
        // the file : everything
        $this->assertSame([$id], array_column($this->api($this->hr)->getJson("/api/workforce/work-incidents?employee_id={$this->sal->id}")->assertOk()->json('incidents'), 'id'));
        // multi-tenant : another company's id is not found
        $this->api($this->hr)->withHeaders(['X-Company-Id' => $this->co->id])->getJson('/api/workforce/work-incidents/999999')->assertNotFound();
    }

    public function test_the_employee_is_told_answers_and_never_sees_third_parties_or_confidential_pieces(): void
    {
        $this->scene();
        $id = $this->declare($this->hr, $this->sal->id, ['documents' => [
            ['file' => UploadedFile::fake()->create('rapport-interne.pdf', 10, 'application/pdf'), 'communicable' => false],
            ['file' => UploadedFile::fake()->create('photo.png', 10, 'image/png'), 'communicable' => true],
        ]])->assertCreated()->json('incident.id');
        $mine = $this->api($this->salU)->getJson('/api/workforce/me/work-incidents')->assertOk()->json('incidents.0');
        $this->assertSame([$id, 'Conduite du chariot sans ceinture le 20 novembre.'], [$mine['id'], $mine['employee_summary']]);
        $this->assertArrayNotHasKey('witnesses', $mine);
        $this->assertArrayNotHasKey('description', $mine);
        $this->assertSame(['photo.png'], array_column($mine['documents'], 'name'), 'only the communicable employer piece');
        $docs = WorkIncident::find($id)->documents()->get()->keyBy('name');
        $this->api($this->salU)->get("/api/workforce/me/work-incidents/{$id}/documents/{$docs['rapport-interne.pdf']->id}")->assertNotFound();
        $this->api($this->salU)->get("/api/workforce/me/work-incidents/{$id}/documents/{$docs['photo.png']->id}")->assertOk();

        $this->api($this->salU)->post("/api/workforce/me/work-incidents/{$id}/observations", ['text' => 'Ceinture cassée, signalée la veille.',
            'documents' => [['file' => UploadedFile::fake()->create('signalement.pdf', 10, 'application/pdf')]]], ['Accept' => 'application/json'])->assertOk();
        $detail = $this->api($this->hr)->getJson("/api/workforce/work-incidents/{$id}")->assertOk()->json('incident');
        $this->assertSame(1, $detail['observations_count']);
        $this->assertContains('Ceinture cassée, signalée la veille.', array_column($detail['events'], 'text'));
        $this->assertEqualsCanonicalizing(['rapport-interne.pdf', 'photo.png', 'signalement.pdf'], array_column($detail['documents'], 'name'));
        $this->assertSame(['Paul Témoin'], $detail['witnesses']);

        // an infected piece : refused, nothing recorded, no orphan file
        $before = count(Storage::disk('local')->allFiles());
        $eicar = UploadedFile::fake()->createWithContent('virus.pdf', \App\Core\Documents\Scanning\SimulatedScanner::EICAR);
        $this->api($this->salU)->post("/api/workforce/me/work-incidents/{$id}/observations", ['text' => 'x', 'documents' => [['file' => $eicar]]], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonValidationErrors('documents');
        $this->assertSame($before, count(Storage::disk('local')->allFiles()));
    }

    public function test_human_qualification_feeds_the_registry_never_erased(): void
    {
        $this->scene();
        $id = $this->declare($this->mgr, $this->sal->id)->json('incident.id');
        $this->api($this->mgr)->postJson("/api/workforce/work-incidents/{$id}/qualify", ['outcome' => 'established', 'reason' => 'x'])->assertForbidden(); // declarer ≠ reviewer
        $this->api($this->hr)->postJson("/api/workforce/work-incidents/{$id}/qualify", ['outcome' => 'established', 'reason' => ''])->assertStatus(422);
        $this->api($this->hr)->postJson("/api/workforce/work-incidents/{$id}/qualify", ['outcome' => 'established', 'reason' => 'Fait reconnu, consigne affichée.', 'expected_version' => 0])->assertOk();
        $this->api($this->hr)->postJson("/api/workforce/work-incidents/{$id}/qualify", ['outcome' => 'no_action', 'reason' => 'x'])->assertStatus(409); // already examined
        $fact = DisciplineFact::where('source_type', 'work_incident')->where('source_id', $id)->sole();
        $this->assertSame(['eligible', 'work_incident.safety', '2026-11-20', '2026-11-21', 'declared'], [$fact->state, $fact->nature, $fact->occurred_on->toDateString(), $fact->known_on->toDateString(), $fact->known_on_origin]);

        $nid = $this->declare($this->hr, $this->other->id)->json('incident.id');
        $this->api($this->hr)->postJson("/api/workforce/work-incidents/{$nid}/qualify", ['outcome' => 'no_action', 'reason' => 'Malentendu'])->assertOk();
        $this->assertSame(0, DisciplineFact::where('source_id', $nid)->where('source_type', 'work_incident')->count(), 'classed : never a fact');

        $this->api($this->hr)->postJson("/api/workforce/work-incidents/{$id}/cancel", ['reason' => 'Mauvaise personne'])->assertOk();
        $this->assertSame(['invalidated', 'source_cancelled'], [$fact->fresh()->state, $fact->fresh()->state_reason]);
        $this->assertSame(1, DisciplineFact::count() - 0, 'kept, never deleted');
        $this->assertSame(0, LeaveRequest::withoutGlobalScopes()->count() + TimeEntry::withoutGlobalScopes()->count(), 'nothing on pay, time or contract');
    }

    public function test_presence_unjustified_feeds_the_registry_and_nothing_historical(): void
    {
        $this->scene();
        $this->presenceShift($this->sal, '2026-11-23', '09:00', '17:00');
        $this->presenceShift($this->other, '2026-11-23', '09:00', '17:00');
        Carbon::setTestNow('2026-11-23 17:00:00');
        app(PresenceIncidentDetector::class)->runCompany($this->co, CarbonImmutable::parse('2026-11-23 17:00:00', 'UTC'), true, '2026-11-23');
        // an incident decided BEFORE the registry existed : simulated by a direct qualification — never backfilled
        $old = PresenceIncident::withoutGlobalScopes()->where('employee_id', $this->other->id)->sole();
        $old->forceFill(['status' => 'confirmed', 'qualification' => 'unjustified_absence', 'decided_at' => now()])->save();
        $this->assertSame(0, DisciplineFact::count());

        $id = PresenceIncident::withoutGlobalScopes()->where('employee_id', $this->sal->id)->value('id');
        $this->api($this->owner)->postJson("/api/workforce/planning/presence-incidents/{$id}/decide", ['qualification' => 'unjustified_absence', 'reason' => 'Aucune nouvelle'])->assertOk();
        $fact = DisciplineFact::sole();
        $this->assertSame(['presence_incident', $id, 'presence.presumed_absence.unjustified', 'eligible', 'detection'], [$fact->source_type, (int) $fact->source_id, $fact->nature, $fact->state, $fact->known_on_origin]);
        // a second projection never duplicates
        app(DisciplineFactRegistry::class)->fromPresenceIncident(PresenceIncident::withoutGlobalScopes()->find($id));
        $this->assertSame(1, DisciplineFact::count());
        // the fact vanished (punch recorded afterwards) : invalidated, kept
        PresenceIncident::withoutGlobalScopes()->whereKey($id)->update(['fact_active' => false]);
        app(DisciplineFactRegistry::class)->fromPresenceIncident(PresenceIncident::withoutGlobalScopes()->find($id));
        $this->assertSame(['invalidated', 'source_fact_vanished'], [$fact->fresh()->state, $fact->fresh()->state_reason]);
    }

    public function test_contestation_known_on_correction_and_regulatory_reading(): void
    {
        $this->scene();
        $id = $this->declare($this->hr, $this->sal->id)->json('incident.id');
        $this->api($this->hr)->postJson("/api/workforce/work-incidents/{$id}/qualify", ['outcome' => 'established', 'reason' => 'Établi'])->assertOk();
        $fact = DisciplineFact::sole();

        // no validated Market rule : « unavailable », said, never guessed
        $this->assertSame(['status' => 'unavailable'], $this->api($this->hr)->getJson("/api/workforce/work-incidents?employee_id={$this->sal->id}")->json('facts.0.regulatory'));
        \App\Core\Markets\MarketRuleSet::create(['market_key' => 'FR', 'domain' => 'workforce', 'source' => 'law', 'rule_key' => 'discipline_prescription', 'value' => ['value' => 2, 'unit' => 'month'],
            'effective_from' => '2026-01-01', 'review_status' => 'validated', 'reviewed_value' => ['value' => 2, 'unit' => 'month']]);
        $reg = DisciplineFactRegistry::regulatory($fact->fresh(), 'FR', '2026-12-01');
        $this->assertSame(['within', '2027-01-21'], [$reg['status'], $reg['deadline']], 'two CALENDAR months from known_on (never 60 days)');

        // known_on corrected : traced, never before the facts
        $this->api($this->hr)->postJson("/api/workforce/discipline-facts/{$fact->id}/known-on", ['known_on' => '2026-11-19', 'reason' => 'x'])->assertStatus(422);
        $this->api($this->hr)->postJson("/api/workforce/discipline-facts/{$fact->id}/known-on", ['known_on' => '2026-11-25', 'reason' => 'Rapport transmis le 25'])->assertOk();
        $this->assertSame(['2026-11-25', 'corrected'], [$fact->fresh()->known_on->toDateString(), $fact->fresh()->known_on_origin]);
        $this->assertSameJsonContent(['from' => '2026-11-21', 'to' => '2026-11-25', 'reason' => 'Rapport transmis le 25'], DisciplineFactEvent::where('event', 'known_on_corrected')->sole()->payload);

        // contestation : an independent dimension ; upheld → invalidated
        $this->api($this->mgr)->postJson("/api/workforce/me/discipline-facts/{$fact->id}/contest", ['reason' => 'x'])->assertNotFound(); // not his fact
        $this->api($this->salU)->postJson("/api/workforce/me/discipline-facts/{$fact->id}/contest", ['reason' => 'La ceinture était cassée.'])->assertOk();
        $this->api($this->salU)->postJson("/api/workforce/me/discipline-facts/{$fact->id}/contest", ['reason' => 'encore'])->assertStatus(409);
        $this->assertSame(['eligible', 'open'], [$fact->fresh()->state, $fact->fresh()->contest_status]);
        $this->api($this->mgr)->postJson("/api/workforce/discipline-facts/{$fact->id}/resolve-contest", ['upheld' => true, 'resolution' => 'x'])->assertForbidden();
        $this->api($this->hr)->postJson("/api/workforce/discipline-facts/{$fact->id}/resolve-contest", ['upheld' => true, 'resolution' => 'Signalement de la veille vérifié.'])->assertOk();
        $this->assertSame(['invalidated', 'upheld', 'contest_upheld'], [$fact->fresh()->state, $fact->fresh()->contest_status, $fact->fresh()->state_reason]);
    }

    /** ADR-962.80 — incidents work alone ; the registry is the Discipline module's, fed only while it is active */
    public function test_incidents_without_the_discipline_module(): void
    {
        $this->scene();
        \App\Core\Modules\CompanyModule::where('company_id', $this->co->id)->where('module_key', 'workforce_discipline')->update(['is_enabled_for_company' => false]);
        \App\Core\Modules\CompanyModuleActivationReason::where('company_id', $this->co->id)->where('module_key', 'workforce_discipline')->delete();
        $this->assertFalse(\App\Core\Modules\ModuleGate::isActive($this->co->fresh(), 'workforce_discipline'));

        $id = $this->declare($this->hr, $this->sal->id)->assertCreated()->json('incident.id');
        $this->api($this->hr)->postJson("/api/workforce/work-incidents/{$id}/qualify", ['outcome' => 'established', 'reason' => 'Établi'])->assertOk();
        $this->assertSame(0, DisciplineFact::count(), 'no Discipline : no fact recorded — and never later (no retroactivity)');
        $r = $this->api($this->hr)->getJson("/api/workforce/work-incidents?employee_id={$this->sal->id}")->assertOk();
        $this->assertSame([false, []], [$r->json('can.facts'), $r->json('facts')]);
        $this->assertSame([], $this->api($this->salU)->getJson('/api/workforce/me/work-incidents')->assertOk()->json('facts'));

        // activated afterwards : the incident established before does not become a fact
        \App\Core\Modules\CompanyModule::where('company_id', $this->co->id)->where('module_key', 'workforce_discipline')->update(['is_enabled_for_company' => true]);
        \App\Core\Modules\CompanyModuleActivationReason::firstOrCreate(['company_id' => $this->co->id, 'module_key' => 'workforce_discipline'], ['reason' => \App\Core\Modules\CompanyModuleActivationReason::REASON_DIRECT]);
        $this->assertSame(0, DisciplineFact::count());
    }

    public function test_a_reviewer_never_acts_on_his_own_file(): void
    {
        $this->scene();
        $hrEmployee = Employee::withoutGlobalScopes()->where('user_id', $this->hr->id)->sole();
        $this->declare($this->hr, $hrEmployee->id)->assertForbidden();
        $this->api($this->hr)->getJson("/api/workforce/work-incidents?employee_id={$hrEmployee->id}")->assertForbidden();
    }
}
