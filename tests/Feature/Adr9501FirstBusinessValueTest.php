<?php

namespace Tests\Feature;

use App\Core\Models\Company;
use App\Core\Workforce\Employee;
use App\Modules\Workforce\Exceptions\ActiveContractRequired;
use App\Modules\Workforce\UseCases\CreateShiftUseCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * ADR-950.1 (B) — first business value : a shift refused for lack of an active contract says so with a CODE (the
 * screen offers « Ajouter le contrat » and comes back with the shift) ; the integration step opens the contract entry ;
 * generation is offered only with the Contracts module ; a refused module call is said in the person's language.
 */
class Adr9501FirstBusinessValueTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_shift_without_active_contract_is_refused_with_a_code_and_the_employee(): void
    {
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        \App\Core\Markets\MarketRegistry::sync();
        $co = Company::create(['name' => 'Act Co', 'slug' => 'act-co', 'market_key' => 'FR', 'plan_key' => 'starter', 'jobdomain_key' => 'logistique']);
        $e = Employee::withoutGlobalScopes()->create(['company_id' => $co->id, 'first_name' => 'Lucas', 'last_name' => 'C', 'status' => Employee::STATUS_ACTIVE, 'hire_date' => '2026-12-01']);

        try {
            app(CreateShiftUseCase::class)->execute(companyId: $co->id, employeeId: $e->id, date: '2026-12-09',
                startAt: '2026-12-09 08:00:00', endAt: '2026-12-09 16:00:00', timezone: 'Europe/Paris');
            $this->fail('a shift without active contract must be refused');
        } catch (ActiveContractRequired $x) {
            $this->assertInstanceOf(\DomainException::class, $x, 'every existing DomainException catch keeps working');
            $this->assertSame(['message' => trans('workforce_errors.employee_must_have_an_active_contract'), 'code' => 'active_contract_required', 'employee_id' => $e->id], $x->toPayload());
        }
    }

    public function test_the_shift_api_returns_the_coded_refusal(): void
    {
        $ctl = file_get_contents(app_path('Modules/Workforce/Planning/Http/ShiftController.php'));
        $this->assertStringContainsString('OverstaffingConfirmationRequired|\App\Modules\Workforce\Exceptions\ActiveContractRequired $e', $ctl);
        $page = file_get_contents(resource_path('js/pages/company/workforce/planning/index.vue'));
        $this->assertSame(2, substr_count($page, "=== 'active_contract_required'"), 'drawer and grid writes both offer the fix');
        $this->assertStringContainsString("query: { do: 'add-contract', return: back }", $page);
        $this->assertStringContainsString('openCreateShift(Number(emp), d || null, st || null, en || null)', $page, 'the typed shift is reopened on return');
    }

    public function test_integration_step_opens_the_contract_entry_and_generation_needs_the_module(): void
    {
        $overview = file_get_contents(resource_path('js/pages/company/people/_PersonOverview.vue'));
        $this->assertStringContainsString("{ key: 'contract', done: !!o.contract, can: store.can.manage_contracts, action: () => emit('add-contract') }", $overview);
        $file = file_get_contents(resource_path('js/pages/company/people/_PersonFile.vue'));
        $this->assertStringContainsString("route.query.do === 'add-contract'", $file);
        $this->assertStringContainsString('v-model:add-open="contractEntryOpen"', $file);
        $read = file_get_contents(app_path('Modules/Core/People/ReadModels/PersonFileReadModel.php'));
        $this->assertStringContainsString("\$has('workforce_contract.generate') && ModuleGate::isActive(\$company, 'workforce_contract')", $read);

        $drawer = file_get_contents(resource_path('js/pages/company/workforce/employees/_EmployeeContract.vue'));
        $this->assertStringContainsString("t('employees.contract.createdDraft'", $drawer, 'a refused activation is said as a draft, with its reason');
        $this->assertStringContainsString("!route.query.return.startsWith('//')", $drawer, 'the return address is internal only');
    }

    public function test_signup_never_announces_unusable_templates_and_module_refusals_are_translated(): void
    {
        $prepared = file_get_contents(resource_path('js/pages/register/_RegisterStepPrepared.vue'));
        $this->assertStringContainsString("selectedAddons.includes('workforce_contract') ? 'register.intelligent.contracts' : 'register.intelligent.contractsWithOption'", $prepared);
        foreach (['fr', 'en'] as $l) {
            $this->assertNotSame('modules.inactive_for_company', trans('modules.inactive_for_company', [], $l));
        }
        $this->assertStringNotContainsString("is not active for this company", file_get_contents(app_path('Company/Http/Middleware/EnsureCompanyAccess.php')));
        $this->assertStringNotContainsString("is not active for this company", file_get_contents(app_path('Http/Middleware/EnsureModuleActive.php')));
    }
}
