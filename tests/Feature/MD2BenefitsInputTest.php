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
use App\Core\Workforce\Services\BenefitCalculator;
use App\Core\Workforce\Services\BenefitLines;
use App\Core\Workforce\TimesheetPeriod;
use App\Modules\Workforce\Contract\Amendments\AmendmentException;
use App\Modules\Workforce\Contract\Amendments\AmendmentService;
use App\Modules\Workforce\UseCases\ComputePayrollUseCase;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * M-D.2 — benefits are entered by the company (contract amendment, compensation right), every fact stated (none
 * defaulted, nothing valued by Leezr), kept across later pay changes, frozen into each payroll's snapshot, read by the
 * engine ; the DSN refuses a period with benefits rather than declare the pay without their detail.
 */
class MD2BenefitsInputTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $user;

    private const CAR = ['label' => 'Véhicule (fictif)', 'amount_cents' => 15000, 'is_cash' => false, 'subject_to_contributions' => true, 'taxable' => true];

    protected function setUp(): void
    {
        parent::setUp();
        Model::unguard();
        Market::create(['key' => 'FR', 'name' => 'France', 'currency' => 'EUR', 'locale' => 'fr-FR', 'timezone' => 'Europe/Paris',
            'vat_rate_bps' => 2000, 'dial_code' => '+33', 'flag_code' => 'fr', 'flag_svg' => '']);
        $this->seed(\Database\Seeders\MarketRuleSetSeeder::class);
        PlatformModule::create(['key' => 'workforce_payroll', 'name' => 'Payroll', 'is_enabled_globally' => true]);
        $this->company = Company::create(['name' => 'MD2 Co', 'slug' => 'md2-'.uniqid(), 'jobdomain_key' => 'logistique', 'market_key' => 'FR']);
        $this->user = User::factory()->create();
        app()->setLocale('fr'); // the documents and messages read here are the French ones
    }

    public function test_every_fact_is_stated_by_the_company_none_is_defaulted(): void
    {
        $this->assertSame([], BenefitLines::normalize(null));
        foreach (['is_cash', 'subject_to_contributions', 'taxable'] as $fact) {
            $line = self::CAR;
            unset($line[$fact]);
            $this->assertRefused([$line], "$fact:1");
        }
        $this->assertRefused([self::CAR, array_merge(self::CAR, ['label' => 'Logement (fictif)', 'amount_cents' => 0])], 'amount:2');
        $this->assertRefused([self::CAR, self::CAR], 'label:2'); // the same benefit twice
        $this->assertRefused([array_merge(self::CAR, ['is_cash' => 'no'])], 'is_cash:1');

        $out = BenefitLines::normalize([self::CAR]);
        $this->assertSame([['code' => 'vehicule_fictif', 'label' => 'Véhicule (fictif)', 'amount_cents' => 15000, 'frequency' => 'monthly',
            'is_cash' => false, 'subject_to_contributions' => true, 'taxable' => true]], $out);
    }

    public function test_benefits_come_by_amendment_survive_a_later_pay_change_and_reach_the_payroll(): void
    {
        [$employee, $contract] = $this->employee();
        $service = app(AmendmentService::class);

        try {
            $service->create($contract, 'compensation', '2026-04-01', ['benefits' => [array_diff_key(self::CAR, ['taxable' => 1])]], $this->user, 'Régularisation fictive', true);
            $this->fail('a benefit without its tax status was accepted');
        } catch (AmendmentException $e) {
            $this->assertStringContainsString('imposable', $e->getMessage());
        }

        $a = $service->create($contract, 'compensation', '2026-04-01', ['benefits' => [self::CAR]], $this->user, 'Régularisation fictive', true);
        $this->sign($a);
        // a later salary change keeps the benefits (the new plan starts from the current one)
        $b = $service->create($contract->fresh(), 'compensation', '2026-05-01', ['base_salary_cents' => 320000], $this->user, 'Régularisation fictive', true);
        $this->sign($b);
        $plan = CompensationPlan::withoutGlobalScopes()->where('contract_id', $contract->id)->whereNull('effective_until')->first();
        $this->assertSame(320000, $plan->base_salary_cents);
        $this->assertSame('Véhicule (fictif)', $plan->benefits[0]['label']);

        $run = PayrollRun::withoutGlobalScopes()->create(['company_id' => $this->company->id, 'period_start' => '2026-05-01', 'period_end' => '2026-05-31',
            'status' => PayrollRun::STATUS_DRAFT, 'currency' => 'EUR']);
        app(ComputePayrollUseCase::class)->execute($run, $this->user->id);
        $line = PayrollLine::withoutGlobalScopes()->where('payroll_run_id', $run->id)->where('employee_id', $employee->id)->firstOrFail();
        // compared key by key : a JSON column may store the keys in its own order (MariaDB)
        $this->assertEquals(BenefitLines::normalize([self::CAR]), $line->compensation_snapshot['benefits'], 'frozen with the period');
        $result = BenefitCalculator::compute($line->compensation_snapshot['benefits']);
        $this->assertSame([15000, 15000, 0], [$result->taxableBenefitsCents, $result->inKindInGrossCents, $result->cashExemptCents]);

        // an amendment of benefits that already exist : the stored ones (key order of the JSON column) are recognised
        try {
            $service->create($contract->fresh(), 'compensation', '2026-06-01', ['benefits' => [array_reverse(self::CAR, true)]], $this->user, 'Régularisation fictive', true);
            $this->fail('the same benefits in another key order were taken for a change');
        } catch (AmendmentException $e) {
            $this->assertSame(__('amendments.nothing_changes'), $e->getMessage());
        }
        $c = $service->create($contract->fresh(), 'compensation', '2026-07-01', ['benefits' => [array_replace(self::CAR, ['amount_cents' => 18000])]], $this->user, 'Régularisation fictive', true);
        $this->sign($c);
        $this->assertSame(18000, CompensationPlan::withoutGlobalScopes()->where('contract_id', $contract->id)->whereNull('effective_until')->first()->benefits[0]['amount_cents']);

        // the plan changes afterwards : the computed period keeps what it froze
        CompensationPlan::withoutGlobalScopes()->whereKey($plan->id)->update(['benefits' => json_encode([])]);
        $this->assertSame(15000, $line->fresh()->compensation_snapshot['benefits'][0]['amount_cents']);
    }

    public function test_the_amendment_document_names_each_benefit_with_its_facts(): void
    {
        [, $contract] = $this->employee();
        $a = app(AmendmentService::class)->create($contract, 'compensation', '2026-04-01', ['benefits' => [self::CAR]], $this->user, 'Régularisation fictive', true);
        $m = new \ReflectionMethod(\App\Core\Documents\Services\DocumentVariableResolver::class, 'resolveAmendment');
        $vars = $m->invoke(null, $a->fresh(), $this->company)['amendment.changes_text'];
        $this->assertStringContainsString('Véhicule (fictif) — 150,00 € / mois (en nature, soumis à cotisations, imposable)', $vars);
    }

    /** recorded signature (paper) : the path that checks `before` again and applies the amendment at its date */
    private function sign(\App\Core\Workforce\EmploymentContractAmendment $a): void
    {
        $a->forceFill(['status' => 'to_sign', 'signature_mode' => 'paper'])->save();
        app(AmendmentService::class)->recordSignature($a->fresh(), $a->fresh()->lock_version, $this->user);
        $this->assertSame('effective', $a->fresh()->status);
    }

    private function assertRefused(array $lines, string $expected): void
    {
        try {
            BenefitLines::normalize($lines);
            $this->fail("accepted, expected $expected");
        } catch (\InvalidArgumentException $e) {
            $this->assertSame($expected, $e->getMessage());
        }
    }

    /** @return array{0: Employee, 1: EmploymentContract} */
    private function employee(): array
    {
        $e = Employee::withoutGlobalScopes()->create(['company_id' => $this->company->id, 'first_name' => 'Ana', 'last_name' => 'Fictive',
            'employee_number' => 'E-MD2', 'hire_date' => '2024-01-01', 'status' => 'active']);
        $c = EmploymentContract::withoutGlobalScopes()->create(['company_id' => $this->company->id, 'employee_id' => $e->id, 'contract_type' => 'cdi',
            'work_model_key' => 'horaire', 'weekly_hours' => 35, 'status' => EmploymentContract::STATUS_ACTIVE, 'start_date' => '2025-01-01', 'is_current' => true]);
        CompensationPlan::withoutGlobalScopes()->create(['company_id' => $this->company->id, 'contract_id' => $c->id, 'compensation_type' => 'monthly',
            'base_salary_cents' => 300000, 'currency' => 'EUR', 'pay_frequency' => 'monthly', 'overtime_rate_bps' => 2500, 'effective_from' => '2025-01-01']);
        TimesheetPeriod::withoutGlobalScopes()->create(['company_id' => $this->company->id, 'employee_id' => $e->id,
            'period_start' => '2026-05-01', 'period_end' => '2026-05-31', 'status' => TimesheetPeriod::STATUS_LOCKED,
            'total_worked_minutes' => 9100, 'total_break_minutes' => 0, 'total_overtime_minutes' => 0, 'total_planned_minutes' => 0,
            'total_leave_days_hundredths' => 0, 'anomaly_count' => 0, 'locked_at' => now(), 'locked_by' => $this->user->id, 'counting' => 'hours']);

        return [$e, $c];
    }
}
