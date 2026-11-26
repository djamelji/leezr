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
 * Workforce finalisation Lot 1 (ADR-907) — payroll preparation with acts : an independent is never a salary line ; a
 * salaried person paid per act gets the approved acts (minimum pay said unverifiable) ; fixed + acts adds them to the
 * base ; pending / contested acts are never included.
 */
class WfLot1PayrollActsTest extends TestCase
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

    public function test_acts_in_the_payroll_preparation_and_independents_outside_it(): void
    {
        $piece = $this->employee('Coiffeur', 'horaire', 35, 'piece', [[420, null], [420, null]], 'hours');
        $mixed = $this->employee('Mixte', 'horaire', 35, 'mixed', [[420, null]], 'hours');
        $indep = $this->employee('Indep', 'horaire', 35, 'monthly', [[0, null]], 'hours');
        $indep->forceFill(['worker_status' => 'independent'])->save();
        // ADR-910 R6 — a coherent independent works under a freelance contract (independent + CDI is « to confirm », WfR6)
        EmploymentContract::withoutGlobalScopes()->where('employee_id', $indep->id)->update(['contract_type' => 'freelance']);
        $this->act($piece, 'approved', 40, 500);
        $this->act($piece, 'declared', 3, 500);
        $this->act($mixed, 'approved', 10, 500);
        $this->act($mixed, 'contested', 2, 500);
        $this->act($indep, 'approved', 100, 300);

        $run = PayrollRun::withoutGlobalScopes()->create(['company_id' => $this->company->id, 'period_start' => '2026-05-01', 'period_end' => '2026-05-31',
            'status' => PayrollRun::STATUS_DRAFT, 'currency' => 'EUR']);
        $run = app(ComputePayrollUseCase::class)->execute($run, $this->user->id)->fresh();
        $line = fn (Employee $e) => PayrollLine::withoutGlobalScopes()->where('payroll_run_id', $run->id)->where('employee_id', $e->id)->first();

        $p = $line($piece);
        $this->assertSame([0, 20000], [(int) $p->gross_breakdown['base_salary_cents'], (int) $p->gross_breakdown['acts_cents']], 'paid per act : 40 × 5 €, the pending act excluded');
        $types = array_column($p->anomalies ?? [], 'type');
        $this->assertContains('piece_minimum_unverifiable', $types);
        $this->assertContains('acts_pending', $types);
        $m = $line($mixed);
        $this->assertSame([300000, 5000], [(int) $m->gross_breakdown['base_salary_cents'], (int) $m->gross_breakdown['acts_cents']], 'fixed + acts ; the contested one excluded');
        $this->assertSame(305000, (int) $m->gross_basis_cents - (int) ($m->gross_breakdown['overtime_cents'] ?? 0));
        $this->assertNull($line($indep), 'an independent is never a salary line');
        $this->assertContains('not_salaried', collect($run->anomalies)->where('employee_id', $indep->id)->pluck('type')->all());
    }
}
