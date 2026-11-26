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
use App\Modules\Workforce\UseCases\CreateShiftUseCase;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BuildsPresenceCompany;
use Tests\TestCase;

/**
 * C2.2 (ADR-907) — prospective planning compliance. Market values are the seeded ones (all « to review ») ; the
 * convention and any extra Market limit are FICTITIOUS test fixtures, « validated » only in the test database.
 */
class C22PlanningComplianceTest extends TestCase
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
        $e = Employee::create(['company_id' => $this->co->id, 'first_name' => $name, 'last_name' => 'C22', 'email' => uniqid().'@co.test', 'status' => 'active', 'hire_date' => '2026-01-01']);
        $c = $this->api()->postJson("/api/workforce/employees/{$e->id}/contracts", $terms + ['contract_type' => 'cdi', 'start_date' => '2026-01-01', 'work_model_key' => 'horaire', 'weekly_hours' => 35])->assertCreated()->json();
        $this->api()->postJson("/api/workforce/employees/{$e->id}/contracts/{$c['id']}/activate")->assertSuccessful();

        return $e;
    }

    /** A draft through the normal path (historic per-shift checks apply). */
    private function draft(Employee $e, string $date, string $from, string $to, string $tz = 'Europe/Paris', ?string $endDate = null): Shift
    {
        return app(CreateShiftUseCase::class)->execute(companyId: $this->co->id, employeeId: $e->id, date: $date, startAt: "$date $from:00",
            endAt: ($endDate ?? $date)." $to:00", timezone: $tz, skipOverstaffing: true);
    }

    /** A draft written as it stands (imported, or created before a rule was tightened) — the publication must still decide. */
    private function raw(Employee $e, string $date, string $from, string $to, string $tz = 'Europe/Paris', ?string $endDate = null): Shift
    {
        return Shift::withoutGlobalScopes()->forceCreate(['company_id' => $this->co->id, 'employee_id' => $e->id, 'date' => $date, 'start_at' => "$date $from:00",
            'end_at' => ($endDate ?? $date)." $to:00", 'timezone' => $tz, 'status' => Shift::STATUS_DRAFT]);
    }

    private function publish(array $ids, ?string $reason = null)
    {
        return $this->api()->postJson('/api/workforce/planning/shifts/publish', ['shift_ids' => $ids] + ($reason ? ['compliance_reason' => $reason] : []));
    }

    private function findings($res, string $check): array
    {
        return collect($res->json('compliance.employees') ?? $res->json('employees'))->flatMap(fn ($e) => $e['findings'])->where('check', $check)->values()->all();
    }

    private function week(Employee $e, array $dates, string $from = '08:00', string $to = '14:00'): array
    {
        return array_map(fn ($d) => $this->draft($e, $d, $from, $to)->id, $dates);
    }

    public function test_seven_days_in_one_reference_week_are_blocked_at_publication_and_no_confirmation_lifts_it(): void
    {
        $this->setUpCompany();
        $e = $this->person('Livreur');
        $ids = $this->week($e, ['2026-12-07', '2026-12-08', '2026-12-09', '2026-12-10', '2026-12-11', '2026-12-12']);
        // the 7th draft is accepted (historic per-shift checks pass) but answered with an ANTICIPATED alert
        $seventh = $this->api()->postJson('/api/workforce/planning/shifts', ['employee_id' => $e->id, 'date' => '2026-12-13', 'start_at' => '2026-12-13 08:00:00', 'end_at' => '2026-12-13 14:00:00', 'timezone' => 'Europe/Paris'])
            ->assertCreated();
        $this->assertSame('blocking', $seventh->json('compliance.status'));
        $this->assertSame('weekly_rest', $seventh->json('compliance.findings.0.check'));
        $ids[] = $seventh->json('id');

        $preview = $this->api()->postJson('/api/workforce/planning/shifts/publish/preview', ['shift_ids' => $ids])->assertOk();
        $res = $this->publish($ids)->assertStatus(422)->assertJsonPath('code', 'planning_compliance_blocked');
        $f = $this->findings($res, 'weekly_rest')[0];
        $this->assertSame($this->findings($preview, 'weekly_rest')[0]['message'], $f['message'], 'the preview says exactly what the server decides');
        $this->assertSame(['blocking', 1080, 2100, 'market_law', 'to_review', 'Code du travail L3132-2'], [$f['severity'], $f['observed'], $f['limit'], $f['rule']['source'], $f['rule']['review_status'], $f['rule']['reference']]);
        $this->assertStringContainsString('lundi 7 déc.', $f['message']);
        $this->assertNotEmpty($f['action']);
        $this->assertNotNull($f['rule']['derogation'], 'imperative : no derogation offered');
        // a « confirmation » with a reason does not lift an imperative rule, nor does an overstaffing acknowledgement
        $this->publish($ids, 'Je confirme, urgence client')->assertStatus(422)->assertJsonPath('code', 'planning_compliance_blocked');
        $this->assertSame(0, Shift::query()->whereIn('id', $ids)->where('status', 'published')->count(), 'atomic : nothing published');
    }

    public function test_eight_consecutive_days_across_two_weeks_are_evaluated_without_arbitrary_block_and_never_called_compliant(): void
    {
        $this->setUpCompany();
        $e = $this->person('Livreur');
        $ids = $this->week($e, ['2026-12-09', '2026-12-10', '2026-12-11', '2026-12-12', '2026-12-13', '2026-12-14', '2026-12-15', '2026-12-16']);
        $res = $this->publish($ids)->assertOk();
        $this->assertSame(8, Shift::query()->whereIn('id', $ids)->where('status', 'published')->count());
        $report = $this->api()->getJson('/api/workforce/planning/compliance?from=2026-12-07&to=2026-12-20')->assertOk();
        $p = $report->json('employees.0');
        $this->assertSame('unverified', $p['status'], 'never « compliant » : legal limit on consecutive days not published, Market values to review');
        $this->assertSame('pass', $p['checks']['weekly_rest'], 'a rest on each side of the series, inside each reference week');
        $this->assertContains('missing:consecutive_legal', array_column($p['unverifiable'], 'key'));
        $this->assertContains('to_review', array_column($p['unverifiable'], 'key'));

        // a COMPANY constraint is an additional condition with its own behaviour : approve = a written reason
        $resolver = app(WorkforceRuleResolver::class);
        $resolver->setOrganizationRule(Company::query()->find($this->co->id), 'max_consecutive_work_days', 6, Carbon::parse('2026-01-01'));
        $resolver->setOrganizationRule(Company::query()->find($this->co->id), 'consecutive_days_behavior', 'approve', Carbon::parse('2026-01-01'));
        // 7 days in a row Wed 23 → Tue 29 : each reference week keeps its weekly rest, only the company limit (6) is exceeded
        $next = array_map(fn ($d) => $this->raw($e, $d, '08:00', '14:00')->id, ['2026-12-23', '2026-12-24', '2026-12-25', '2026-12-26', '2026-12-27', '2026-12-28', '2026-12-29']);
        $refused = $this->publish($next)->assertStatus(422)->assertJsonPath('code', 'planning_compliance_reason_required');
        $this->assertSame('approval', $this->findings($refused, 'company_consecutive')[0]['severity']);
        $this->publish($next, 'Renfort de fin d\'année validé par la direction')->assertOk();
        $this->assertSame('Renfort de fin d\'année validé par la direction', \App\Core\Audit\CompanyAuditLog::query()->where('action', 'shifts.published')->latest('id')->first()->metadata['compliance']['reason']);
        $this->assertSame('Renfort de fin d\'année validé par la direction', Shift::query()->find($next[0])->metadata['compliance']['reason']);
    }

    public function test_insufficient_daily_rest_daily_and_weekly_maximum_are_blocked_at_publication_even_written_directly(): void
    {
        $this->setUpCompany();
        $e = $this->person('RH');
        // the normal path refuses at once (historic) …
        $this->draft($e, '2026-12-08', '14:00', '22:00');
        $this->api()->postJson('/api/workforce/planning/shifts', ['employee_id' => $e->id, 'date' => '2026-12-09', 'start_at' => '2026-12-09 07:00:00', 'end_at' => '2026-12-09 12:00:00', 'timezone' => 'Europe/Paris'])->assertStatus(422);
        // … and a draft written directly (API import, rule tightened since) is stopped when published
        $tue = Shift::query()->where('employee_id', $e->id)->value('id');
        $wed = $this->raw($e, '2026-12-09', '07:00', '12:00')->id;
        $res = $this->publish([$tue, $wed])->assertStatus(422);
        $f = $this->findings($res, 'daily_rest')[0];
        $this->assertSame('Repos insuffisant entre mardi 8 déc. 22:00 et mercredi 9 déc. 07:00 : 9 h (minimum 11 h).', $f['message']);
        $this->assertStringContainsString('mercredi 9 déc. 09:00', $f['action']);

        $long = $this->raw($e, '2026-12-15', '07:00', '18:30')->id; // 11 h 30 in one day
        $this->assertSame([690, 600], array_values(array_intersect_key($this->findings($this->publish([$long])->assertStatus(422), 'daily_max')[0], array_flip(['observed', 'limit']))));
        $five = array_map(fn ($d) => $this->raw($e, $d, '07:00', '17:00')->id, ['2026-12-21', '2026-12-22', '2026-12-23', '2026-12-24', '2026-12-25']);
        $this->raw($e, '2026-12-26', '07:00', '09:00');
        $w = $this->findings($this->publish($five)->assertStatus(422), 'weekly_max')[0];
        // C2.2.1 — the publication judges the planning AS IT WILL BE PUBLISHED : the Saturday draft stays out (50 h > 48 h) ;
        // the forecast board, drafts included, still counts it (52 h)
        $this->assertSame([3000, 2880], [$w['observed'], $w['limit']], 'published + batch : 50 h > 48 h');
        $board = $this->api()->getJson('/api/workforce/planning/compliance?from=2026-12-21&to=2026-12-27')->assertOk();
        $this->assertSame(3120, $this->findings($board, 'weekly_max')[0]['observed'], 'the forecast counts every draft : 52 h');
    }

    public function test_a_conventional_rule_applies_to_its_population_only_and_a_missing_or_unvalidated_rule_is_not_verifiable(): void
    {
        $this->setUpCompany();
        $cc = ConventionCollective::query()->create(['idcc' => 'TST1', 'full_name' => 'FICTIF', 'short_name' => 'FICTIF', 'market_key' => 'FR', 'is_active' => true]);
        $this->co->forceFill(['default_convention_collective_id' => $cc->id, 'convention_confirmed_at' => now()])->save();
        $roulant = ConventionCategory::query()->create(['market_key' => 'FR', 'convention_collective_id' => $cc->id, 'key' => 'roulant', 'label' => 'Personnel roulant', 'source' => 'FICTIF']);
        $employe = ConventionCategory::query()->create(['market_key' => 'FR', 'convention_collective_id' => $cc->id, 'key' => 'employe', 'label' => 'Employé', 'source' => 'FICTIF']);
        $mk = fn ($key, $v, $pop, $ok) => tap(ConventionCollectiveRule::query()->create(['convention_collective_id' => $cc->id, 'domain' => 'workforce', 'rule_type' => 'working_time', 'rule_key' => $key,
            'value' => ['amount' => $v], 'population' => $pop, 'effective_from' => '2026-01-01', 'override_mode' => 'replace', 'source' => 'FICTIF', 'reference' => 'FICTIF — annexe roulants', 'review_status' => 'to_review']),
            fn ($r) => $ok && $r->forceFill(['review_status' => 'validated', 'reviewed_value' => $r->value])->save());
        $mk('daily_rest_min_hours', 12, ['categories' => ['roulant']], true);   // FICTITIOUS validated variant (stronger than the Market)
        $mk('weekly_hours_max', 40, ['time_bases' => ['part_time']], false);    // concerned but NOT validated
        $driver = $this->person('Livreur', ['time_basis' => 'full_time', 'category_ref_id' => $roulant->id]);
        $part = $this->person('Partiel', ['time_basis' => 'part_time', 'weekly_hours' => 24, 'category_ref_id' => $employe->id]);
        $ids = [];
        foreach ([$driver, $part] as $e) {
            $ids[] = $this->raw($e, '2026-12-08', '08:00', '19:30')->id; // rest of 11 h 30 before the next day
            $ids[] = $this->raw($e, '2026-12-09', '07:00', '12:00')->id;
        }
        $res = $this->publish($ids)->assertStatus(422);
        $byEmp = collect($res->json('compliance.employees'))->keyBy('employee_id');
        $f = collect($byEmp[$driver->id]['findings'])->firstWhere('check', 'daily_rest');
        $this->assertSame(['convention', 'validated', 720], [$f['rule']['source'], $f['rule']['review_status'], $f['limit']]);
        $this->assertSame([['categories' => ['roulant']], 'company_confirmed'], [$f['rule']['population']['population'], $f['rule']['population']['convention_origin']]);
        $this->assertNull(collect($byEmp[$part->id]['findings'])->firstWhere('check', 'daily_rest'), 'not the driver\'s population : the Market minimum (11 h) is met');
        $this->assertContains('convention:weekly_hours_max', array_column($byEmp[$part->id]['unverifiable'], 'key'), 'concerned, not validated : not applied, said');

        // a rule missing from the Market : not verifiable, never presumed, never « compliant »
        MarketRuleSet::query()->where('rule_key', 'rest_weekly_min')->delete();
        $p = $this->api()->getJson('/api/workforce/planning/compliance?from=2026-12-07&to=2026-12-13&employee_ids[]='.$part->id)->assertOk()->json('employees.0');
        $this->assertContains('missing:weekly_rest', array_column($p['unverifiable'], 'key'));
        $this->assertSame('not_verifiable', $p['checks']['weekly_rest']);
    }

    public function test_validated_published_limits_block_and_only_then_can_a_person_be_compliant(): void
    {
        $this->setUpCompany();
        foreach (['work_days_week_max' => ['amount' => 6, 'unit' => 'days'], 'consecutive_work_days_max' => ['amount' => 6, 'unit' => 'days'], 'weekly_hours_avg_max' => ['amount' => 30, 'weeks' => 2, 'unit' => 'hours']] as $k => $v) {
            MarketRuleSet::query()->create(['market_key' => 'FR', 'domain' => 'workforce', 'rule_key' => $k, 'scope' => 'national', 'value' => $v, 'effective_from' => '2000-01-01', 'source' => 'FICTIF', 'reference' => 'FICTIF', 'review_status' => 'to_review']);
        }
        MarketRuleSet::query()->where('domain', 'workforce')->get()->each(fn ($r) => $r->forceFill(['review_status' => 'validated', 'reviewed_value' => $r->value])->save());
        $e = $this->person('Exploitation');
        $ids = $this->week($e, ['2026-12-07', '2026-12-08', '2026-12-09', '2026-12-10', '2026-12-11']);
        $p = $this->api()->postJson('/api/workforce/planning/shifts/publish/preview', ['shift_ids' => $ids])->assertOk()->json('employees.0');
        $this->assertSame('compliant', $p['status'], 'every rule used is validated and met');
        $ids = [...$ids, ...$this->week($e, ['2026-12-14', '2026-12-15', '2026-12-16', '2026-12-17', '2026-12-18', '2026-12-19'])];
        $res = $this->publish($ids)->assertStatus(422);
        $this->assertNotEmpty($this->findings($res, 'weekly_hours_avg'), '2-week average 33 h > 30 h (fictitious validated limit)');
    }

    public function test_daylight_saving_and_two_time_zones_are_measured_in_real_time(): void
    {
        $this->setUpCompany();
        $e = $this->person('Livreur');
        // 28 March 2027 : Paris skips an hour. Wall gap 11 h 30, real rest 10 h 30.
        $a = $this->raw($e, '2027-03-27', '14:00', '20:00')->id;
        $b = $this->raw($e, '2027-03-28', '07:30', '12:00')->id;
        $f = $this->findings($this->publish([$a, $b])->assertStatus(422), 'daily_rest')[0];
        $this->assertSame(630, $f['observed']);

        // a site in La Réunion (UTC+4) then Paris the next morning : the rest is the real elapsed time between the two
        $re = Establishment::query()->create(['company_id' => $this->co->id, 'name' => 'Dépôt Réunion', 'timezone' => 'Indian/Reunion', 'subdivision_key' => null]);
        $other = $this->person('Navette', ['establishment_id' => $re->id]);
        $x = $this->raw($other, '2026-12-08', '18:00', '22:00', 'Indian/Reunion')->id;   // ends 18:00 UTC
        $y = $this->raw($other, '2026-12-09', '05:30', '12:00', 'Europe/Paris')->id;     // 04:30 UTC
        $g = $this->findings($this->publish([$x, $y])->assertStatus(422), 'daily_rest')[0];
        $this->assertSame(630, $g['observed']);
        $this->assertStringContainsString('22:00', $g['message'], 'each time shown in its own zone');
        $this->assertStringContainsString('05:30', $g['message']);
    }

    public function test_after_publication_a_shift_is_changed_only_through_paths_that_are_checked_again(): void
    {
        $this->setUpCompany();
        $a = $this->person('Titulaire');
        $b = $this->person('Remplaçant');
        $s = $this->draft($a, '2026-12-09', '07:00', '12:00');
        $this->publish([$s->id])->assertOk();
        $this->api()->putJson("/api/workforce/planning/shifts/{$s->id}", ['start_at' => '2026-12-09 06:00:00'])->assertStatus(422); // published = immutable
        // the replacement would leave B with 9 h of rest : refused by the publication engine, nothing created
        $late = $this->draft($b, '2026-12-08', '14:00', '22:00');
        $this->publish([$late->id])->assertOk();
        $before = Shift::query()->count();
        $r = $this->api()->postJson("/api/workforce/planning/shifts/{$s->id}/replace", ['employee_id' => $b->id, 'start_at' => '2026-12-09 07:00:00', 'end_at' => '2026-12-09 12:00:00']);
        $this->assertSame(422, $r->status());
        $this->assertSame($before, Shift::query()->count(), 'rolled back');
        $this->assertSame('published', $s->fresh()->status);
    }
}
