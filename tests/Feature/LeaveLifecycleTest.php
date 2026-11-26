<?php

namespace Tests\Feature;

use App\Core\Events\ModuleEnabled;
use App\Core\Jobdomains\Jobdomain;
use App\Core\Markets\Market;
use App\Core\Models\Company;
use App\Core\Modules\CompanyModule;
use App\Core\Modules\CompanyModuleActivationReason;
use App\Core\Modules\PlatformModule;
use App\Core\Workforce\Employee;
use App\Core\Workforce\EmploymentContract;
use App\Core\Workforce\LeaveRequest;
use App\Core\Workforce\LeaveType;
use App\Core\Workforce\Services\LeaveLedger;
use App\Modules\Workforce\UseCases\AccrueLeaveUseCase;
use App\Modules\Workforce\UseCases\ActivateContractUseCase;
use App\Modules\Workforce\UseCases\ApproveLeaveRequestUseCase;
use App\Modules\Workforce\UseCases\RequestLeaveUseCase;
use Database\Seeders\LeaveTypeSeeder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * W-HR-UX-5 (P3) — cycle de vie des congés : seed des types à l'activation du module, acquisition
 * mensuelle (batch + à l'embauche) idempotente et bornée aux règles configurées, consommation au
 * moment prévu sans double consommation.
 */
class LeaveLifecycleTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();
        Model::unguard();
        Jobdomain::create(['key' => 'logistique', 'label' => 'L', 'default_modules' => ['workforce', 'workforce_leave']]);
        Market::create(['key' => 'FR', 'name' => 'France', 'currency' => 'EUR', 'locale' => 'fr-FR', 'timezone' => 'Europe/Paris', 'vat_rate_bps' => 2000, 'dial_code' => '+33', 'flag_code' => 'fr', 'flag_svg' => '']);
        PlatformModule::create(['key' => 'workforce', 'name' => 'Workforce', 'is_enabled_globally' => true]);
        PlatformModule::create(['key' => 'workforce_leave', 'name' => 'Leave', 'is_enabled_globally' => true]);
        $this->company = Company::create(['name' => 'Leave Co', 'slug' => 'leave-co', 'jobdomain_key' => 'logistique', 'market_key' => 'FR']);
        foreach (['workforce', 'workforce_leave'] as $m) {
            CompanyModuleActivationReason::create(['company_id' => $this->company->id, 'module_key' => $m, 'reason' => CompanyModuleActivationReason::REASON_DIRECT]);
            CompanyModule::create(['company_id' => $this->company->id, 'module_key' => $m, 'is_enabled_for_company' => true]);
        }
    }

    private function activeEmployee(): Employee
    {
        $emp = Employee::withoutGlobalScopes()->create(['company_id' => $this->company->id, 'first_name' => 'Tom', 'last_name' => 'B', 'status' => Employee::STATUS_ACTIVE, 'hire_date' => '2026-01-01', 'employee_number' => 'E-'.uniqid()]);
        EmploymentContract::withoutGlobalScopes()->create(['company_id' => $this->company->id, 'employee_id' => $emp->id, 'contract_type' => 'cdi', 'work_model_key' => 'horaire', 'weekly_hours' => 35, 'start_date' => '2026-01-01', 'status' => 'active', 'is_current' => true]);

        return $emp;
    }

    private function annualLeaveType(): LeaveType
    {
        app(LeaveTypeSeeder::class)->seedForCompany($this->company->id, 'FR');

        return LeaveType::withoutGlobalScopes()->where('company_id', $this->company->id)->where('code', 'annual_leave')->firstOrFail();
    }

    public function test_leave_types_seeded_on_module_enabled_and_idempotent(): void
    {
        $this->assertSame(0, LeaveType::withoutGlobalScopes()->where('company_id', $this->company->id)->count());

        event(new ModuleEnabled($this->company, 'workforce_leave'));
        $after = LeaveType::withoutGlobalScopes()->where('company_id', $this->company->id)->count();
        $this->assertGreaterThan(0, $after, 'les types FR sont seedés à l\'activation du module');

        // Ré-activation → aucun doublon (contrainte unique company_id+code).
        event(new ModuleEnabled($this->company, 'workforce_leave'));
        $this->assertSame($after, LeaveType::withoutGlobalScopes()->where('company_id', $this->company->id)->count());
    }

    public function test_other_module_does_not_seed_leave_types(): void
    {
        event(new ModuleEnabled($this->company, 'workforce_planning'));
        $this->assertSame(0, LeaveType::withoutGlobalScopes()->where('company_id', $this->company->id)->count());
    }

    public function test_monthly_accrual_credits_configured_share_and_is_idempotent(): void
    {
        $type = $this->annualLeaveType();   // annual 2500, accrual monthly
        $emp = $this->activeEmployee();
        $expected = (int) floor($type->annual_entitlement_hundredths / 12); // 208

        app(AccrueLeaveUseCase::class)->execute($this->company->id, '2026-06');
        $bal1 = LeaveLedger::computeBalance($this->company->id, $emp->id, $type->id);
        $this->assertSame($expected, (int) $bal1['accrued']);

        // Ré-exécution du MÊME mois → aucun double crédit.
        app(AccrueLeaveUseCase::class)->execute($this->company->id, '2026-06');
        $bal2 = LeaveLedger::computeBalance($this->company->id, $emp->id, $type->id);
        $this->assertSame($expected, (int) $bal2['accrued']);
    }

    public function test_accrual_skips_types_without_configured_rule(): void
    {
        $this->annualLeaveType();
        $emp = $this->activeEmployee();
        // 'unpaid' = accrual_mode none → aucun droit crédité automatiquement.
        $unpaid = LeaveType::withoutGlobalScopes()->where('company_id', $this->company->id)->where('code', 'unpaid')->firstOrFail();

        app(AccrueLeaveUseCase::class)->execute($this->company->id, '2026-06');

        $bal = LeaveLedger::computeBalance($this->company->id, $emp->id, $unpaid->id);
        $this->assertSame(0, (int) $bal['accrued'], 'pas de droit inventé pour un type sans règle d\'accrual');
    }

    public function test_accrual_triggered_on_first_contract_activation(): void
    {
        $this->annualLeaveType();
        $emp = Employee::withoutGlobalScopes()->create(['company_id' => $this->company->id, 'first_name' => 'Hire', 'last_name' => 'Day', 'status' => Employee::STATUS_ACTIVE, 'hire_date' => now()->toDateString(), 'employee_number' => 'E-'.uniqid()]);
        $contract = EmploymentContract::withoutGlobalScopes()->create(['company_id' => $this->company->id, 'employee_id' => $emp->id, 'contract_type' => 'cdi', 'work_model_key' => 'horaire', 'weekly_hours' => 35, 'start_date' => now()->toDateString(), 'status' => 'draft', 'is_current' => false]);

        app(ActivateContractUseCase::class)->execute($contract);

        $type = LeaveType::withoutGlobalScopes()->where('company_id', $this->company->id)->where('code', 'annual_leave')->first();
        $bal = LeaveLedger::computeBalance($this->company->id, $emp->id, $type->id);
        // ADR-910 R5 (GA-18) — the running month is a PROJECTION, never credited before it is over : shown apart
        $this->assertSame(0, (int) $bal['accrued'], 'nothing acquired before the month is over');
        $row = collect(\App\Modules\Workforce\ReadModels\LeaveBalanceReadModel::forEmployee($this->company->id, $emp->id))->firstWhere('leave_type_id', $type->id);
        $this->assertGreaterThan(0, (int) $row['being_acquired'], 'the employee sees the month being acquired from the activation');
        $this->assertSame(0, (int) $row['usable'], 'a projection is never usable');
    }

    /** ADR-818 (chantier G) — Leave enabled AFTER the contracts : active employees get their balance opened, once. */
    public function test_enabling_leave_after_contracts_opens_balances_once(): void
    {
        $emp = $this->activeEmployee();
        $listener = new \App\Modules\Workforce\Listeners\SeedLeaveTypesOnModuleEnabled;
        $listener->handle(new \App\Core\Events\ModuleEnabled($this->company, 'workforce_leave', true));
        $type = LeaveType::withoutGlobalScopes()->where('company_id', $this->company->id)->where('code', 'annual_leave')->firstOrFail();
        $first = (int) LeaveLedger::computeBalance($this->company->id, $emp->id, $type->id)['accrued'];
        // ADR-910 R5 (GA-18) — recognised as a month BEING acquired (projection), credited once over
        $this->assertSame(0, $first, 'nothing credited for a running month');
        $this->assertGreaterThan(0, (int) collect(\App\Modules\Workforce\ReadModels\LeaveBalanceReadModel::forEmployee($this->company->id, $emp->id))->firstWhere('leave_type_id', $type->id)['being_acquired']);

        $listener->handle(new \App\Core\Events\ModuleEnabled($this->company, 'workforce_leave'));
        $this->assertSame($first, (int) LeaveLedger::computeBalance($this->company->id, $emp->id, $type->id)['accrued'], 'idempotent : re-enabling never credits twice');
    }

    public function test_hire_mid_month_accrual_is_prorated(): void
    {
        $this->annualLeaveType(); // CP annuel 2500 → part mensuelle floor(2500/12)=208
        // Embauche le 16 juillet (31 j) → couverture 16→31 = 16 jours → facteur 16/31.
        $emp = Employee::withoutGlobalScopes()->create(['company_id' => $this->company->id, 'first_name' => 'Mid', 'last_name' => 'Month', 'status' => Employee::STATUS_ACTIVE, 'hire_date' => '2026-07-16', 'employee_number' => 'E-'.uniqid()]);
        $type = LeaveType::withoutGlobalScopes()->where('company_id', $this->company->id)->where('code', 'annual_leave')->firstOrFail();

        app(AccrueLeaveUseCase::class)->executeForEmployee($this->company->id, $emp->id, '2026-07');

        $expected = (int) round(208 * 16 / 31); // 107
        $accrued = (int) LeaveLedger::computeBalance($this->company->id, $emp->id, $type->id)['accrued'];
        $this->assertSame($expected, $accrued, 'la part du mois d\'embauche est proratisée');
        $this->assertLessThan(208, $accrued, 'strictement inférieure à un mois complet');
    }

    public function test_hire_first_of_month_accrual_is_full(): void
    {
        $this->annualLeaveType();
        $emp = Employee::withoutGlobalScopes()->create(['company_id' => $this->company->id, 'first_name' => 'First', 'last_name' => 'Day', 'status' => Employee::STATUS_ACTIVE, 'hire_date' => '2026-07-01', 'employee_number' => 'E-'.uniqid()]);
        $type = LeaveType::withoutGlobalScopes()->where('company_id', $this->company->id)->where('code', 'annual_leave')->firstOrFail();

        app(AccrueLeaveUseCase::class)->executeForEmployee($this->company->id, $emp->id, '2026-07');

        $this->assertSame(208, (int) LeaveLedger::computeBalance($this->company->id, $emp->id, $type->id)['accrued'], 'embauche le 1er = mois complet');
    }

    public function test_consume_due_consumes_approved_past_request_once(): void
    {
        $type = $this->annualLeaveType();
        $emp = $this->activeEmployee();
        // Donne un solde suffisant (ADR-910 R5 : le dernier mois ÉCOULÉ, jamais le mois en cours).
        app(AccrueLeaveUseCase::class)->execute($this->company->id, now()->subMonthNoOverflow()->format('Y-m'));

        $req = app(RequestLeaveUseCase::class)->execute(
            employee: $emp, leaveTypeId: $type->id,
            dateFrom: now()->subDay()->toDateString(), dateTo: now()->subDay()->toDateString(),
            daysCountHundredths: 100, reason: null,
        );
        app(ApproveLeaveRequestUseCase::class)->execute($req->fresh(), null, 'ok');
        $this->assertSame(LeaveRequest::STATUS_APPROVED, $req->fresh()->status);

        // date_from = hier → éligible à la consommation.
        $this->artisan('leave:consume-due')->assertSuccessful();
        $this->assertSame(LeaveRequest::STATUS_CONSUMED, $req->fresh()->status);
        $consumedAfter = (int) LeaveLedger::computeBalance($this->company->id, $emp->id, $type->id)['consumed'];
        $this->assertSame(100, $consumedAfter);

        // Ré-exécution → pas de double consommation.
        $this->artisan('leave:consume-due')->assertSuccessful();
        $this->assertSame(100, (int) LeaveLedger::computeBalance($this->company->id, $emp->id, $type->id)['consumed']);
    }

    public function test_future_approved_request_is_not_consumed_yet(): void
    {
        $type = $this->annualLeaveType();
        $emp = $this->activeEmployee();
        app(AccrueLeaveUseCase::class)->execute($this->company->id, now()->subMonthNoOverflow()->format('Y-m'));

        $req = app(RequestLeaveUseCase::class)->execute(
            employee: $emp, leaveTypeId: $type->id,
            dateFrom: now()->addDays(10)->toDateString(), dateTo: now()->addDays(10)->toDateString(),
            daysCountHundredths: 100, reason: null,
        );
        app(ApproveLeaveRequestUseCase::class)->execute($req->fresh(), null, 'ok');

        $this->artisan('leave:consume-due')->assertSuccessful();
        $this->assertSame(LeaveRequest::STATUS_APPROVED, $req->fresh()->status, 'un congé futur n\'est pas encore consommé');
    }

    // ADR-895 — HR adjusts a balance through the SAME ledger (adjustment entry) : reason required, never below zero,
    // permission and audit ; the employee's balance shows it in « adjusted »
    public function test_hr_adjusts_a_balance_through_the_ledger_with_a_reason_and_never_below_zero(): void
    {
        $emp = $this->activeEmployee();
        $type = $this->annualLeaveType();
        $owner = \App\Core\Models\User::factory()->create();
        \App\Core\Models\Membership::create(['company_id' => $this->company->id, 'user_id' => $owner->id, 'role' => 'owner']);
        $plain = \App\Core\Models\User::factory()->create();
        // RC : a non-owner member always has a role (the MySQL / MariaDB trigger refuses otherwise ; SQLite does not check)
        $none = \App\Company\RBAC\CompanyRole::create(['company_id' => $this->company->id, 'key' => 'none'.uniqid(), 'name' => 'Aucun droit']);
        \App\Core\Models\Membership::create(['company_id' => $this->company->id, 'user_id' => $plain->id, 'role' => 'user', 'company_role_id' => $none->id]);
        $url = "/api/workforce/employees/{$emp->id}/leave-adjustments";
        $as = fn ($u) => $this->actingAs($u)->withHeaders(['X-Company-Id' => $this->company->id]);

        $as($plain)->postJson($url, ['leave_type_id' => $type->id, 'amount_hundredths' => 100, 'reason' => 'x'])->assertForbidden();
        $as($owner)->postJson($url, ['leave_type_id' => $type->id, 'amount_hundredths' => 150])->assertStatus(422)->assertJsonValidationErrors('reason');
        $as($owner)->postJson($url, ['leave_type_id' => $type->id, 'amount_hundredths' => -100, 'reason' => 'Correction'])->assertStatus(422)->assertJsonValidationErrors('amount_hundredths');

        $r = $as($owner)->postJson($url, ['leave_type_id' => $type->id, 'amount_hundredths' => 150, 'reason' => 'Report de l’an dernier'])->assertCreated();
        $this->assertSame(150, $r->json('balance.adjusted'));
        $this->assertSame(150, $r->json('balance.available'));
        $as($owner)->postJson($url, ['leave_type_id' => $type->id, 'amount_hundredths' => -50, 'reason' => 'Correction de saisie'])->assertCreated()->assertJsonPath('balance.available', 100);
        $this->assertSame(2, \App\Core\Workforce\LeaveLedgerEntry::withoutGlobalScopes()->where('employee_id', $emp->id)->where('entry_type', 'adjustment')->count());
        $this->assertSame(2, \App\Core\Audit\CompanyAuditLog::where('action', 'workforce.leave.adjusted')->count());
    }

    /** ADR-896 — what is left of a previous year stays usable (cumulative balance, as for a request) ; the yearly view
     *  shows each movement in its own year ; no carry_over entry is written by the engine. */
    public function test_an_adjustment_uses_the_cumulative_balance_like_a_leave_request(): void
    {
        $emp = $this->activeEmployee();
        $type = $this->annualLeaveType();
        $owner = \App\Core\Models\User::factory()->create();
        \App\Core\Models\Membership::create(['company_id' => $this->company->id, 'user_id' => $owner->id, 'role' => 'owner']);
        $last = (int) now()->format('Y') - 1;
        \App\Core\Workforce\Services\LeaveLedger::credit(companyId: $this->company->id, employeeId: $emp->id, leaveTypeId: $type->id, amount: 500,
            entryType: \App\Core\Workforce\LeaveLedgerEntry::TYPE_ACCRUAL, periodKey: "{$last}-12", correlationId: 'acc-last', description: 'last year');

        $r = $this->actingAs($owner)->withHeaders(['X-Company-Id' => $this->company->id])->postJson("/api/workforce/employees/{$emp->id}/leave-adjustments",
            ['leave_type_id' => $type->id, 'amount_hundredths' => -200, 'reason' => 'Correction du report'])->assertCreated();
        $this->assertSame(300, $r->json('cumulative.available'));   // 5 days left from last year − 2
        $this->assertSame(-200, $r->json('balance.available'));     // the yearly view shows this year's movement only
        $this->assertSame(0, \App\Core\Workforce\LeaveLedgerEntry::withoutGlobalScopes()->where('employee_id', $emp->id)->where('entry_type', 'carry_over')->count());
    }

    /** ADR-897 — the employee sees this year's rights, the carry-over from previous years and the usable balance. */
    public function test_employee_balances_split_year_rights_carry_over_and_usable(): void
    {
        $emp = $this->activeEmployee();
        $type = $this->annualLeaveType();
        $last = (int) now()->format('Y') - 1;
        $credit = fn (int $amount, string $period, string $cid) => \App\Core\Workforce\Services\LeaveLedger::credit(companyId: $this->company->id, employeeId: $emp->id,
            leaveTypeId: $type->id, amount: $amount, entryType: \App\Core\Workforce\LeaveLedgerEntry::TYPE_ACCRUAL, periodKey: $period, correlationId: $cid, description: 't');

        $credit(500, "{$last}-12", 'a1');
        $row = collect(\App\Modules\Workforce\ReadModels\LeaveBalanceReadModel::forEmployee($this->company->id, $emp->id))->firstWhere('leave_type_id', $type->id);
        $this->assertSame(500, $row['usable']);          // left from last year, still usable (no expiry applied)
        $this->assertSame(500, $row['carried_over']);

        $credit(200, now()->format('Y-m'), 'a2');
        $row = collect(\App\Modules\Workforce\ReadModels\LeaveBalanceReadModel::forEmployee($this->company->id, $emp->id))->firstWhere('leave_type_id', $type->id);
        $this->assertSame(200, $row['available']);       // this year's view, unchanged meaning
        $this->assertSame(700, $row['usable']);
        $this->assertSame(500, $row['carried_over']);
    }
}
