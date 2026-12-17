<?php

namespace App\Modules\Workforce\Locking;

use App\Core\Workforce\Employee;
use App\Core\Workforce\EmploymentContract;
use App\Core\Workforce\EmploymentContractAmendment;
use App\Core\Workforce\LeaveRequest;
use App\Modules\Workforce\Signature\Models\SignatureRequest;
use App\Modules\Workforce\Signature\UseCases\CancelSignatureRequestUseCase;

/**
 * DOC-SIGN-01 (round 3) — THE canonical row-lock order of the employment / signature domain, for every path that writes
 * these rows (MySQL InnoDB ; a foreign-key insert also takes a shared lock on its parent row) :
 *
 *     employee → signature requests → (signers) → contracts → amendments → live-event sequence
 *
 * The live-event sequence (LiveEvents::record) is locked by any model save that records an event and held until commit :
 * it is always last, so everything a transaction may lock is locked BEFORE its first such save.
 *  - lockEmployee()            : amendment create / transitions, signature ceremony, webhook, cancellation — first statement ;
 *  - lockEmployeeOfRequest()   : a signature path that only knows the request : its subject's employee first ;
 *  - lockSubjectRows()         : after request + signers, the contract / amendment a completion writes ;
 *  - lockExitScope()           : termination, departure, contract replacement, draft contract abandoned — employee, then
 *                                every active request, contract and open amendment of the employee, before any write.
 * Re-locking a row already held by the same transaction is free : callers do not need to know what an outer one holds.
 */
final class WorkforceLockOrder
{
    /** The employee a signature subject belongs to (null when the subject is not an employee's). */
    public static function employeeOfSubject(int $companyId, ?string $subjectType, int|string|null $subjectId): ?int
    {
        $id = (int) $subjectId;
        if ($id <= 0) {
            return null;
        }
        $value = match ($subjectType) {
            'employee' => $id,
            'contract' => EmploymentContract::withoutGlobalScopes()->where('company_id', $companyId)->where('id', $id)->value('employee_id'),
            'contract_amendment' => EmploymentContractAmendment::withoutGlobalScopes()->where('company_id', $companyId)->where('id', $id)->value('employee_id'),
            'leave_request' => LeaveRequest::withoutGlobalScopes()->where('company_id', $companyId)->where('id', $id)->value('employee_id'),
            default => null,
        };

        return $value ? (int) $value : null;
    }

    public static function lockEmployee(int $companyId, int|string|null $employeeId): void
    {
        if ($employeeId) {
            Employee::withoutGlobalScopes()->where('company_id', $companyId)->where('id', (int) $employeeId)->lockForUpdate()->first(['id']);
        }
    }

    /** Before a signature request is locked : its subject's employee (read without lock, then locked). */
    public static function lockEmployeeOfRequest(int $requestId, ?int $companyId = null): void
    {
        $r = SignatureRequest::withoutGlobalScopes()->where('id', $requestId)->when($companyId, fn ($q) => $q->where('company_id', $companyId))
            ->first(['id', 'company_id', 'subject_type', 'subject_id']);
        if ($r) {
            self::lockEmployee((int) $r->company_id, self::employeeOfSubject((int) $r->company_id, $r->subject_type, $r->subject_id));
        }
    }

    /**
     * After the request (and its signers) : the business rows its completion writes (amendment recorded as signed →
     * contract → amendment), so that they are locked BEFORE the request save records its live event.
     */
    public static function lockSubjectRows(SignatureRequest $request): void
    {
        $companyId = (int) $request->company_id;
        $id = (int) $request->subject_id;
        if ($request->subject_type === 'contract_amendment' && $id > 0) {
            $contractId = EmploymentContractAmendment::withoutGlobalScopes()->where('company_id', $companyId)->where('id', $id)->value('contract_id');
            if ($contractId) {
                EmploymentContract::withoutGlobalScopes()->where('company_id', $companyId)->where('id', $contractId)->lockForUpdate()->first(['id']);
            }
            EmploymentContractAmendment::withoutGlobalScopes()->where('company_id', $companyId)->where('id', $id)->lockForUpdate()->first(['id']);
        } elseif ($request->subject_type === 'contract' && $id > 0) {
            EmploymentContract::withoutGlobalScopes()->where('company_id', $companyId)->where('id', $id)->lockForUpdate()->first(['id']);
        }
    }

    /** Termination / departure / contract replacement : everything the cascade may write, in the canonical order, first. */
    public static function lockExitScope(int $companyId, int $employeeId): void
    {
        self::lockEmployee($companyId, $employeeId);
        app(CancelSignatureRequestUseCase::class)->lockActiveForEmployee($companyId, $employeeId);
        EmploymentContract::withoutGlobalScopes()->where('company_id', $companyId)->where('employee_id', $employeeId)
            ->orderBy('id')->lockForUpdate()->get(['id']);
        EmploymentContractAmendment::withoutGlobalScopes()->where('company_id', $companyId)->where('employee_id', $employeeId)
            ->whereIn('status', [EmploymentContractAmendment::STATUS_DRAFT, EmploymentContractAmendment::STATUS_TO_SIGN, EmploymentContractAmendment::STATUS_SIGNED])
            ->orderBy('id')->lockForUpdate()->get(['id']);
    }

    /** A live-layer / side-effect failure inside a transaction that MySQL already rolled back must surface (COM-FIX rule). */
    public static function rethrowIfTransactionLost(\Throwable $e): void
    {
        if (\Illuminate\Support\Facades\DB::transactionLevel() > 0 && ($e instanceof \Illuminate\Database\QueryException || $e instanceof \PDOException)) {
            throw $e;
        }
    }
}
