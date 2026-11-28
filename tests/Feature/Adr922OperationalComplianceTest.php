<?php

namespace Tests\Feature;

use App\Core\Rules\RuleReviewStatus;
use App\Core\Workforce\ConventionCategory;
use App\Core\Workforce\ConventionCollective;
use App\Core\Workforce\ConventionCollectiveRule;
use App\Core\Workforce\Employee;
use App\Core\Workforce\LeaveType;
use App\Modules\Platform\Markets\Rules\RuleLegalReviewService;
use App\Modules\Workforce\Conventions\ProvisionSubmission;
use App\Modules\Workforce\Conventions\ReferenceConfiguration;
use App\Modules\Workforce\Counting\CountingRules;
use App\Modules\Workforce\Services\ShiftRuleValidator;
use App\Modules\Workforce\UseCases\CreateContractUseCase;
use App\Modules\Workforce\UseCases\RequestLeaveUseCase;
use App\Platform\Models\PlatformPermission;
use App\Platform\Models\PlatformRole;
use App\Platform\Models\PlatformUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Support\BuildsPresenceCompany;
use Tests\TestCase;

/**
 * ADR-922 — the chain, end to end : validated legal rule → operational parameter → reference configuration of the trade →
 * inherited by the company (no copy) → control effectively applied by the module → updated by itself at the date of a
 * newly validated rule. Fixture values are fictitious in the official shape ; « validated » = the designated reviewer.
 */
class Adr922OperationalComplianceTest extends TestCase
{
    use BuildsPresenceCompany, RefreshDatabase;

    private ConventionCollective $cc;

    private ConventionCategory $ouvrier;

    private PlatformUser $jurist;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-06-01 09:00:00');
        $this->presenceCompany();
        $this->cc = ConventionCollective::create(['idcc' => '16', 'short_name' => 'Transports routiers', 'full_name' => 'Transports routiers', 'market_key' => 'FR', 'is_active' => true]);
        $this->ouvrier = ConventionCategory::create(['market_key' => 'FR', 'convention_collective_id' => $this->cc->id, 'key' => 'ouvrier', 'label' => 'Ouvriers', 'source' => 'FICTIF']);
        $role = PlatformRole::create(['key' => 'jurist', 'name' => 'Jurist']);
        $role->permissions()->sync(PlatformPermission::whereIn('key', ['view_markets', 'review_market_rules_legal'])->pluck('id')->all());
        $this->jurist = PlatformUser::create(['first_name' => 'J', 'last_name' => 'R', 'email' => 'j@test.com', 'password' => 'P@ssw0rd!Strong']);
        $this->jurist->roles()->attach($role->id);
        $this->co->forceFill(['default_convention_collective_id' => $this->cc->id, 'convention_confirmed_at' => now()])->save();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function rule(string $domain, string $type, string $key, array $value, string $from, ?array $population = null, bool $validate = true): ConventionCollectiveRule
    {
        $r = ProvisionSubmission::submit($this->cc, ['domain' => $domain, 'rule_type' => $type, 'rule_key' => $key, 'value' => $value, 'population' => $population,
            'effective_from' => $from, 'reference' => 'FICTIF '.$key.' '.$from], 'import:test', null, RuleReviewStatus::TO_REVIEW)['rule'];
        if ($validate) {
            app(RuleLegalReviewService::class)->reviewConventionRule($this->jurist, $this->cc->id, $r->id, ['decision' => 'validated', 'note' => 'Vérifié sur le texte (test)']);
        }

        return $r->fresh();
    }

    // ── working time : the conventional daily rest is enforced by the planning, and follows a new validated value at its date ──
    public function test_conventional_daily_rest_is_enforced_by_the_planning_and_updates_at_its_date(): void
    {
        $e = $this->presenceEmployee('Rest');
        $this->rule('workforce', 'rest', 'daily_rest_min_hours', ['amount' => 12], '2026-09-01');
        $v = app(ShiftRuleValidator::class);
        // August : the country's 11 h apply — 11.5 h of rest is fine
        $this->presenceShift($e, '2026-08-10', '09:00', '19:00');
        $v->validate(companyId: $this->co->id, employeeId: $e->id, contract: null, startAt: Carbon::parse('2026-08-11 06:30:00'), endAt: Carbon::parse('2026-08-11 14:30:00'), date: '2026-08-11');
        // September : the convention's 12 h apply BY THEMSELVES (nothing written in the company) — the same pattern is refused
        $this->presenceShift($e, '2026-09-10', '09:00', '19:00');
        $this->expectException(\DomainException::class);
        $v->validate(companyId: $this->co->id, employeeId: $e->id, contract: null, startAt: Carbon::parse('2026-09-11 06:30:00'), endAt: Carbon::parse('2026-09-11 14:30:00'), date: '2026-09-11');
    }

    // ── overtime : the convention's premiums (as extracted) ARE the counting engine's scale ; unvalidated = never valued ──
    public function test_conventional_overtime_premiums_feed_the_counting_engine_only_once_validated(): void
    {
        $r = $this->rule('workforce_payroll', 'overtime', 'overtime_premium', ['tiers' => [['from_hour' => 36, 'to_hour' => 43, 'rate_percent' => 25], ['from_hour' => 44, 'rate_percent' => 50]]], '2026-01-01', null, false);
        $this->assertFalse(CountingRules::read($this->co, null, '2026-06-01', 'overtime_scale')['usable'], 'to review : not valued');
        app(RuleLegalReviewService::class)->reviewConventionRule($this->jurist, $this->cc->id, $r->id, ['decision' => 'validated', 'note' => 'Vérifié sur le texte (test)']);
        $scale = CountingRules::read($this->co, null, '2026-06-01', 'overtime_scale');
        $this->assertTrue($scale['usable']);
        $this->assertSame('convention', $scale['layer']);
        $this->assertSame([['from_hours' => 35.0, 'to_hours' => 43.0, 'rate_bps' => 2500], ['from_hours' => 43.0, 'to_hours' => null, 'rate_bps' => 5000]], $scale['value']['tranches']);
    }

    // ── contracts : the trial period is prepared and bounded, the pay is controlled against the coefficient's minimum ──
    public function test_contract_receives_the_conventional_trial_period_and_minimum_wage_control(): void
    {
        $this->rule('workforce_contract', 'trial_period', 'trial_period', ['variants' => [['unit' => 'month', 'value' => 2]]], '2026-01-01', ['categories' => ['ouvrier']]);
        $this->rule('workforce_payroll', 'salary_minimum', 'salary_minimum.hourly', ['kind' => 'hourly', 'rows' => [['job' => 'Préparateur', 'coefficient' => '110 L', 'amounts' => ['12.50', '12.80']]]], '2026-01-01', ['categories' => ['ouvrier']]);
        $uc = app(CreateContractUseCase::class);
        $terms = ['category_ref_id' => $this->ouvrier->id, 'classification_coefficient' => '110 L', 'time_basis' => 'full_time'];
        $mk = fn (array $args) => $uc->execute(...array_merge(['employee' => $this->presenceEmployee('C'.uniqid(), null, false), 'contractType' => 'cdi', 'workModelKey' => 'horaire',
            'startDate' => '2026-07-01', 'weeklyHours' => 35.0, 'compensationType' => 'hourly', 'hourlyRateCents' => 1300, 'terms' => $terms], $args));

        $c = $mk([]);
        $this->assertSame('2026-08-31', $c->probation_end_date->toDateString(), 'trial period prepared from the convention (2 months)');
        $this->assertSame('convention', $c->metadata['probation_from']);
        try {
            $mk(['probationEndDate' => '2026-10-31']);
            $this->fail('a trial period beyond the conventional maximum is refused');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('2026-08-31', $e->getMessage());
        }
        try {
            $mk(['hourlyRateCents' => 1200]);
            $this->fail('a pay below the minimum of the coefficient is refused');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('110 L', $e->getMessage());
        }
        $this->assertNotNull($mk(['hourlyRateCents' => 1250]), 'at the minimum : accepted');
    }

    // ── a table still to review : no control claimed ──
    public function test_unvalidated_minimum_wage_controls_nothing(): void
    {
        $this->rule('workforce_payroll', 'salary_minimum', 'salary_minimum.hourly', ['kind' => 'hourly', 'rows' => [['job' => 'X', 'coefficient' => '110 L', 'amounts' => ['20.00']]]], '2026-01-01', null, false);
        $c = app(CreateContractUseCase::class)->execute(employee: $this->presenceEmployee('U', null, false), contractType: 'cdi', workModelKey: 'horaire', startDate: '2026-07-01', weeklyHours: 35.0,
            compensationType: 'hourly', hourlyRateCents: 1200, terms: ['classification_coefficient' => '110 L', 'time_basis' => 'full_time']);
        $this->assertNotNull($c);
        $ref = app(ReferenceConfiguration::class)->build(['company' => $this->co->fresh()]);
        $this->assertSame('to_review', collect($ref['groups']['pay'])->firstWhere('key', 'minimum_wage')['status']);
        $this->assertFalse($ref['summary']['guaranteed'], 'never presented as compliant');
    }

    // ── leave : a family-event absence is bounded by the conventional right, which follows a new validated value at its date ──
    public function test_family_event_leave_is_bounded_by_the_convention_and_follows_an_amendment(): void
    {
        $this->rule('workforce_leave', 'leave', 'exceptional_leave', ['unit' => 'working_days', 'events' => [['event' => 'mariage', 'label' => 'mariage', 'days' => 4, 'min_seniority_months' => 0]]], '2026-01-01');
        $this->rule('workforce_leave', 'leave', 'exceptional_leave', ['unit' => 'working_days', 'events' => [['event' => 'mariage', 'label' => 'mariage', 'days' => 5, 'min_seniority_months' => 0]]], '2026-09-01');
        $e = $this->presenceEmployee('L');
        $type = LeaveType::withoutGlobalScopes()->create(['company_id' => $this->co->id, 'code' => 'conv_mariage', 'name' => 'Mariage', 'category' => 'family_event', 'counting_unit' => 'days',
            'durations' => ['full', 'multi'], 'accrual_mode' => LeaveType::ACCRUAL_NONE, 'requires_approval' => true, 'is_paid' => true, 'enabled' => true, 'market_key' => 'FR',
            'metadata' => ['origin' => 'convention', 'provenance' => 'inherited']]);
        $uc = app(RequestLeaveUseCase::class);
        try {
            $uc->execute($e->fresh(), $type->id, '2026-07-06', '2026-07-10', 500);
            $this->fail('5 days refused before the amendment (right : 4)');
        } catch (\DomainException $ex) {
            $this->assertStringContainsString('4', $ex->getMessage());
        }
        $this->assertNotNull($uc->execute($e->fresh(), $type->id, '2026-07-13', '2026-07-16', 400));
        $this->assertNotNull($uc->execute($e->fresh(), $type->id, '2026-09-14', '2026-09-18', 500), 'from the amendment date : 5 days, nothing to reconfigure');
    }

    // ── the trade's reference configuration = what the company has ; honest statuses ──
    public function test_the_trade_reference_configuration_is_what_the_company_inherits(): void
    {
        $this->rule('workforce', 'rest', 'daily_rest_min_hours', ['amount' => 12], '2026-01-01');
        $this->rule('workforce_leave', 'leave', 'annual_leave', ['unit' => 'working_days', 'max_days' => 30, 'days_per_month' => 2.5], '2026-01-01');
        $trade = app(ReferenceConfiguration::class)->build(['jobdomain_key' => 'logistique', 'market_key' => 'FR', 'convention_id' => $this->cc->id]);
        $company = app(ReferenceConfiguration::class)->build(['company' => $this->co->fresh()]);
        $rest = fn ($r) => collect($r['groups']['working_time'])->firstWhere('key', 'daily_rest_min_hours');
        $this->assertEquals(12, $rest($trade)['value']);
        $this->assertEquals($rest($trade)['value'], $rest($company)['value'], 'the company inherits the trade configuration');
        $this->assertSame('applied', $rest($company)['status']);
        $this->assertContains('planning', $rest($company)['controls']);
        $annual = collect($company['groups']['leave'])->firstWhere('key', 'annual_leave');
        $this->assertSame('to_decide', $annual['status'], 'validated, never applied silently : the company chooses its basis (ADR-926)');
        $this->assertSame('choose_basis', $annual['why']);
    }
}
