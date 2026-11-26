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
 * C2.3 (ADR-907) — payroll preparation of a contract counted in DAYS next to hourly ones : worked days (half days
 * included), never hours nor hourly overtime, never the implicit 35 h ; the hourly people of the same run unchanged.
 */
class C23PayrollDaysTest extends TestCase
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

    public function test_a_days_package_is_prepared_in_days_next_to_hourly_people_without_conflict(): void
    {
        $monthly = $this->employee('Exploitation', 'forfait_jours', null, 'monthly', [[0, 1.0], [0, 1.0], [0, 0.5], [0, 1.0]], 'days');
        $daily = $this->employee('Mission', 'forfait_jours', null, 'daily', [[0, 1.0], [0, 0.5]], 'days');
        $driver = $this->employee('Livreur', 'horaire', 35, 'monthly', [[420, null], [420, null], [420, null], [420, null], [420, null]], 'hours');

        $run = PayrollRun::withoutGlobalScopes()->create(['company_id' => $this->company->id, 'period_start' => '2026-05-01', 'period_end' => '2026-05-31',
            'status' => PayrollRun::STATUS_DRAFT, 'currency' => 'EUR']);
        $run = app(ComputePayrollUseCase::class)->execute($run, $this->user->id)->fresh();
        $line = fn (Employee $e) => PayrollLine::withoutGlobalScopes()->where('payroll_run_id', $run->id)->where('employee_id', $e->id)->first();

        $m = $line($monthly);
        $this->assertNotNull($m, 'prepared');
        $this->assertSame(['days', 3.5, 0.0, 0.0, 0], [$m->gross_breakdown['counting'], (float) $m->gross_breakdown['worked_days'], (float) $m->gross_breakdown['base_hours'],
            (float) $m->gross_breakdown['overtime_hours'], (int) $m->gross_breakdown['overtime_cents']]);
        $this->assertNotContains('zero_worked', array_column($m->anomalies ?? [], 'type'), 'zero minutes is normal for days');
        $this->assertSame(30000, (int) $line($daily)->gross_breakdown['base_salary_cents'], '1.5 day × 200 € : half days counted, never hours');
        $d = $line($driver);
        $this->assertSame(['hours', 2100], [$d->gross_breakdown['counting'], (int) $d->worked_minutes], 'the hourly people of the same run are unchanged');
    }
}
