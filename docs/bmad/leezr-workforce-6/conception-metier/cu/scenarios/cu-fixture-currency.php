<?php
// CU — one salaried employee per recipe company (clone only) : the compensation currency is the company's Market's.
use App\Core\Workforce\Employee;
use App\Modules\Workforce\UseCases\CreateContractUseCase;

$out = [];
foreach (['Bistrot Universel', 'Salon Universel', 'Universal Services Ltd'] as $name) {
    $c = \App\Core\Models\Company::query()->where('name', $name)->firstOrFail();
    $e = Employee::withoutGlobalScopes()->firstOrCreate(['company_id' => $c->id, 'first_name' => 'Salarie', 'last_name' => 'Devise'],
        ['status' => 'active', 'hire_date' => '2026-01-05', 'email' => 'devise.'.$c->id.'@leezr.invalid']);
    $ct = \App\Core\Workforce\EmploymentContract::withoutGlobalScopes()->where('employee_id', $e->id)->first()
        ?? app(CreateContractUseCase::class)->execute(employee: $e, contractType: 'cdi', workModelKey: 'horaire', startDate: '2026-01-05', weeklyHours: 35.0, baseSalaryCents: 220000);
    $out[$name] = ['market' => $c->market_key, 'currency' => \App\Core\Workforce\CompensationPlan::withoutGlobalScopes()->where('contract_id', $ct->id)->value('currency')];
}
echo json_encode($out, JSON_UNESCAPED_UNICODE)."\n";
