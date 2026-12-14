<?php

namespace App\Modules\Workforce\Employees\Http;

use App\Core\Workforce\Employee;
use App\Http\Controllers\Controller;
use App\Modules\Workforce\Leave\LeaveRightsTakeOver;
use App\Modules\Workforce\Security\WorkforceAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * MF-2 (M-E J-03) — HR takes over the leave rights of a backdated contract : what is pending (months the monthly runs
 * could not see), then ONE explicit decision — days taken over per type, or nothing to take over — with a reason.
 * Nothing is ever credited automatically (LeaveRightsTakeOver).
 */
class LeaveRightsTakeOverController extends Controller
{
    public function show(Request $request, int $employeeId): JsonResponse
    {
        $employee = $this->employee($request, $employeeId);

        return response()->json(['pending' => LeaveRightsTakeOver::pending($employee)]);
    }

    public function store(Request $request, int $employeeId): JsonResponse
    {
        $employee = $this->employee($request, $employeeId);
        $v = $request->validate([
            'lines' => 'present|array',
            'lines.*.leave_type_id' => 'required|integer',
            'lines.*.amount_hundredths' => 'required|integer|between:0,36500',
            'reason' => 'required|string|min:3|max:300',
        ]);
        $lines = [];
        foreach ($v['lines'] as $l) {
            $lines[(int) $l['leave_type_id']] = (int) $l['amount_hundredths'];
        }
        try {
            $result = LeaveRightsTakeOver::decide($employee, $lines, $v['reason'], (int) $request->user()->id);
        } catch (\DomainException $e) {
            throw ValidationException::withMessages(['lines' => $e->getMessage()]);
        }

        return response()->json($result, 201);
    }

    private function employee(Request $request, int $employeeId): Employee
    {
        $companyId = (int) $request->attributes->get('company_id');
        $employee = Employee::withoutGlobalScopes()->where('company_id', $companyId)->where('id', $employeeId)->firstOrFail();
        abort_unless(WorkforceAccess::canViewEmployeeData($request, $employee->id, 'leave'), 403);

        return $employee;
    }
}
