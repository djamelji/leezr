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
use App\Core\Workforce\LeaveRequest;
use App\Core\Workforce\LeaveType;
use App\Modules\Workforce\UseCases\ReopenPayrollUseCase;
use App\Modules\Workforce\UseCases\ValidatePayrollUseCase;
use Tests\TestCase;

/**
 * Workforce finalisation Lot 1 (ADR-907) — payroll preparation with acts : an independent is never a salary line ; a
 * salaried person paid per act gets the approved acts (minimum pay said unverifiable) ; fixed + acts adds them to the
 * base ; pending / contested acts are never included.
 */
/**
 * C6 (ADR-909) — pre-payroll closing : an absence without authorization decision BLOCKS the validation (decided in the
 * absence file, never by a note) ; a missing document is only a warning (no automatic deduction) ; the absence variables
 * carry the Company type's pay effect ; acts are counted once ; controlled reopening (reason, not exported, no DSN beyond
 * draft) with its decision history.
 */
class WfPrePayrollC6Test extends TestCase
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
        $this->seed(\Database\Seeders\MarketRuleSetSeeder::class); // C2.3.1 : the days counting is Market data (FR, « to review »)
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

    private function act(Employee $e, string $status, float $qty, int $unit): void
    {
        $type = \App\Modules\Workforce\Acts\ActType::withoutGlobalScopes()->firstOrCreate(['company_id' => $this->company->id, 'key' => 'cut'], ['name' => 'Coupe', 'unit' => 'coupe']);
        \App\Modules\Workforce\Acts\ActRecord::withoutGlobalScopes()->create(['company_id' => $this->company->id, 'employee_id' => $e->id, 'act_type_id' => $type->id,
            'date' => '2026-05-12', 'quantity' => $qty, 'unit_amount_cents' => $unit, 'currency' => 'EUR', 'total_cents' => (int) round($qty * $unit), 'status' => $status]);
    }

    public function test_absence_decisions_block_documents_warn_and_controlled_reopening(): void
    {
        app()->setLocale('fr');
        $e = $this->employee('Sam', 'horaire', 35, 'monthly', [[420, null], [420, null]], 'hours');
        $t = LeaveType::withoutGlobalScopes()->create(['company_id' => $this->company->id, 'code' => 'AUT', 'name' => 'Absence autorisée', 'accrual_mode' => 'none', 'enabled' => true,
            'category' => 'authorized', 'payroll_effect' => 'unpaid', 'justification_policy' => 'required']);
        $l = LeaveRequest::withoutGlobalScopes()->create(['company_id' => $this->company->id, 'employee_id' => $e->id, 'leave_type_id' => $t->id, 'date_from' => '2026-05-06', 'date_to' => '2026-05-06',
            'start_time' => '10:00', 'end_time' => '10:15', 'hours_count_hundredths' => 25, 'days_count_hundredths' => 0, 'status' => 'approved']);
        $l->forceFill(['authorization_status' => 'to_review', 'justification_status' => 'late'])->save();
        $run = PayrollRun::withoutGlobalScopes()->create(['company_id' => $this->company->id, 'period_start' => '2026-05-01', 'period_end' => '2026-05-31', 'status' => PayrollRun::STATUS_DRAFT, 'currency' => 'EUR']);
        $run = app(ComputePayrollUseCase::class)->execute($run, $this->user->id)->fresh();
        $line = PayrollLine::withoutGlobalScopes()->where('payroll_run_id', $run->id)->where('employee_id', $e->id)->first();
        $types = collect($line->anomalies)->pluck('severity', 'type');
        $this->assertSame(['error', 'warning'], [$types['absence_authorization_undecided'], $types['absence_document_missing']]);
        $this->assertSame([['type' => 'AUT', 'hours' => 0.25, 'payroll_effect' => 'unpaid']], collect($line->metadata['variables']['absences'])->map(fn ($v) => array_intersect_key($v, array_flip(['type', 'hours', 'payroll_effect'])))->all());
        $this->assertSame(840, (int) $line->worked_minutes, 'a 15-minute absence removes no worked time');

        app(\App\Modules\Workforce\UseCases\ComputePayrollCalculationsUseCase::class)->execute($run->fresh(), $this->user->id);
        try {
            app(ValidatePayrollUseCase::class)->execute($run->fresh(), $this->user->id, 'Vu avec la RH');
            $this->fail('validated with an undecided absence');
        } catch (\DomainException $x) {
            $this->assertStringContainsString('autorisation', $x->getMessage());
        }
        // decided in the absence file → recompute → validation (the missing document stays a warning)
        $l->forceFill(['authorization_status' => 'authorized'])->save();
        $run = app(\App\Modules\Workforce\UseCases\RecomputePayrollUseCase::class)->execute($run->fresh(), $this->user->id)->fresh();
        app(\App\Modules\Workforce\UseCases\ComputePayrollCalculationsUseCase::class)->execute($run, $this->user->id);
        try { // the decision guard is lifted ; what remains is the fixture's lack of contribution rules (out of this test)
            app(ValidatePayrollUseCase::class)->execute($run->fresh(), $this->user->id, 'x');
        } catch (\DomainException $x) {
            $this->assertSame(__('workforce_errors.cannot_validate_calculation_s_have_blocking_anomalies', ['p1' => 1]), $x->getMessage());
        }
        \App\Core\Workforce\PayrollCalculation::withoutGlobalScopes()->update(['blocking_anomalies' => null]); // fixture : contribution rules assumed published
        $run = app(ValidatePayrollUseCase::class)->execute($run->fresh(), $this->user->id, 'Justificatif en retard suivi par la RH');
        $this->assertSame(PayrollRun::STATUS_VALIDATED, $run->status);
        $this->assertSame(1, PayrollLine::withoutGlobalScopes()->where('payroll_run_id', $run->id)->where('employee_id', $e->id)->count(), 'recompute never doubles a line');

        // controlled reopening
        $reopen = app(ReopenPayrollUseCase::class);
        try {
            $reopen->execute($run->fresh(), $this->user->id, 'x');
            $this->fail('reopened without a reason');
        } catch (\DomainException) {
        }
        $reopen->execute($run->fresh(), $this->user->id, 'Erreur de variable découverte');
        $this->assertSame(PayrollRun::STATUS_COMPUTED, $run->fresh()->status);
        $this->assertTrue(\App\Core\Audit\CompanyAuditLog::withoutGlobalScopes()->where('action', 'payroll_run.reopened')->where('target_id', (string) $run->id)->exists());
        // an exported period never reopens
        $run->fresh()->forceFill(['status' => PayrollRun::STATUS_EXPORTED, 'exported_at' => now()])->save();
        $this->expectException(\DomainException::class);
        $reopen->execute($run->fresh(), $this->user->id, 'Encore une erreur');
    }
}
