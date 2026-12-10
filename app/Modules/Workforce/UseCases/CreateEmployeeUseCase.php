<?php

namespace App\Modules\Workforce\UseCases;

use App\Core\Audit\AuditLogger;
use App\Core\Workforce\Employee;
use App\Modules\Workforce\Data\CreateEmployeeData;

class CreateEmployeeUseCase
{
    public function execute(CreateEmployeeData $data): Employee
    {
        // ADR-962.65 — one HR record per person and Company, whatever the path (form, API, import, from a member) ;
        // the Company row lock serialises simultaneous creations, so two requests cannot both pass the check
        return \Illuminate\Support\Facades\DB::transaction(function () use ($data) {
            \App\Core\Models\Company::whereKey($data->companyId)->lockForUpdate()->first(['id']);
            \App\Modules\Workforce\Employees\Services\EmployeeDuplicateGuard::assertNone($data->companyId, $data->email, $data->userId, null, $data->userId);

            return $this->create($data);
        });
    }

    private function create(CreateEmployeeData $data): Employee
    {
        $employee = Employee::create([
            'company_id' => $data->companyId,
            'user_id' => $data->userId,
            // ADR-787 : numéro automatique quand aucun n'est fourni (séquence par Company, sûre en concurrence).
            'employee_number' => filled($data->employeeNumber) ? trim($data->employeeNumber) : \App\Core\Workforce\EmployeeNumbering::next($data->companyId),
            'first_name' => $data->firstName,
            'last_name' => $data->lastName,
            'email' => $data->email,
            'phone' => $data->phone,
            'hire_date' => $data->hireDate,
            'status' => $data->status,
            'metadata' => $data->metadata,
            'department_id' => $data->departmentId,
            'job_role_id' => $data->jobRoleId,
            'manager_id' => $data->managerId,
        ]);

        app(AuditLogger::class)->logCompany(
            companyId: $data->companyId,
            action: 'employee.created',
            targetType: 'employee',
            targetId: (string) $employee->id,
            options: [
                'metadata' => [
                    'category' => 'workforce.employee',
                    'description' => "Employee {$employee->full_name} created",
                ],
            ],
        );

        return $employee;
    }
}
