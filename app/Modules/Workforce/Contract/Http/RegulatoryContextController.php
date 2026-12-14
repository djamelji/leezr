<?php

namespace App\Modules\Workforce\Contract\Http;

use App\Core\Workforce\Employee;
use App\Core\Workforce\EmploymentContract;
use Illuminate\Routing\Controller;
use App\Modules\Workforce\Contract\ContractTermsConfirmation;
use App\Modules\Workforce\Contract\RegulatoryContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** C2 (ADR-907) — the regulatory context of an employee at a date, and HR's confirmation of a proposed term. */
class RegulatoryContextController extends Controller
{
    public function show(Request $request, int $employeeId, RegulatoryContext $context): JsonResponse
    {
        $data = $request->validate(['date' => 'nullable|date']);
        $employee = Employee::withoutGlobalScopes()->where('company_id', $request->attributes->get('company_id'))->findOrFail($employeeId);
        $ctx = $context->at($employee, $data['date'] ?? now()->toDateString());
        // ADR-959 — the function profile of the person's position (category, coefficient, road crew…) : proposed in the contract form, never imposed
        $profile = $employee->job_role_id ? \App\Core\Workforce\JobRole::withoutGlobalScopes()->where('company_id', $employee->company_id)->whereKey($employee->job_role_id)->value('metadata') : null;
        $profile = is_string($profile) ? json_decode($profile, true) : $profile;

        return response()->json($ctx + ['options' => $context->companyOptions((int) $employee->company_id)
            + ['position_profile' => array_intersect_key((array) $profile, array_flip(['category', 'coefficient', 'sub_sector', 'staff_group']))]]);
    }

    public function confirm(Request $request, int $employeeId, int $contractId, ContractTermsConfirmation $service): JsonResponse
    {
        $data = $request->validate(['time_basis' => 'nullable|in:full_time,part_time', 'establishment_id' => 'nullable|integer', 'category_ref_id' => 'nullable|integer',
            'population' => 'nullable|array:staff_group,driving_job,night_work,vehicle_class']); // ADR-928 : values checked by the service
        $contract = EmploymentContract::withoutGlobalScopes()->where('company_id', $request->attributes->get('company_id'))->where('employee_id', $employeeId)->findOrFail($contractId);

        return response()->json(['contract' => $service->confirm($contract, $data, $request->user())->only(['id', 'time_basis', 'establishment_id', 'category_ref_id'])]);
    }
}
