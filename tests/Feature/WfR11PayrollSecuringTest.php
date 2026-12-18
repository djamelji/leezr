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
use App\Core\Workforce\LeaveRequest;
use App\Core\Workforce\LeaveType;
use App\Modules\Workforce\Payroll\PayrollPartialExport;
use App\Modules\Workforce\Payroll\PayrollPopulation;
use App\Modules\Workforce\Payroll\PayrollPreparationService;
use App\Modules\Workforce\Payroll\PayrollTimeSource;
use App\Modules\Workforce\UseCases\ComputePayrollUseCase;
use App\Modules\Workforce\UseCases\ExportPayrollUseCase;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * ADR-910 R1.1 — the pre-payroll cannot be emptied by exclusions nor show an incomplete amount as definitive :
 *  - an exclusion is a situation the server demonstrates (unpaid suspension covered by approved absences), or a declared
 *    circuit with a reference AND another person's approval — never « no activity », never for a person whose time
 *    Leezr records ; re-evaluated at every reading, validation and export ;
 *  - hours no validated rule values block the line until an explicit decision on their exact quantity, and the amount
 *    is exported as INCOMPLETE ; carried hours reach the next period ;
 *  - the consequences of exclusions are acknowledged before an export ; a partial export never closes the period.
 */
class WfR11PayrollSecuringTest extends TestCase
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

    private function state(PayrollRun $run, Employee $e): array
    {
        return collect(PayrollPopulation::summary($run->fresh())['people'])->firstWhere('employee_id', $e->id);
    }

    private function refused(\Closure $f, string $contains): void
    {
        try {
            $f();
            $this->fail('accepted : '.$contains);
        } catch (\DomainException $x) {
            $this->assertStringContainsString($contains, $x->getMessage());
        }
    }

    public function test_the_45_exclusions_of_the_recipe_are_refused_and_a_legacy_exclusion_no_longer_counts(): void
    {
        $ok = $this->employee('Ok');
        $this->sheet($ok, '2026-06-01', '2026-06-30');
        $idle = $this->employee('Idle');
        $run = $this->computeJune();
        $prep = app(PayrollPreparationService::class);
        // the recipe's « no paid activity » : no longer a reason (UI and API share this service)
        $this->refused(fn () => $prep->exclude($run, $this->user, $idle->id, 'no_activity', 'Aucune activité rémunérée'), __('payroll_population.exclusion_unknown'));
        // an exclusion written before R1.1 (free text) : read, but not valid — the person is missing again
        $run->forceFill(['metadata' => ['exclusions' => [$idle->id => ['reason' => 'no_activity', 'note' => 'ok ok ok', 'by' => $this->user->id, 'at' => now()->toIso8601String()]]]])->saveQuietly();
        $st = $this->state($run, $idle);
        $this->assertSame(['missing', 'exclusion_invalid'], [$st['state'], $st['reasons'][0]['type']]);
        $this->refused(fn () => PayrollPopulation::assertComplete($run->fresh(), 'validate'), 'Idle R0');
        // an unpaid suspension is verified : refused without approved unpaid absences over the employed days
        $this->refused(fn () => $prep->exclude($run->fresh(), $this->user, $idle->id, 'unpaid_suspension', 'Congé sans solde'), __('payroll_population.exclusion.unpaid_not_covered', ['days' => 30]));
    }

    public function test_an_unpaid_suspension_is_verified_now_and_falls_when_its_absence_is_cancelled(): void
    {
        $this->sheet($this->employee('Ok'), '2026-06-01', '2026-06-30');
        $sab = $this->employee('Sabbatical');
        $type = LeaveType::withoutGlobalScopes()->create(['company_id' => $this->company->id, 'code' => 'unpaid', 'name' => 'Congé sans solde', 'is_paid' => false, 'accrual_mode' => 'none']);
        $leave = LeaveRequest::withoutGlobalScopes()->create(['company_id' => $this->company->id, 'employee_id' => $sab->id, 'leave_type_id' => $type->id,
            'date_from' => '2026-05-15', 'date_to' => '2026-07-15', 'status' => LeaveRequest::STATUS_APPROVED, 'days_count_hundredths' => 4300]);
        $run = $this->computeJune();
        app(PayrollPreparationService::class)->exclude($run, $this->user, $sab->id, 'unpaid_suspension', 'Congé sabbatique accepté');
        $st = $this->state($run, $sab);
        $this->assertSame(['excluded', [$leave->id]], [$st['state'], $st['exclusion']['evidence']['leave_request_ids']]);
        $this->assertTrue(PayrollPopulation::summary($run->fresh())['complete']);
        $this->assertSame('proposed', $run->fresh()->metadata['exclusion_history'][0]['event']);

        $leave->forceFill(['status' => LeaveRequest::STATUS_CANCELLED])->saveQuietly(); // the evidence disappears
        $this->assertSame('missing', $this->state($run, $sab)['state'], 're-evaluated from the current data');
        $this->refused(fn () => PayrollPopulation::assertComplete($run->fresh(), 'export'), 'Sabbatical R0');
    }

    public function test_another_payroll_circuit_needs_a_reference_no_recorded_time_and_another_person_s_approval(): void
    {
        $this->sheet($this->employee('Ok'), '2026-06-01', '2026-06-30');
        $sec = $this->employee('Seconded');
        $worker = $this->employee('Worker');
        $this->sheet($worker, '2026-06-01', '2026-06-14', TimesheetPeriod::STATUS_APPROVED); // Leezr records his time
        $run = $this->computeJune();
        $prep = app(PayrollPreparationService::class);
        $this->refused(fn () => $prep->exclude($run, $this->user, $sec->id, 'other_payroll_circuit', 'Détaché chez la filiale'), __('payroll_population.exclusion.reference_required'));
        $this->refused(fn () => $prep->exclude($run, $this->user, $worker->id, 'other_payroll_circuit', 'Payé ailleurs', 'Convention 2026-04'), __('payroll_population.exclusion.time_recorded'));

        $prep->exclude($run, $this->user, $sec->id, 'other_payroll_circuit', 'Détaché chez la filiale', 'Avenant de détachement 2026-03');
        $this->assertSame('pending_exclusion', $this->state($run, $sec)['state']);
        $this->refused(fn () => PayrollPopulation::assertComplete($run->fresh(), 'validate'), 'Seconded R0');
        $this->refused(fn () => $prep->approveExclusion($run->fresh(), $this->user, $sec->id), __('payroll_population.exclusion.self_approval'));
        $prep->approveExclusion($run->fresh(), User::factory()->create(), $sec->id);
        $this->assertSame('excluded', $this->state($run, $sec)['state']);
        $this->assertSame(['proposed', 'approved'], array_column($run->fresh()->metadata['exclusion_history'], 'event'));
    }

    public function test_a_previous_quantity_is_not_a_decision_for_the_recomputed_line(): void
    {
        $employee = $this->employee('Simulation');
        $this->sheet($employee, '2026-06-01', '2026-06-30', TimesheetPeriod::STATUS_LOCKED, ['2026-06-02' => 27]);
        $run = $this->computeJune();
        $metadata = $run->metadata ?? [];
        $metadata['hours_decisions'][$employee->id] = ['decision' => 'transmit_for_valuation', 'minutes' => 651];
        $run->forceFill(['metadata' => $metadata])->save();
        $person = $this->state($run, $employee);
        $this->assertSame('blocked', $person['state']);
        $this->assertSame(['minutes' => 27, 'decision' => null, 'previous_minutes' => 651], $person['hours_not_valued']);
        $service = app(PayrollPreparationService::class);
        $choose = fn (int $minutes) => $service->decideHours($run, $this->user, $employee->id, 'transmit_for_valuation', 'Quantité à valoriser', $minutes);
        $this->refused(fn () => $choose(651), __('payroll_population.hours.changed'));
        $this->assertSame(651, PayrollPopulation::hoursDecisions($run->fresh())[$employee->id]['minutes']);
        $fresh = $choose(27);
        $person = $this->state($fresh, $employee);
        $this->assertSame('calculated', $person['state']);
        $this->assertSame('incomplete', $person['amount_status']);
        $this->assertSame(27, $person['hours_not_valued']['decision']['minutes']);
        $this->assertArrayNotHasKey('previous_minutes', $person['hours_not_valued']);
        $this->assertSame(PayrollRun::STATUS_COMPUTED, $fresh->status);
    }

    public function test_hours_not_valued_block_until_decided_and_are_exported_as_incomplete_then_carried(): void
    {
        $e = $this->employee('Karim');
        $this->sheet($e, '2026-06-01', '2026-06-30', TimesheetPeriod::STATUS_LOCKED, ['2026-06-02' => 120, '2026-06-03' => 150]);
        $run = $this->computeJune();
        $st = $this->state($run, $e);
        $this->assertSame(['blocked', 270, 'incomplete'], [$st['state'], $st['hours_not_valued']['minutes'], $st['amount_status']]);
        $this->assertSame(['qualification', 'validated_rate'], $st['reasons'][0]['missing_variables'], 'the missing variables are named');
        $prep = app(PayrollPreparationService::class);
        $this->refused(fn () => $prep->decideHours($run, $this->user, $e->id, 'unpaid', 'pas payées'), __('payroll_population.hours.invalid'));
        $prep->decideHours($run->fresh(), $this->user, $e->id, 'carry_over', 'À qualifier avec le gestionnaire de paie');
        $st = $this->state($run, $e);
        $this->assertSame(['calculated', 'incomplete', 'carry_over'], [$st['state'], $st['amount_status'], $st['hours_not_valued']['decision']['decision']]);

        $run->forceFill(['status' => PayrollRun::STATUS_VALIDATED])->saveQuietly();
        $done = app(ExportPayrollUseCase::class)->execute($run->fresh(), $this->user->id);
        $payload = PayrollLine::withoutGlobalScopes()->where('payroll_run_id', $run->id)->where('employee_id', $e->id)->value('export_payload');
        $payload = is_array($payload) ? $payload : json_decode($payload, true);
        $this->assertSame(['incomplete', 270, 'carry_over'], [$payload['amount_status'], $payload['hours_not_valued_minutes'], $payload['hours_decision']]);
        $this->assertSame('incomplete', $done->exported_snapshot['lines'][0]['amount_status']);

        // July : the 270 minutes come back, still owed, still to qualify
        $this->sheet($e, '2026-07-01', '2026-07-31');
        $july = app(ComputePayrollUseCase::class)->execute(PayrollRun::withoutGlobalScopes()->create(['company_id' => $this->company->id,
            'period_start' => '2026-07-01', 'period_end' => '2026-07-31', 'status' => PayrollRun::STATUS_DRAFT, 'currency' => 'EUR']), $this->user->id)->fresh();
        $st = $this->state($july, $e);
        $this->assertSame(['blocked', 'overtime_carried', 270], [$st['state'], $st['reasons'][0]['type'], $st['hours_not_valued']['minutes']]);
    }

    public function test_export_needs_the_acknowledged_consequences_and_a_partial_export_never_closes_the_period(): void
    {
        $a = $this->employee('Alpha');
        $this->sheet($a, '2026-06-01', '2026-06-30');
        $b = $this->employee('Beta');
        $sab = $this->employee('Sab');
        $type = LeaveType::withoutGlobalScopes()->create(['company_id' => $this->company->id, 'code' => 'unpaid', 'name' => 'Sans solde', 'is_paid' => false, 'accrual_mode' => 'none']);
        LeaveRequest::withoutGlobalScopes()->create(['company_id' => $this->company->id, 'employee_id' => $sab->id, 'leave_type_id' => $type->id,
            'date_from' => '2026-06-01', 'date_to' => '2026-06-30', 'status' => LeaveRequest::STATUS_APPROVED, 'days_count_hundredths' => 3000]);
        $run = $this->computeJune();
        $partial = new PayrollPartialExport;
        $this->refused(fn () => $partial->execute($run, $this->user, [$a->id, $b->id]), __('payroll_population.partial.only_calculated', ['count' => 1]));
        $x = $partial->execute($run, $this->user, [$a->id]);
        $this->assertSame(['P1', 1, 3], [$x['ref'], $x['covers'], $x['expected']]);
        $this->assertSame('computed', $run->fresh()->status, 'a partial export neither validates nor closes');

        $this->sheet($b, '2026-06-01', '2026-06-30');
        $run = app(\App\Modules\Workforce\UseCases\RecomputePayrollUseCase::class)->execute($run->fresh(), $this->user->id)->fresh();
        app(PayrollPreparationService::class)->exclude($run, $this->user, $sab->id, 'unpaid_suspension', 'Congé sans solde de juin');
        $run->forceFill(['status' => PayrollRun::STATUS_VALIDATED])->saveQuietly();
        $this->refused(fn () => app(ExportPayrollUseCase::class)->execute($run->fresh(), $this->user->id), __('payroll_population.export_acknowledge', ['lines' => 2, 'expected' => 3, 'excluded' => 1]));
        $done = app(ExportPayrollUseCase::class)->execute($run->fresh(), $this->user->id, 'json', 1);
        $this->assertSame('exported', $done->status);
        $this->assertSame('unpaid_suspension', $done->exported_snapshot['population']['excluded'][0]['reason']);
        $payload = PayrollLine::withoutGlobalScopes()->where('payroll_run_id', $run->id)->where('employee_id', $a->id)->value('export_payload');
        $payload = is_array($payload) ? $payload : json_decode($payload, true);
        $this->assertSame(['P1', false], [$payload['partial_export']['ref'], $payload['partial_export']['changed_since']], 'the line already sent is marked');
    }
}
