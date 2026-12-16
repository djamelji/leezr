<?php

namespace Tests\Feature;

use App\Core\Workforce\Employee;
use App\Modules\Workforce\Discipline\DisciplineCaseDocument;
use App\Modules\Workforce\Discipline\DisciplineFact;
use Carbon\Carbon;
use Database\Seeders\DisciplineLetterTemplateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
}
