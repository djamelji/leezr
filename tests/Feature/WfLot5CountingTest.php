<?php

namespace Tests\Feature;

use App\Core\Markets\Market;
use App\Core\Models\Company;
use App\Core\Models\User;
use App\Core\Modules\PlatformModule;
use App\Core\Workforce\CompensationPlan;
use App\Core\Workforce\Employee;
use App\Core\Workforce\EmploymentContract;
use App\Core\Workforce\PayrollLine;
use App\Core\Workforce\PayrollRun;
use App\Core\Workforce\TimesheetPeriod;
use App\Modules\Workforce\UseCases\ComputePayrollUseCase;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Workforce finalisation Lot 5 (C4, ADR-908) — the universal counting engine : validated rules only, with origin ;
 * FR seeded values « to review » → unverifiable (never applied) ; a TEST market « ZZ » whose values are FICTITIOUS
 * FIXTURES (not legal values) proves the mechanics : period threshold, overtime and complementary tranches, a week cut
 * by the period or by a regime change said unverifiable, a days package never in hours ; the comparative simulation,
 * the dated switch per Company, the payroll valued per tranche only once switched.
 */
class WfLot5CountingTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Model::unguard();
        Market::create(['key' => 'FR', 'name' => 'France', 'currency' => 'EUR', 'locale' => 'fr-FR', 'timezone' => 'Europe/Paris',
            'vat_rate_bps' => 2000, 'dial_code' => '+33', 'flag_code' => 'fr', 'flag_svg' => '']);
        $this->seed(\Database\Seeders\MarketRuleSetSeeder::class); // FR : seeded values, « to review »
        PlatformModule::create(['key' => 'workforce_payroll', 'name' => 'Payroll', 'is_enabled_globally' => true]);
        $this->company = Company::create(['name' => 'C23 Co', 'slug' => 'c23-'.uniqid(), 'jobdomain_key' => 'logistique', 'market_key' => 'FR']);
        $this->user = User::factory()->create();
    }

    /** @param list<array{0: int, 1: ?float}> $days [worked minutes, day fraction] from Monday 2026-05-04 */
    private function employee(string $name, string $model, ?float $weekly, string $pay, array $days, string $counting): Employee
    {
        $e = Employee::withoutGlobalScopes()->create(['company_id' => $this->company->id, 'first_name' => $name, 'last_name' => 'T',
            'employee_number' => 'E-'.$name, 'hire_date' => '2024-01-01', 'status' => 'active']);
        $c = EmploymentContract::withoutGlobalScopes()->create(['company_id' => $this->company->id, 'employee_id' => $e->id, 'contract_type' => 'cdi',
            'work_model_key' => $model, 'weekly_hours' => $weekly, 'forfait_days' => $model === 'forfait_jours' ? 218 : null, 'status' => EmploymentContract::STATUS_ACTIVE, 'start_date' => '2025-01-01', 'is_current' => true]);
        CompensationPlan::withoutGlobalScopes()->create(['company_id' => $this->company->id, 'contract_id' => $c->id, 'compensation_type' => $pay,
            'base_salary_cents' => 300000, 'daily_rate_cents' => 20000, 'currency' => 'EUR', 'pay_frequency' => 'monthly', 'overtime_rate_bps' => 2500, 'effective_from' => '2025-01-01']);
        $ts = TimesheetPeriod::withoutGlobalScopes()->create(['company_id' => $this->company->id, 'employee_id' => $e->id,
            'period_start' => '2026-05-01', 'period_end' => '2026-05-31', 'status' => TimesheetPeriod::STATUS_LOCKED,
            'total_worked_minutes' => array_sum(array_column($days, 0)), 'total_break_minutes' => 0, 'total_overtime_minutes' => 0,
            'total_planned_minutes' => 0, 'total_leave_days_hundredths' => 0, 'anomaly_count' => 0, 'locked_at' => now(), 'locked_by' => $this->user->id,
            'counting' => $counting, 'total_worked_days' => $counting === 'days' ? array_sum(array_column($days, 1)) : null]);
        foreach ($days as $i => [$m, $f]) {
            DB::table('workforce_timesheet_lines')->insert(['company_id' => $this->company->id, 'timesheet_period_id' => $ts->id, 'employee_id' => $e->id,
                'date' => \Illuminate\Support\Carbon::parse('2026-05-04')->addDays($i)->toDateString(), 'worked_minutes' => $m, 'day_fraction' => $f,
                'tracking_mode' => $counting === 'days' ? 'days' : 'clock', 'source_snapshot' => '{}', 'created_at' => now(), 'updated_at' => now()]);
        }

        return $e;
    }

    /** TEST FIXTURE market « ZZ » : fictitious validated values (never legal ones) to prove the mechanics */
    private function testMarket(): void
    {
        Market::create(['key' => 'ZZ', 'name' => 'Test market (fixture)', 'currency' => 'EUR', 'locale' => 'fr-FR', 'timezone' => 'Europe/Paris',
            'vat_rate_bps' => 0, 'dial_code' => '+0', 'flag_code' => 'zz', 'flag_svg' => '']);
        $rule = fn (string $key, array $v) => \App\Core\Markets\MarketRuleSet::query()->create(['market_key' => 'ZZ', 'domain' => 'workforce', 'rule_key' => $key, 'value' => $v,
            'effective_from' => '2020-01-01', 'source' => 'test', 'reference' => 'C4 test fixture (fictitious)', 'review_status' => 'validated', 'reviewed_value' => $v]);
        $rule('weekly_reference_period', ['start_day' => 'monday', 'start_time' => '00:00', 'unit' => 'week']);
        $rule('weekly_hours_legal', ['amount' => 35, 'unit' => 'hours']);
        $rule('overtime_scale', ['tranches' => [['from_hours' => 35, 'to_hours' => 43, 'rate_bps' => 2500], ['from_hours' => 43, 'to_hours' => null, 'rate_bps' => 5000]]]);
        $rule('complementary_hours_scale', ['tranches' => [['up_to_percent' => 10, 'rate_bps' => 1000], ['up_to_percent' => 33, 'rate_bps' => 2500]]]);
        $this->company->forceFill(['market_key' => 'ZZ'])->save();
    }

    /** a week of timesheet lines from Monday 2026-05-04 (minutes per day) */
    private function week(Employee $e, array $minutes): void
    {
        $ts = TimesheetPeriod::withoutGlobalScopes()->where('employee_id', $e->id)->first();
        DB::table('workforce_timesheet_lines')->where('employee_id', $e->id)->delete();
        foreach ($minutes as $i => $m) {
            DB::table('workforce_timesheet_lines')->insert(['company_id' => $this->company->id, 'timesheet_period_id' => $ts->id, 'employee_id' => $e->id,
                'date' => \Illuminate\Support\Carbon::parse('2026-05-04')->addDays($i)->toDateString(), 'worked_minutes' => $m, 'daily_overtime_minutes' => max(0, $m - 420),
                'tracking_mode' => 'clock', 'source_snapshot' => '{}', 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    public function test_seeded_values_to_review_are_never_applied(): void
    {
        $e = $this->employee('Livreur', 'horaire', 35, 'monthly', [[540, null]], 'hours');
        $this->week($e, [540, 540, 540, 540, 540]);
        $r = app(\App\Modules\Workforce\Counting\TimeCountingEngine::class)->forPeriod($e, '2026-05-04', '2026-05-10');
        $this->assertSame('unverifiable', $r['status']);
        $this->assertSame(0, $r['totals']['overtime_minutes'], 'no threshold applied from a value « to review »');
        $this->assertContains('weekly_hours_legal_to_review', $r['reasons']);
        $this->assertSame('to_review', $r['weeks'][0]['origins']['weekly_hours_legal']['status']);
    }

    public function test_the_mechanics_on_a_test_market_with_validated_fixture_values(): void
    {
        $this->testMarket();
        $full = $this->employee('Plein', 'horaire', 35, 'monthly', [[0, null]], 'hours');
        $this->week($full, [600, 600, 600, 600, 600]); // 50 h
        $r = app(\App\Modules\Workforce\Counting\TimeCountingEngine::class)->forPeriod($full, '2026-05-04', '2026-05-10');
        $this->assertSame(['computed', 3000, 2100, 900], [$r['status'], $r['totals']['worked_minutes'], $r['totals']['normal_minutes'], $r['totals']['overtime_minutes']]);
        $this->assertSame(['2500' => 480, '5000' => 420], $r['totals']['overtime_by_rate'], '8 h in the first tranche, the rest in the second');
        $this->assertSame('market', $r['weeks'][0]['origins']['overtime_scale']['layer']);

        $part = $this->employee('Partiel', 'horaire', 24, 'monthly', [[0, null]], 'hours');
        $this->week($part, [360, 360, 360, 360, 360]); // 30 h for 24 h contractual
        $p = app(\App\Modules\Workforce\Counting\TimeCountingEngine::class)->forPeriod($part, '2026-05-04', '2026-05-10');
        $this->assertSame([360, 0, ['1000' => 144, '2500' => 216]], [$p['totals']['complementary_minutes'], $p['totals']['overtime_minutes'], $p['totals']['complementary_by_rate']]);

        $days = $this->employee('Cadre', 'forfait_jours', null, 'monthly', [[0, 1.0]], 'days');
        $d = app(\App\Modules\Workforce\Counting\TimeCountingEngine::class)->forPeriod($days, '2026-05-04', '2026-05-10');
        $this->assertSame(['not_applicable', 0], [$d['status'], $d['totals']['overtime_minutes']], 'a days package is never counted in hours');

        $cut = app(\App\Modules\Workforce\Counting\TimeCountingEngine::class)->forPeriod($full, '2026-05-06', '2026-05-10');
        $this->assertContains('week_cut_by_period', $cut['reasons'], 'never prorated by guess');
    }

    public function test_simulation_dated_switch_and_payroll_valued_per_tranche(): void
    {
        $this->testMarket();
        $e = $this->employee('Plein', 'horaire', 35, 'monthly', [[0, null]], 'hours');
        $this->week($e, [600, 600, 600, 600, 600]);
        TimesheetPeriod::withoutGlobalScopes()->where('employee_id', $e->id)->update(['total_worked_minutes' => 3000, 'total_overtime_minutes' => 900]);
        $switch = app(\App\Modules\Workforce\Counting\CountingSwitch::class);
        \Carbon\Carbon::setTestNow('2026-04-20 10:00:00');
        app()->setLocale('fr');
        $this->expectExceptionOnce(fn () => $switch->switchTo($this->company->id, 'c4', '2026-05-01', 'Bascule'), 'simulation');
        $sim = $switch->simulate($this->company->id, '2026-05-04', '2026-05-10');
        $this->assertSame([900, 900, 'computed'], [$sim['rows'][0]['old_overtime_minutes'], $sim['rows'][0]['new_overtime_minutes'], $sim['rows'][0]['status']]);
        $this->expectExceptionOnce(fn () => $switch->switchTo($this->company->id, 'c4', '2026-04-01', 'Bascule'), 'venir');
        $switch->switchTo($this->company->id, 'c4', '2026-05-01', 'Bascule après simulation validée par la RH');
        $this->assertSame(['legacy', 'c4'], [\App\Modules\Workforce\Counting\CountingSwitch::modeAt($this->company->id, '2026-04-30'), \App\Modules\Workforce\Counting\CountingSwitch::modeAt($this->company->id, '2026-05-01')]);
        \Carbon\Carbon::setTestNow();

        $run = PayrollRun::withoutGlobalScopes()->create(['company_id' => $this->company->id, 'period_start' => '2026-05-01', 'period_end' => '2026-05-31', 'status' => PayrollRun::STATUS_DRAFT, 'currency' => 'EUR']);
        $run = app(ComputePayrollUseCase::class)->execute($run, $this->user->id)->fresh();
        $l = PayrollLine::withoutGlobalScopes()->where('payroll_run_id', $run->id)->where('employee_id', $e->id)->first();
        $this->assertSame('c4', $l->gross_breakdown['counting_engine']);
        $this->assertSame([2500, 5000], array_column($l->gross_breakdown['overtime_tranches'], 'rate_bps'));
        $this->assertSame(0, (int) $l->gross_breakdown['overtime_25_cents'], 'the coded 25 / 50 % ventilation is never used once switched');
    }

    /** PAY-FIX-B2 — a 39 h full-time contract : 35 → 39 h are STRUCTURAL overtime, paid once (premium only on top of a monthly salary) */
    public function test_structural_hours_of_a_39h_contract_are_not_paid_twice(): void
    {
        $this->testMarket();
        $e = $this->employee('Trenteneuf', 'horaire', 39, 'monthly', [[0, null]], 'hours');
        $this->week($e, [468, 468, 468, 468, 468, 60]); // 39 h + 1 h beyond the contract
        $r = app(\App\Modules\Workforce\Counting\TimeCountingEngine::class)->forPeriod($e, '2026-05-04', '2026-05-10');
        $w = $r['weeks'][0];
        $this->assertSame([300, 240], [$w['overtime_minutes'], $w['structural_minutes']], '5 h beyond 35 h, of which 4 h scheduled by the contract');
        $this->assertSame([[240, true], [60, false]], array_map(fn ($t) => [$t['minutes'], ! empty($t['structural'])], $w['overtime']['tranches']));

        TimesheetPeriod::withoutGlobalScopes()->where('employee_id', $e->id)->update(['total_worked_minutes' => 2400]);
        \Carbon\Carbon::setTestNow('2026-04-20 10:00:00');
        $switch = app(\App\Modules\Workforce\Counting\CountingSwitch::class);
        $switch->simulate($this->company->id, '2026-05-04', '2026-05-10');
        $switch->switchTo($this->company->id, 'c4', '2026-05-01', 'Bascule après simulation validée par la RH');
        \Carbon\Carbon::setTestNow();
        $run = PayrollRun::withoutGlobalScopes()->create(['company_id' => $this->company->id, 'period_start' => '2026-05-01', 'period_end' => '2026-05-31', 'status' => PayrollRun::STATUS_DRAFT, 'currency' => 'EUR']);
        app(ComputePayrollUseCase::class)->execute($run, $this->user->id);
        $g = PayrollLine::withoutGlobalScopes()->where('payroll_run_id', $run->id)->where('employee_id', $e->id)->first()->gross_breakdown;
        $rate = (int) $g['hourly_rate_cents'];
        // 4 h structural : premium only (the monthly salary on 39 h pays the hours) ; 1 h beyond the contract : hour + premium
        $this->assertSame((int) round(4 * $rate * 0.25 + 1 * $rate * 1.25), (int) $g['overtime_cents']);
    }

    /** PAY-FIX-PREM — legacy counting : measured Sunday minutes without rule are TO DECIDE (never a silent zero) ; no night window is said */
    public function test_legacy_counting_reports_unvalued_sunday_and_unmeasured_night(): void
    {
        $e = $this->employee('Dimanche', 'horaire', 35, 'monthly', [[0, null]], 'hours');
        $this->week($e, [420, 420, 420, 420, 0, 0, 300]);
        DB::table('workforce_timesheet_lines')->where('employee_id', $e->id)->where('worked_minutes', '>', 0)
            ->update(['metadata' => json_encode(['night_window' => null, 'sunday_minutes' => 0])]);
        DB::table('workforce_timesheet_lines')->where('employee_id', $e->id)->whereDate('date', '2026-05-10')
            ->update(['metadata' => json_encode(['night_window' => null, 'sunday_minutes' => 300])]);
        TimesheetPeriod::withoutGlobalScopes()->where('employee_id', $e->id)->update(['total_worked_minutes' => 1980]);
        $run = PayrollRun::withoutGlobalScopes()->create(['company_id' => $this->company->id, 'period_start' => '2026-05-01', 'period_end' => '2026-05-31', 'status' => PayrollRun::STATUS_DRAFT, 'currency' => 'EUR']);
        app(ComputePayrollUseCase::class)->execute($run, $this->user->id);
        $a = collect(PayrollLine::withoutGlobalScopes()->where('payroll_run_id', $run->id)->where('employee_id', $e->id)->first()->anomalies);

        $this->assertSame(300, $a->firstWhere('kind', 'sunday')['minutes']);
        $this->assertSame('premium_rate_not_established', $a->firstWhere('kind', 'sunday')['type']);
        $this->assertNotNull($a->firstWhere('type', 'night_not_measured'));
        $this->assertSame(300, \App\Modules\Workforce\Payroll\PayrollPopulation::hoursToDecide($a->all()), 'a quantity to decide, not a zero');
    }

    /** ADR-924 — night minutes without a validated premium rate : said on the line, never valued ; no rate assumed on the plan */
    public function test_night_minutes_without_validated_rate_are_signalled_and_no_overtime_rate_is_assumed(): void
    {
        $this->testMarket();
        $e = $this->employee('Nuit', 'horaire', 35, 'monthly', [[0, null]], 'hours');
        $this->week($e, [420, 420, 420, 420, 420]);
        DB::table('workforce_timesheet_lines')->where('employee_id', $e->id)->update(['metadata' => json_encode(['night_minutes' => 60])]);
        TimesheetPeriod::withoutGlobalScopes()->where('employee_id', $e->id)->update(['total_worked_minutes' => 2100]);
        $plan = CompensationPlan::withoutGlobalScopes()->where('contract_id', EmploymentContract::withoutGlobalScopes()->where('employee_id', $e->id)->value('id'))->first();
        $plan->forceFill(['overtime_rate_bps' => 0, 'metadata' => CompensationPlan::overtimeRateMetadata(null)])->save();
        \Carbon\Carbon::setTestNow('2026-04-20 10:00:00');
        $switch = app(\App\Modules\Workforce\Counting\CountingSwitch::class);
        $switch->simulate($this->company->id, '2026-05-04', '2026-05-10');
        $switch->switchTo($this->company->id, 'c4', '2026-05-01', 'Bascule après simulation validée par la RH');
        \Carbon\Carbon::setTestNow();

        $run = PayrollRun::withoutGlobalScopes()->create(['company_id' => $this->company->id, 'period_start' => '2026-05-01', 'period_end' => '2026-05-31', 'status' => PayrollRun::STATUS_DRAFT, 'currency' => 'EUR']);
        $run = app(ComputePayrollUseCase::class)->execute($run, $this->user->id)->fresh();
        $l = PayrollLine::withoutGlobalScopes()->where('payroll_run_id', $run->id)->where('employee_id', $e->id)->first();
        $night = collect($l->anomalies)->firstWhere('type', 'premium_rate_not_established');
        $this->assertNotNull($night, 'night minutes without a validated rate are said');
        $this->assertSame(['night', 300], [$night['kind'], $night['minutes']]);
        $this->assertNull($night['rate_bps'], 'no rate invented');
        $this->assertSame(0, (int) $l->overtime_rate_bps);
        $this->assertNull($l->gross_breakdown['overtime_multiplier'], 'no multiplier assumed when the contract set no rate');
        $this->assertNull($l->compensation_snapshot['overtime_rate_bps']);
        $this->assertSame('not_established', $l->compensation_snapshot['overtime_rate_status']);
    }

    private function expectExceptionOnce(\Closure $f, string $fragment): void
    {
        try {
            $f();
            $this->fail('expected a refusal');
        } catch (\DomainException $x) {
            $this->assertStringContainsString($fragment, $x->getMessage());
        }
    }
}
