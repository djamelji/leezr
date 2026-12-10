<?php

namespace Tests\Feature;

use App\Core\Markets\PublicHolidays;
use App\Modules\Workforce\Discipline\DisciplineCase;
use App\Modules\Workforce\Discipline\DisciplineFact;
use App\Modules\Workforce\Discipline\DisciplineSanction;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsDisciplineScene;
use Tests\TestCase;

/**
 * ADR-962.83 (D5b2) — cancelling a sanction (closed category, explanation, nothing erased ; facts invalidated or
 * dismissed, never eligible again ; out of the antecedents ; the employee told, never the internal explanation) and the
 * « to handle » queue (blocked ≠ close to the deadline, prescription and pronouncement deadlines at J-5, open contests,
 * registered letters without receipt at J+15 — never for a hand delivery).
 */
class Adr96283DisciplineCancellationQueueTest extends TestCase
{
    use BuildsDisciplineScene, RefreshDatabase;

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

    private function warned(string $mode = 'hand_delivery_receipt', string $on = '2026-12-15'): int
    {
        $id = $this->caseWith('simplified', 'written_warning', $on < '2026-12-02' ? ['2026-11-18', '2026-11-19'] : null);
        $this->api($this->hr)->postJson("/api/workforce/discipline-cases/{$id}/decide", ['sanction' => 'written_warning', 'decision_text' => 'Décision INTERNE motivée.'])->assertOk();
        $this->api($this->hr)->post("/api/workforce/discipline-cases/{$id}/pronounce", ['pronounced_on' => $on, 'mode' => $mode, 'sent_on' => $on, 'letter' => $this->letter()])->assertOk();

        return $id;
    }

    private function queue(): array
    {
        return $this->api($this->hr)->getJson('/api/workforce/discipline/queue')->assertOk()->json('items');
    }

    public function test_cancelling_a_notified_sanction(): void
    {
        $this->scene();
        $this->rule('discipline_prescription', ['value' => 2, 'unit' => 'month']);
        $this->rule('discipline_procedure_delays', self::DELAYS);
        $id = $this->warned();
        $s = DisciplineSanction::sole();
        $url = "/api/workforce/discipline-cases/{$id}/cancel-sanction";

        $this->api($this->mgr)->post($url, ['category' => 'procedural_defect', 'explanation' => 'x'])->assertForbidden();
        $this->api($this->hr)->post($url, ['category' => 'whim', 'explanation' => 'x'])->assertStatus(422)->assertJsonValidationErrors('category');
        $this->api($this->hr)->post($url, ['category' => 'procedural_defect'])->assertStatus(422)->assertJsonValidationErrors('explanation');
        $this->api($this->hr)->post($url, ['category' => 'procedural_defect', 'explanation' => 'Explication INTERNE : délai non respecté.',
            'letter' => UploadedFile::fake()->create('annulation.pdf', 10, 'application/pdf'), 'expected_version' => $s->lock_version])->assertOk();

        $s->refresh();
        $this->assertSame(['cancelled', 'procedural_defect'], [$s->status, $s->cancel_category]);
        $fact = DisciplineFact::sole();
        $this->assertSame(['dismissed', $s->id], [$fact->state, (int) $fact->sanction_id], 'dismissed, never eligible again ; the history keeps the sanction');
        $this->assertSame(['letter', 'cancellation_letter'], DB::table('workforce_discipline_case_documents')->where('case_id', $id)->orderBy('id')->pluck('kind')->all(), 'nothing erased');
        $this->api($this->hr)->post($url, ['category' => 'other', 'explanation' => 'encore'])->assertStatus(409);

        // out of the antecedents of a next case
        $next = $this->caseWith('simplified', 'blame');
        $this->assertSame([], $this->api($this->hr)->getJson("/api/workforce/discipline-cases/{$next}")->json('case.antecedents'));

        // the employee : told, the cancellation letter readable, never the internal explanation nor category
        $mine = $this->api($this->salU)->getJson('/api/workforce/me/work-incidents')->assertOk();
        $this->assertTrue($mine->json('sanctions.0.cancelled'));
        $this->assertStringNotContainsString('INTERNE', json_encode($mine->json()));
        $this->assertStringNotContainsString('procedural_defect', json_encode($mine->json()));
        $this->api($this->salU)->get("/api/workforce/me/discipline-sanctions/{$s->id}/letter?kind=cancellation_letter")->assertOk();
        $this->assertDatabaseHas('notification_events', ['recipient_id' => $this->salU->id, 'topic_key' => 'workforce.discipline_sanction_cancelled']);
    }

    public function test_a_contest_upheld_invalidates_the_facts(): void
    {
        $this->scene();
        $this->rule('discipline_prescription', ['value' => 2, 'unit' => 'month']);
        $id = $this->warned();
        $this->api($this->hr)->post("/api/workforce/discipline-cases/{$id}/cancel-sanction", ['category' => 'contest_upheld', 'explanation' => 'Le salarié avait raison.'])->assertOk();
        $this->assertSame('invalidated', DisciplineFact::sole()->state);
        $this->assertSame('pronounced', DisciplineCase::find($id)->status, 'the case keeps its history');
    }

    public function test_the_queue(): void
    {
        $this->scene();
        $this->rule('discipline_prescription', ['value' => 2, 'unit' => 'month']);
        $this->rule('discipline_procedure_delays', self::DELAYS);
        $this->holidays();
        $this->api($this->salU)->getJson('/api/workforce/discipline/queue')->assertForbidden();
        $this->assertSame([], $this->queue());

        // a registered letter sent on 20 November, no receipt by 15 December (J+15 passed) ; a hand delivery never
        Carbon::setTestNow('2026-11-20 10:00:00');
        $this->warned('registered_mail', '2026-11-20');
        $this->warned('hand_delivery_receipt', '2026-11-20');
        Carbon::setTestNow('2026-12-15 10:00:00');
        $this->assertSame(['receipt'], array_column($this->queue(), 'kind'));

        // an eligible fact known on 17 October : prescription on 17 December (J-2)
        $wi = $this->api($this->hr)->post('/api/workforce/work-incidents', ['employee_id' => $this->sal->id, 'category' => 'safety', 'occurred_on' => '2026-10-16',
            'known_on' => '2026-10-17', 'title' => 'Ancien', 'description' => 'x', 'employee_summary' => 'Fait ancien.'])->assertCreated()->json('incident.id');
        $this->api($this->hr)->postJson("/api/workforce/work-incidents/{$wi}/qualify", ['outcome' => 'established', 'reason' => 'Établi'])->assertOk();
        $q = collect($this->queue())->keyBy('kind');
        $this->assertSame('2026-12-17', $q['prescription']['due']);

        // the employee contests it : an open contest
        $fact = DisciplineFact::where('source_id', $wi)->sole();
        $this->api($this->salU)->postJson("/api/workforce/me/discipline-facts/{$fact->id}/contest", ['reason' => 'Je conteste.'])->assertOk();
        $this->assertContains('contest', array_column($this->queue(), 'kind'));

        // an interview case decided, then too late : BLOCKED, not « close to the deadline »
        Carbon::setTestNow('2026-12-04 10:00:00');
        $id = $this->caseWith('interview', 'blame');
        $this->api($this->hr)->postJson("/api/workforce/discipline-cases/{$id}/convoke", ['sent_on' => '2026-12-03', 'mode' => 'registered_mail', 'interview_on' => '2026-12-04'])->assertOk();
        $this->api($this->hr)->postJson("/api/workforce/discipline-cases/{$id}/interview", ['held_on' => '2026-12-04', 'report' => 'Tenu.'])->assertOk();
        $this->api($this->hr)->postJson("/api/workforce/discipline-cases/{$id}/decide", ['sanction' => 'blame', 'decision_text' => 'Blâme.'])->assertOk();
        Carbon::setTestNow('2027-01-01 10:00:00'); // latest 4 January : J-3
        $deadline = collect($this->queue())->firstWhere('case_id', $id);
        $this->assertSame(['deadline', '2027-01-04'], [$deadline['kind'], $deadline['due']]);
        Carbon::setTestNow('2027-01-05 10:00:00');
        $blocked = collect($this->queue())->firstWhere('case_id', $id);
        $this->assertSame('blocked', $blocked['kind']);
        $this->assertNull($blocked['due']);
        $this->assertSame('blocked', $this->queue()[0]['kind'], 'most urgent first');
    }
}
