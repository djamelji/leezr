<?php

namespace App\Modules\Workforce\Expenses;

use App\Core\Workforce\Employee;
use App\Core\Workforce\Expense;
use App\Modules\Workforce\Security\WorkforceAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** ADR-898 (Lot 7) — expense receipts : attach (the employee, pending expense), read (the employee, or an approver over him). */
class ExpenseReceiptController
{
    public function __construct(private readonly ExpenseReceiptService $receipts) {}

    public function attach(Request $request, int $id): JsonResponse
    {
        $me = $this->me($request);
        $e = Expense::query()->where('company_id', $me->company_id)->where('employee_id', $me->id)->whereKey($id)->firstOrFail();
        $request->validate(['file' => 'required|file|max:'.ExpenseReceiptService::MAX_KB.'|mimetypes:'.implode(',', ExpenseReceiptService::MIMES)]);
        try {
            $this->receipts->attach($e, $me, $request->file('file'));
        } catch (\DomainException $x) {
            return response()->json(['message' => $x->getMessage()], 422);
        }

        return response()->json(['receipt' => ['status' => $e->receipt_status, 'name' => $e->receipt_name]], 201);
    }

    public function mine(Request $request, int $id): BinaryFileResponse
    {
        $me = $this->me($request);

        return $this->send(Expense::query()->where('company_id', $me->company_id)->where('employee_id', $me->id)->whereKey($id)->firstOrFail());
    }

    public function show(Request $request, int $id): BinaryFileResponse
    {
        $companyId = (int) $request->attributes->get('company_id');
        $e = Expense::query()->where('company_id', $companyId)->whereKey($id)->firstOrFail();
        abort_unless(WorkforceAccess::hasViewAll($request, 'employee') || in_array((int) $e->employee_id, WorkforceAccess::visibleEmployeeIds($request, 'employee'), true), 404);

        return $this->send($e);
    }

    private function send(Expense $e): BinaryFileResponse
    {
        $f = $this->receipts->file($e);
        abort_unless($f !== null, 404);

        return response()->file($f[0], ['Content-Type' => $f[2], 'Content-Disposition' => 'inline; filename="'.addcslashes($f[1], '"\\').'"', 'X-Content-Type-Options' => 'nosniff']);
    }

    private function me(Request $request): Employee
    {
        return Employee::query()->where('company_id', (int) $request->attributes->get('company_id'))->where('user_id', $request->user()->id)->firstOrFail();
    }
}
