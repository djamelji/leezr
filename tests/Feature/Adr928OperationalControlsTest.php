<?php

namespace Tests\Feature;

use App\Core\Markets\MarketRuleSet;
use App\Core\Rules\RuleReviewStatus;
use App\Core\Workforce\CompensationPlan;
use App\Core\Workforce\ConventionCollective;
use App\Core\Workforce\Conventions\PopulationInference;
use App\Core\Workforce\Employee;
use App\Core\Workforce\EmploymentContract;
use App\Core\Workforce\JobRole;
use App\Core\Workforce\PayrollLine;
use App\Core\Workforce\PayrollRun;
use App\Core\Workforce\TimesheetPeriod;
use App\Modules\Platform\Markets\Law\MarketLawSync;
use App\Modules\Platform\Markets\Law\SnapshotLabourCodeSource;
use App\Modules\Platform\Markets\Rules\RuleLegalReviewService;
use App\Modules\Workforce\Contract\Amendments\AmendmentException;
use App\Modules\Workforce\Contract\Amendments\AmendmentService;
use App\Modules\Workforce\Contract\ContractTermsConfirmation;
use App\Modules\Workforce\Contract\RegulatoryContext;
use App\Modules\Workforce\Conventions\ProvisionSubmission;
use App\Modules\Workforce\Counting\CountingRules;
use App\Modules\Workforce\Payroll\PayrollPopulation;
use App\Modules\Workforce\Planning\Compliance\PlanningComplianceEngine;
use App\Modules\Workforce\UseCases\ComputePayrollUseCase;
use App\Modules\Workforce\UseCases\CreateContractUseCase;
use App\Modules\Workforce\UseCases\TerminateEmployeeUseCase;
use App\Platform\Models\PlatformPermission;
use App\Platform\Models\PlatformRole;
use App\Platform\Models\PlatformUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Support\BuildsPresenceCompany;
use Tests\TestCase;

/**
 * ADR-928 (lot 5 of audit 923) — the extracted / legal rules made operational in Planning, Pointage, Contracts, Leave and
 * Pre-payroll, for the population, territory, date and convention they cover. Mandatory scenarios : driver vs sedentary,
 * night worker, 25/50 % overtime under an equivalence regime, days package, part time, pay amendment, notice ; plus quota
 * and compensatory rest. Validation = a TEST reviewer ; the equivalence durations are FICTITIOUS test values (the official
 * transport-code source could not be captured here : they are entered and validated by the jurist through the existing flow).
 */
class Adr928OperationalControlsTest extends TestCase
{
    use BuildsPresenceCompany, RefreshDatabase;

    private PlatformUser $jurist;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-01 09:00:00');
        $this->presenceCompany();
        PopulationInference::flush();
        app(MarketLawSync::class)->run('FR', new SnapshotLabourCodeSource(__DIR__.'/../Fixtures/labour-code/fr-2026-11-28.json'));
        $role = PlatformRole::create(['key' => 'jurist928', 'name' => 'Jurist']);
        $role->permissions()->sync(PlatformPermission::whereIn('key', ['view_markets', 'review_market_rules_legal'])->pluck('id')->all());
        $this->jurist = PlatformUser::create(['first_name' => 'J', 'last_name' => 'R', 'email' => 'j928@test.com', 'password' => 'P@ssw0rd!Strong']);
        $this->jurist->roles()->attach($role->id);
        foreach (MarketRuleSet::query()->withoutGlobalScope(MarketRuleSet::SCOPE_GUARD)->where('market_key', 'FR')->get() as $r) {
            app(RuleLegalReviewService::class)->reviewMarketRule($this->jurist, 'FR', $r->id, ['decision' => 'validated', 'note' => 'Relu (test)']);
        }
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function person(string $name, ?string $function = null, array $contract = []): Employee
    {
        $role = $function ? JobRole::create(['company_id' => $this->co->id, 'title' => $function]) : null;
        $e = $this->presenceEmployee($name);
        $e->forceFill(['job_role_id' => $role?->id, 'hire_date' => '2023-01-01'])->save();
        if ($contract) {
            $e->currentContract->forceFill($contract)->save();
        }

        return $e->fresh();
    }

    private function equivalence(): void
    {
        $v = ['regimes' => [['conventions' => ['16'], 'staff_groups' => ['roulant'], 'driving_jobs' => ['grand_routier'], 'weekly_hours' => 43], ['conventions' => ['16'], 'staff_groups' => ['roulant'], 'driving_jobs' => ['courte_distance'], 'weekly_hours' => 39]]];
        $cc = ConventionCollective::firstOrCreate(['idcc' => '16', 'market_key' => 'FR'], ['short_name' => 'Transports routiers', 'full_name' => 'Transports routiers', 'is_active' => true]);
        if (! $this->co->default_convention_collective_id) {
            $this->co->forceFill(['default_convention_collective_id' => $cc->id, 'convention_confirmed_at' => now()])->save();
        }
        $r = MarketRuleSet::query()->create(['market_key' => 'FR', 'domain' => 'workforce', 'rule_key' => 'weekly_hours_equivalence', 'value' => $v, 'scope' => 'national', 'effective_from' => '2020-01-01',
            'source' => 'platform', 'reference' => 'FICTIF (test) — durées d\'équivalence', 'review_status' => RuleReviewStatus::TO_REVIEW]);
        app(RuleLegalReviewService::class)->reviewMarketRule($this->jurist, 'FR', $r->id, ['decision' => 'validated', 'note' => 'Valeurs de test']);
    }

    public function test_driver_and_sedentary_are_deduced_from_the_function_and_asked_only_when_needed(): void
    {
        $driver = $this->person('Paul', 'Conducteur PL courte distance');
        $clerk = $this->person('Sara', 'Préparateur de commandes');
        $cc = ConventionCollective::create(['idcc' => '9928', 'short_name' => 'CC test', 'full_name' => 'CC test', 'market_key' => 'FR', 'is_active' => true]);
        $this->co->forceFill(['default_convention_collective_id' => $cc->id, 'convention_confirmed_at' => now()])->save();
        ProvisionSubmission::submit($cc, ['domain' => 'workforce', 'rule_type' => 'classification', 'rule_key' => 'classification', 'value' => ['levels' => [['coefficient' => '115 L', 'jobs' => ['Préparateur de commandes']]]],
            'effective_from' => '2020-01-01', 'reference' => 'FICTIF classification'], 'import:test', null, RuleReviewStatus::TO_REVIEW);

        $this->assertSame(['roulant', 'function'], [PopulationInference::for($driver->currentContract)['staff_group']['value'], PopulationInference::for($driver->currentContract)['staff_group']['source']]);
        $this->assertSame('courte_distance', PopulationInference::for($driver->currentContract)['driving_job']['value']);
        $this->assertSame(['sedentaire', 'classification'], [PopulationInference::for($clerk->currentContract)['staff_group']['value'], PopulationInference::for($clerk->currentContract)['staff_group']['source']]);
        $unknown = $this->person('Noa', 'Assistant polyvalent');
        $this->assertNull(PopulationInference::for($unknown->currentContract)['staff_group']['value'], 'never guessed');

        // nothing targets the staff group yet : nothing is required (M-D.3 TRM-0 : a transport company is only invited to confirm it)
        $rows = collect(app(RegulatoryContext::class)->at($unknown, '2026-12-01')['population'])->keyBy('key');
        $this->assertSame(['to_confirm', false], [$rows['staff_group']['status'], $rows['staff_group']['needed']]);
        // an equivalence regime targets drivers : the unknown one is asked, the deduced ones are not
        $this->equivalence();
        $rows = collect(app(RegulatoryContext::class)->at($unknown->fresh(), '2026-12-01')['population'])->keyBy('key');
        $this->assertSame(['to_complete', true], [$rows['staff_group']['status'], $rows['staff_group']['needed']]);
        // M-D.3 (K2) — in a JobDomain that asks to confirm the staff group, the title only SUGGESTS : a needed answer is asked,
        // with the suggestion pre-filled, and nothing specific applies before
        $this->assertSame([null, 'to_complete', 'roulant'], array_values(array_intersect_key(collect(app(RegulatoryContext::class)->at($driver->fresh(), '2026-12-01')['population'])->firstWhere('key', 'staff_group'), ['value' => 1, 'status' => 1, 'proposal' => 1])));
        // HR answers once (audited)
        app(ContractTermsConfirmation::class)->confirm($unknown->currentContract, ['population' => ['staff_group' => 'sedentaire']], $this->owner);
        $this->assertSame('confirmed', collect(app(RegulatoryContext::class)->at($unknown->fresh(), '2026-12-01')['population'])->firstWhere('key', 'staff_group')['status']);
    }

    public function test_equivalence_regime_sets_the_overtime_threshold_only_for_the_population_it_covers(): void
    {
        $this->equivalence();
        $short = $this->person('Court', 'Conducteur courte distance');
        $long = $this->person('Long', 'Conducteur grand routier');
        $driver = $this->person('Inconnu', 'Conducteur');
        $clerk = $this->person('Bureau', 'Agent administratif');
        $hours = fn (Employee $e) => CountingRules::read($this->co->fresh(), $e->currentContract->fresh(), '2026-11-30', 'weekly_hours_legal');
        // M-D.3 (K2) — the titles only suggest : the regime applies once the company confirms who drives what
        $this->assertSame('equivalence_regime_unknown', $hours($short)['status'], 'a suggested population is never applied');
        PopulationInference::flush();
        app(ContractTermsConfirmation::class)->confirm($short->currentContract, ['population' => ['staff_group' => 'roulant', 'driving_job' => 'courte_distance']], $this->owner);
        app(ContractTermsConfirmation::class)->confirm($long->currentContract, ['population' => ['staff_group' => 'roulant', 'driving_job' => 'grand_routier']], $this->owner);
        app(ContractTermsConfirmation::class)->confirm($driver->currentContract, ['population' => ['staff_group' => 'roulant']], $this->owner);
        $short = $short->fresh();
        $long = $long->fresh();
        $driver = $driver->fresh();
        $this->assertSame(39.0, CountingRules::hours($hours($short)));
        $this->assertSame(43.0, CountingRules::hours($hours($long)));
        $this->assertSame('equivalence_regime_unknown', $hours($driver)['status'], 'a driver whose job is unknown : never 35 h assumed');
        $this->assertSame('equivalence_regime_unknown', $hours($clerk)['status'], 'an unknown function in a transport company : asked, never assumed');
        app(ContractTermsConfirmation::class)->confirm($clerk->currentContract, ['population' => ['staff_group' => 'sedentaire']], $this->owner);
        $this->assertSame([35.0, null], [CountingRules::hours($hours($clerk->fresh())), $hours($clerk->fresh())['derived_from'] ?? null], 'a sedentary employee : the legal duration');
        $other = ConventionCollective::create(['idcc' => '1090', 'short_name' => 'Automobile', 'full_name' => 'Automobile', 'market_key' => 'FR', 'is_active' => true]);
        $garage = \App\Core\Models\Company::create(['name' => 'Garage', 'slug' => 'g-'.uniqid(), 'jobdomain_key' => 'logistique', 'market_key' => 'FR', 'default_convention_collective_id' => $other->id, 'convention_confirmed_at' => now()]);
        $this->assertNull(CountingRules::read($garage, null, '2026-11-30', 'weekly_hours_legal')['derived_from'] ?? null, 'another convention : the regime never applies');

        // 25 / 50 % « beyond the equivalent duration » : 50 h for the short-distance driver = 8 h at 25 %, 3 h at 50 %
        $l = $this->payroll($short, [600, 600, 600, 600, 600]);
        $t = collect($l->gross_breakdown['overtime_tranches'])->groupBy('rate_bps')->map->sum('minutes');
        $this->assertSame([480, 180], [(int) ($t[2500] ?? 0), (int) ($t[5000] ?? 0)], json_encode($l->gross_breakdown['overtime_tranches']).json_encode(collect($l->anomalies)->pluck('type')));
        $this->assertSame([], PayrollPopulation::lineBlocking((array) $l->anomalies));
        $unknownLine = $this->payroll($driver, [600, 600, 600, 600, 600]);
        $this->assertNotEmpty(PayrollPopulation::lineBlocking((array) $unknownLine->anomalies), 'only this driver\'s overtime waits for a decision');
    }

    private function payroll(Employee $e, array $days, array $metadata = []): PayrollLine
    {
        $c = $e->currentContract;
        CompensationPlan::withoutGlobalScopes()->where('contract_id', $c->id)->delete();
        CompensationPlan::withoutGlobalScopes()->create(['company_id' => $this->co->id, 'contract_id' => $c->id, 'compensation_type' => 'hourly', 'base_salary_cents' => 0, 'hourly_rate_cents' => 2000,
            'currency' => 'EUR', 'pay_frequency' => 'monthly', 'overtime_rate_bps' => 0, 'metadata' => CompensationPlan::overtimeRateMetadata(null), 'effective_from' => '2023-01-01']);
        $ts = TimesheetPeriod::withoutGlobalScopes()->create(['company_id' => $this->co->id, 'employee_id' => $e->id, 'period_start' => '2026-05-01', 'period_end' => '2026-05-31', 'status' => 'locked',
            'total_worked_minutes' => array_sum($days), 'total_break_minutes' => 0, 'total_overtime_minutes' => 0, 'total_planned_minutes' => 0, 'total_leave_days_hundredths' => 0, 'anomaly_count' => 0,
            'locked_at' => now(), 'locked_by' => $this->owner->id, 'counting' => 'hours']);
        foreach ($days as $i => $m) {
            DB::table('workforce_timesheet_lines')->insert(['company_id' => $this->co->id, 'timesheet_period_id' => $ts->id, 'employee_id' => $e->id, 'date' => Carbon::parse('2026-05-04')->addDays($i)->toDateString(),
                'worked_minutes' => $m, 'tracking_mode' => 'clock', 'source_snapshot' => '{}', 'metadata' => json_encode($metadata), 'created_at' => now(), 'updated_at' => now()]);
        }
        if (\App\Modules\Workforce\Counting\CountingSwitch::modeAt($this->co->id, '2026-05-01') !== 'c4') {
            Carbon::setTestNow('2026-04-20 10:00:00');
            $sw = app(\App\Modules\Workforce\Counting\CountingSwitch::class);
            $sw->simulate($this->co->id, '2026-05-04', '2026-05-10');
            $sw->switchTo($this->co->id, 'c4', '2026-05-01', 'Bascule après simulation validée par la RH');
            Carbon::setTestNow('2026-12-01 09:00:00');
        }
        // ADR-969 — a fresh draft run per call : the « reuse » lookup never matched on SQLite (date stored with a time) and
        // matched an already COMPUTED run on MySQL (« status is computed, expected draft ») — same behaviour on both engines now
        $run = PayrollRun::withoutGlobalScopes()->create(['company_id' => $this->co->id, 'period_start' => '2026-05-01', 'period_end' => '2026-05-31', 'status' => PayrollRun::STATUS_DRAFT, 'currency' => 'EUR']);
        app(ComputePayrollUseCase::class)->execute($run->fresh(), $this->owner->id);

        return PayrollLine::withoutGlobalScopes()->where('payroll_run_id', $run->id)->where('employee_id', $e->id)->firstOrFail();
    }

    public function test_a_night_worker_sunday_and_1_may_are_signalled_in_the_planning(): void
    {
        $e = $this->person('Nuit', 'Agent de quai');
        $e->currentContract->forceFill(['metadata' => ['population' => ['night_work' => 'contractual']]])->save();
        $this->presenceShift($e, '2026-12-08', '21:00', '06:30', 'Europe/Paris', '2026-12-09'); // 9 h 30 of night work
        $this->presenceShift($e, '2026-12-13', '09:00', '12:00'); // a Sunday
        $r = app(PlanningComplianceEngine::class)->evaluate($this->co->id, [$e->id], '2026-12-07', '2026-12-13')['employees'][0];
        $checks = collect($r['findings'])->pluck('check')->all();
        $this->assertContains('night_daily_max', $checks, 'a night worker : 8 h a day (L3122-6)');
        $this->assertContains('sunday_work', $checks, 'Sunday rest (L3132-3)');
        $this->assertSame('warning', collect($r['findings'])->firstWhere('check', 'sunday_work')['severity'], 'derogations exist : said, never blocking');
        $day = $this->person('Jour', 'Agent de quai');
        $this->presenceShift($day, '2026-12-08', '21:00', '06:30', 'Europe/Paris', '2026-12-09');
        $this->assertNotContains('night_daily_max', collect(app(PlanningComplianceEngine::class)->evaluate($this->co->id, [$day->id], '2026-12-07', '2026-12-13')['employees'][0]['findings'])->pluck('check')->all(),
            'not a night worker : the night worker limit does not apply');
        $this->presenceShift($day, '2027-05-01', '09:00', '12:00');
        $this->assertContains('may_first', collect(app(PlanningComplianceEngine::class)->evaluate($this->co->id, [$day->id], '2027-05-01', '2027-05-01')['employees'][0]['findings'])->pluck('check')->all(), '1 May, public holiday off');
    }

    public function test_days_package_part_time_and_pay_amendment_are_controlled(): void
    {
        $uc = app(CreateContractUseCase::class);
        $mk = fn (array $args) => $uc->execute(...array_merge(['employee' => $this->presenceEmployee('C'.uniqid(), null, false), 'contractType' => 'cdi', 'startDate' => '2027-01-01'], $args));
        try {
            $mk(['workModelKey' => 'forfait_jours', 'weeklyHours' => null, 'terms' => ['forfait_days' => 230]]);
            $this->fail('230 days > 218');
        } catch (\DomainException $x) {
            $this->assertStringContainsString('218', $x->getMessage());
        }
        $this->assertNotNull($mk(['workModelKey' => 'forfait_jours', 'weeklyHours' => null, 'terms' => ['forfait_days' => 218]]));
        try {
            $mk(['workModelKey' => 'horaire', 'weeklyHours' => 20.0, 'terms' => ['time_basis' => 'part_time']]);
            $this->fail('20 h part time without reason');
        } catch (\DomainException $x) {
            $this->assertStringContainsString('24', $x->getMessage());
        }
        $this->assertNotNull($mk(['workModelKey' => 'horaire', 'weeklyHours' => 20.0, 'terms' => ['time_basis' => 'part_time', 'part_time_derogation' => 'Demande écrite du salarié (études) du 2 décembre 2026']]));
        try {
            $mk(['workModelKey' => 'horaire', 'weeklyHours' => 35.0, 'compensationType' => 'hourly', 'hourlyRateCents' => 1000]);
            $this->fail('below the legal minimum wage');
        } catch (\DomainException $x) {
            $this->assertStringContainsString('11,78', $x->getMessage());
        }

        // a pay amendment below the minimum wage is refused ; above, accepted
        $c = $mk(['workModelKey' => 'horaire', 'weeklyHours' => 35.0, 'compensationType' => 'hourly', 'hourlyRateCents' => 1300]);
        $c->forceFill(['status' => EmploymentContract::STATUS_ACTIVE, 'is_current' => true])->save();
        $svc = app(AmendmentService::class);
        try {
            $svc->create($c->fresh(), 'compensation', '2027-02-01', ['hourly_rate_cents' => 1100], $this->owner);
            $this->fail('amendment below the minimum wage');
        } catch (AmendmentException $x) {
            $this->assertStringContainsString('11,78', $x->getMessage());
        }
        $this->assertNotNull($svc->create($c->fresh(), 'compensation', '2027-02-01', ['hourly_rate_cents' => 1400], $this->owner));
    }

    public function test_the_notice_of_a_dismissal_cannot_be_shortened_silently(): void
    {
        $e = $this->person('Preavis', 'Agent de quai'); // hired 2023-01-01 : more than 2 years
        try {
            app(TerminateEmployeeUseCase::class)->execute($e, 'Licenciement', Carbon::parse('2026-12-15'), ['end_kind' => 'dismissal', 'notified_at' => '2026-12-01']);
            $this->fail('2 months of notice (L1234-1) : until 1 February 2027');
        } catch (ValidationException $x) {
            $this->assertStringContainsString('2027-02-01', json_encode($x->errors()));
        }
        $done = app(TerminateEmployeeUseCase::class)->execute($e->fresh(), 'Licenciement', Carbon::parse('2026-12-15'), ['end_kind' => 'dismissal', 'notified_at' => '2026-12-01', 'notice_decision' => 'waived_by_employer']);
        $this->assertSame(['2027-02-01', 'waived_by_employer'], [$done->metadata['termination_notice']['required_end'], $done->metadata['termination_notice']['decision']]);
        $r = $this->person('Demission', 'Agent de quai');
        $this->assertSame('terminated', app(TerminateEmployeeUseCase::class)->execute($r, 'Démission', Carbon::parse('2026-12-10'), ['end_kind' => 'resignation', 'notified_at' => '2026-12-01'])->status,
            'no validated resignation notice : nothing claimed, nothing blocked');
    }

    public function test_quota_compensatory_rest_and_night_rest_are_rights_never_amounts(): void
    {
        $e = $this->person('Quota', 'Agent de quai');
        // the year's previous overtime : 216 h already counted in April
        $april = PayrollRun::withoutGlobalScopes()->create(['company_id' => $this->co->id, 'period_start' => '2026-04-01', 'period_end' => '2026-04-30', 'status' => PayrollRun::STATUS_DRAFT, 'currency' => 'EUR']);
        $ts = TimesheetPeriod::withoutGlobalScopes()->create(['company_id' => $this->co->id, 'employee_id' => $e->id, 'period_start' => '2026-04-01', 'period_end' => '2026-04-30', 'status' => 'locked', 'total_worked_minutes' => 0,
            'total_break_minutes' => 0, 'total_overtime_minutes' => 0, 'total_planned_minutes' => 0, 'total_leave_days_hundredths' => 0, 'anomaly_count' => 0, 'counting' => 'hours']);
        DB::table('workforce_payroll_lines')->insert(['company_id' => $this->co->id, 'payroll_run_id' => $april->id, 'employee_id' => $e->id, 'timesheet_period_id' => $ts->id,
            'gross_breakdown' => json_encode(['overtime_tranches' => [['kind' => 'overtime', 'minutes' => 216 * 60, 'rate_bps' => 2500]]]), 'compensation_snapshot' => '{}', 'timesheet_snapshot' => '{}',
            'created_at' => now(), 'updated_at' => now()]);
        $l = $this->payroll($e, [600, 600, 600, 600, 600]); // + 15 h
        $q = collect($l->anomalies)->firstWhere('type', 'overtime_quota_exceeded');
        $this->assertEquals([220, 11 * 60, 50], [$q['quota_hours'] ?? null, $q['beyond_minutes'] ?? null, $q['rest_percent'] ?? null], '231 h > 220 h : 11 h beyond, 50 % rest (≤ 20 employees)');
        $this->assertSame(330, $q['rest_minutes']);
        $this->assertSame([], PayrollPopulation::lineBlocking([$q]), 'a rest right : never blocking');

        // a conventional night counterpart in REST : the rest owed is said, nothing paid, nothing blocked
        $cc = ConventionCollective::create(['idcc' => '9929', 'short_name' => 'CC nuit', 'full_name' => 'CC nuit', 'market_key' => 'FR', 'is_active' => true]);
        $this->co->forceFill(['default_convention_collective_id' => $cc->id, 'convention_confirmed_at' => now()])->save();
        $r = ProvisionSubmission::submit($cc, ['domain' => 'workforce', 'rule_type' => 'night_work', 'rule_key' => 'night_work_premium', 'value' => ['rate_bps' => 1500, 'form' => 'rest'], 'effective_from' => '2020-01-01',
            'reference' => 'FICTIF repos de nuit'], 'import:test', null, RuleReviewStatus::TO_REVIEW)['rule'];
        app(RuleLegalReviewService::class)->reviewConventionRule($this->jurist, $cc->id, $r->id, ['decision' => 'validated', 'note' => 'Vérifié (test)']);
        $n = $this->person('NuitRepos', 'Agent de quai');
        $line = $this->payroll($n, [480, 480], ['night_minutes' => 120]);
        $rest = collect($line->anomalies)->firstWhere('type', 'night_rest_due');
        $this->assertSame(36, $rest['rest_minutes'], '15 % of 240 night minutes');
        $this->assertNull($line->gross_breakdown['premiums']);
        $this->assertSame([], PayrollPopulation::lineBlocking((array) $line->anomalies));
    }
}
