<?php

namespace Tests\Feature;

use App\Core\Markets\Market;
use App\Core\Models\Company;
use App\Core\Models\User;
use App\Core\Modules\PlatformModule;
use App\Core\Workforce\CompensationPlan;
use App\Core\Workforce\Employee;
use App\Core\Workforce\EmploymentContract;
use App\Core\Workforce\LeaveLedgerEntry;
use App\Core\Workforce\LeaveType;
use App\Core\Workforce\PayrollRun;
use App\Modules\Workforce\Acts\ActService;
use App\Modules\Workforce\Payroll\PayrollPopulation;
use App\Modules\Workforce\UseCases\AccrueLeaveUseCase;
use App\Modules\Workforce\UseCases\ComputePayrollUseCase;
use App\Modules\Workforce\UseCases\RequestLeaveUseCase;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * ADR-910 R6 (GA-19) — the status is read WITH the contract : a freelance contract with an empty status is never an
 * employee ; an incoherent pair is « to confirm » (no salary line, no paid leave, no export) until someone confirms it
 * with a reason for that contract ; a coherent independent stays outside the salary payroll, his services exportable.
 */
class WfR6WorkerStatusTest extends TestCase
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
        $this->company = Company::create(['name' => 'R6 Co', 'slug' => 'r6-'.uniqid(), 'jobdomain_key' => 'logistique', 'market_key' => 'FR']);
        $this->user = User::factory()->create();
    }

    private function person(string $name, string $contract, ?string $status): Employee
    {
        $e = Employee::withoutGlobalScopes()->create(['company_id' => $this->company->id, 'first_name' => $name, 'last_name' => 'R6', 'employee_number' => 'R6-'.$name,
            'hire_date' => '2024-01-01', 'status' => 'active', 'worker_status' => $status]);
        $c = EmploymentContract::withoutGlobalScopes()->create(['company_id' => $this->company->id, 'employee_id' => $e->id, 'contract_type' => $contract,
            'work_model_key' => 'horaire', 'weekly_hours' => 35, 'status' => EmploymentContract::STATUS_ACTIVE, 'start_date' => '2025-01-01', 'is_current' => true]);
        CompensationPlan::withoutGlobalScopes()->create(['company_id' => $this->company->id, 'contract_id' => $c->id, 'compensation_type' => 'monthly',
            'base_salary_cents' => 250000, 'currency' => 'EUR', 'pay_frequency' => 'monthly', 'effective_from' => '2025-01-01']);

        return $e->fresh();
    }

    public function test_status_is_read_with_the_contract_and_an_incoherent_pair_waits_for_a_confirmation(): void
    {
        Carbon::setTestNow('2026-07-02 09:00:00');
        $ilyes = $this->person('Ilyes', 'freelance', null);      // GA-19 : freelance, empty status
        $indep = $this->person('Indep', 'freelance', 'independent');
        $odd = $this->person('Odd', 'cdi', 'independent');
        $sal = $this->person('Sal', 'cdi', null);
        $this->assertSame(['to_confirm', 'independent', 'to_confirm', 'employee'], [$ilyes->workerStatus(), $indep->workerStatus(), $odd->workerStatus(), $sal->workerStatus()]);
        $this->assertNull($ilyes->fresh()->worker_status, 'nothing rewritten automatically');

        \App\Core\Workforce\TimesheetPeriod::withoutGlobalScopes()->create(['company_id' => $this->company->id, 'employee_id' => $sal->id, 'period_start' => '2026-06-01', 'period_end' => '2026-06-30',
            'status' => 'locked', 'total_worked_minutes' => 9000, 'total_break_minutes' => 0, 'total_overtime_minutes' => 0, 'total_planned_minutes' => 0, 'total_leave_days_hundredths' => 0,
            'anomaly_count' => 0, 'counting' => 'hours', 'locked_at' => now(), 'locked_by' => $this->user->id]);
        // payroll : the status to confirm is missing (blocks), the coherent independent is excluded by status
        $run = app(ComputePayrollUseCase::class)->execute(PayrollRun::withoutGlobalScopes()->create(['company_id' => $this->company->id,
            'period_start' => '2026-06-01', 'period_end' => '2026-06-30', 'status' => PayrollRun::STATUS_DRAFT, 'currency' => 'EUR']), $this->user->id)->fresh();
        $state = collect(PayrollPopulation::summary($run)['people'])->keyBy('employee_id');
        $this->assertSame(['missing', 'worker_status_to_confirm'], [$state[$ilyes->id]['state'], $state[$ilyes->id]['reasons'][0]['type']]);
        $this->assertSame('excluded', $state[$indep->id]['state']);
        $this->assertSame('missing', $state[$odd->id]['state']);
        // a salary line computed BEFORE the status became incoherent : blocked from the current status, never validated
        $this->assertSame('calculated', $state[$sal->id]['state']);
        EmploymentContract::withoutGlobalScopes()->where('employee_id', $sal->id)->update(['contract_type' => 'freelance']);
        $now = collect(PayrollPopulation::summary($run->fresh())['people'])->firstWhere('employee_id', $sal->id);
        $this->assertSame(['blocked', 'worker_status_to_confirm'], [$now['state'], collect($now['reasons'])->last()['type']]);
        EmploymentContract::withoutGlobalScopes()->where('employee_id', $sal->id)->update(['contract_type' => 'cdi']);

        // paid leave : acquired by the salaried only ; never requested by an independent or a status to confirm
        $cp = LeaveType::withoutGlobalScopes()->create(['company_id' => $this->company->id, 'code' => 'CP', 'name' => 'Congés payés', 'accrual_mode' => LeaveType::ACCRUAL_MONTHLY, 'annual_entitlement_hundredths' => 2500, 'enabled' => true, 'is_paid' => true]);
        app(AccrueLeaveUseCase::class)->execute($this->company->id, '2026-06');
        $this->assertSame([$sal->id], LeaveLedgerEntry::withoutGlobalScopes()->where('company_id', $this->company->id)->pluck('employee_id')->unique()->values()->all());
        foreach ([$ilyes, $indep] as $p) {
            try {
                app(RequestLeaveUseCase::class)->execute(employee: $p, leaveTypeId: $cp->id, dateFrom: '2026-07-20', dateTo: '2026-07-20', daysCountHundredths: 100, allowNegative: true);
                $this->fail('paid leave requested by '.$p->first_name);
            } catch (\DomainException $x) {
                $this->assertStringContainsString(__('acts.statuses.'.$p->workerStatus()), $x->getMessage());
            }
        }

        // services : the coherent independent's acts are exported to settle ; a status to confirm is exported nowhere
        $type = \App\Modules\Workforce\Acts\ActType::withoutGlobalScopes()->create(['company_id' => $this->company->id, 'key' => 'run', 'name' => 'Course', 'unit' => 'course']);
        foreach ([$ilyes, $indep] as $p) {
            \App\Modules\Workforce\Acts\ActRecord::withoutGlobalScopes()->create(['company_id' => $this->company->id, 'employee_id' => $p->id, 'act_type_id' => $type->id,
                'date' => '2026-06-12', 'quantity' => 3, 'unit_amount_cents' => 1000, 'currency' => 'EUR', 'total_cents' => 3000, 'status' => 'approved']);
        }
        $acts = app(ActService::class);
        $this->assertSame(['Indep R6'], array_column($acts->export($this->company->id, '2026-06-01', '2026-06-30', 'settlement'), 'name'));
        $this->assertSame([], $acts->export($this->company->id, '2026-06-01', '2026-06-30', 'payroll'));

        // confirmation : a reason, for THIS contract, recorded — then the status applies
        try {
            $acts->setStatus($ilyes, 'independent', null, true, $this->user->id);
        } catch (\App\Modules\Workforce\Acts\ActException) {
            $this->fail('independent + freelance is coherent : no confirmation needed');
        }
        $this->assertSame('independent', $ilyes->fresh()->workerStatus());
        try {
            $acts->setStatus($odd->fresh(), 'independent', ' ', true, $this->user->id);
            $this->fail('confirmed without reason');
        } catch (\App\Modules\Workforce\Acts\ActException) {
        }
        $acts->setStatus($odd->fresh(), 'independent', 'Portage salarial, contrat commercial à venir', true, $this->user->id);
        $this->assertSame('independent', $odd->fresh()->workerStatus());
        $this->assertSame((int) $odd->currentContract->id, (int) $odd->fresh()->metadata['worker_status_confirmation']['contract_id']);
        $this->assertDatabaseHas('company_audit_logs', ['action' => 'workforce.worker_status_changed', 'target_id' => (string) $odd->id]);
    }
}
