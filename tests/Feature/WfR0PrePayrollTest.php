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
use App\Modules\Workforce\Payroll\PayrollCalendar;
use App\Modules\Workforce\Payroll\PayrollPopulation;
use App\Modules\Workforce\Payroll\PayrollTimeSource;
use App\Modules\Workforce\UseCases\ComputePayrollUseCase;
use App\Modules\Workforce\UseCases\CreatePayrollRunUseCase;
use App\Modules\Workforce\UseCases\ExportPayrollUseCase;
use App\Modules\Workforce\UseCases\RecomputePayrollUseCase;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * ADR-910 R0 — the pre-payroll is never finalised on an incomplete or unqualified basis :
 *  GA-02 weekly (and across two months) locked sheets are aggregated day by day ; an uncovered day is named ;
 *  GA-01 the expected population (leavers of the month included) ; a note never waives a missing person ; export
 *        re-checks the CURRENT data (a reopened sheet refuses the export) ;
 *  GA-04 unqualified overtime is never an amount.
 */
class WfR0PrePayrollTest extends TestCase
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
        $this->seed(\Database\Seeders\MarketRuleSetSeeder::class);
        PlatformModule::create(['key' => 'workforce_payroll', 'name' => 'Payroll', 'is_enabled_globally' => true]);
        $this->company = Company::create(['name' => 'R0 Co', 'slug' => 'r0-'.uniqid(), 'jobdomain_key' => 'logistique', 'market_key' => 'FR']);
        $this->user = User::factory()->create();
    }

    private function employee(string $name, array $extra = []): Employee
    {
        $e = Employee::withoutGlobalScopes()->create(['company_id' => $this->company->id, 'first_name' => $name, 'last_name' => 'R0',
            'employee_number' => 'R0-'.$name, 'hire_date' => '2024-01-01', 'status' => 'active'] + $extra);
        $c = EmploymentContract::withoutGlobalScopes()->create(['company_id' => $this->company->id, 'employee_id' => $e->id, 'contract_type' => 'cdi',
            'work_model_key' => 'horaire', 'weekly_hours' => 35, 'status' => EmploymentContract::STATUS_ACTIVE, 'start_date' => '2025-01-01', 'is_current' => true]);
        CompensationPlan::withoutGlobalScopes()->create(['company_id' => $this->company->id, 'contract_id' => $c->id, 'compensation_type' => 'monthly',
            'base_salary_cents' => 300000, 'currency' => 'EUR', 'pay_frequency' => 'monthly', 'overtime_rate_bps' => 2500, 'effective_from' => '2025-01-01']);

        return $e;
    }

    /** A locked sheet [from, to] with 420 worked minutes per weekday ; daily overtime on the given dates. */
    private function sheet(Employee $e, string $from, string $to, string $status = TimesheetPeriod::STATUS_LOCKED, array $overtime = [], int $weeklyOvertime = 0): TimesheetPeriod
    {
        $ts = TimesheetPeriod::withoutGlobalScopes()->create(['company_id' => $this->company->id, 'employee_id' => $e->id, 'period_start' => $from, 'period_end' => $to,
            'status' => $status, 'total_worked_minutes' => 0, 'total_break_minutes' => 0, 'total_overtime_minutes' => 0, 'total_planned_minutes' => 0,
            'total_leave_days_hundredths' => 0, 'anomaly_count' => 0, 'counting' => 'hours', 'locked_at' => now(), 'locked_by' => $this->user->id]);
        $worked = 0;
        $ot = 0;
        for ($d = \Carbon\CarbonImmutable::parse($from); $d->toDateString() <= $to; $d = $d->addDay()) {
            $m = $d->isWeekend() ? 0 : 420;
            $worked += $m;
            $ot += $overtime[$d->toDateString()] ?? 0;
            DB::table('workforce_timesheet_lines')->insert(['company_id' => $this->company->id, 'timesheet_period_id' => $ts->id, 'employee_id' => $e->id,
                'date' => $d->toDateString(), 'worked_minutes' => $m, 'planned_minutes' => $m, 'daily_overtime_minutes' => $overtime[$d->toDateString()] ?? 0,
                'tracking_mode' => 'clock', 'source_snapshot' => '{}', 'created_at' => now(), 'updated_at' => now()]);
        }
        $ts->forceFill(['total_worked_minutes' => $worked, 'total_overtime_minutes' => $ot + $weeklyOvertime])->saveQuietly();

        return $ts;
    }

    private function computeJune(): PayrollRun
    {
        return app(ComputePayrollUseCase::class)->execute(PayrollRun::withoutGlobalScopes()->create(['company_id' => $this->company->id,
            'period_start' => '2026-06-01', 'period_end' => '2026-06-30', 'status' => PayrollRun::STATUS_DRAFT, 'currency' => 'EUR']), $this->user->id)->fresh();
    }

    public function test_calendar_finds_gaps_and_leap_months_without_writing_runs_or_guessing_a_mixed_frequency(): void
    {
        $this->travelTo(now()->parse('2028-04-17 10:00:00'));
        $this->employee('Monthly');
        $create = app(CreatePayrollRunUseCase::class);
        $create->execute($this->company->id, '2028-01-01', '2028-01-31', $this->user->id);
        $create->execute($this->company->id, '2028-03-01', '2028-03-31', $this->user->id);
        $calendar = PayrollCalendar::forCompany($this->company->id);
        $this->assertSame('monthly', $calendar['frequency']);
        $this->assertNull($calendar['review']);
        $this->assertSame(['2028-02-29', '2028-04-30', '2028-05-31'], array_column($calendar['periods'], 'period_end'));
        $this->assertSame(2, PayrollRun::withoutGlobalScopes()->count());
        $this->employee('Other');
        CompensationPlan::withoutGlobalScopes()->latest('id')->first()->update(['pay_frequency' => 'weekly']);
        $this->assertSame(['frequency' => 'mixed', 'periods' => [], 'review' => 'mixed'], PayrollCalendar::forCompany($this->company->id));
    }

    public function test_weekly_calendar_respects_company_week_and_fortnight_requires_an_anchor(): void
    {
        $this->travelTo(now()->parse('2026-12-18 12:00:00'));
        $this->company->update(['week_start_day' => 0]);
        $this->assertSame('missing', PayrollCalendar::forCompany($this->company->id)['review']);
        $this->employee('Weekly');
        $plan = CompensationPlan::withoutGlobalScopes()->firstOrFail();
        $plan->update(['pay_frequency' => 'weekly']);
        $this->assertSame(['period_start' => '2026-12-13', 'period_end' => '2026-12-19'], PayrollCalendar::forCompany($this->company->id)['periods'][0]);
        $plan->update(['pay_frequency' => 'biweekly']);
        $this->assertSame('anchor', PayrollCalendar::forCompany($this->company->id)['review']);
        app(CreatePayrollRunUseCase::class)->execute($this->company->id, '2026-11-29', '2026-12-12', $this->user->id);
        $this->assertSame(['period_start' => '2026-12-13', 'period_end' => '2026-12-26'], PayrollCalendar::forCompany($this->company->id)['periods'][0]);
    }

    public function test_failed_recompute_restores_the_previous_lines_and_a_stale_draft_cannot_compute_again(): void
    {
        $this->sheet($this->employee('Active'), '2026-06-01', '2026-06-30');
        $run = $this->computeJune();
        $before = $run->lines()->sole()->id;
        $draft = clone $run;
        $draft->status = PayrollRun::STATUS_DRAFT;
        try {
            app(ComputePayrollUseCase::class)->execute($draft, $this->user->id);
            $this->fail('A concurrent compute must not replace lines.');
        } catch (\DomainException) {
            $this->assertSame($before, $run->lines()->sole()->id);
        }
        $this->mock(ComputePayrollUseCase::class)->shouldReceive('execute')->once()->andThrow(new \DomainException('interrupted'));
        try {
            app(RecomputePayrollUseCase::class)->execute($run, $this->user->id);
            $this->fail('Expected interrupted recomputation.');
        } catch (\DomainException $e) {
            $this->assertSame('interrupted', $e->getMessage());
        }
        $this->assertSame(PayrollRun::STATUS_COMPUTED, $run->fresh()->status);
        $this->assertSame($before, $run->lines()->sole()->id);
    }

    public function test_monthly_sheet_clipped_to_employment_is_not_a_cross_period_week(): void
    {
        $joiner = $this->employee('Joiner');
        $joiner->forceFill(['hire_date' => '2026-06-16'])->save();
        $leaver = $this->employee('Leaver', ['termination_date' => '2026-06-15']);
        foreach ([$joiner, $leaver] as $employee) {
            $this->sheet($employee, '2026-06-01', '2026-06-30', overtime: ['2026-06-15' => 17, '2026-06-16' => 27]);
            $source = PayrollTimeSource::for($employee, '2026-06-01', '2026-06-30');
            $this->assertFalse($source['across']);
            $this->assertSame(11 * 420, $source['aggregate']->total_worked_minutes);
            $this->assertSame($employee === $joiner ? 27 : 17, $source['aggregate']->total_overtime_minutes);
        }
        $lines = $this->computeJune()->lines()->get();
        $this->assertCount(2, $lines);
        foreach ($lines as $line) {
            $this->assertNotContains('week_across_periods', array_column($line->anomalies ?? [], 'type'));
        }
    }

    public function test_weekly_sheets_across_months_are_aggregated_day_by_day_and_a_gap_is_named(): void
    {
        $weekly = $this->employee('Weekly');
        // June 2026 : Mon 1 → Tue 30 ; the last week (29 Jun → 5 Jul) spans July
        foreach ([['2026-06-01', '2026-06-07'], ['2026-06-08', '2026-06-14'], ['2026-06-15', '2026-06-21'], ['2026-06-22', '2026-06-28'], ['2026-06-29', '2026-07-05']] as [$f, $t]) {
            $this->sheet($weekly, $f, $t);
        }
        $gap = $this->employee('Gap');
        $this->sheet($gap, '2026-06-01', '2026-06-14');
        $this->sheet($gap, '2026-06-15', '2026-06-21', TimesheetPeriod::STATUS_APPROVED); // approved, not locked yet
        $this->sheet($gap, '2026-06-22', '2026-06-30');

        $src = PayrollTimeSource::for($weekly, '2026-06-01', '2026-06-30');
        $this->assertSame(['complete', true], [$src['status'], $src['across']]);
        $this->assertSame(22 * 420, $src['aggregate']->total_worked_minutes, '22 weekdays of June, the July days of the last sheet never counted');

        $run = $this->computeJune();
        $line = PayrollLine::withoutGlobalScopes()->where('payroll_run_id', $run->id)->where('employee_id', $weekly->id)->first();
        $this->assertNotNull($line, 'prepared from FIVE weekly sheets');
        $this->assertSame(22 * 420, (int) $line->worked_minutes);
        $this->assertCount(5, $line->timesheet_snapshot['timesheet_period_ids']);
        $this->assertContains('week_across_periods', array_column($line->anomalies, 'type'));

        $miss = collect($run->anomalies)->firstWhere('employee_id', $gap->id);
        $this->assertSameJsonContent([['from' => '2026-06-15', 'to' => '2026-06-21']], $miss['uncovered']);
        $this->assertSame('approved', $miss['pending'][0]['status'], 'the sheet to finish is named');
        $this->assertStringContainsString('2026-06-15 → 2026-06-21', $miss['message']);
    }

    public function test_a_note_never_validates_an_incomplete_period_and_a_leaver_of_the_month_is_expected(): void
    {
        $ok = $this->employee('Ok');
        $this->sheet($ok, '2026-06-01', '2026-06-30');
        $leaver = $this->employee('Leaver', ['status' => 'terminated', 'termination_date' => '2026-06-10']);
        $gone = $this->employee('Gone', ['status' => 'terminated', 'termination_date' => '2026-05-20']);
        $run = $this->computeJune();
        $s = PayrollPopulation::summary($run);
        $this->assertSame(['expected' => 2, 'calculated' => 1, 'blocked' => 0, 'excluded' => 0, 'pending_exclusion' => 0, 'missing' => 1, 'prepared' => 1, 'amount_incomplete' => 0], $s['counts'], 'a leaver of the month is expected, one gone before is not');
        $this->assertSame('missing', collect($s['people'])->firstWhere('employee_id', $leaver->id)['state']);
        $this->assertNull(collect($s['people'])->firstWhere('employee_id', $gone->id));

        $this->assertSame(['2026-06-01', '2026-06-10'], PayrollTimeSource::employmentWindow($leaver, '2026-06-01', '2026-06-30'), 'only his days are expected');
        try {
            app(\App\Modules\Workforce\UseCases\ValidatePayrollUseCase::class)->execute($run, $this->user->id, 'ok');
            $this->fail('validated with a missing person');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('Leaver R0', $e->getMessage());
        }
        $this->sheet($leaver, '2026-06-01', '2026-06-10'); // his 10 days, locked : nothing to exclude, recompute
        $run = app(\App\Modules\Workforce\UseCases\RecomputePayrollUseCase::class)->execute($run->fresh(), $this->user->id)->fresh();
        $this->assertTrue(PayrollPopulation::summary($run)['complete']);
    }

    /** ADR-959 — a hire with an active contract over the period is expected even while the hiring file is not finalised. */
    public function test_an_active_contract_makes_a_not_yet_finalised_hire_expected_with_its_reason(): void
    {
        $ok = $this->employee('Ok');
        $this->sheet($ok, '2026-06-01', '2026-06-30');
        $hire = $this->employee('Hire', ['status' => 'inactive', 'hire_date' => '2026-06-08']);
        $draftOnly = $this->employee('Draft', ['status' => 'inactive', 'hire_date' => '2026-06-08']);
        EmploymentContract::withoutGlobalScopes()->where('employee_id', $draftOnly->id)->update(['status' => EmploymentContract::STATUS_DRAFT]);
        // as in the hiring assistant : the contract is active while the file is not finalised (status kept « inactive »)
        Employee::withoutGlobalScopes()->whereIn('id', [$hire->id, $draftOnly->id])->update(['status' => 'inactive']);
        $run = $this->computeJune();
        $s = PayrollPopulation::summary($run);
        $row = collect($s['people'])->firstWhere('employee_id', $hire->id);
        $this->assertSame('missing', $row['state']);
        $this->assertSame('hiring_not_finalized', $row['reasons'][0]['type']);
        $this->assertNull(collect($s['people'])->firstWhere('employee_id', $draftOnly->id), 'a draft contract does not make anyone expected');
        $this->assertFalse($s['complete']);

        // a contract that starts after the period : no anticipated payroll
        $future = $this->employee('Future', ['hire_date' => '2026-07-06']);
        EmploymentContract::withoutGlobalScopes()->where('employee_id', $future->id)->update(['start_date' => '2026-07-06']);
        Employee::withoutGlobalScopes()->whereKey($future->id)->update(['status' => 'inactive']);
        $this->assertNull(collect(PayrollPopulation::summary($run->fresh())['people'])->firstWhere('employee_id', $future->id));

        // the person file says it : contract active ≠ hiring finalised
        $this->assertSame('2025-01-01', \App\Core\Workforce\EmploymentSituation::of($hire->fresh())['contract_active_since'] ?? null);
        // hiring finalised : the reason disappears
        Employee::withoutGlobalScopes()->whereKey($hire->id)->update(['status' => 'active']);
        $row = collect(PayrollPopulation::summary($run->fresh())['people'])->firstWhere('employee_id', $hire->id);
        $this->assertNotContains('hiring_not_finalized', array_column($row['reasons'], 'type'));
        $this->assertArrayNotHasKey('contract_active_since', \App\Core\Workforce\EmploymentSituation::of($hire->fresh()));
    }

    public function test_export_rechecks_the_current_data_and_refuses_a_reopened_sheet(): void
    {
        $e = $this->employee('Exp');
        $ts = $this->sheet($e, '2026-06-01', '2026-06-30');
        $run = $this->computeJune();
        $run->forceFill(['status' => PayrollRun::STATUS_VALIDATED])->saveQuietly(); // as validated (calculations are out of scope here)
        $ts->forceFill(['status' => TimesheetPeriod::STATUS_APPROVED])->saveQuietly(); // reopened after the validation
        try {
            app(ExportPayrollUseCase::class)->execute($run->fresh(), $this->user->id);
            $this->fail('exported over a reopened sheet');
        } catch (\DomainException $e) {
            $this->assertStringContainsString(__('payroll_population.stale_timesheet'), $e->getMessage());
        }
        $this->assertSame('validated', $run->fresh()->status);
        $this->employee('Late hire', ['hire_date' => '2026-06-20']); // a person expected now, not covered by the computation
        $ts->forceFill(['status' => TimesheetPeriod::STATUS_LOCKED])->saveQuietly();
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('Late hire R0');
        app(ExportPayrollUseCase::class)->execute($run->fresh(), $this->user->id);
    }

    public function test_unqualified_overtime_is_kept_to_qualify_never_valued(): void
    {
        $e = $this->employee('Ot');
        $this->sheet($e, '2026-06-01', '2026-06-30', TimesheetPeriod::STATUS_LOCKED, ['2026-06-02' => 120, '2026-06-03' => 150]);
        $l = PayrollLine::withoutGlobalScopes()->where('payroll_run_id', $this->computeJune()->id)->where('employee_id', $e->id)->first();
        $gb = $l->gross_breakdown;
        $this->assertSame([0, 0, 0, 300000], [(int) $gb['overtime_cents'], (int) $gb['overtime_daily_cents'], (int) $gb['overtime_25_cents'], (int) $l->gross_basis_cents]);
        $this->assertEquals(4.5, $gb['overtime_hours_to_qualify']);
        $this->assertSame(270, collect($l->anomalies)->firstWhere('type', 'overtime_unqualified')['minutes']);
    }

    public function test_bulk_lock_and_generation_complete_a_period_and_respect_rights(): void
    {
        \App\Core\Modules\CompanyModuleActivationReason::create(['company_id' => $this->company->id, 'module_key' => 'workforce_payroll',
            'reason' => \App\Core\Modules\CompanyModuleActivationReason::REASON_DIRECT]);
        $e = $this->employee('Bulk');
        $this->sheet($e, '2026-06-01', '2026-06-14', TimesheetPeriod::STATUS_APPROVED);
        $excluded = $this->employee('Excluded');
        $excludedSheet = $this->sheet($excluded, '2026-06-06', '2026-06-07', TimesheetPeriod::STATUS_APPROVED);
        $run = $this->computeJune();
        $prep = app(\App\Modules\Workforce\Payroll\PayrollPreparationService::class);
        $run = $prep->exclude($run, $this->user, $excluded->id, 'other_payroll_circuit', 'Paid by a separate entity', 'OTHER-01');
        $this->assertSame(0, $prep->generateMissing($run, $this->user, [$excluded->id]));
        $this->assertSame(0, $prep->lockApproved($run, $this->user, [$excluded->id]));
        $this->assertSame(1, $prep->generateMissing($run, $this->user), 'one sheet for the uncovered range 15 → 30');
        $this->assertDatabaseHas('workforce_timesheet_periods', ['employee_id' => $e->id, 'period_start' => '2026-06-15 00:00:00', 'status' => 'draft']);
        $this->assertSame(1, $prep->lockApproved($run, $this->user), 'only the APPROVED sheet is locked ; the draft waits for its approval');
        $this->assertSame('approved', $excludedSheet->fresh()->status);
        $this->assertSame('locked', TimesheetPeriod::withoutGlobalScopes()->where('employee_id', $e->id)->whereDate('period_start', '2026-06-01')->value('status'));
    }
}
