<?php

namespace Tests\Feature;

use App\Core\Markets\MarketRuleSet;
use App\Core\Markets\PublicHolidays;
use App\Modules\Workforce\Discipline\DisciplineAutomation;
use App\Modules\Workforce\Discipline\DisciplineCase;
use App\Modules\Workforce\Discipline\DisciplineCaseDocument;
use App\Modules\Workforce\Discipline\DisciplineFact;
use App\Modules\Workforce\Discipline\DisciplineRule;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BuildsDisciplineScene;
use Tests\TestCase;

/**
 * ADR-962.84 (D6) — repeated facts open a PREPARATORY case : off by default ; the count is a projection of the registry ;
 * only eligible, uncontested, confirmed, not time-barred facts within the window and from the rule's date of effect ;
 * never re-triggered after an abandon or a close ; deterministic across concurrent rules ; nothing convoked, decided,
 * pronounced or notified to the employee.
 */
class Adr96284DisciplineAutomationTest extends TestCase
{
    use BuildsDisciplineScene, RefreshDatabase;

    private const SAFETY = 'work_incident.safety';

    protected function setUp(): void
    {
        parent::setUp();
        PublicHolidays::flush();
        Carbon::setTestNow('2026-12-01 09:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        PublicHolidays::flush();
        parent::tearDown();
    }

    private function fact(string $on): DisciplineFact
    {
        $id = $this->api($this->hr)->post('/api/workforce/work-incidents', ['employee_id' => $this->sal->id, 'category' => 'safety', 'occurred_on' => $on,
            'known_on' => $on, 'title' => 'Casque absent', 'description' => 'Vu.', 'employee_summary' => 'Casque non porté.'])->assertCreated()->json('incident.id');
        $this->api($this->hr)->postJson("/api/workforce/work-incidents/{$id}/qualify", ['outcome' => 'established', 'reason' => 'Établi'])->assertOk();

        return DisciplineFact::where('source_type', 'work_incident')->where('source_id', $id)->sole();
    }

    private function enable(bool $draft = false): void
    {
        $this->api($this->hr)->putJson('/api/workforce/discipline/automation', ['enabled' => true, 'draft_warning' => $draft])->assertOk();
    }

    private function addRule(int $threshold = 3, int $window = 30, array $natures = [self::SAFETY]): int
    {
        return $this->api($this->hr)->postJson('/api/workforce/discipline/automation/rules', ['natures' => $natures, 'threshold' => $threshold, 'window_days' => $window,
            'effective_from' => now()->toDateString(), 'active' => true])->assertOk()->json('rules.0.id');
    }

    private function scene3(): void
    {
        $this->scene();
        $this->rule('discipline_prescription', ['value' => 2, 'unit' => 'month']);
    }

    public function test_off_by_default_then_the_third_fact_opens_a_preparatory_case(): void
    {
        $this->scene3();
        $this->assertFalse($this->api($this->hr)->getJson('/api/workforce/discipline/automation')->assertOk()->json('enabled'));
        $this->addRule();
        Carbon::setTestNow('2026-12-15 09:00:00');
        foreach (['2026-12-02', '2026-12-04', '2026-12-08'] as $d) {
            $this->fact($d);
        }
        $this->assertSame(0, DisciplineCase::count(), 'disabled : the rule watches nothing');

        $this->enable(); // enabling evaluates : the 3 facts already there count (they are after the date of effect)
        $c = DisciplineCase::sole();
        $this->assertSame(['automatic', 'interview', null, 1], [$c->origin, $c->path, $c->planned_sanction, (int) $c->auto_rule_version]);
        $this->assertSame(DisciplineCase::STATUS_DRAFT, $c->status);
        $this->assertNull($c->convocation_sent_on);
        $this->assertNull($c->opened_by);
        $this->assertSame(3, DisciplineFact::where('procedure_id', $c->id)->where('state', 'reserved')->count());
        foreach ([$this->hr, $this->hr2, $this->mgr] as $u) {
            $this->assertDatabaseHas('notification_events', ['recipient_id' => $u->id, 'topic_key' => 'workforce.discipline_case_auto_opened']);
        }
        $this->assertDatabaseMissing('notification_events', ['recipient_id' => $this->salU->id, 'topic_key' => 'workforce.discipline_case_auto_opened']);
        $this->assertSame(0, DisciplineCaseDocument::count(), 'no letter, no template needed');

        // a fourth fact : alone, nothing ; a second pass : nothing (resumable without duplicates)
        $this->fact('2026-12-10');
        $this->assertSame([], app(DisciplineAutomation::class)->evaluate($this->co));
        $this->assertSame(1, DisciplineCase::count());
    }

    public function test_only_counting_facts_trigger(): void
    {
        $this->scene3();
        $rule = $this->addRule(threshold: 2);
        Carbon::setTestNow('2026-12-15 09:00:00');
        $a = $this->fact('2026-12-02');
        $b = $this->fact('2026-12-03');
        $this->api($this->salU)->postJson("/api/workforce/me/discipline-facts/{$a->id}/contest", ['reason' => 'Pas moi.'])->assertOk();
        $b->forceFill(['known_on_confirmed_at' => null])->save();
        $this->enable();
        $this->assertSame(0, DisciplineCase::count(), 'contested and unconfirmed facts never count');

        $this->api($this->hr)->postJson("/api/workforce/discipline-facts/{$b->id}/confirm-known-on")->assertOk();
        $this->assertSame(0, DisciplineCase::count());
        $this->api($this->hr)->postJson("/api/workforce/discipline-facts/{$a->id}/resolve-contest", ['upheld' => false, 'resolution' => 'Non fondée.'])->assertOk();
        $this->assertSame(1, DisciplineCase::count(), 'the rejected contest makes the pair count : evaluated at once');
        $this->assertSame($rule, (int) DisciplineCase::sole()->auto_rule_id);
    }

    public function test_no_trigger_without_validated_prescription_nor_out_of_window_nor_before_effect(): void
    {
        $this->scene(); // no prescription rule
        $this->addRule(threshold: 2, window: 5);
        Carbon::setTestNow('2026-12-20 09:00:00');
        $this->fact('2026-12-02');
        $this->fact('2026-12-18');
        $this->fact('2026-12-19');
        $this->enable();
        $this->assertSame(0, DisciplineCase::count(), 'no validated prescription : nothing');
        $this->rule('discipline_prescription', ['value' => 2, 'unit' => 'month']);
        app(DisciplineAutomation::class)->evaluate($this->co);
        $c = DisciplineCase::sole();
        $this->assertSame(['2026-12-18', '2026-12-19'], DisciplineFact::where('procedure_id', $c->id)->orderBy('occurred_on')->get()->map(fn ($f) => $f->occurred_on->toDateString())->all(),
            'the fact out of the 5-day window stays eligible');

        // a date of effect in the past is refused : no historical replay
        $this->api($this->hr)->postJson('/api/workforce/discipline/automation/rules', ['natures' => [self::SAFETY], 'threshold' => 2, 'window_days' => 30,
            'effective_from' => '2026-11-01', 'active' => true])->assertStatus(422)->assertJsonValidationErrors('effective_from');
        // a fact before the date of effect never counts
        Carbon::setTestNow('2026-11-20 09:00:00');
        $this->assertSame([], app(DisciplineAutomation::class)->evaluate($this->co, null, '2026-11-20'));
    }

    public function test_never_retriggered_after_abandon_or_close_and_module_off(): void
    {
        $this->scene3();
        $this->addRule(threshold: 2);
        Carbon::setTestNow('2026-12-15 09:00:00');
        $this->fact('2026-12-02');
        $this->fact('2026-12-03');
        $this->enable();
        $c = DisciplineCase::sole();
        $this->api($this->hr)->postJson("/api/workforce/discipline-cases/{$c->id}/abandon", ['reason' => 'Faits mineurs.'])->assertOk();
        $this->assertSame(2, DisciplineFact::where('state', 'eligible')->count(), 'released by the abandon');
        $this->assertSame([], app(DisciplineAutomation::class)->evaluate($this->co), 'never re-triggered on the same facts');

        $this->fact('2026-12-05');
        $this->fact('2026-12-06');
        $c2 = DisciplineCase::where('id', '!=', $c->id)->sole();
        $this->api($this->hr)->postJson("/api/workforce/discipline-cases/{$c2->id}/close", ['reason' => 'Classé.'])->assertOk();
        $this->assertSame([], app(DisciplineAutomation::class)->evaluate($this->co));

        // module off : nothing
        \App\Core\Modules\CompanyModule::where('company_id', $this->co->id)->where('module_key', 'workforce_discipline')->update(['is_enabled_for_company' => false]);
        \App\Core\Modules\CompanyModuleActivationReason::where('company_id', $this->co->id)->where('module_key', 'workforce_discipline')->delete();
        $this->assertFalse(DisciplineAutomation::enabled($this->co->fresh()));
    }

    public function test_concurrent_rules_versions_and_the_warning_draft_option(): void
    {
        $this->scene3();
        $first = $this->addRule(threshold: 2);
        $this->api($this->hr)->postJson('/api/workforce/discipline/automation/rules', ['natures' => [self::SAFETY, 'work_incident.conduct'], 'threshold' => 2, 'window_days' => 60,
            'effective_from' => now()->toDateString(), 'active' => true])->assertOk();
        Carbon::setTestNow('2026-12-15 09:00:00');
        $this->fact('2026-12-02');
        $this->fact('2026-12-03');
        $this->fact('2026-12-04');
        $this->enable(draft: true);
        $c = DisciplineCase::sole();
        $this->assertSame([$first, 'simplified', 'written_warning'], [(int) $c->auto_rule_id, $c->path, $c->planned_sanction], 'the oldest rule first ; the warning draft on option');
        $this->assertSame(1, DisciplineFact::where('state', 'eligible')->count(), 'each fact reserved once');

        // a changed rule takes a new version ; the case keeps the one that opened it
        $this->api($this->hr)->putJson("/api/workforce/discipline/automation/rules/{$first}", ['natures' => [self::SAFETY], 'threshold' => 4, 'window_days' => 30,
            'effective_from' => '2026-12-01', 'active' => true])->assertOk();
        $this->assertSame(2, DisciplineRule::find($first)->version);
        $this->assertSame(1, (int) $c->fresh()->auto_rule_version);

        // the impact preview opens nothing
        $before = DisciplineCase::count();
        $this->api($this->hr)->postJson('/api/workforce/discipline/automation/preview', ['natures' => [self::SAFETY], 'threshold' => 1 + 1, 'window_days' => 30,
            'effective_from' => '2026-12-01'])->assertOk()->assertJsonPath('employees', 0);
        $this->assertSame($before, DisciplineCase::count());
        $this->assertSame(1, MarketRuleSet::where('rule_key', 'discipline_prescription')->count());
    }

    public function test_settings_need_the_settings_permission(): void
    {
        $this->scene3();
        $this->api($this->mgr)->getJson('/api/workforce/discipline/automation')->assertForbidden();
        $this->api($this->salU)->putJson('/api/workforce/discipline/automation', ['enabled' => true, 'draft_warning' => false])->assertForbidden();
    }
}
