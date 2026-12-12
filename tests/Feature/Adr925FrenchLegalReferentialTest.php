<?php

namespace Tests\Feature;

use App\Core\Markets\Market;
use App\Core\Markets\MarketRuleSet;
use App\Core\Models\Company;
use App\Core\Models\User;
use App\Core\Modules\PlatformModule;
use App\Core\Rules\RuleReviewStatus;
use App\Core\Workforce\CompensationPlan;
use App\Core\Workforce\ConventionCollective;
use App\Core\Workforce\Employee;
use App\Core\Workforce\EmploymentContract;
use App\Core\Workforce\PayrollLine;
use App\Core\Workforce\PayrollRun;
use App\Core\Workforce\TimesheetPeriod;
use App\Modules\Platform\Markets\Law\MarketLawSync;
use App\Modules\Platform\Markets\Law\SnapshotLabourCodeSource;
use App\Modules\Platform\Markets\Rules\RuleLegalReviewService;
use App\Modules\Workforce\Conventions\ProvisionSubmission;
use App\Modules\Workforce\Conventions\ReferenceConfiguration;
use App\Modules\Workforce\Counting\CountingRules;
use App\Modules\Workforce\Payroll\PayrollPopulation;
use App\Modules\Workforce\UseCases\ComputePayrollUseCase;
use App\Platform\Models\PlatformPermission;
use App\Platform\Models\PlatformRole;
use App\Platform\Models\PlatformUser;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * ADR-925 (lot 2 of audit 923) — the French legal referential fed from the official labour code : grounded proposals into
 * the existing legal review ; once validated, a company without a particular agreement receives the legal configuration
 * and its payroll preparation applies it (overtime per tranche, no premium where the law gives none, 1 May paid double) ;
 * a company with an agreement receives the agreement's validated rules, an unknown rate is never replaced by the law, an
 * agreement rate below the legal floor is never applied. Validation here = a TEST reviewer (never a real legal opinion).
 */
class Adr925FrenchLegalReferentialTest extends TestCase
{
    use RefreshDatabase;

    private const SNAPSHOT = __DIR__.'/../Fixtures/labour-code/fr-2026-11-28.json';

    private Company $company;

    private User $user;

    private PlatformUser $jurist;

    protected function setUp(): void
    {
        parent::setUp();
        Model::unguard();
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        Market::updateOrCreate(['key' => 'FR'], ['name' => 'France', 'currency' => 'EUR', 'locale' => 'fr-FR', 'timezone' => 'Europe/Paris', 'vat_rate_bps' => 2000, 'dial_code' => '+33', 'flag_code' => 'fr', 'flag_svg' => '']);
        $this->seed(\Database\Seeders\MarketRuleSetSeeder::class);
        PlatformModule::updateOrCreate(['key' => 'workforce_payroll'], ['name' => 'Payroll', 'is_enabled_globally' => true]);
        $this->company = Company::create(['name' => 'Sans convention', 'slug' => 'law-'.uniqid(), 'jobdomain_key' => 'logistique', 'market_key' => 'FR']);
        $this->user = User::factory()->create();
        $role = PlatformRole::create(['key' => 'jurist925', 'name' => 'Jurist']);
        $role->permissions()->sync(PlatformPermission::whereIn('key', ['view_markets', 'review_market_rules_legal'])->pluck('id')->all());
        $this->jurist = PlatformUser::create(['first_name' => 'J', 'last_name' => 'R', 'email' => 'j925@test.com', 'password' => 'P@ssw0rd!Strong']);
        $this->jurist->roles()->attach($role->id);
    }

    private function sync(?string $path = null)
    {
        return app(MarketLawSync::class)->run('FR', new SnapshotLabourCodeSource($path ?? self::SNAPSHOT));
    }

    /** the test reviewer validates every FR workforce version (seeded and official) */
    private function validateAll(): void
    {
        foreach (MarketRuleSet::query()->withoutGlobalScope(MarketRuleSet::SCOPE_GUARD)->where('market_key', 'FR')->where('domain', 'workforce')->get() as $r) {
            app(RuleLegalReviewService::class)->reviewMarketRule($this->jurist, 'FR', $r->id, ['decision' => 'validated', 'note' => 'Relu sur le texte officiel (test)']);
        }
    }

    public function test_the_official_code_feeds_grounded_proposals_to_the_legal_review(): void
    {
        $run = $this->sync();
        $this->assertSame('succeeded', $run->status, (string) $run->error);
        $rules = $run->stats['rules'];
        $this->assertSame('confirmed', $rules['weekly_hours_legal']['outcome'], 'the seeded 35 h is the official text');
        foreach (['daily_hours_max', 'weekly_hours_max', 'break_after_hours', 'rest_daily_min', 'rest_weekly_min'] as $k) {
            $this->assertSame('confirmed', $rules[$k]['outcome'], $k);
        }
        $this->assertSame('new_version', $rules['annual_leave_days']['outcome'], 'ADR-926 : 30 « ouvrables », a new version to review (units normalised by PaidLeaveRules)');
        $created = collect($rules)->where('outcome', 'created');
        $this->assertGreaterThanOrEqual(18, $created->count());

        $snapshot = json_decode(file_get_contents(self::SNAPSHOT), true)['articles'];
        $scale = MarketRuleSet::applicable('FR', 'workforce', 'overtime_scale', '2026-11-28');
        $this->assertSame(RuleReviewStatus::TO_REVIEW, $scale->effectiveReviewStatus(), 'never validated by the feed');
        $this->assertSame([2500, 5000], array_column($scale->value['tranches'], 'rate_bps'));
        $this->assertSame(['tranches' => ['mode' => 'supplementary'], 'floor_rate_bps' => ['mode' => 'public_order']], $scale->articulation);
        foreach ($created->keys() as $key) {
            $row = MarketRuleSet::applicable('FR', 'workforce', $key, '2026-11-28');
            foreach ($row->value['_legal']['articles'] as $a) {
                $this->assertNotNull($a['legiarti'], $key);
                if ($a['excerpt']) {
                    $this->assertStringContainsString($a['excerpt'], $snapshot[$a['num']]['text'], "$key : grounded in {$a['num']}");
                }
            }
        }
        $this->assertFalse(CountingRules::read($this->company, null, '2026-11-28', 'overtime_scale')['usable'], 'to review : not usable');

        $count = MarketRuleSet::query()->withoutGlobalScope(MarketRuleSet::SCOPE_GUARD)->count();
        $again = $this->sync();
        $this->assertSame($count, MarketRuleSet::query()->withoutGlobalScope(MarketRuleSet::SCOPE_GUARD)->count(), 'idempotent');
        $this->assertSame([], collect($again->stats['rules'])->whereIn('outcome', ['created', 'new_version'])->all());
    }

    public function test_a_changed_or_unreadable_text_never_publishes_a_guess_and_never_touches_a_validated_version(): void
    {
        $this->sync();
        $this->validateAll();
        $old = MarketRuleSet::applicable('FR', 'workforce', 'overtime_scale', '2026-11-28');
        $data = json_decode(file_get_contents(self::SNAPSHOT), true);
        $data['articles']['L3121-36']['text'] = str_replace('majoration de salaire de 25 %', 'majoration de salaire de 30 %', $data['articles']['L3121-36']['text']);
        $data['articles']['L3121-36']['version_date'] = '2027-01-01';
        $data['articles']['L3122-20']['text'] = 'Texte reformulé sans plage horaire.';
        unset($data['articles']['D3121-24']);
        $path = tempnam(sys_get_temp_dir(), 'law').'.json';
        file_put_contents($path, json_encode($data));

        $rules = $this->sync($path)->stats['rules'];
        $this->assertSame('new_version', $rules['overtime_scale']['outcome']);
        $this->assertSame('no_match', $rules['night_work_window']['outcome'], 'nothing guessed from a text that changed');
        $this->assertSame('unavailable', $rules['overtime_annual_quota']['outcome']);
        $this->assertSame([2500, 5000], array_column($old->fresh()->value['tranches'], 'rate_bps'), 'the validated version is never modified');
        $this->assertSame('validated', $old->fresh()->effectiveReviewStatus());
        $this->assertSame(2500, CountingRules::read($this->company, null, '2026-12-31', 'overtime_scale')['value']['tranches'][0]['rate_bps'], 'the former keeps applying');
        $this->assertFalse(CountingRules::read($this->company, null, '2027-02-01', 'overtime_scale')['usable'], 'the new text applies only once validated');
        @unlink($path);
    }

    /** a locked May 2026 timesheet ; lines [date => [worked minutes, night, holiday]] ; C4 switched from May */
    private function payroll(Company $co, array $lines, string $pay = 'monthly', ?int $contractRate = null, ?float $weekly = 35): PayrollLine
    {
        $e = Employee::withoutGlobalScopes()->create(['company_id' => $co->id, 'first_name' => 'P'.uniqid(), 'last_name' => 'T', 'employee_number' => 'E-'.uniqid(), 'hire_date' => '2024-01-01', 'status' => 'active']);
        $c = EmploymentContract::withoutGlobalScopes()->create(['company_id' => $co->id, 'employee_id' => $e->id, 'contract_type' => 'cdi', 'work_model_key' => 'horaire', 'weekly_hours' => $weekly,
            'time_basis' => $weekly < 35 ? 'part_time' : 'full_time', 'status' => EmploymentContract::STATUS_ACTIVE, 'start_date' => '2025-01-01', 'is_current' => true]);
        CompensationPlan::withoutGlobalScopes()->create(['company_id' => $co->id, 'contract_id' => $c->id, 'compensation_type' => $pay, 'base_salary_cents' => 300000, 'hourly_rate_cents' => 2000,
            'currency' => 'EUR', 'pay_frequency' => 'monthly', 'overtime_rate_bps' => $contractRate ?? 0, 'metadata' => CompensationPlan::overtimeRateMetadata($contractRate), 'effective_from' => '2025-01-01']);
        $ts = TimesheetPeriod::withoutGlobalScopes()->create(['company_id' => $co->id, 'employee_id' => $e->id, 'period_start' => '2026-05-01', 'period_end' => '2026-05-31', 'status' => TimesheetPeriod::STATUS_LOCKED,
            'total_worked_minutes' => array_sum(array_column($lines, 0)), 'total_break_minutes' => 0, 'total_overtime_minutes' => 0, 'total_planned_minutes' => 0, 'total_leave_days_hundredths' => 0,
            'anomaly_count' => 0, 'locked_at' => now(), 'locked_by' => $this->user->id, 'counting' => 'hours']);
        foreach ($lines as $date => [$m, $night, $holiday]) {
            DB::table('workforce_timesheet_lines')->insert(['company_id' => $co->id, 'timesheet_period_id' => $ts->id, 'employee_id' => $e->id, 'date' => $date, 'worked_minutes' => $m,
                'tracking_mode' => 'clock', 'source_snapshot' => '{}', 'metadata' => json_encode(['night_minutes' => $night, 'holiday_minutes' => $holiday]), 'created_at' => now(), 'updated_at' => now()]);
        }
        if (\App\Modules\Workforce\Counting\CountingSwitch::modeAt($co->id, '2026-05-01') !== 'c4') {
            Carbon::setTestNow('2026-04-20 10:00:00');
            $switch = app(\App\Modules\Workforce\Counting\CountingSwitch::class);
            $switch->simulate($co->id, '2026-05-04', '2026-05-10');
            $switch->switchTo($co->id, 'c4', '2026-05-01', 'Bascule après simulation validée par la RH');
            Carbon::setTestNow();
        }
        $run = PayrollRun::withoutGlobalScopes()->where('company_id', $co->id)->first()
            ?? PayrollRun::withoutGlobalScopes()->create(['company_id' => $co->id, 'period_start' => '2026-05-01', 'period_end' => '2026-05-31', 'status' => PayrollRun::STATUS_DRAFT, 'currency' => 'EUR']);
        app(ComputePayrollUseCase::class)->execute($run, $this->user->id);

        return PayrollLine::withoutGlobalScopes()->where('payroll_run_id', $run->id)->where('employee_id', $e->id)->firstOrFail();
    }

    /** a 50 h week (4–8 May) with 2 h of night per day, and 7 h worked on 1 May */
    private function week50(): array
    {
        return ['2026-05-01' => [420, 0, 420], '2026-05-04' => [600, 120, 0], '2026-05-05' => [600, 120, 0], '2026-05-06' => [600, 120, 0], '2026-05-07' => [600, 120, 0], '2026-05-08' => [600, 120, 0]];
    }

    public function test_a_company_without_convention_receives_the_validated_legal_configuration_and_payroll_applies_it(): void
    {
        $this->sync();
        $this->validateAll();
        $ref = collect(app(ReferenceConfiguration::class)->build(['company' => $this->company->fresh()])['groups'])->flatten(1)->keyBy('key');
        $this->assertSame('applied', $ref['overtime_scale']['status']);
        $this->assertSame([25.0, 50.0], array_map('floatval', array_column($ref['overtime_scale']['value'], 'rate_percent')));
        $this->assertSame('applied', $ref['complementary_hours_scale']['status']);
        $this->assertSame('applied', $ref['night_work_premium']['status']);
        $this->assertFalse($ref['night_work_premium']['value']['applicable'], 'no legal night premium — said as such, not « unknown »');
        $this->assertSame('provided', $ref['overtime_annual_quota']['status'], 'no control uses it yet : never « applied »');

        $l = $this->payroll($this->company, $this->week50(), 'monthly', 6000);
        $tranches = collect($l->gross_breakdown['overtime_tranches'])->groupBy('rate_bps')->map->sum('minutes');
        $this->assertSame(480, (int) $tranches[2500], '8 first hours at 25 %');
        $this->assertSame(420, (int) $tranches[5000], 'beyond at 50 % — the contract\'s single 60 % is never used');
        $this->assertSame(['holiday'], array_keys($l->gross_breakdown['premiums']), 'night : no premium applies (none), no anomaly');
        $this->assertSameJsonContent([['rate_bps' => 10000, 'minutes' => 420]], $l->gross_breakdown['premiums']['holiday']['tranches'], '1 May worked = paid double');
        $this->assertNull(collect($l->anomalies)->firstWhere('type', 'premium_rate_not_established'));
        $this->assertSame([], PayrollPopulation::lineBlocking((array) $l->anomalies), 'qualified : nothing to decide');
    }

    private function convention(string $idcc, ?array $tiers, bool $validate): ConventionCollective
    {
        $cc = ConventionCollective::create(['idcc' => $idcc, 'short_name' => 'CC '.$idcc, 'full_name' => 'CC '.$idcc, 'market_key' => 'FR', 'is_active' => true]);
        if ($tiers) {
            $r = ProvisionSubmission::submit($cc, ['domain' => 'workforce_payroll', 'rule_type' => 'overtime', 'rule_key' => 'overtime_premium', 'value' => ['tiers' => $tiers], 'population' => null,
                'effective_from' => '2020-01-01', 'reference' => 'FICTIF heures supplémentaires'], 'import:test', null, RuleReviewStatus::TO_REVIEW)['rule'];
            if ($validate) {
                app(RuleLegalReviewService::class)->reviewConventionRule($this->jurist, $cc->id, $r->id, ['decision' => 'validated', 'note' => 'Vérifié sur le texte (test)']);
            }
        }

        return $cc;
    }

    private function companyWith(ConventionCollective $cc): Company
    {
        return Company::create(['name' => 'Avec '.$cc->idcc, 'slug' => 'cc-'.uniqid(), 'jobdomain_key' => 'logistique', 'market_key' => 'FR',
            'default_convention_collective_id' => $cc->id, 'convention_confirmed_at' => now()]);
    }

    public function test_a_company_with_a_convention_receives_the_rules_applicable_to_it(): void
    {
        $this->sync();
        $this->validateAll();
        // a validated agreement scale (fictitious) : 15 % then 40 % — it replaces the supplementary law, above the 10 % floor
        $co = $this->companyWith($this->convention('9101', [['from_hour' => 36, 'to_hour' => 39, 'rate_percent' => 15], ['from_hour' => 40, 'rate_percent' => 40]], true));
        $l = $this->payroll($co, $this->week50());
        $this->assertSame([1500, 4000], collect($l->gross_breakdown['overtime_tranches'])->pluck('rate_bps')->unique()->sort()->values()->all());
        $night = collect($l->anomalies)->firstWhere('type', 'premium_rate_not_established');
        $this->assertSame(['night', 'convention_provision_unknown'], [$night['kind'], $night['reason']], 'the law gives no night premium, the agreement may : unknown, not « none »');
        $this->assertNotEmpty(PayrollPopulation::lineBlocking((array) $l->anomalies), 'an unknown rate is never exported as final');
        $ref = collect(app(ReferenceConfiguration::class)->build(['company' => $co->fresh()])['groups'])->flatten(1)->keyBy('key');
        $this->assertSame(['to_review', 'convention_provision_unknown'], [$ref['night_work_premium']['status'], $ref['night_work_premium']['why']]);

        // an agreement provision still to review : the rate is unknown — the law is NOT used instead
        $pending = $this->companyWith($this->convention('9102', [['from_hour' => 36, 'to_hour' => 43, 'rate_percent' => 25], ['from_hour' => 44, 'rate_percent' => 50]], false));
        $r = CountingRules::read($pending, null, '2026-05-31', 'overtime_scale');
        $this->assertSame([false, 'convention_to_review'], [$r['usable'], $r['status']]);

        // an agreement rate below the legal floor (5 % < 10 %) : never applied
        $low = $this->companyWith($this->convention('9103', [['from_hour' => 36, 'rate_percent' => 5]], true));
        $this->assertSame('below_legal_floor', CountingRules::read($low, null, '2026-05-31', 'overtime_scale')['status']);

        // an agreement without any overtime provision : the supplementary law applies
        $silent = $this->companyWith($this->convention('9104', null, false));
        $this->assertSame([true, 'market'], [CountingRules::read($silent, null, '2026-05-31', 'overtime_scale')['usable'], CountingRules::read($silent, null, '2026-05-31', 'overtime_scale')['layer']]);
    }

    public function test_hours_below_an_agreement_scale_are_never_valued_and_ordinary_holidays_stay_unknown(): void
    {
        $this->sync();
        $this->validateAll();
        // the agreement's tranches start at the 40th hour (as the IDCC 16 text does) : 36th–39th hours have NO validated rate
        $co = $this->companyWith($this->convention('9105', [['from_hour' => 40, 'to_hour' => 47, 'rate_percent' => 25], ['from_hour' => 48, 'rate_percent' => 50]], true));
        $lines = $this->week50();
        $lines['2026-05-08'] = [600, 0, 600]; // 8 May : an ordinary public holiday, worked
        $l = $this->payroll($co, $lines);
        $t = collect($l->gross_breakdown['overtime_tranches']);
        $this->assertSame(240, (int) $t->whereNull('rate_bps')->sum('minutes'), '4 h between the legal threshold and the agreement scale : unrated');
        $this->assertSame([480, 180], [(int) $t->where('rate_bps', 2500)->sum('minutes'), (int) $t->where('rate_bps', 5000)->sum('minutes')]);
        $this->assertNotEmpty(PayrollPopulation::lineBlocking((array) $l->anomalies), 'unrated hours : to decide before any final export');
        $holiday = collect($l->anomalies)->first(fn ($a) => ($a['type'] ?? null) === 'premium_rate_not_established' && $a['kind'] === 'holiday');
        $this->assertNotNull($holiday, '8 May worked under an agreement : the rate is unknown, never 0 % by the law');
        // ADR-926 — the 4 hours keep their cause and are a PRIORITY decision of whoever validates the payroll
        $ot = collect($l->anomalies)->firstWhere('type', 'overtime_unqualified');
        $this->assertSame(['below_agreement_scale', true], [$ot['cause'], $ot['priority']]);
        $ctx = new \App\Core\Home\HomeContext(\Illuminate\Http\Request::create('/'), $co, $this->user, null);
        $row = collect(app(\App\Modules\Workforce\Payroll\PayrollDecisions::class)->decisions($ctx))->firstWhere('type', 'payroll_hours_to_decide');
        $this->assertTrue($row['priority']);
        $this->assertContains('overtime_unqualified', $row['summary']['reasons']);
        $this->assertContains('premium_rate_not_established', $row['summary']['reasons']);
    }

    public function test_the_official_page_is_read_as_published(): void
    {
        config(['conventions.law.enabled' => true]);
        \Illuminate\Support\Facades\Http::fake(['code.travail.gouv.fr/*' => \Illuminate\Support\Facades\Http::response(file_get_contents(__DIR__.'/../Fixtures/labour-code/l3121-36.html'))]);
        $a = (new \App\Modules\Platform\Markets\Law\CdtnLabourCodeSource)->article('L3121-36');
        $snap = json_decode(file_get_contents(self::SNAPSHOT), true)['articles']['L3121-36'];
        $this->assertSame([$snap['legiarti'], $snap['version_date'], $snap['text']], [$a['legiarti'], $a['version_date'], $a['text']]);
        config(['conventions.law.enabled' => false]);
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        (new \App\Modules\Platform\Markets\Law\CdtnLabourCodeSource)->article('L3121-36');
    }

    public function test_part_time_complementary_hours_follow_the_legal_scale(): void
    {
        $this->sync();
        $this->validateAll();
        // 24 h contract, 29 h worked in the week of 4 May : 2.4 h at 10 % then 2.6 h at 25 %
        $l = $this->payroll($this->company, ['2026-05-04' => [348, 0, 0], '2026-05-05' => [348, 0, 0], '2026-05-06' => [348, 0, 0], '2026-05-07' => [348, 0, 0], '2026-05-08' => [348, 0, 0]], 'hourly', null, 24.0);
        $comp = collect($l->gross_breakdown['overtime_tranches'])->where('kind', 'complementary')->groupBy('rate_bps')->map->sum('minutes');
        $this->assertSame(144, (int) $comp[1000]);
        $this->assertSame(156, (int) $comp[2500]);
    }
}
