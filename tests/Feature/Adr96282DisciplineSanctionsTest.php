<?php

namespace Tests\Feature;

use App\Company\RBAC\CompanyPermission;
use App\Company\RBAC\CompanyRole;
use App\Core\Markets\MarketRuleSet;
use App\Core\Markets\PublicHolidays;
use App\Core\Models\User;
use App\Core\Workforce\Employee;
use App\Modules\Workforce\Discipline\DisciplineCase;
use App\Modules\Workforce\Discipline\DisciplineFact;
use App\Modules\Workforce\Discipline\DisciplineProcedureDelays;
use App\Modules\Workforce\Discipline\DisciplineSanction;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\BuildsPresenceCompany;
use Tests\TestCase;

/**
 * ADR-962.82 (D5b1) — from a prepared case to a notified sanction : the procedure delays rule (no minimum ≠ unknown,
 * working days on the Market calendar, calendar months), the checks before pronouncing on validated rules only (a
 * missing indispensable check blocks), four-eyes (a distinct validator, a change voids the approval), facts sanctioned at
 * pronouncement, never twice, the notification (admitted mode, letter, proofs, receipt), the antecedents, what the
 * employee sees (never drafts nor internal grounds). Nothing on pay, time or contract.
 */
class Adr96282DisciplineSanctionsTest extends TestCase
{
    use BuildsPresenceCompany, RefreshDatabase;

    private User $hr;

    private User $hr2;

    private User $salU;

    private User $mgr;

    private Employee $sal;

    private const CATALOG = ['sanctions' => [
        ['code' => 'written_warning', 'kind' => 'sanction', 'name' => 'Avertissement', 'gravity' => 1, 'interview' => 'optional', 'notification_modes' => ['hand_delivery_receipt', 'registered_mail']],
        ['code' => 'blame', 'kind' => 'sanction', 'name' => 'Blâme', 'gravity' => 2, 'interview' => 'optional', 'notification_modes' => ['hand_delivery_receipt', 'registered_mail']],
        ['code' => 'suspension', 'kind' => 'sanction', 'name' => 'Mise à pied disciplinaire', 'gravity' => 3, 'interview' => 'required', 'notification_modes' => ['registered_mail']],
    ]];

    private const DELAYS = ['interview_after_convocation' => null, 'pronounce_min_after_interview' => ['value' => 2, 'unit' => 'working_day', 'basis' => 'ouvrables'],
        'pronounce_max_after_interview' => ['value' => 1, 'unit' => 'month'], 'antecedent_invocable' => ['value' => 3, 'unit' => 'year']];

    protected function setUp(): void
    {
        parent::setUp();
        PublicHolidays::flush();
        Carbon::setTestNow('2026-12-15 10:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        PublicHolidays::flush();
        parent::tearDown();
    }

    private function api(User $u)
    {
        return $this->actingAs($u)->withHeaders(['X-Company-Id' => $this->co->id, 'Accept' => 'application/json']);
    }

    private function role(string $key, array $perms, bool $admin = false): CompanyRole
    {
        $r = CompanyRole::create(['company_id' => $this->co->id, 'key' => $key, 'name' => $key, 'is_administrative' => $admin]);
        $r->syncPermissionsSafe(CompanyPermission::whereIn('key', $perms)->pluck('id')->all());

        return $r;
    }

    private function scene(bool $fourEyes = false): void
    {
        Storage::fake('local');
        Storage::fake('quarantine');
        config(['documents.scanner.driver' => 'simulated']);
        $this->presenceCompany();
        \App\Core\Jobdomains\Jobdomain::where('key', 'logistique')->update(['default_modules' => ['workforce', 'workforce_planning', 'workforce_incidents', 'workforce_discipline']]);
        foreach (['workforce_incidents', 'workforce_discipline'] as $m) {
            \App\Core\Modules\CompanyModuleActivationReason::firstOrCreate(['company_id' => $this->co->id, 'module_key' => $m], ['reason' => \App\Core\Modules\CompanyModuleActivationReason::REASON_DIRECT]);
        }
        $all = ['workforce.view', 'workforce_incidents.declare', 'workforce_incidents.review', 'workforce_incidents.view', 'workforce_discipline.facts_review',
            'workforce_discipline.view', 'workforce_discipline.open', 'workforce_discipline.decide', 'workforce_discipline.notify', 'workforce_discipline.settings'];
        $rh = $this->role('rh', $all, true);
        $this->hr = User::factory()->create();
        $this->co->memberships()->create(['user_id' => $this->hr->id, 'role' => 'user', 'company_role_id' => $rh->id]);
        $this->presenceEmployee('RH', null, true, $this->hr);
        $this->hr2 = User::factory()->create();
        $this->co->memberships()->create(['user_id' => $this->hr2->id, 'role' => 'user', 'company_role_id' => $rh->id]);
        $this->presenceEmployee('RH2', null, true, $this->hr2);
        $this->mgr = User::factory()->create(); // conducts cases, decides nothing
        $this->co->memberships()->create(['user_id' => $this->mgr->id, 'role' => 'user', 'company_role_id' => $this->role('conduct', ['workforce.view', 'workforce_discipline.view', 'workforce_discipline.open'], true)->id]);
        $this->presenceEmployee('Conduite', null, true, $this->mgr);
        $this->salU = User::factory()->create();
        $this->co->memberships()->create(['user_id' => $this->salU->id, 'role' => 'user', 'company_role_id' => $this->role('staff', [])->id]);
        $this->sal = $this->presenceEmployee('Sal', null, true, $this->salU);
        $this->rule('discipline_sanctions', self::CATALOG);
        $this->api($this->hr)->putJson('/api/workforce/discipline/settings', ['four_eyes' => $fourEyes, 'scale' => [
            ['code' => 'written_warning', 'enabled' => true], ['code' => 'blame', 'label' => 'Blâme écrit', 'enabled' => true], ['code' => 'suspension', 'enabled' => true]]])->assertOk();
    }

    private function rule(string $key, array $value): void
    {
        MarketRuleSet::create(['market_key' => 'FR', 'domain' => 'workforce', 'source' => 'law', 'rule_key' => $key, 'value' => $value,
            'effective_from' => '2020-01-01', 'review_status' => 'validated', 'reviewed_value' => $value]);
    }

    private function holidays(array $extra = []): void
    {
        foreach (['2026-01-01' => 'Jour de l\'an', '2026-12-25' => 'Noël', '2027-01-01' => 'Jour de l\'an'] + $extra as $d => $n) {
            DB::table('market_public_holidays')->insert(['market_key' => 'FR', 'date' => $d, 'name' => $n, 'scope' => 'national', 'created_at' => now(), 'updated_at' => now()]);
        }
        PublicHolidays::flush();
    }

    private function caseWith(string $path, ?string $planned): int
    {
        $id = $this->api($this->hr)->post('/api/workforce/work-incidents', ['employee_id' => $this->sal->id, 'category' => 'safety', 'occurred_on' => '2026-12-01',
            'known_on' => '2026-12-02', 'title' => 'Casque absent', 'description' => 'Vu par le chef.', 'employee_summary' => 'Casque non porté le 1er décembre.'])->assertCreated()->json('incident.id');
        $this->api($this->hr)->postJson("/api/workforce/work-incidents/{$id}/qualify", ['outcome' => 'established', 'reason' => 'Établi'])->assertOk();
        $fact = DisciplineFact::where('source_type', 'work_incident')->where('source_id', $id)->sole();

        return $this->api($this->hr)->postJson('/api/workforce/discipline-cases', ['employee_id' => $this->sal->id, 'fact_ids' => [$fact->id], 'path' => $path,
            'planned_sanction' => $planned, 'summary' => 'Sécurité.'])->assertCreated()->json('case.id');
    }

    private function letter(): UploadedFile
    {
        return UploadedFile::fake()->create('avertissement.pdf', 20, 'application/pdf');
    }

    public function test_the_delays_rule_and_its_calendar(): void
    {
        $v = new DisciplineProcedureDelays;
        $v->validate(self::DELAYS); // null minimum = « none », accepted
        foreach ([array_diff_key(self::DELAYS, ['antecedent_invocable' => 1]), ['pronounce_min_after_interview' => ['value' => 2, 'unit' => 'day', 'basis' => 'ouvrables']] + self::DELAYS] as $bad) {
            try {
                $v->validate($bad);
                $this->fail('invalid delays accepted');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->presenceCompany();
        $this->assertNull(DisciplineProcedureDelays::earliest('2026-12-07', 2, 'FR'), 'no calendar : unavailable, never guessed');
        $this->holidays(['2026-12-08' => 'Férié fictif']);
        // Monday 7 : Tuesday 8 is a holiday → Wednesday 9 (1), Thursday 10 (2) → Friday 11 at the earliest
        $this->assertSame('2026-12-11', DisciplineProcedureDelays::earliest('2026-12-07', 2, 'FR'));
        // Friday 11 : Saturday 12 counts (ouvrable), Sunday no, Monday 14 (2) → Tuesday 15
        $this->assertSame('2026-12-15', DisciplineProcedureDelays::earliest('2026-12-11', 2, 'FR'));
        $this->assertSame('2027-02-28', DisciplineProcedureDelays::add('2027-01-31', ['value' => 1, 'unit' => 'month']), 'calendar month, end of month kept');
    }

    public function test_simplified_path_pronounced_and_notified_together(): void
    {
        $this->scene();
        $id = $this->caseWith('simplified', 'written_warning');
        $this->api($this->hr)->postJson("/api/workforce/discipline-cases/{$id}/pronounce", ['pronounced_on' => '2026-12-15'])->assertStatus(422); // no decision, no notification
        $this->api($this->mgr)->postJson("/api/workforce/discipline-cases/{$id}/decide", ['sanction' => 'written_warning', 'decision_text' => 'x'])->assertForbidden();
        $this->api($this->hr)->postJson("/api/workforce/discipline-cases/{$id}/decide", ['sanction' => 'suspension', 'decision_text' => 'x'])->assertStatus(422); // not supported
        $this->api($this->hr)->postJson("/api/workforce/discipline-cases/{$id}/decide", ['sanction' => 'written_warning', 'decision_text' => 'Avertissement pour manquement à la sécurité.'])->assertOk();

        // prescription not validated : an indispensable check is missing → blocked, said
        $show = $this->api($this->hr)->getJson("/api/workforce/discipline-cases/{$id}")->assertOk();
        $this->assertSame(['prescription_unavailable'], $show->json('case.readiness.blocking'));
        $body = ['pronounced_on' => '2026-12-15', 'mode' => 'hand_delivery_receipt', 'sent_on' => '2026-12-15'];
        $this->api($this->hr)->post("/api/workforce/discipline-cases/{$id}/pronounce", $body + ['letter' => $this->letter()])->assertStatus(422);
        $this->assertSame(0, DisciplineSanction::count());
        $this->assertSame([], Storage::disk('local')->allFiles('discipline'), 'a refused pronouncement leaves no file');

        $this->rule('discipline_prescription', ['value' => 2, 'unit' => 'month']);
        $this->api($this->hr)->post("/api/workforce/discipline-cases/{$id}/pronounce", $body)->assertStatus(422)->assertJsonValidationErrors('letter');
        $this->api($this->hr)->post("/api/workforce/discipline-cases/{$id}/pronounce", $body + ['letter' => $this->letter()])->assertOk();
        $s = DisciplineSanction::sole();
        $this->assertSame(['notified', 'written_warning', '2026-12-15', 'hand_delivery_receipt'], [$s->status, $s->code, $s->notified_on->toDateString(), $s->notification_mode]);
        $this->assertNotNull($s->regulatory['catalog_version_id']);
        $this->assertSame(['sanctioned', $s->id], [DisciplineFact::sole()->state, (int) DisciplineFact::sole()->sanction_id]);
        $this->assertSame('pronounced', DisciplineCase::find($id)->status);
        // never twice
        $this->api($this->hr)->post("/api/workforce/discipline-cases/{$id}/pronounce", $body + ['letter' => $this->letter()])->assertStatus(409);
        $this->api($this->hr)->post("/api/workforce/discipline-cases/{$id}/notify", ['mode' => 'registered_mail', 'sent_on' => '2026-12-15', 'letter' => $this->letter()])->assertStatus(409);

        // the employee : the notified sanction and its letter ; never the internal decision text
        $mine = $this->api($this->salU)->getJson('/api/workforce/me/work-incidents')->assertOk();
        $this->assertSame('Avertissement', $mine->json('sanctions.0.label'));
        $this->assertStringNotContainsString('manquement à la sécurité', json_encode($mine->json()));
        $this->api($this->salU)->get('/api/workforce/me/discipline-sanctions/'.$s->id.'/letter')->assertOk();
        $this->api($this->hr2)->get('/api/workforce/me/discipline-sanctions/'.$s->id.'/letter')->assertNotFound(); // not his
        $this->assertSame('active', $this->sal->fresh()->status);

        // receipt : once, never before the sending
        $this->api($this->hr)->post("/api/workforce/discipline-cases/{$id}/receipt", ['received_on' => '2026-12-14'])->assertStatus(422);
        $this->api($this->hr)->post("/api/workforce/discipline-cases/{$id}/receipt", ['received_on' => '2026-12-15'])->assertOk();
        $this->api($this->hr)->post("/api/workforce/discipline-cases/{$id}/receipt", ['received_on' => '2026-12-15'])->assertStatus(409);

        // the antecedent of a next case
        $next = $this->caseWith('simplified', 'blame');
        $ante = $this->api($this->hr)->getJson("/api/workforce/discipline-cases/{$next}")->json('case.antecedents');
        $this->assertSame(['Avertissement', null], [$ante[0]['label'], $ante[0]['invocable']], 'no validated delays rule : invocability not certified');
        $this->rule('discipline_procedure_delays', self::DELAYS);
        $this->assertTrue($this->api($this->hr)->getJson("/api/workforce/discipline-cases/{$next}")->json('case.antecedents.0.invocable'));
    }

    public function test_interview_path_delays_and_four_eyes(): void
    {
        $this->scene(fourEyes: true);
        $this->rule('discipline_prescription', ['value' => 2, 'unit' => 'month']);
        $id = $this->caseWith('interview', 'blame');
        $this->api($this->hr)->postJson("/api/workforce/discipline-cases/{$id}/convoke", ['sent_on' => '2026-12-03', 'mode' => 'registered_mail', 'interview_on' => '2026-12-11'])->assertOk();
        $this->api($this->hr)->postJson("/api/workforce/discipline-cases/{$id}/decide", ['sanction' => 'blame', 'decision_text' => 'x'])->assertStatus(409); // interview not held
        $this->api($this->hr)->postJson("/api/workforce/discipline-cases/{$id}/interview", ['held_on' => '2026-12-11', 'report' => 'Le salarié reconnaît.'])->assertOk();
        $this->api($this->hr)->postJson("/api/workforce/discipline-cases/{$id}/decide", ['sanction' => 'blame', 'decision_text' => 'Blâme : récidive.'])->assertOk();

        $blocking = fn () => $this->api($this->hr)->getJson("/api/workforce/discipline-cases/{$id}")->json('case.readiness.blocking');
        $this->assertEqualsCanonicalizing(['approval_missing', 'delays_unavailable'], $blocking());
        $this->rule('discipline_procedure_delays', self::DELAYS);
        $this->assertEqualsCanonicalizing(['approval_missing', 'calendar_unavailable'], $blocking());
        $this->holidays();

        // four eyes : never the author, a change voids the approval
        $v = DisciplineCase::find($id)->decision_version;
        $this->api($this->hr)->postJson("/api/workforce/discipline-cases/{$id}/approve", ['decision_version' => $v])->assertStatus(409);
        $this->api($this->hr2)->postJson("/api/workforce/discipline-cases/{$id}/approve", ['decision_version' => $v + 1])->assertStatus(409);
        $this->api($this->hr2)->postJson("/api/workforce/discipline-cases/{$id}/approve", ['decision_version' => $v])->assertOk();
        // Friday 11 : Saturday 12 (1), Monday 14 (2) → Tuesday 15 at the earliest
        Carbon::setTestNow('2026-12-14 10:00:00');
        $this->assertSame(['too_early'], $blocking());
        Carbon::setTestNow('2026-12-15 10:00:00');
        $this->assertSame([], $blocking());
        $this->api($this->hr)->postJson("/api/workforce/discipline-cases/{$id}/decide", ['sanction' => 'blame', 'decision_text' => 'Blâme : récidive avérée.'])->assertOk();
        $this->assertSame(['approval_missing'], $blocking(), 'the approved version changed');
        $this->api($this->hr2)->postJson("/api/workforce/discipline-cases/{$id}/approve", ['decision_version' => $v + 1])->assertOk();

        // a contestation opened on a reserved fact suspends the pronouncement
        $fact = DisciplineFact::sole();
        $this->api($this->salU)->postJson("/api/workforce/me/discipline-facts/{$fact->id}/contest", ['reason' => 'Ce n\'était pas moi.'])->assertOk();
        $this->assertSame(['facts_to_treat'], $blocking());
        $this->api($this->hr)->postJson("/api/workforce/discipline-facts/{$fact->id}/resolve-contest", ['upheld' => false, 'resolution' => 'Vidéo vérifiée.'])->assertOk();
        $this->assertSame([], $blocking());

        // pronounced (interview path : the notification apart) ; mode admitted ; then notified
        $this->api($this->hr)->postJson("/api/workforce/discipline-cases/{$id}/pronounce", ['pronounced_on' => '2026-12-15'])->assertOk();
        $this->assertSame('sanctioned', $fact->fresh()->state);
        $this->api($this->mgr)->post("/api/workforce/discipline-cases/{$id}/notify", ['mode' => 'registered_mail', 'sent_on' => '2026-12-15', 'letter' => $this->letter()])->assertForbidden();
        $this->api($this->hr)->post("/api/workforce/discipline-cases/{$id}/notify", ['mode' => 'registered_mail', 'sent_on' => '2026-12-14', 'letter' => $this->letter()])->assertStatus(422); // before the pronouncement
        $this->api($this->hr)->post("/api/workforce/discipline-cases/{$id}/notify", ['mode' => 'registered_mail', 'sent_on' => '2026-12-15', 'letter' => $this->letter(),
            'send_proof' => UploadedFile::fake()->create('depot.pdf', 5, 'application/pdf')])->assertOk();
        $this->assertSame(['letter', 'send_proof'], DB::table('workforce_discipline_case_documents')->where('case_id', $id)->orderBy('id')->pluck('kind')->all());
        $mine = $this->api($this->salU)->getJson('/api/workforce/me/work-incidents')->assertOk();
        $this->assertSame(['2026-12-03', '2026-12-11'], [$mine->json('convocations.0.sent_on'), $mine->json('convocations.0.interview_on')]);
        $this->assertSame('Blâme écrit', $mine->json('sanctions.0.label'));
    }

    public function test_too_late_after_the_interview(): void
    {
        $this->scene();
        $this->rule('discipline_prescription', ['value' => 2, 'unit' => 'month']);
        $this->rule('discipline_procedure_delays', self::DELAYS);
        $this->holidays();
        Carbon::setTestNow('2026-12-04 10:00:00');
        $id = $this->caseWith('interview', 'blame');
        $this->api($this->hr)->postJson("/api/workforce/discipline-cases/{$id}/convoke", ['sent_on' => '2026-12-03', 'mode' => 'registered_mail', 'interview_on' => '2026-12-04'])->assertOk();
        $this->api($this->hr)->postJson("/api/workforce/discipline-cases/{$id}/interview", ['held_on' => '2026-12-04', 'report' => 'Tenu.'])->assertOk();
        $this->api($this->hr)->postJson("/api/workforce/discipline-cases/{$id}/decide", ['sanction' => 'blame', 'decision_text' => 'Blâme.'])->assertOk();
        Carbon::setTestNow('2027-01-05 10:00:00'); // more than a calendar month after the day fixed for the interview
        $r = $this->api($this->hr)->getJson("/api/workforce/discipline-cases/{$id}")->json('case.readiness');
        $this->assertSame(['too_late'], $r['blocking']);
        $this->assertSame('2027-01-04', $r['latest']);
        $this->api($this->hr)->postJson("/api/workforce/discipline-cases/{$id}/pronounce", ['pronounced_on' => '2027-01-05'])->assertStatus(422);
        $this->assertSame(0, DisciplineSanction::count());
    }
}
