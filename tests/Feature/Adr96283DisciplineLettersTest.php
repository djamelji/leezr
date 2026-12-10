<?php

namespace Tests\Feature;

use App\Core\Markets\PublicHolidays;
use App\Modules\Workforce\Discipline\DisciplineCase;
use App\Modules\Workforce\Discipline\DisciplineCaseDocument;
use App\Modules\Workforce\Discipline\DisciplineSanction;
use Carbon\Carbon;
use Database\Seeders\DisciplineLetterTemplateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Support\BuildsDisciplineScene;
use Tests\TestCase;

/**
 * ADR-962.83 (D5b2b) — disciplinary letters prepared from the EXISTING document engine : closed communicable variables
 * (never the internal decision text, description or witnesses), preview = the same rendering, a frozen PDF with template
 * code + version and SHA-256, a sanction letter bound to the decision version (a changed decision makes it unusable),
 * used as the notified / convocation / cancellation letter (a new piece ; the prepared one stays), read by the employee.
 */
class Adr96283DisciplineLettersTest extends TestCase
{
    use BuildsDisciplineScene, RefreshDatabase;

    private const SIGN = ['place' => 'Lyon', 'signatory_name' => 'Claire Fictive', 'signatory_title' => 'Responsable RH'];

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

    private function ready(): void
    {
        $this->scene();
        $this->seed(DisciplineLetterTemplateSeeder::class);
        $this->rule('discipline_prescription', ['value' => 2, 'unit' => 'month']);
        $this->rule('discipline_procedure_delays', self::DELAYS);
        $this->holidays();
    }

    public function test_sanction_letter_prepared_bound_to_the_decision_and_notified(): void
    {
        $this->ready();
        $id = $this->caseWith('simplified', 'written_warning');
        $url = "/api/workforce/discipline-cases/{$id}/letters";
        $this->api($this->hr)->postJson($url, ['purpose' => 'sanction'] + self::SIGN + ['motivation' => 'x'])->assertStatus(422); // no decision yet
        $this->api($this->hr)->postJson("/api/workforce/discipline-cases/{$id}/decide", ['sanction' => 'written_warning', 'decision_text' => 'Décision INTERNE confidentielle.'])->assertOk();

        $this->api($this->mgr)->postJson("{$url}/preview", ['purpose' => 'sanction'] + self::SIGN + ['motivation' => 'x'])->assertForbidden();
        $this->api($this->hr)->postJson("{$url}/preview", ['purpose' => 'sanction'] + self::SIGN)->assertStatus(422)->assertJsonValidationErrors('motivation');
        $html = $this->api($this->hr)->postJson("{$url}/preview", ['purpose' => 'sanction'] + self::SIGN + ['motivation' => 'Le port du casque est obligatoire sur le quai.'])
            ->assertOk()->json('html');
        $this->assertStringContainsString('Casque non porté le 1er décembre.', $html, 'the communicable summary');
        $this->assertStringContainsString('avertissement', $html);
        $this->assertStringContainsString('Claire Fictive', $html);
        foreach (['INTERNE', 'Vu par le chef', 'Casque absent'] as $internal) {
            $this->assertStringNotContainsString($internal, $html, 'never the internal decision, description or title');
        }

        $this->api($this->hr)->postJson($url, ['purpose' => 'sanction'] + self::SIGN + ['motivation' => 'Le port du casque est obligatoire.'])->assertOk();
        $p = DisciplineCaseDocument::where('kind', 'prepared_letter')->sole();
        $this->assertSame(['sanction', 'discipline_written_warning_fr', 1, 'generated'], [$p->purpose, $p->template_code, (int) $p->template_version, $p->origin]);
        $this->assertSame(hash('sha256', Storage::disk('local')->get($p->path)), $p->sha256);
        $show = fn () => $this->api($this->hr)->getJson("/api/workforce/discipline-cases/{$id}")->json('case');
        $this->assertSame($p->id, $show()['letters']['usable']['sanction']['id']);

        // the decision changes : the prepared letter can no longer be used (derived), said as outdated
        $this->api($this->hr)->postJson("/api/workforce/discipline-cases/{$id}/decide", ['sanction' => 'written_warning', 'decision_text' => 'Décision INTERNE révisée.'])->assertOk();
        $this->assertNull($show()['letters']['usable']['sanction']);
        $this->assertTrue(collect($show()['documents'])->firstWhere('id', $p->id)['outdated']);
        $body = ['pronounced_on' => '2026-12-15', 'mode' => 'hand_delivery_receipt', 'sent_on' => '2026-12-15'];
        $this->api($this->hr)->post("/api/workforce/discipline-cases/{$id}/pronounce", $body + ['prepared_letter_id' => $p->id])->assertStatus(422);
        $this->assertSame(0, DisciplineSanction::count());

        // prepared again for the current version : pronounced and notified with it ; the prepared one stays
        $this->api($this->hr)->postJson($url, ['purpose' => 'sanction'] + self::SIGN + ['motivation' => 'Le port du casque est obligatoire.'])->assertOk();
        $p2 = DisciplineCaseDocument::where('kind', 'prepared_letter')->latest('id')->first();
        $this->api($this->hr)->post("/api/workforce/discipline-cases/{$id}/pronounce", $body + ['prepared_letter_id' => $p2->id])->assertOk();
        $letter = DisciplineCaseDocument::where('kind', 'letter')->sole();
        $this->assertSame([$p2->path, $p2->sha256, 'generated'], [$letter->path, $letter->sha256, $letter->origin]);
        $this->assertSame(3, DisciplineCaseDocument::where('case_id', $id)->count(), 'two prepared versions kept + the notified letter');
        $s = DisciplineSanction::sole();
        $this->assertSame('notified', $s->status);
        $this->api($this->salU)->get("/api/workforce/me/discipline-sanctions/{$s->id}/letter")->assertOk();
        $this->assertNotContains('sanction', $show()['letters']['available'], 'notified : the sanction letter is never prepared again');

        // the cancellation letter, prepared then used
        $this->api($this->hr)->postJson($url, ['purpose' => 'cancellation'] + self::SIGN + ['motivation' => 'La procédure est reprise.'])->assertOk();
        $pc = DisciplineCaseDocument::where('kind', 'prepared_letter')->where('purpose', 'cancellation')->sole();
        $this->api($this->hr)->post("/api/workforce/discipline-cases/{$id}/cancel-sanction", ['category' => 'procedural_defect', 'explanation' => 'Vice.', 'prepared_letter_id' => $pc->id])->assertOk();
        $this->api($this->salU)->get("/api/workforce/me/discipline-sanctions/{$s->id}/letter?kind=cancellation_letter")->assertOk();
    }

    public function test_convocation_letter(): void
    {
        $this->ready();
        $id = $this->caseWith('interview', 'blame');
        $url = "/api/workforce/discipline-cases/{$id}/letters";
        $fields = ['purpose' => 'convocation'] + self::SIGN + ['interview_on' => '2026-12-22', 'interview_time' => '10:30', 'interview_place' => 'Bureau RH, 1er étage'];
        $this->api($this->mgr)->postJson($url, $fields)->assertOk(); // the case conductor prepares the convocation
        $html = $this->api($this->hr)->postJson("{$url}/preview", $fields)->assertOk()->json('html');
        $this->assertStringContainsString('22 décembre 2026', $html);
        $this->assertStringContainsString('10:30', $html);
        $p = DisciplineCaseDocument::where('kind', 'prepared_letter')->sole();

        $convoke = ['sent_on' => '2026-12-15', 'mode' => 'hand_delivery_receipt', 'prepared_letter_id' => $p->id];
        $this->api($this->hr)->postJson("/api/workforce/discipline-cases/{$id}/convoke", $convoke + ['interview_on' => '2026-12-23'])->assertStatus(422)->assertJsonValidationErrors('interview_on');
        $this->assertNull(DisciplineCase::find($id)->convocation_sent_on);
        $this->api($this->hr)->postJson("/api/workforce/discipline-cases/{$id}/convoke", $convoke + ['interview_on' => '2026-12-22'])->assertOk();
        $this->assertTrue(DisciplineCaseDocument::where('case_id', $id)->where('kind', 'convocation_letter')->exists());

        $mine = $this->api($this->salU)->getJson('/api/workforce/me/work-incidents')->assertOk();
        $this->assertTrue($mine->json('convocations.0.letter'));
        $this->api($this->salU)->get("/api/workforce/me/discipline-convocations/{$id}/letter")->assertOk();
        $this->api($this->hr2)->get("/api/workforce/me/discipline-convocations/{$id}/letter")->assertNotFound();
        $this->assertNotContains('convocation', $this->api($this->hr)->getJson("/api/workforce/discipline-cases/{$id}")->json('case.letters.available'));
    }
}
