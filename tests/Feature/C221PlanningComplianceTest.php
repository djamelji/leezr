<?php

namespace Tests\Feature;

use App\Core\Markets\MarketRuleSet;
use App\Core\Models\Company;
use App\Core\Models\User;
use App\Core\Workforce\ConventionCategory;
use App\Core\Workforce\ConventionCollective;
use App\Core\Workforce\ConventionCollectiveRule;
use App\Core\Workforce\Employee;
use App\Core\Workforce\Establishment;
use App\Core\Workforce\Services\WorkforceRuleResolver;
use App\Core\Workforce\Shift;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BuildsPresenceCompany;
use Tests\TestCase;

/**
 * C2.2.1 (ADR-907) — finishing of the prospective planning compliance. Market values are the seeded ones (all « to
 * review ») ; any extra Market limit, convention or validation below is a FICTITIOUS fixture of the test database —
 * no legal value is published.
 */
class C221PlanningComplianceTest extends TestCase
{
    use BuildsPresenceCompany, RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function api(?User $u = null)
    {
        return $this->actingAs($u ?? $this->owner)->withHeaders(['X-Company-Id' => $this->co->id, 'X-Locale' => 'fr']);
    }

    private function setUpCompany(): void
    {
        $this->presenceCompany();
        Carbon::setTestNow('2026-11-25 10:00:00');
        app()->setLocale('fr');
    }

    private function person(string $name, array $terms = []): Employee
    {
        $e = Employee::create(['company_id' => $this->co->id, 'first_name' => $name, 'last_name' => 'C221', 'email' => uniqid().'@co.test', 'status' => 'active', 'hire_date' => '2026-01-01']);
        $c = $this->api()->postJson("/api/workforce/employees/{$e->id}/contracts", $terms + ['contract_type' => 'cdi', 'start_date' => '2026-01-01', 'work_model_key' => 'horaire', 'weekly_hours' => 35])->assertCreated()->json();
        $this->api()->postJson("/api/workforce/employees/{$e->id}/contracts/{$c['id']}/activate")->assertSuccessful();

        return $e;
    }

    private function raw(Employee $e, string $date, string $from, string $to, string $tz = 'Europe/Paris', ?string $endDate = null, string $status = Shift::STATUS_DRAFT): Shift
    {
        return Shift::withoutGlobalScopes()->forceCreate(['company_id' => $this->co->id, 'employee_id' => $e->id, 'date' => $date, 'start_at' => "$date $from:00",
            'end_at' => ($endDate ?? $date)." $to:00", 'timezone' => $tz, 'status' => $status]);
    }

    /** @param list<string> $dates */
    private function days(Employee $e, array $dates, string $from = '08:00', string $to = '14:00', string $tz = 'Europe/Paris'): array
    {
        return array_map(fn ($d) => $this->raw($e, $d, $from, $to, $tz)->id, $dates);
    }

    private function range(string $from, int $n): array
    {
        return array_map(fn ($k) => Carbon::parse($from)->addDays($k)->toDateString(), range(0, $n - 1));
    }

    private function board(string $from, string $to, Employee $e): array
    {
        return $this->api()->getJson("/api/workforce/planning/compliance?from=$from&to=$to&employee_ids[]={$e->id}")->assertOk()->json('employees.0');
    }

    private function publish(array $ids, array $extra = [])
    {
        return $this->api()->postJson('/api/workforce/planning/shifts/publish', ['shift_ids' => $ids] + $extra);
    }

    private function market(string $key, array $value, bool $validated = false): void
    {
        $r = MarketRuleSet::query()->create(['market_key' => 'FR', 'domain' => 'workforce', 'rule_key' => $key, 'scope' => 'national', 'value' => $value,
            'effective_from' => '2000-01-01', 'source' => 'FICTIF', 'reference' => 'FICTIF — recette', 'review_status' => 'to_review']);
        if ($validated) {
            $r->forceFill(['review_status' => 'validated', 'reviewed_value' => $r->value])->save();
        }
    }

    private function findings(array $p, string $check): array
    {
        return collect($p['findings'])->where('check', $check)->values()->all();
    }

    // ── 1. weekly rest ──────────────────────────────────────────────────────────────────────────────────────────────

    public function test_weekly_rest_follows_the_civil_week_up_to_twelve_consecutive_days_and_not_thirteen(): void
    {
        $this->setUpCompany();
        // Cass. soc. 13 Nov 2025 n° 24-10.733 : a rest of 24 h in EACH civil week, not necessarily after six days of work.
        // Tue 8 Dec → Sat 19 Dec (12 days) : rest on Monday 7 then on Sunday 20 — each week keeps its rest.
        $e = $this->person('Douze');
        $this->days($e, $this->range('2026-12-08', 12));
        $p = $this->board('2026-12-07', '2026-12-20', $e);
        $this->assertSame('pass', $p['checks']['weekly_rest']);
        $this->assertSame([], $this->findings($p, 'weekly_rest'));
        $this->assertContains('weekly_rest', $p['verified']);

        // 13 days (Tue 8 → Sun 20) : the second civil week has no 24 h rest left ⇒ breach
        $f = $this->person('Treize');
        $this->days($f, $this->range('2026-12-08', 13));
        $q = $this->board('2026-12-07', '2026-12-20', $f);
        $w = $this->findings($q, 'weekly_rest');
        $this->assertCount(1, $w);
        $this->assertSame(['2026-12-14', '2026-12-20'], [$w[0]['dates'][0], $w[0]['dates'][6]]);
        $this->assertSame('blocking', $w[0]['severity']);
    }

    public function test_a_sunday_rest_straddling_into_monday_counts_and_nights_are_measured_in_real_time(): void
    {
        $this->setUpCompany();
        // Mon → Sat until 18:00, back on Monday 08:00 : 38 h of rest, 30 h of them inside the week — the textbook case
        $e = $this->person('Dimanche');
        $this->days($e, $this->range('2026-12-07', 6), '10:00', '18:00');
        $this->days($e, ['2026-12-14'], '08:00', '12:00');
        $this->assertSame('pass', $this->board('2026-12-07', '2026-12-13', $e)['checks']['weekly_rest']);

        // nights Mon → Fri 22:00 → 06:00 : the last one ends Saturday 06:00, next night Monday 22:00 — 64 h, 42 h in the week
        $n = $this->person('Nuit');
        foreach ($this->range('2026-12-07', 5) as $d) {
            $this->raw($n, $d, '22:00', '06:00', 'Europe/Paris', Carbon::parse($d)->addDay()->toDateString());
        }
        $this->raw($n, '2026-12-14', '22:00', '06:00', 'Europe/Paris', '2026-12-15');
        $p = $this->board('2026-12-07', '2026-12-13', $n);
        $this->assertSame('pass', $p['checks']['weekly_rest']);

        // daylight saving (Sunday 28 March 2027) : Sat 21:00 → Mon 08:00 is 35 h on the wall clock but 34 h in reality ⇒ breach
        $d = $this->person('Heure');
        $this->days($d, $this->range('2027-03-22', 6), '13:00', '21:00');
        $this->days($d, ['2027-03-29'], '08:00', '12:00');
        $w = $this->findings($this->board('2027-03-22', '2027-03-28', $d), 'weekly_rest');
        $this->assertCount(1, $w, 'the real elapsed time is measured, not the wall clock');
    }

    public function test_the_platform_sees_the_essential_referential_of_a_market(): void
    {
        $this->setUpCompany();
        MarketRuleSet::query()->where('rule_key', 'rest_weekly_min')->delete();
        $rows = collect(app(\App\Modules\Platform\Markets\Rules\MarketRulesController::class)->index('FR')->getData(true)['essential'])->keyBy('rule_key');
        $this->assertSame('missing', $rows['rest_weekly_min']['status']);
        $this->assertSame('to_review', $rows['rest_daily_min']['status'], 'the historic French values stay « to review », never shown validated');
        $this->assertSame(['weekly_reference_period', 'rest_daily_min', 'rest_weekly_min', 'daily_hours_max', 'weekly_hours_max'], $rows->keys()->all());
    }

    public function test_the_reference_week_is_the_markets_and_is_cut_in_the_employees_zone(): void
    {
        $this->setUpCompany();
        // same 12-day series : Monday weeks pass, Sunday weeks (a FICTITIOUS Market setting here) do not
        $e = $this->person('Semaine');
        $this->days($e, $this->range('2026-12-08', 12), '08:00', '16:00');
        $this->assertSame('pass', $this->board('2026-12-07', '2026-12-20', $e)['checks']['weekly_rest']);
        MarketRuleSet::query()->where('rule_key', 'weekly_reference_period')->get()->each(fn ($r) => $r->forceFill(['value' => ['start_day' => 'sunday', 'start_time' => '00:00', 'unit' => 'week']])->save());
        $p = $this->board('2026-12-06', '2026-12-19', $e);
        $w = $this->findings($p, 'weekly_rest');
        $this->assertCount(1, $w);
        $this->assertSame('2026-12-13', $w[0]['dates'][0], 'the week from Sunday 13 to Saturday 19 is fully worked');
        $this->assertContains('weekly_reference_period', collect($p['unverifiable'])->firstWhere('key', 'to_review')['detail']['rules'], 'the week itself is a value to review');

        // Réunion (UTC+4) : the civil week ends Monday 00:00 in Réunion — 3 h before Monday 00:00 in Paris. A rest from
        // Sunday 01:00 to Monday 12:00 (35 h) has only 23 h inside the Réunion week ⇒ breach (it would pass cut in Paris).
        $re = Establishment::query()->create(['company_id' => $this->co->id, 'name' => 'Dépôt Réunion', 'timezone' => 'Indian/Reunion', 'subdivision_key' => null]);
        MarketRuleSet::query()->where('rule_key', 'weekly_reference_period')->get()->each(fn ($r) => $r->forceFill(['value' => ['start_day' => 'monday', 'start_time' => '00:00', 'unit' => 'week']])->save());
        $r = $this->person('Réunion', ['establishment_id' => $re->id]);
        $this->days($r, $this->range('2026-12-07', 6), '08:00', '12:00', 'Indian/Reunion');
        $this->raw($r, '2026-12-13', '00:00', '01:00', 'Indian/Reunion');
        $this->raw($r, '2026-12-14', '12:00', '16:00', 'Indian/Reunion');
        $q = $this->board('2026-12-07', '2026-12-13', $r);
        $this->assertSame('Indian/Reunion', $q['zone']);
        $this->assertCount(1, $this->findings($q, 'weekly_rest'));
    }

    public function test_one_rest_counted_for_two_weeks_is_a_question_for_the_legal_reviewer_and_needs_an_explicit_acknowledgement(): void
    {
        $this->setUpCompany();
        // Week 1 Mon → Sat 16:00-24:00, week 2 Tue → Sun 08:00-16:00 : the only rest is Sun 00:00 → Tue 08:00 (56 h), 24 h in
        // each week. Two weekly rests of 35 h would need 70 h : whether one rest may serve both weeks is not settled here.
        $e = $this->person('Partage');
        $ids = [];
        foreach ($this->range('2026-12-07', 6) as $d) {
            $ids[] = $this->raw($e, $d, '16:00', '00:00', 'Europe/Paris', Carbon::parse($d)->addDay()->toDateString())->id;
        }
        $ids = [...$ids, ...$this->days($e, $this->range('2026-12-15', 6), '08:00', '16:00')];
        $p = $this->board('2026-12-07', '2026-12-20', $e);
        $u = collect($p['unverifiable'])->firstWhere('key', 'interpretation:weekly_rest:2026-12-14');
        $this->assertSame(['interpretation', true], [$u['cause'], $u['critical']]);
        $this->assertSame('not_verifiable', $p['checks']['weekly_rest']);
        $this->assertSame([], $this->findings($p, 'weekly_rest'), 'neither a breach nor a pass : not presumed either way');

        $this->publish($ids)->assertStatus(422)->assertJsonPath('code', 'planning_compliance_ack_required');
        $this->publish($ids, ['acknowledge_unverifiable' => true])->assertStatus(422)->assertJsonPath('code', 'planning_compliance_ack_required'); // a reason is required
        $this->publish($ids, ['acknowledge_unverifiable' => true, 'compliance_reason' => 'Rotation validée, question transmise au juriste'])->assertOk();
        $c = Shift::query()->find($ids[0])->metadata['compliance'];
        $this->assertSame('unverified', $c['status'], 'published « not verified », never « compliant »');
        $this->assertSame('interpretation:weekly_rest:2026-12-14', $c['unverified_acknowledged'][0]['key']);
        $this->assertSame($this->owner->id, $c['acknowledged_by']);
        $this->assertSame('Rotation validée, question transmise au juriste', \App\Core\Audit\CompanyAuditLog::query()->where('action', 'shifts.published')->latest('id')->first()->metadata['compliance']['reason']);
    }

    public function test_a_shared_rest_is_seen_whatever_the_published_range_and_a_week_with_its_own_rest_does_not_claim_it(): void
    {
        $this->setUpCompany();
        // week 1 published first (its rest : after Saturday midnight) ; week 2 Tue → Sat published ; then Sunday alone
        $e = $this->person('Dimanche seul');
        $w1 = [];
        foreach ($this->range('2026-12-07', 6) as $d) {
            $w1[] = $this->raw($e, $d, '16:00', '00:00', 'Europe/Paris', Carbon::parse($d)->addDay()->toDateString())->id;
        }
        $this->publish($w1)->assertOk();
        $this->publish($this->days($e, $this->range('2026-12-15', 5), '08:00', '16:00'))->assertOk(); // its rest : Saturday 16:00 onwards
        $sunday = $this->days($e, ['2026-12-20'], '08:00', '16:00');
        $this->publish($sunday)->assertStatus(422)->assertJsonPath('code', 'planning_compliance_ack_required')
            ->assertJsonPath('compliance.critical_unverifiable.0.key', 'interpretation:weekly_rest:2026-12-14');

        // a week with its OWN full rest inside does not claim the rest it shares with the next week
        $f = $this->person('Repos propre');
        $this->days($f, ['2026-12-07', '2026-12-08', '2026-12-11', '2026-12-12', '2026-12-13'], '08:00', '16:00'); // Wed–Thu free
        $this->days($f, $this->range('2026-12-15', 6), '08:00', '16:00');
        $p = $this->board('2026-12-07', '2026-12-20', $f);
        $this->assertNull(collect($p['unverifiable'])->first(fn ($u) => str_starts_with($u['key'], 'interpretation:')));
        $this->assertSame('pass', $p['checks']['weekly_rest']);
    }

    // ── 2. worked days per week ─────────────────────────────────────────────────────────────────────────────────────

    public function test_worked_days_per_week_is_distinct_from_consecutive_days_and_comes_from_the_rule_engine(): void
    {
        $this->setUpCompany();
        $e = $this->person('Sept');
        // 7 worked dates in the week AND a 44 h rest inside it (Mon 02:00 → Tue 22:00) : weekly rest met, 7 days worked
        $this->raw($e, '2026-12-07', '00:00', '02:00');
        $this->raw($e, '2026-12-08', '22:00', '23:00');
        $this->days($e, $this->range('2026-12-09', 5), '10:00', '14:00'); // 11 h after Tuesday 23:00 : only the days are at stake
        $p = $this->board('2026-12-07', '2026-12-13', $e);
        $this->assertSame('pass', $p['checks']['weekly_rest']);
        $this->assertSame('pass', $p['checks']['daily_rest']);
        $this->assertSame('not_verifiable', $p['checks']['work_days_week'], 'no Market value is published : not verifiable, never presumed');
        $this->assertFalse(collect($p['unverifiable'])->firstWhere('key', 'missing:work_days_week')['critical']);

        // FICTITIOUS recipe value (test database only) : 6 days per week ⇒ the 7th date is a breach, from the Market
        $this->market('work_days_week_max', ['amount' => 6, 'unit' => 'days']);
        $p = $this->board('2026-12-07', '2026-12-13', $e);
        $f = $this->findings($p, 'work_days_week')[0];
        $this->assertSame([7, 6, 'market_law', 'to_review', 'blocking'], [$f['observed'], $f['limit'], $f['rule']['source'], $f['rule']['review_status'], $f['severity']]);
        $this->assertSame([], $this->findings($p, 'consecutive_legal'), 'no limit on consecutive days is published : none is invented');

        // 12 consecutive days, 6 per civil week : the weekly limit is met ; a FICTITIOUS consecutive limit of 10 is a separate rule
        $s = $this->person('Série');
        $this->days($s, $this->range('2026-12-08', 12));
        $q = $this->board('2026-12-07', '2026-12-20', $s);
        $this->assertSame('pass', $q['checks']['work_days_week']);
        $this->market('consecutive_work_days_max', ['amount' => 10, 'unit' => 'days']);
        $q = $this->board('2026-12-07', '2026-12-20', $s);
        $this->assertSame('pass', $q['checks']['work_days_week']);
        $this->assertSame([12, 10], [$this->findings($q, 'consecutive_legal')[0]['observed'], $this->findings($q, 'consecutive_legal')[0]['limit']]);
    }

    public function test_worked_days_follow_the_convention_population_and_a_stricter_company_policy(): void
    {
        $this->setUpCompany();
        $this->market('work_days_week_max', ['amount' => 6, 'unit' => 'days']);
        $cc = ConventionCollective::query()->create(['idcc' => 'TST2', 'full_name' => 'FICTIF', 'short_name' => 'FICTIF', 'market_key' => 'FR', 'is_active' => true]);
        $this->co->forceFill(['default_convention_collective_id' => $cc->id, 'convention_confirmed_at' => now()])->save();
        $roulant = ConventionCategory::query()->create(['market_key' => 'FR', 'convention_collective_id' => $cc->id, 'key' => 'roulant', 'label' => 'Personnel roulant', 'source' => 'FICTIF']);
        $rule = ConventionCollectiveRule::query()->create(['convention_collective_id' => $cc->id, 'domain' => 'workforce', 'rule_type' => 'working_time', 'rule_key' => 'work_days_week_max',
            'value' => ['amount' => 5], 'population' => ['categories' => ['roulant']], 'effective_from' => '2026-01-01', 'override_mode' => 'replace', 'source' => 'FICTIF', 'reference' => 'FICTIF — annexe roulants', 'review_status' => 'to_review']);
        $rule->forceFill(['review_status' => 'validated', 'reviewed_value' => $rule->value])->save(); // FICTITIOUS validation (test database)
        $driver = $this->person('Livreur', ['time_basis' => 'full_time', 'category_ref_id' => $roulant->id]);
        $office = $this->person('Bureau');
        foreach ([$driver, $office] as $p) {
            $this->days($p, $this->range('2026-12-07', 6));
        }
        $d = $this->findings($this->board('2026-12-07', '2026-12-13', $driver), 'work_days_week')[0];
        $this->assertSame([6, 5, 'convention'], [$d['observed'], $d['limit'], $d['rule']['source']]);
        $this->assertSame(['categories' => ['roulant']], $d['rule']['population']['population']);
        $this->assertSame('pass', $this->board('2026-12-07', '2026-12-13', $office)['checks']['work_days_week'], 'not the driver\'s population : Market 6');

        // a stricter internal policy (2 rest days) is an ADDITIONAL condition with the company's behaviour, not a legal rule
        $resolver = app(WorkforceRuleResolver::class);
        $resolver->setOrganizationRule(Company::query()->find($this->co->id), 'weekly_rest_days', 2, Carbon::parse('2026-01-01'));
        $resolver->setOrganizationRule(Company::query()->find($this->co->id), 'consecutive_days_behavior', 'block', Carbon::parse('2026-01-01'));
        $c = $this->findings($this->board('2026-12-07', '2026-12-13', $office), 'company_rest_days')[0];
        $this->assertSame(['company', 'blocking', 1, 2], [$c['kind'], $c['severity'], $c['observed'], $c['limit']]);
    }

    public function test_a_night_touching_a_seventh_calendar_day_is_a_reading_to_settle_not_a_presumed_breach(): void
    {
        $this->setUpCompany();
        $this->market('work_days_week_max', ['amount' => 6, 'unit' => 'days']);
        $e = $this->person('Nuit');
        $this->days($e, $this->range('2026-12-07', 5)); // Mon → Fri
        $this->raw($e, '2026-12-12', '22:00', '04:00', 'Europe/Paris', '2026-12-13'); // Saturday night ends on Sunday
        $p = $this->board('2026-12-07', '2026-12-13', $e);
        $this->assertSame([], $this->findings($p, 'work_days_week'));
        $u = collect($p['unverifiable'])->firstWhere('key', 'interpretation:work_days_week:2026-12-07');
        $this->assertSame(['interpretation', true], [$u['cause'], $u['critical']]);
        $this->assertStringContainsString('7 jours calendaires', $u['message']);
    }

    // ── 3. unknown compliance ───────────────────────────────────────────────────────────────────────────────────────

    public function test_compliant_non_compliant_and_not_verifiable_are_kept_apart_and_a_critical_unknown_is_never_waved_through(): void
    {
        $this->setUpCompany();
        $e = $this->person('Statuts');
        $ok = $this->days($e, $this->range('2026-12-07', 5));
        // values to review only : checked, published without acknowledgement, recorded « not verified » with what passed
        $res = $this->publish($ok)->assertOk();
        $c = Shift::query()->find($ok[0])->metadata['compliance'];
        $this->assertSame('unverified', $c['status']);
        $this->assertNull($c['unverified_acknowledged'] ?? null, 'nothing critical was unknown : no acknowledgement asked');
        $p = $this->board('2026-12-07', '2026-12-13', $e);
        $this->assertEqualsCanonicalizing(['daily_rest', 'daily_max', 'weekly_max', 'weekly_rest'], array_values(array_intersect($p['verified'], \App\Modules\Workforce\Planning\Compliance\PlanningComplianceEngine::CRITICAL)));
        $this->assertFalse($p['validated_only'], 'checked against values not legally validated : said');
        $this->assertSame('validation', collect($p['unverifiable'])->firstWhere('key', 'to_review')['cause']);

        // the Market's essential referential missing (no reference week) : refused outright — no checkbox lifts it, only
        // the Platform completes the Market (C2.2.1 review) ; a breach is never lifted either
        MarketRuleSet::query()->where('rule_key', 'weekly_reference_period')->delete();
        $more = $this->days($e, $this->range('2026-12-14', 5));
        $r = $this->publish($more)->assertStatus(422)->assertJsonPath('code', 'planning_compliance_referential_incomplete');
        $this->assertTrue($r->json('compliance.referential_incomplete'));
        $this->assertSame('reference_period', $r->json('compliance.referential_missing.0.key'));
        $this->assertStringContainsString('« FR »', $r->json('message'));
        $this->publish($more, ['acknowledge_unverifiable' => true, 'compliance_reason' => 'Semaine de référence non publiée'])->assertStatus(422)
            ->assertJsonPath('code', 'planning_compliance_referential_incomplete');
        $this->assertSame(0, Shift::query()->whereIn('id', $more)->where('status', 'published')->count());
    }

    public function test_a_replacement_follows_the_same_publication_controls_and_a_missing_referential_is_never_acknowledged(): void
    {
        $this->setUpCompany();
        $a = $this->person('Titulaire');
        $b = $this->person('Remplaçant');
        $s = $this->raw($a, '2026-12-09', '08:00', '12:00')->id;
        $this->publish([$s])->assertOk();
        MarketRuleSet::query()->where('rule_key', 'weekly_reference_period')->delete();
        $body = ['employee_id' => $b->id, 'start_at' => '2026-12-09 08:00:00', 'end_at' => '2026-12-09 12:00:00'];
        $this->api()->postJson("/api/workforce/planning/shifts/$s/replace", $body)->assertStatus(422)->assertJsonPath('code', 'planning_compliance_referential_incomplete');
        $this->api()->postJson("/api/workforce/planning/shifts/$s/replace", $body + ['acknowledge_unverifiable' => true, 'compliance_reason' => 'Remplacement urgent, semaine non publiée'])
            ->assertStatus(422)->assertJsonPath('code', 'planning_compliance_referential_incomplete');
        $this->assertSame(0, Shift::query()->where('replaces_shift_id', $s)->count(), 'rolled back : no replacement created');
        $this->assertSame('published', Shift::query()->find($s)->status);
    }

    // ── 4. selective publication ────────────────────────────────────────────────────────────────────────────────────

    public function test_selective_publication_publishes_only_the_eligible_shifts_recomputed_by_the_server_with_their_dependencies(): void
    {
        $this->setUpCompany();
        $e = $this->person('Sélection');
        $other = $this->person('Autre');
        $a = $this->raw($e, '2026-12-07', '08:00', '14:00')->id;             // fine
        $b = $this->raw($e, '2026-12-08', '14:00', '22:00')->id;             // fine alone …
        $c = $this->raw($e, '2026-12-09', '07:00', '12:00')->id;             // … but 9 h of rest after B : only one of the two
        $d = $this->raw($e, '2026-12-10', '06:00', '19:00')->id;             // 13 h : blocked on its own
        $published = $this->raw($other, '2026-12-08', '14:00', '22:00', 'Europe/Paris', null, Shift::STATUS_PUBLISHED)->id;
        $x = $this->raw($other, '2026-12-09', '07:00', '12:00')->id;         // 9 h after an already PUBLISHED shift
        $y = $this->raw($other, '2026-12-11', '08:00', '12:00')->id;         // fine
        $this->raw($other, '2026-12-11', '20:00', '23:00');                  // a draft OUTSIDE the selection : not published, not counted
        $sel = [$a, $b, $c, $d, $x, $y];

        $this->publish($sel)->assertStatus(422)->assertJsonPath('code', 'planning_compliance_blocked'); // all-or-nothing stays the default
        $preview = $this->api()->postJson('/api/workforce/planning/shifts/publish/preview', ['shift_ids' => $sel])->assertOk();
        $plan = $preview->json('plan');
        $this->assertSame([$a, $b, $y], $plan['publish']);
        $kept = collect($plan['keep_draft'])->keyBy('shift_id');
        $this->assertEqualsCanonicalizing([$c, $d, $x], $kept->keys()->all());
        $this->assertSame('daily_rest', $kept[$c]['reasons'][0]['check'], 'C depends on B');
        $this->assertSame('daily_max', $kept[$d]['reasons'][0]['check']);
        $this->assertSame('daily_rest', $kept[$x]['reasons'][0]['check'], 'X depends on a published shift');

        // the publisher must send what was shown : a stale list is refused, nothing published
        $this->publish($sel, ['expected_shift_ids' => [$a, $b, $c, $y]])->assertStatus(422)->assertJsonPath('code', 'planning_compliance_plan_changed')
            ->assertJsonPath('plan.publish', [$a, $b, $y]);
        $this->assertSame(0, Shift::query()->whereIn('id', $sel)->where('status', 'published')->count());

        $this->publish($sel, ['expected_shift_ids' => $plan['publish']])->assertOk();
        $this->assertSame([$a, $b, $y], Shift::query()->whereIn('id', $sel)->where('status', 'published')->orderBy('id')->pluck('id')->all());
        $this->assertSame(['draft', 'draft', 'draft'], Shift::query()->whereIn('id', [$c, $d, $x])->pluck('status')->unique()->pad(3, 'draft')->all());
        $audit = \App\Core\Audit\CompanyAuditLog::query()->where('action', 'shifts.published')->latest('id')->first()->metadata;
        $this->assertEqualsCanonicalizing([$c, $d, $x], $audit['compliance']['kept_draft'], 'the drafts left behind are recorded');

        // nothing eligible : said, nothing published
        $this->publish([$d], ['expected_shift_ids' => []])->assertStatus(422)->assertJsonPath('code', 'planning_compliance_nothing_eligible');
    }

    // ── 5. conventions ──────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_targeted_conventional_rule_identified_but_not_validated_is_never_applied_as_a_validated_obligation(): void
    {
        $this->setUpCompany();
        $cc = ConventionCollective::query()->create(['idcc' => 'TST3', 'full_name' => 'FICTIF', 'short_name' => 'FICTIF', 'market_key' => 'FR', 'is_active' => true]);
        $this->co->forceFill(['default_convention_collective_id' => $cc->id, 'convention_confirmed_at' => now()])->save();
        $roulant = ConventionCategory::query()->create(['market_key' => 'FR', 'convention_collective_id' => $cc->id, 'key' => 'roulant', 'label' => 'Personnel roulant', 'source' => 'FICTIF']);
        $rule = ConventionCollectiveRule::query()->create(['convention_collective_id' => $cc->id, 'domain' => 'workforce', 'rule_type' => 'working_time', 'rule_key' => 'daily_rest_min_hours',
            'value' => ['amount' => 12], 'population' => ['categories' => ['roulant']], 'effective_from' => '2026-01-01', 'override_mode' => 'replace', 'source' => 'FICTIF', 'reference' => 'FICTIF — annexe roulants', 'review_status' => 'to_review']);
        $driver = $this->person('Livreur', ['time_basis' => 'full_time', 'category_ref_id' => $roulant->id]);
        $ids = [$this->raw($driver, '2026-12-08', '10:00', '19:30')->id, $this->raw($driver, '2026-12-09', '07:00', '12:00')->id]; // 11 h 30 of rest

        $p = $this->board('2026-12-07', '2026-12-13', $driver);
        $this->assertSame([], $this->findings($p, 'daily_rest'), 'the 12 h provision is NOT applied : the Market minimum (11 h) is what is checked');
        $u = collect($p['unverifiable'])->firstWhere('key', 'convention:daily_rest_min_hours');
        $this->assertSame(['validation', false, 'not_validated', false], [$u['cause'], $u['critical'], $u['detail']['reason'], $u['detail']['applied']]);
        $this->assertSame(['categories' => ['roulant']], $u['detail']['population']['population'], 'identified for the driver\'s population');
        $this->assertStringContainsString('non validée', $u['message']);
        $this->assertStringContainsString('12 h', $u['message'], 'the provision identified is named with its value …');
        $this->assertStringContainsString('roulant', $u['message'], '… and its population');
        $this->assertNotSame('compliant', $p['status']);
        $resolved = app(WorkforceRuleResolver::class)->resolveWorkTimeRules(Company::query()->find($this->co->id), Carbon::parse('2026-12-09'), $driver->currentContract)['daily_rest_min_hours'];
        $this->assertSame(['market_law', 11], [$resolved['source'], (int) $resolved['value']], 'the binding value stays the Market\'s');

        $this->publish($ids)->assertOk();
        $this->assertSame('unverified', Shift::query()->find($ids[0])->metadata['compliance']['status'], 'published « not verified », never presented as conventionally compliant');

        // only once validated (FICTITIOUS validation, test database) does it bind — and block
        $rule->forceFill(['review_status' => 'validated', 'reviewed_value' => $rule->value])->save();
        $next = [$this->raw($driver, '2026-12-15', '10:00', '19:30')->id, $this->raw($driver, '2026-12-16', '07:00', '12:00')->id];
        $f = collect($this->publish($next)->assertStatus(422)->json('compliance.employees.0.findings'))->firstWhere('check', 'daily_rest');
        $this->assertSame(['convention', 'validated', 720], [$f['rule']['source'], $f['rule']['review_status'], $f['limit']]);
    }
}
