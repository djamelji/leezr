<?php

namespace App\Modules\Workforce\Employees\Http;

use App\Core\Audit\AuditLogger;
use App\Core\Workforce\Employee;
use App\Core\Workforce\LeaveLedgerEntry;
use App\Core\Workforce\LeaveType;
use App\Core\Workforce\Services\LeaveLedger;
use App\Http\Controllers\Controller;
use App\Modules\Workforce\Security\WorkforceAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * ADR-895 (Lot 5) — HR adjusts a leave balance : ONE ledger entry of type `adjustment` (the existing ledger, no second
 * counter), signed amount in hundredths of a day, a reason always, never below zero, in the reader's perimeter,
 * audited. The balance (computeBalance) reflects it in its `adjusted` bucket.
 */
class LeaveAdjustmentController extends Controller
{
    public function store(Request $request, int $employeeId): JsonResponse
    {
        $companyId = (int) $request->attributes->get('company_id');
        $employee = Employee::withoutGlobalScopes()->where('company_id', $companyId)->where('id', $employeeId)->firstOrFail();
        abort_unless(WorkforceAccess::canViewEmployeeData($request, $employee->id, 'leave'), 403);
        $v = $request->validate([
            'leave_type_id' => 'required|integer',
            'amount_hundredths' => 'required|integer|not_in:0|between:-36500,36500',
            'reason' => 'required|string|min:3|max:300',
        ]);
        $type = LeaveType::withoutGlobalScopes()->where('company_id', $companyId)->where('id', $v['leave_type_id'])->firstOrFail();

        $year = (int) now()->format('Y');
        // ADR-896 — the SAME rule as a leave request / approval : the cumulative balance (every year ; what is left of a
        // previous year stays usable, ADR-896 §soldes). The entry is dated this month (the yearly view shows it there).
        $before = LeaveLedger::computeBalance($companyId, $employee->id, $type->id);
        $available = (int) ($before['available'] ?? 0);
        if ($v['amount_hundredths'] < 0 && $available + $v['amount_hundredths'] < 0) {
            throw ValidationException::withMessages(['amount_hundredths' => __('leave_adjustment.below_zero', ['available' => $available / 100])]);
        }

        $args = [
            'companyId' => $companyId, 'employeeId' => $employee->id, 'leaveTypeId' => $type->id, 'amount' => abs($v['amount_hundredths']),
            'entryType' => LeaveLedgerEntry::TYPE_ADJUSTMENT, 'periodKey' => now()->format('Y-m'), 'correlationId' => (string) Str::uuid(),
            'description' => $v['reason'], 'actorType' => 'user', 'actorId' => (int) $request->user()->id,
            'metadata' => ['source' => 'hr_adjustment'], 'auditCategory' => 'workforce.leave.adjustment',
        ];
        $entry = $v['amount_hundredths'] > 0 ? LeaveLedger::credit(...$args) : LeaveLedger::debit(...$args);

        app(AuditLogger::class)->logCompany($companyId, 'workforce.leave.adjusted', 'employee', (string) $employee->id, [
            'diffBefore' => ['available' => $available], 'diffAfter' => ['available' => $available + $v['amount_hundredths']],
            'metadata' => ['leave_type_id' => $type->id, 'amount_hundredths' => $v['amount_hundredths'], 'reason' => $v['reason'], 'ledger_entry_id' => $entry->id],
        ]);

        return response()->json(['entry_id' => $entry->id, 'balance' => LeaveLedger::computeBalance($companyId, $employee->id, $type->id, $year), 'cumulative' => LeaveLedger::computeBalance($companyId, $employee->id, $type->id)], 201);
    }
}
