<?php

namespace Tests\Feature;

use App\Core\Models\Company;
use App\Core\Models\User;
use App\Core\Workforce\ConventionCategory;
use App\Core\Workforce\ConventionCollective;
use App\Core\Workforce\ConventionCollectiveRule;
use App\Core\Workforce\Employee;
use App\Core\Workforce\EmploymentContract;
use App\Core\Workforce\Establishment;
use App\Core\Workforce\Services\PayrollRuleResolver;
use App\Core\Workforce\Services\WorkforceRuleResolver;
use App\Modules\Workforce\Contract\Amendments\DatedContract;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BuildsPresenceCompany;
use Tests\TestCase;

/**
 * C2.1 (ADR-907) — a provision meant for one population never applies to another. FICTITIOUS convention and values
 * (test fixtures) ; « validated » is set directly in the test database to exercise the C1 path, never on real data.
 */
class C21ConventionPopulationTest extends TestCase
{
    use BuildsPresenceCompany, RefreshDatabase;

    private ConventionCollective $cc;

    private array $cat = [];

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function api(?User $u = null)
    {
        return $this->actingAs($u ?? $this->owner)->withHeaders(['X-Company-Id' => $this->co->id]);
    }

    private function setUpCompany(): void
    {
        $this->presenceCompany();
        Carbon::setTestNow('2026-11-25 10:00:00');
        $this->cc = ConventionCollective::query()->create(['idcc' => 'TST1', 'full_name' => 'FICTIF', 'short_name' => 'FICTIF', 'market_key' => 'FR', 'is_active' => true]);
        $this->co->forceFill(['default_convention_collective_id' => $this->cc->id, 'convention_confirmed_at' => now()])->save();
        foreach (['roulant' => 'Personnel roulant', 'cadre' => 'Cadre', 'employe' => 'Employé'] as $k => $l) {
            $this->cat[$k] = ConventionCategory::query()->create(['market_key' => 'FR', 'convention_collective_id' => $this->cc->id, 'key' => $k, 'label' => $l, 'source' => 'FICTIF']);
        }
    }

    private function rule(string $key, mixed $value, ?array $population, bool $validated = true, string $domain = 'workforce', string $type = 'working_time', ?string $annex = null): ConventionCollectiveRule
    {
        $r = ConventionCollectiveRule::query()->create(['convention_collective_id' => $this->cc->id, 'domain' => $domain, 'rule_type' => $type, 'rule_key' => $key,
            'value' => is_array($value) ? $value : ['amount' => $value], 'population' => $population, 'annex' => $annex, 'effective_from' => '2026-01-01',
            'override_mode' => 'replace', 'source' => 'FICTIF', 'reference' => 'FICTIF — test du moteur', 'review_status' => 'to_review']);
        if ($validated) {
            $r->forceFill(['review_status' => 'validated', 'reviewed_value' => $r->value])->save();
        }

        return $r;
    }

    private function person(string $name, array $terms): Employee
    {
        $e = Employee::create(['company_id' => $this->co->id, 'first_name' => $name, 'last_name' => 'C21', 'email' => uniqid().'@co.test', 'status' => 'active', 'hire_date' => '2026-01-01']);
        $c = $this->api()->postJson("/api/workforce/employees/{$e->id}/contracts", $terms + ['contract_type' => 'cdi', 'start_date' => '2026-01-01'])->assertCreated()->json();
        $this->api()->postJson("/api/workforce/employees/{$e->id}/contracts/{$c['id']}/activate")->assertSuccessful();

        return $e;
    }

    private function breakMin(Employee $e): array
    {
        return app(WorkforceRuleResolver::class)->resolveBreakRules(Company::query()->find($this->co->id), Carbon::parse('2026-11-25'), DatedContract::at($e, '2026-11-25'))['min_duration_minutes'];
    }

    private function transport(): array
    {
        return [
            'livreur' => $this->person('Livreur', ['work_model_key' => 'horaire', 'weekly_hours' => 35, 'time_basis' => 'full_time', 'professional_category' => 'Chauffeur livreur', 'category_ref_id' => $this->cat['roulant']->id]),
            'exploitation' => $this->person('Exploitation', ['work_model_key' => 'forfait_jours', 'forfait_days' => 218, 'weekly_hours' => 35, 'professional_category' => 'Cadre', 'category_ref_id' => $this->cat['cadre']->id]),
            'rh' => $this->person('RH', ['work_model_key' => 'horaire', 'weekly_hours' => 35, 'time_basis' => 'full_time', 'professional_category' => 'Responsable RH']), // not mapped yet
            'partiel' => $this->person('Partiel', ['work_model_key' => 'horaire', 'weekly_hours' => 24, 'time_basis' => 'part_time', 'professional_category' => 'Employé', 'category_ref_id' => $this->cat['employe']->id]),
        ];
    }

    public function test_variants_of_one_provision_coexist_at_the_same_date_and_each_population_gets_its_own(): void
    {
        $this->setUpCompany();
        $cadre = $this->rule('break_min_minutes', 30, ['categories' => ['cadre']]);
        $roulant = $this->rule('break_min_minutes', 45, ['categories' => ['Roulant ']]); // same key, same date : allowed now
        $this->assertSame(['categories=cadre', 'categories=roulant'], [$cadre->population_key, $roulant->population_key], 'canonical, normalized');
        $this->expectExceptionObject(new \InvalidArgumentException('Unknown population dimension : job_title'));
        try {
            $this->rule('break_min_minutes', 10, ['job_title' => ['Livreur']]);
        } finally {
            $p = $this->transport();
            $this->assertSame([45, 30, 'population_unverifiable', null], [
                $this->breakMin($p['livreur'])['value'], $this->breakMin($p['exploitation'])['value'],
                collect($this->breakMin($p['rh'])['conflicts'])->firstWhere('layer', 'convention')['reason'] ?? null, // unknown population : nothing applied
                collect($this->breakMin($p['partiel'])['chain'])->firstWhere('layer', 'convention'), // employé : not concerned
            ]);
            $this->assertNotSame(30, $this->breakMin($p['livreur'])['value'], 'a cadre provision never reaches the driver');
        }
    }

    public function test_general_provision_specific_variant_conflict_and_validation(): void
    {
        $this->setUpCompany();
        $this->rule('break_target_minutes', 20, null);                                   // general
        $this->rule('break_target_minutes', 40, ['categories' => ['cadre']]);            // more specific
        $this->rule('break_max_minutes', 50, ['categories' => ['cadre']]);
        $this->rule('break_max_minutes', 60, ['work_models' => ['forfait_jours']]);       // equal specificity, other value → conflict for a cadre au forfait
        $this->rule('break_paid', true, ['time_bases' => ['part_time']], validated: false); // concerned but NOT validated (C1)
        $p = $this->transport();
        $rules = fn (Employee $e) => app(WorkforceRuleResolver::class)->resolveBreakRules(Company::query()->find($this->co->id), Carbon::parse('2026-11-25'), DatedContract::at($e, '2026-11-25'));
        $this->assertSame(20, $rules($p['livreur'])['target_duration_minutes']['value'], 'general provision for the driver');
        $this->assertSame(40, $rules($p['exploitation'])['target_duration_minutes']['value'], 'the most specific variant wins');
        $this->assertSame('population_conflict', collect($rules($p['exploitation'])['max_duration_minutes']['conflicts'])->firstWhere('layer', 'convention')['reason']);
        $this->assertSame('population_unverifiable', collect($rules($p['rh'])['target_duration_minutes']['conflicts'])->firstWhere('layer', 'convention')['reason'],
            'RH not mapped : a cadre variant may concern her → the general one is not applied silently');
        $this->assertSame('not_validated', collect($rules($p['partiel'])['paid']['conflicts'])->firstWhere('layer', 'convention')['reason']);
        $this->assertNull(collect($rules($p['exploitation'])['paid']['chain'])->firstWhere('layer', 'convention'), 'a days package is not « part time » : excluded, not unknown');

        // HR maps RH's free-text category once (the text is kept) → the cadre variant now applies, explained in the context
        $c = EmploymentContract::withoutGlobalScopes()->where('employee_id', $p['rh']->id)->first();
        $ctx = $this->api()->getJson("/api/workforce/employees/{$p['rh']->id}/regulatory-context")->assertOk()->json();
        $this->assertSame('to_map', $ctx['classification']['reference_status']);
        $this->api()->postJson("/api/workforce/employees/{$p['rh']->id}/contracts/{$c->id}/confirm-terms", ['category_ref_id' => $this->cat['cadre']->id])->assertOk();
        $this->assertSame(40, $rules($p['rh'])['target_duration_minutes']['value']);
        $ctx = $this->api()->getJson("/api/workforce/employees/{$p['rh']->id}/regulatory-context")->assertOk()->json();
        $this->assertSame(['confirmed', 'Responsable RH'], [$ctx['classification']['reference_status'], $ctx['classification']['category']]);
        $prov = collect($ctx['provisions'])->keyBy('rule_key');
        $this->assertSame('applied', $prov['break_target_minutes']['outcome']);
        $this->assertSame('excluded', collect($prov['break_max_minutes']['candidates'])->firstWhere('population_key', 'work_models=forfait_jours')['verdict']);
    }

    public function test_payroll_reads_the_same_convention_and_only_the_employee_population(): void
    {
        $this->setUpCompany();
        $this->rule('prevoyance_test', ['employer_rate_bps' => 150, 'employee_rate_bps' => 0, 'base' => 'gross'], ['categories' => ['cadre']], domain: 'workforce_payroll', type: 'contribution');
        $p = $this->transport();
        $resolver = app(PayrollRuleResolver::class);
        $profile = fn (Employee $e) => \App\Core\Workforce\Conventions\ConventionPopulation::profile(DatedContract::at($e, '2026-11-25'));
        $applicable = \App\Core\Workforce\Conventions\ApplicableConvention::resolve(Company::query()->find($this->co->id), DatedContract::at($p['livreur'], '2026-11-25'));
        $this->assertSame([$this->cc->id, 'company_confirmed'], [$applicable['id'], $applicable['origin']], 'the contract carries no convention : the company\'s, for payroll too');
        $keys = fn (Employee $e) => $resolver->selectConventionRules($this->cc->id, Carbon::parse('2026-11-25'), $profile($e))['applied']->pluck('rule_key')->all();
        $this->assertSame(['prevoyance_test'], $keys($p['exploitation']));
        $this->assertSame([], $keys($p['livreur']));
        $this->assertSame([], $resolver->selectConventionRules($this->cc->id, Carbon::parse('2026-11-25'), null)['applied']->all(), 'no profile : no population-specific rule');
    }

    public function test_establishment_convention_justified_contract_exception_with_reason_and_days_package_without_weekly_hours(): void
    {
        $this->setUpCompany();
        $other = ConventionCollective::query()->create(['idcc' => 'TST2', 'full_name' => 'FICTIF 2', 'short_name' => 'FICTIF 2', 'market_key' => 'FR', 'is_active' => true]);
        $this->api()->postJson('/api/workforce/establishments', ['name' => 'Dépôt', 'convention_collective_id' => $other->id])->assertStatus(422); // activity + justification required
        $est = $this->api()->postJson('/api/workforce/establishments', ['name' => 'Dépôt', 'convention_collective_id' => $other->id,
            'activity_label' => 'Entreposage (activité réelle)', 'convention_justification' => 'Activité principale distincte (FICTIF)'])->assertCreated()->json('establishment');
        $e = $this->person('Magasinier', ['work_model_key' => 'horaire', 'weekly_hours' => 35, 'time_basis' => 'full_time', 'establishment_id' => $est['id']]);
        $app = \App\Core\Workforce\Conventions\ApplicableConvention::resolve(Company::query()->find($this->co->id), DatedContract::at($e, '2026-11-25'));
        $this->assertSame([$other->id, 'establishment', 'Entreposage (activité réelle)'], [$app['id'], $app['origin'], $app['activity']]);

        $x = Employee::create(['company_id' => $this->co->id, 'first_name' => 'X', 'last_name' => 'C21', 'email' => uniqid().'@co.test', 'status' => 'active', 'hire_date' => '2026-01-01']);
        $this->api()->postJson("/api/workforce/employees/{$x->id}/contracts", ['contract_type' => 'cdi', 'work_model_key' => 'horaire', 'start_date' => '2026-01-01', 'convention_collective_id' => $other->id])->assertStatus(422);

        // the form sends its default 35 h even for a days package : nothing artificial is stored any more
        $d = $this->person('Forfait', ['work_model_key' => 'forfait_jours', 'forfait_days' => 218, 'weekly_hours' => 35]);
        $this->assertNull(EmploymentContract::withoutGlobalScopes()->where('employee_id', $d->id)->value('weekly_hours'));
    }

    /** ADR-954 (S) — a provision still in legal review asks the Company nothing ; once validated it may. Coverage is honest. */
    public function test_a_provision_in_legal_review_asks_the_company_nothing(): void
    {
        $this->setUpCompany();
        $rh = $this->person('Nuit', ['work_model_key' => 'horaire', 'weekly_hours' => 35, 'time_basis' => 'full_time', 'professional_category' => 'Responsable RH']);
        $rule = $this->rule('night_break_minutes', 20, ['night_work' => ['contractual']], validated: false);
        $ctx = fn () => $this->api()->getJson("/api/workforce/employees/{$rh->id}/regulatory-context?date=2026-11-25")->assertOk()->json();

        $c = $ctx();
        $this->assertNotSame('to_complete', collect($c['population'])->firstWhere('key', 'night_work')['status'] ?? null, 'a rule in review is not a task for the Company');
        $this->assertSame(['market' => $c['coverage']['market'], 'convention' => 'pending'], $c['coverage']);

        $rule->forceFill(['review_status' => 'validated', 'reviewed_value' => $rule->value])->save();
        $c = $ctx();
        $this->assertSame('to_complete', collect($c['population'])->firstWhere('key', 'night_work')['status'], 'a validated provision may ask');
        $this->assertSame('active', $c['coverage']['convention']);
    }

    /** ADR-954.5 (D) — the night-work question waits for a night in the published planning */
    public function test_the_night_work_question_waits_for_night_hours_in_the_planning(): void
    {
        $this->setUpCompany();
        $v = ['start' => '21:00', 'end' => '06:00']; // TEST FIXTURE window
        \App\Core\Markets\MarketRuleSet::query()->create(['market_key' => 'FR', 'domain' => 'workforce', 'rule_key' => 'night_work_window', 'value' => $v,
            'effective_from' => '2020-01-01', 'source' => 'test', 'reference' => 'fixture', 'review_status' => 'validated', 'reviewed_value' => $v]);
        $p = $this->person('Veilleur', ['work_model_key' => 'horaire', 'weekly_hours' => 35, 'time_basis' => 'full_time', 'professional_category' => 'Agent']);
        $this->rule('night_break_minutes', 20, ['night_work' => ['contractual']]);
        $night = fn () => collect($this->api()->getJson("/api/workforce/employees/{$p->id}/regulatory-context?date=2026-11-25")->assertOk()->json('population'))->firstWhere('key', 'night_work');

        $this->assertSame('deferred', $night()['status'], 'no planning yet : not a task');
        $this->presenceShift($p, '2026-11-20', '09:00', '17:00');
        $this->assertSame('deferred', $night()['status'], 'day shifts only : still not a task');
        $this->presenceShift($p, '2026-11-21', '22:00', '05:00', 'Europe/Paris', '2026-11-22');
        $this->assertSame('to_complete', $night()['status'], 'a night in the planning : now asked');
    }

    /** ADR-954.7 (D) — the normalized category is asked only once a validated provision aims at a category */
    public function test_the_normalized_category_waits_for_a_validated_provision_that_needs_it(): void
    {
        $this->setUpCompany();
        $p = $this->person('Sans', ['work_model_key' => 'horaire', 'weekly_hours' => 35, 'time_basis' => 'full_time', 'professional_category' => 'Agent polyvalent']);
        $ctx = fn () => $this->api()->getJson("/api/workforce/employees/{$p->id}/regulatory-context?date=2026-11-25")->assertOk()->json();
        $r = $this->rule('break_min_minutes', 30, ['categories' => ['roulant']], validated: false);
        $this->assertSame('not_needed', $ctx()['classification']['reference_status'], 'a provision in review needs nothing');
        $this->assertNotContains('category_not_mapped', $ctx()['warnings']);
        $r->forceFill(['review_status' => 'validated', 'reviewed_value' => $r->value])->save();
        $this->assertSame('to_map', $ctx()['classification']['reference_status']);
        $this->assertContains('category_not_mapped', $ctx()['warnings']);
    }
}
