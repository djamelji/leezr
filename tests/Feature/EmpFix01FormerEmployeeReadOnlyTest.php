<?php

namespace Tests\Feature;

use App\Core\Workforce\Employee;
use App\Modules\Workforce\Discipline\DisciplineCaseDocument;
use App\Modules\Workforce\Discipline\DisciplineFact;
use Carbon\Carbon;
use Database\Seeders\DisciplineLetterTemplateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\Support\BuildsDisciplineScene;
use Tests\TestCase;

/**
 * EMP-FIX-01 (Option A, architect) — a former employee (contract ended) whose access to the company is still authorised
 * keeps a READ-ONLY access to his own communicable disciplinary items : his incidents, his notified convocations /
 * sanctions and their letters. Never a draft, an internal note (description, witnesses), an unnotified letter, nor
 * anyone else's data ; no action (observations, contest) ; a revoked access reads nothing.
 */
class EmpFix01FormerEmployeeReadOnlyTest extends TestCase
{
    use BuildsDisciplineScene, RefreshDatabase;

    private const SIGN = ['place' => 'Lyon', 'signatory_name' => 'Claire Fictive', 'signatory_title' => 'Responsable RH'];

    protected function setUp(): void
    {
        parent::setUp();
        \App\Core\Markets\PublicHolidays::flush();
        Carbon::setTestNow('2026-12-15 10:00:00');
        $this->scene();
        \App\Core\Modules\CompanyModuleActivationReason::firstOrCreate(['company_id' => $this->co->id, 'module_key' => 'workforce_documents'], ['reason' => \App\Core\Modules\CompanyModuleActivationReason::REASON_DIRECT]);
        \App\Core\Jobdomains\Jobdomain::where('key', 'logistique')->update(['default_modules' => ['workforce', 'workforce_planning', 'workforce_incidents', 'workforce_discipline', 'workforce_documents']]);
        $this->seed(DisciplineLetterTemplateSeeder::class);
        $this->rule('discipline_prescription', ['value' => 2, 'unit' => 'month']);
        $this->rule('discipline_procedure_delays', self::DELAYS);
        $this->holidays();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        \App\Core\Markets\PublicHolidays::flush();
        parent::tearDown();
    }

    private function space(): array
    {
        return $this->api($this->salU)->getJson('/api/profile/space')->assertOk()->json('capabilities');
    }

    private function mine(): \Illuminate\Testing\TestResponse
    {
        return $this->api($this->salU)->getJson('/api/workforce/me/work-incidents');
    }

    private function terminate(): void
    {
        $this->sal->update(['status' => Employee::STATUS_TERMINATED]);
    }

    public function test_capabilities_active_then_former(): void
    {
        $space = $this->space();
        $this->assertTrue($space['work_incidents']);
        $this->assertFalse($space['work_incidents_readonly']);

        $this->terminate();
        $space = $this->space();
        $this->assertFalse($space['work_incidents'], 'no live « Aujourd\'hui » section');
        $this->assertTrue($space['work_incidents_readonly'], 'a read-only consultation');
        $this->assertTrue($space['personal_space']);
    }

    public function test_a_former_employee_reads_only_his_communicable_items(): void
    {
        // a convocation letter only PREPARED (an internal draft) on a case about him
        $case = $this->caseWith('interview', 'blame');
        $this->api($this->hr)->postJson("/api/workforce/discipline-cases/{$case}/letters", ['purpose' => 'convocation'] + self::SIGN
            + ['interview_on' => '2026-12-22', 'interview_time' => '10:30', 'interview_place' => 'Bureau RH'])->assertOk();
        $draft = DisciplineCaseDocument::where('kind', 'prepared_letter')->sole();
        // another employee's incident
        $other = $this->api($this->hr)->post('/api/workforce/work-incidents', ['employee_id' => Employee::where('company_id', $this->co->id)->where('id', '!=', $this->sal->id)
            ->where(fn ($q) => $q->whereNull('user_id')->orWhere('user_id', '!=', $this->hr->id))->value('id'),
            'category' => 'conduct', 'occurred_on' => '2026-12-01', 'known_on' => '2026-12-02', 'title' => 'Autre', 'description' => 'Interne', 'employee_summary' => 'Autre personne'])
            ->assertCreated()->json('incident.id');

        $this->terminate();
        $r = $this->mine()->assertOk();
        $this->assertTrue($r->json('read_only'));
        $this->assertCount(1, $r->json('incidents'), 'his own incident only');
        $this->assertNotContains($other, array_column($r->json('incidents'), 'id'));
        $incident = $r->json('incidents.0');
        $this->assertSame('Casque non porté le 1er décembre.', $incident['employee_summary']);
        $this->assertArrayNotHasKey('description', $incident, 'never the internal description');
        $this->assertArrayNotHasKey('witnesses', $incident, 'never the witnesses');
        $this->assertSame([], $r->json('convocations'), 'a prepared letter is a draft : not his');
        $this->assertSame([], $r->json('sanctions'), 'nothing notified yet');
        $this->assertStringNotContainsString('Vu par le chef', $r->getContent());
        $this->api($this->salU)->get("/api/workforce/me/discipline-convocations/{$case}/letter")->assertNotFound();

        // the convocation is sent : the former employee reads and downloads it
        $this->sal->update(['status' => Employee::STATUS_ACTIVE]);
        $this->api($this->hr)->postJson("/api/workforce/discipline-cases/{$case}/convoke", ['sent_on' => '2026-12-15', 'mode' => 'hand_delivery_receipt',
            'prepared_letter_id' => $draft->id, 'interview_on' => '2026-12-22'])->assertOk();
        $this->terminate();
        $r = $this->mine()->assertOk();
        $this->assertCount(1, $r->json('convocations'));
        $this->assertTrue($r->json('convocations.0.letter'));
        $this->api($this->salU)->get("/api/workforce/me/discipline-convocations/{$case}/letter")->assertOk();
    }

    public function test_a_former_employee_has_no_action(): void
    {
        $this->caseWith('interview', 'blame');
        $incident = $this->mine()->assertOk()->json('incidents.0.id');
        $fact = DisciplineFact::where('employee_id', $this->sal->id)->value('id');

        $this->terminate();
        $observe = $this->api($this->salU)->postJson("/api/workforce/me/work-incidents/{$incident}/observations", ['text' => 'Mes observations'])->assertForbidden();
        $this->assertSame(__('discipline.mine_read_only'), $observe->json('message'));
        $this->api($this->salU)->postJson("/api/workforce/me/discipline-facts/{$fact}/contest", ['reason' => 'Je conteste'])->assertForbidden();
        $this->assertSame(0, \App\Modules\Workforce\Discipline\WorkIncidentEvent::where('incident_id', $incident)->where('event', 'observation')->count());
        $this->assertSame('none', DisciplineFact::find($fact)->contest_status ?? 'none');

        // the same person while employed : the actions exist (the read-only is the former's only)
        $this->sal->update(['status' => Employee::STATUS_ACTIVE]);
        $this->assertFalse($this->mine()->assertOk()->json('read_only'));
        $this->api($this->salU)->postJson("/api/workforce/me/work-incidents/{$incident}/observations", ['text' => 'Mes observations'])->assertOk();
    }

    public function test_a_revoked_access_reads_nothing(): void
    {
        $this->caseWith('interview', 'blame');
        $this->terminate();
        $this->co->memberships()->where('user_id', $this->salU->id)->delete();
        $this->assertContains($this->mine()->status(), [403, 404], 'no membership : no company context');
        $this->assertContains($this->api($this->salU)->getJson('/api/profile/space')->status(), [403, 404]);
    }

    /**
     * B1 — a REAL departure (the departure flow : exit date, access kept until a date) : the personal read-only surface
     * lets him read his incidents and letters (GET), every write is refused ; past the access date, nothing.
     */
    public function test_a_real_departure_keeps_the_reads_refuses_the_writes_then_ends(): void
    {
        $case = $this->caseWith('interview', 'blame');
        $this->api($this->hr)->postJson("/api/workforce/discipline-cases/{$case}/letters", ['purpose' => 'convocation'] + self::SIGN
            + ['interview_on' => '2026-12-22', 'interview_time' => '10:30', 'interview_place' => 'Bureau RH'])->assertOk();
        $this->api($this->hr)->postJson("/api/workforce/discipline-cases/{$case}/convoke", ['sent_on' => '2026-12-15', 'mode' => 'hand_delivery_receipt',
            'prepared_letter_id' => DisciplineCaseDocument::where('kind', 'prepared_letter')->sole()->id, 'interview_on' => '2026-12-22'])->assertOk();
        $incident = $this->mine()->assertOk()->json('incidents.0.id');
        $fact = DisciplineFact::where('employee_id', $this->sal->id)->value('id');
        $departed = fn () => collect($this->actingAs($this->salU)->getJson('/api/my-companies')->assertOk()->json('companies'))->firstWhere('id', $this->co->id)['departed'] ?? null;
        $this->assertFalse($departed(), 'in post : the full shell');

        $this->actingAs($this->owner)->withHeaders(['X-Company-Id' => $this->co->id])->postJson("/api/workforce/employees/{$this->sal->id}/departure",
            ['termination_date' => '2026-12-31', 'end_kind' => 'other', 'reason' => 'Départ volontaire', 'access_policy' => 'keep_until', 'access_until' => '2027-01-15'])->assertOk();

        Carbon::setTestNow('2027-01-10 10:00:00'); // after the exit, access kept
        $this->assertTrue($departed(), 'round 3 : the shell knows it serves only the personal surface');
        $space = $this->space();
        $this->assertFalse($space['work_incidents']);
        $this->assertTrue($space['work_incidents_readonly']);
        $r = $this->mine()->assertOk();
        $this->assertTrue($r->json('read_only'));
        $this->assertSame([$incident], array_column($r->json('incidents'), 'id'));
        $this->assertCount(1, $r->json('convocations'));
        $this->api($this->salU)->get("/api/workforce/me/discipline-convocations/{$case}/letter")->assertOk();
        $this->assertSame('terminated', $this->sal->fresh()->status, 'the departure was applied by the request');
        // writes : refused (departure surface is GET only, and the controller refuses a former employee anyway)
        $this->api($this->salU)->postJson("/api/workforce/me/work-incidents/{$incident}/observations", ['text' => 'x'])->assertForbidden();
        $this->api($this->salU)->postJson("/api/workforce/me/discipline-facts/{$fact}/contest", ['reason' => 'x'])->assertForbidden();
        $this->assertSame(0, \App\Modules\Workforce\Discipline\WorkIncidentEvent::where('incident_id', $incident)->where('event', 'observation')->count());
        // never the former operational surface
        $refused = $this->api($this->salU)->getJson('/api/workforce/me/shifts')->assertForbidden()->assertJsonPath('reason', 'departure_personal_only');
        $this->assertSame(__('departures.personal_only'), $refused->json('message'), 'in the person\'s language');
        // the shell calls these only for a person in post : refused here (never widened)
        foreach (['/api/modules', '/api/live/config'] as $shell) {
            $this->api($this->salU)->getJson($shell)->assertForbidden()->assertJsonPath('reason', 'departure_personal_only');
        }

        Carbon::setTestNow('2027-01-16 10:00:00'); // access ended
        $this->assertSame(__('departures.access_ended'), $this->mine()->assertForbidden()->assertJsonPath('reason', 'departure')->json('message'));
        $this->api($this->salU)->get("/api/workforce/me/discipline-convocations/{$case}/letter")->assertForbidden();
        $this->api($this->salU)->getJson('/api/profile/space')->assertForbidden();
    }

    /**
     * Round 4 (L3, decided : read only, within the communicable scope) — a REAL former employee is served his communicated
     * items and NOTHING else : no HR draft (prepared letter, sanction pronounced but not notified), no confidential internal
     * note (description, case summary, interview report, decision grounds, dismissal / cancellation reasons), no third party
     * (witness, another employee, the HR author), no non-communicable piece — in the index JSON and in the downloads.
     * « The mere fact that a piece of data concerns the employee does not authorise exposing it. »
     */
    public function test_a_real_former_employee_is_served_only_the_communicated_items(): void
    {
        $tiers = $this->presenceEmployee('Tierscollegue');
        $declare = fn (string $tag, string $occurred, string $known, array $extra = []) => $this->api($this->hr)->post('/api/workforce/work-incidents', ['employee_id' => $this->sal->id,
            'category' => 'safety', 'occurred_on' => $occurred, 'known_on' => $known, 'title' => "Incident {$tag}", 'description' => "NOTE-INTERNE-{$tag}",
            'employee_summary' => "Résumé communiqué {$tag}"] + $extra)->assertCreated()->json('incident.id');
        $establish = function (int $incident, string $tag): int {
            $this->api($this->hr)->postJson("/api/workforce/work-incidents/{$incident}/qualify", ['outcome' => 'established', 'reason' => "Décision communiquée {$tag}"])->assertOk();

            return (int) DisciplineFact::where('source_type', 'work_incident')->where('source_id', $incident)->sole()->id;
        };
        $open = fn (int $fact, string $tag) => $this->api($this->hr)->postJson('/api/workforce/discipline-cases', ['employee_id' => $this->sal->id, 'fact_ids' => [$fact],
            'path' => 'interview', 'planned_sanction' => 'blame', 'summary' => "SYNTHESE-INTERNE-{$tag}"])->assertCreated()->json('case.id');

        // A — communicated end to end : incident (a witness, a communicable and an internal piece), convocation, contest
        // answered, sanction pronounced and NOTIFIED (letter + send proof)
        $a = $declare('A', '2026-12-01', '2026-12-02', ['witnesses' => ['Marc Temoinx'], 'documents' => [
            ['file' => UploadedFile::fake()->create('piece-communicable.pdf', 5, 'application/pdf'), 'communicable' => true],
            ['file' => UploadedFile::fake()->create('piece-interne.pdf', 5, 'application/pdf'), 'communicable' => false]]]);
        $factA = $establish($a, 'A');
        $caseA = $open($factA, 'A');
        $this->api($this->hr)->postJson("/api/workforce/discipline-cases/{$caseA}/convoke", ['sent_on' => '2026-12-03', 'mode' => 'registered_mail', 'interview_on' => '2026-12-11'])->assertOk();
        $this->api($this->hr)->postJson("/api/workforce/discipline-cases/{$caseA}/interview", ['held_on' => '2026-12-11', 'report' => 'RAPPORT-INTERNE-A'])->assertOk();
        $this->api($this->hr)->postJson("/api/workforce/discipline-cases/{$caseA}/decide", ['sanction' => 'blame', 'decision_text' => 'MOTIF-INTERNE-A'])->assertOk();
        $this->api($this->salU)->postJson("/api/workforce/me/discipline-facts/{$factA}/contest", ['reason' => 'Ma contestation A'])->assertOk();
        $this->api($this->hr)->postJson("/api/workforce/discipline-facts/{$factA}/resolve-contest", ['upheld' => false, 'resolution' => 'Issue communiquée A'])->assertOk();
        $this->api($this->hr)->postJson("/api/workforce/discipline-cases/{$caseA}/pronounce", ['pronounced_on' => '2026-12-15'])->assertOk();
        $this->api($this->hr)->post("/api/workforce/discipline-cases/{$caseA}/notify", ['mode' => 'registered_mail', 'sent_on' => '2026-12-15', 'letter' => $this->letter(),
            'send_proof' => UploadedFile::fake()->create('depot.pdf', 5, 'application/pdf')])->assertOk();
        $sanctionA = (int) \App\Modules\Workforce\Discipline\DisciplineSanction::where('case_id', $caseA)->sole()->id;

        // B — an HR DRAFT only : a convocation letter prepared, never sent
        $caseB = $open($establish($b = $declare('B', '2026-12-05', '2026-12-06'), 'B'), 'B');
        $this->api($this->hr)->postJson("/api/workforce/discipline-cases/{$caseB}/letters", ['purpose' => 'convocation'] + self::SIGN
            + ['interview_on' => '2026-12-22', 'interview_time' => '10:30', 'interview_place' => 'Bureau RH'])->assertOk();

        // C — convoked (communicated), sanction PRONOUNCED but not notified, its letter only prepared (drafts)
        $caseC = $open($establish($c = $declare('C', '2026-12-04', '2026-12-05'), 'C'), 'C');
        $this->api($this->hr)->postJson("/api/workforce/discipline-cases/{$caseC}/convoke", ['sent_on' => '2026-12-07', 'mode' => 'registered_mail', 'interview_on' => '2026-12-11'])->assertOk();
        $this->api($this->hr)->postJson("/api/workforce/discipline-cases/{$caseC}/interview", ['held_on' => '2026-12-11', 'report' => 'RAPPORT-INTERNE-C'])->assertOk();
        $this->api($this->hr)->postJson("/api/workforce/discipline-cases/{$caseC}/decide", ['sanction' => 'blame', 'decision_text' => 'MOTIF-INTERNE-C'])->assertOk();
        $this->api($this->hr)->postJson("/api/workforce/discipline-cases/{$caseC}/pronounce", ['pronounced_on' => '2026-12-15'])->assertOk();
        $this->api($this->hr)->postJson("/api/workforce/discipline-cases/{$caseC}/letters", ['purpose' => 'sanction'] + self::SIGN + ['motivation' => 'MOTIVATION-BROUILLON-C'])->assertOk();
        $sanctionC = \App\Modules\Workforce\Discipline\DisciplineSanction::where('case_id', $caseC)->sole();
        $this->assertNull($sanctionC->notified_on, 'C : pronounced, not notified');

        // D — a fact DISMISSED by HR (internal reason) ; E — an incident CANCELLED by HR (internal reason)
        $factD = $establish($d = $declare('D', '2026-12-08', '2026-12-09'), 'D');
        $this->api($this->hr)->postJson("/api/workforce/discipline-facts/{$factD}/dismiss", ['reason' => 'REJET-INTERNE-D'])->assertOk();
        $e = $declare('E', '2026-12-10', '2026-12-10');
        $this->api($this->hr)->postJson("/api/workforce/work-incidents/{$e}/cancel", ['reason' => 'ANNULATION-INTERNE-E'])->assertOk();

        // a THIRD PARTY's incident
        $other = $this->api($this->hr)->post('/api/workforce/work-incidents', ['employee_id' => $tiers->id, 'category' => 'conduct', 'occurred_on' => '2026-12-01',
            'known_on' => '2026-12-02', 'title' => 'TITRE-TIERS', 'description' => 'NOTE-INTERNE-TIERS', 'employee_summary' => 'RESUME-TIERS'])->assertCreated()->json('incident.id');

        // the REAL departure (access kept until 2027-01-15), then read after the exit
        $this->actingAs($this->owner)->withHeaders(['X-Company-Id' => $this->co->id])->postJson("/api/workforce/employees/{$this->sal->id}/departure",
            ['termination_date' => '2026-12-31', 'end_kind' => 'other', 'reason' => 'Départ volontaire', 'access_policy' => 'keep_until', 'access_until' => '2027-01-15'])->assertOk();
        Carbon::setTestNow('2027-01-10 10:00:00');
        $r = $this->mine()->assertOk();
        $this->assertSame('terminated', $this->sal->fresh()->status, 'a real departure, applied by the request');
        $this->assertTrue($r->json('read_only'));

        // communicated : present
        $this->assertEqualsCanonicalizing([$a, $b, $c, $d, $e], array_column($r->json('incidents'), 'id'), 'his incidents, all told at once (none hidden by the model)');
        $this->assertNotContains($other, array_column($r->json('incidents'), 'id'), 'never a third party\'s incident');
        $incA = collect($r->json('incidents'))->firstWhere('id', $a);
        $this->assertSame('Résumé communiqué A', $incA['employee_summary']);
        $this->assertSame('Décision communiquée A', $incA['qualification_reason'], 'the decision told to him');
        $this->assertSame(['piece-communicable.pdf'], array_column($incA['documents'], 'name'), 'only the communicable piece');
        $this->assertSame('cancelled', collect($r->json('incidents'))->firstWhere('id', $e)['status']);
        $facts = collect($r->json('facts'));
        $this->assertSame(['status' => 'rejected', 'resolution' => 'Issue communiquée A'], $facts->firstWhere('id', $factA)['contest'], 'the contest outcome');
        $this->assertNull($facts->firstWhere('id', $factD), 'a dismissed fact is not his to read');
        $this->assertEqualsCanonicalizing([$caseA, $caseC], array_column($r->json('convocations'), 'id'), 'sent convocations only — never B\'s draft');
        $this->assertSame([$sanctionA], array_column($r->json('sanctions'), 'id'), 'the notified sanction only — never C, pronounced but not notified');

        // forbidden : no internal field, no internal text, no third-party identity anywhere in the JSON
        $json = $r->getContent();
        foreach (['NOTE-INTERNE', 'SYNTHESE-INTERNE', 'RAPPORT-INTERNE', 'MOTIF-INTERNE', 'MOTIVATION-BROUILLON', 'REJET-INTERNE', 'ANNULATION-INTERNE',
            'Marc Temoinx', 'Tierscollegue', 'TITRE-TIERS', 'RESUME-TIERS', 'piece-interne.pdf', 'depot.pdf', 'Ma contestation A', $this->hr->email, 'RH P0'] as $leak) {
            $this->assertStringNotContainsString($leak, $json, "leak : {$leak}");
        }
        $keys = [];
        $walk = function ($v) use (&$walk, &$keys) {
            if (is_array($v)) {
                foreach ($v as $k => $x) {
                    is_string($k) && $keys[] = $k;
                    $walk($x);
                }
            }
        };
        $walk($r->json());
        foreach (['description', 'witnesses', 'summary', 'interview_report', 'decision_text', 'state_reason', 'declared_by_user_id', 'actor_user_id', 'decided_by',
            'pronounced_by', 'notified_by', 'uploaded_by', 'cancel_reason', 'reason', 'path'] as $field) {
            $this->assertNotContains($field, $keys, "internal field served : {$field}");
        }

        // downloads : the communicated ones only
        $pieces = \App\Modules\Workforce\Discipline\WorkIncidentDocument::where('incident_id', $a)->pluck('id', 'name');
        $this->api($this->salU)->get("/api/workforce/me/work-incidents/{$a}/documents/{$pieces['piece-communicable.pdf']}")->assertOk();
        $this->api($this->salU)->get("/api/workforce/me/work-incidents/{$a}/documents/{$pieces['piece-interne.pdf']}")->assertNotFound();
        $this->api($this->salU)->get("/api/workforce/me/discipline-sanctions/{$sanctionA}/letter")->assertOk();
        $this->assertStringNotContainsString('depot.pdf', (string) $this->api($this->salU)->get("/api/workforce/me/discipline-sanctions/{$sanctionA}/letter?kind=send_proof")->assertOk()->headers->get('Content-Disposition'), 'never the send proof');
        $this->api($this->salU)->get("/api/workforce/me/discipline-sanctions/{$sanctionC->id}/letter")->assertNotFound();
        $this->api($this->salU)->get("/api/workforce/me/discipline-convocations/{$caseB}/letter")->assertNotFound();
        $otherPiece = \App\Modules\Workforce\Discipline\WorkIncidentDocument::where('incident_id', $other)->value('id') ?? 1;
        $this->api($this->salU)->get("/api/workforce/me/work-incidents/{$other}/documents/{$otherPiece}")->assertNotFound();

        // after expiry : nothing
        Carbon::setTestNow('2027-01-16 10:00:00');
        $this->mine()->assertForbidden();
        $this->api($this->salU)->get("/api/workforce/me/discipline-sanctions/{$sanctionA}/letter")->assertForbidden();
        $this->api($this->salU)->get("/api/workforce/me/work-incidents/{$a}/documents/{$pieces['piece-communicable.pdf']}")->assertForbidden();
    }

    /** R3 — on leave or suspended (still employed) : the section is offered with its actions, as the server allows */
    public function test_on_leave_or_suspended_keep_the_section_and_its_actions(): void
    {
        $this->caseWith('interview', 'blame');
        $incident = $this->mine()->assertOk()->json('incidents.0.id');
        foreach ([Employee::STATUS_ON_LEAVE, Employee::STATUS_SUSPENDED] as $status) {
            $this->sal->update(['status' => $status]);
            $space = $this->space();
            $this->assertTrue($space['work_incidents'], $status);
            $this->assertFalse($space['work_incidents_readonly'], $status);
            $this->assertFalse($space['employment'], $status.' : no « Aujourd\'hui » — the section lives in « Mes documents »');
            $this->assertFalse($this->mine()->assertOk()->json('read_only'), $status);
            $this->api($this->salU)->postJson("/api/workforce/me/work-incidents/{$incident}/observations", ['text' => "Observation ({$status})"])->assertOk();
        }
    }
}
