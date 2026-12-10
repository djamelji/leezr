<?php

namespace Tests\Feature;

use App\Core\Markets\PublicHolidays;
use App\Core\Models\User;
use App\Modules\Workforce\Discipline\DisciplineCase;
use App\Modules\Workforce\Discipline\DisciplineFact;
use App\Modules\Workforce\Discipline\DisciplineSanction;
use Carbon\Carbon;
use Database\Seeders\DisciplineLetterTemplateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BuildsDisciplineScene;
use Tests\TestCase;

/**
 * ADR-962.83 — the targeted review of D5 : strict dates (no « 2026-12-9 » slipping past a string comparison), an upheld
 * contest blocks, the convocation → interview delay of the validated rule, convocation and interview once, a fact under
 * a procedure never corrected nor dismissed behind it, decide / notify holders reach the case, no sanction letter on a
 * closed case.
 */
class Adr96283DisciplineHardeningTest extends TestCase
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

    private function blocking(int $id): array
    {
        return $this->api($this->hr)->getJson("/api/workforce/discipline-cases/{$id}")->json('case.readiness.blocking') ?? [];
    }

    public function test_dates_contests_and_facts_under_a_procedure(): void
    {
        $this->scene();
        $this->rule('discipline_prescription', ['value' => 2, 'unit' => 'month']);
        $id = $this->caseWith('simplified', 'written_warning');
        $this->api($this->hr)->postJson("/api/workforce/discipline-cases/{$id}/decide", ['sanction' => 'written_warning', 'decision_text' => 'D.'])->assertOk();
        $this->api($this->hr)->post("/api/workforce/discipline-cases/{$id}/pronounce", ['pronounced_on' => '2026-12-9', 'mode' => 'hand_delivery_receipt', 'sent_on' => '2026-12-15',
            'letter' => $this->letter()])->assertStatus(422)->assertJsonValidationErrors('pronounced_on');

        $fact = DisciplineFact::sole();
        $this->api($this->hr)->postJson("/api/workforce/discipline-facts/{$fact->id}/known-on", ['known_on' => '2026-12-10', 'reason' => 'Plus tard.'])->assertStatus(409);
        $this->api($this->hr)->postJson("/api/workforce/discipline-facts/{$fact->id}/dismiss", ['reason' => 'Non.'])->assertStatus(409);
        $this->assertSame(['reserved', '2026-12-02'], [$fact->fresh()->state, $fact->fresh()->known_on->toDateString()]);

        // an upheld contest blocks until the fact is treated
        $this->api($this->salU)->postJson("/api/workforce/me/discipline-facts/{$fact->id}/contest", ['reason' => 'Pas moi.'])->assertOk();
        $this->api($this->hr)->postJson("/api/workforce/discipline-facts/{$fact->id}/resolve-contest", ['upheld' => true, 'resolution' => 'Fondée.'])->assertOk();
        $this->assertContains('facts_to_treat', $this->blocking($id));
        $this->api($this->hr)->post("/api/workforce/discipline-cases/{$id}/pronounce", ['pronounced_on' => '2026-12-15', 'mode' => 'hand_delivery_receipt', 'sent_on' => '2026-12-15',
            'letter' => $this->letter()])->assertStatus(422);
        $this->assertSame(0, DisciplineSanction::count());
    }

    public function test_interview_path_once_and_its_delays(): void
    {
        $this->scene();
        $this->rule('discipline_prescription', ['value' => 2, 'unit' => 'month']);
        $this->rule('discipline_procedure_delays', ['interview_after_convocation' => ['value' => 5, 'unit' => 'day']] + self::DELAYS);
        $this->holidays();
        Carbon::setTestNow('2026-12-04 10:00:00');
        $id = $this->caseWith('interview', 'blame');
        $url = "/api/workforce/discipline-cases/{$id}";
        $this->api($this->hr)->postJson("{$url}/convoke", ['sent_on' => '2026-12-03', 'mode' => 'registered_mail', 'interview_on' => '2026-12-05'])->assertOk();
        $this->api($this->hr)->postJson("{$url}/convoke", ['sent_on' => '2026-12-03', 'mode' => 'registered_mail', 'interview_on' => '2026-12-20'])->assertStatus(409);
        Carbon::setTestNow('2026-12-15 10:00:00');
        $this->api($this->hr)->postJson("{$url}/interview", ['held_on' => '2026-12-04', 'report' => 'Avant la date fixée.'])->assertStatus(422);
        $this->api($this->hr)->postJson("{$url}/interview", ['held_on' => '2026-12-05', 'report' => 'Tenu.'])->assertOk();
        $this->api($this->hr)->postJson("{$url}/interview", ['held_on' => '2026-12-05', 'report' => 'Réécrit.'])->assertStatus(409);
        $this->assertSame('Tenu.', DisciplineCase::find($id)->interview_report);
        $this->api($this->hr)->postJson("{$url}/decide", ['sanction' => 'blame', 'decision_text' => 'B.'])->assertOk();
        $this->assertContains('interview_too_soon', $this->blocking($id), 'convoked on the 3rd for the 5th : under the 5-day minimum');
    }

    public function test_decide_or_notify_only_holders_and_letters_on_a_closed_case(): void
    {
        $this->scene(fourEyes: true);
        $this->seed(DisciplineLetterTemplateSeeder::class);
        $approver = User::factory()->create();
        $this->co->memberships()->create(['user_id' => $approver->id, 'role' => 'user', 'company_role_id' => $this->role('approver', ['workforce_discipline.decide'], true)->id]);
        $this->presenceEmployee('Valideur', null, true, $approver);
        $id = $this->caseWith('simplified', 'written_warning');
        $this->api($this->hr)->postJson("/api/workforce/discipline-cases/{$id}/decide", ['sanction' => 'written_warning', 'decision_text' => 'D.'])->assertOk();
        $this->api($approver)->postJson("/api/workforce/discipline-cases/{$id}/approve", ['decision_version' => DisciplineCase::find($id)->decision_version])->assertOk();

        $this->api($this->hr)->postJson("/api/workforce/discipline-cases/{$id}/close", ['reason' => 'Classé.'])->assertOk();
        $this->assertSame([], $this->api($this->hr)->getJson("/api/workforce/discipline-cases/{$id}")->json('case.letters.available'));
        $this->api($this->hr)->postJson("/api/workforce/discipline-cases/{$id}/letters", ['purpose' => 'sanction', 'place' => 'Lyon', 'signatory_name' => 'X', 'signatory_title' => 'RH',
            'motivation' => 'M.'])->assertStatus(422);
    }
}
