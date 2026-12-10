<?php

namespace App\Modules\Workforce\Employees\Services;

use App\Core\Audit\AuditLogger;
use App\Core\Workforce\Employee;
use App\Core\Workforce\EmploymentContract;
use Illuminate\Http\Request;

/** ADR-962.67 — the Leezr role and the professional position are two things ; a promotion under contract is an amendment. */
final class EmployeePositionGuard
{
    /**
     * ADR-962.67 — under an ACTIVE principal contract a change of position is an amendment (dated, signed, applied at its
     * effective date). Here only a CORRECTION of a wrong entry : `workforce.contracts`, a reason, before / after audited ;
     * the contract and the Leezr access are never touched. Without an active contract nothing changes (nothing to amend).
     *
     * @return array{from:?int,to:?int,reason:string}|null
     */
    public static function assertChangeAllowed(Request $request, Employee $employee, array &$validated): ?array
    {
        $reason = trim((string) ($validated['correction_reason'] ?? ''));
        unset($validated['correction_reason']); // never stored : only the audit keeps it
        if (! array_key_exists('job_role_id', $validated) || (int) $validated['job_role_id'] === (int) $employee->job_role_id) {
            return null;
        }
        if (! self::hasActivePrincipalContract($employee)) {
            return null;
        }
        if (! $request->user()->hasCompanyPermission($request->attributes->get('company'), 'workforce.contracts')) {
            abort(response()->json(['message' => __('Un changement de poste sous contrat se fait par avenant.'), 'code' => 'position_change_needs_amendment'], 403));
        }
        if ($reason === '') {
            throw \Illuminate\Validation\ValidationException::withMessages(['correction_reason' => __('Un contrat est en cours : indiquez le motif de la correction, ou changez de poste par avenant.')]);
        }

        return ['from' => $employee->job_role_id ? (int) $employee->job_role_id : null, 'to' => $validated['job_role_id'] !== null ? (int) $validated['job_role_id'] : null, 'reason' => $reason];
    }

    public static function hasActivePrincipalContract(Employee $employee): bool
    {
        return EmploymentContract::withoutGlobalScopes()->where('company_id', $employee->company_id)
            ->where('employee_id', $employee->id)->where('is_current', true)->where('status', EmploymentContract::STATUS_ACTIVE)->exists();
    }

    /** @param array{from:?int,to:?int,reason:string} $c */
    public static function audit(Employee $employee, array $c): void
    {
        app(AuditLogger::class)->logCompany(
            companyId: (int) $employee->company_id, action: 'employee.position_corrected', targetType: 'employee', targetId: (string) $employee->id,
            options: ['metadata' => ['category' => 'workforce.employee', 'description' => "Position corrected without amendment : {$c['reason']}",
                'before' => $c['from'], 'after' => $c['to'], 'reason' => $c['reason']]],
        );
    }

    /** The update answer : a correction is audited, and says the signed contract document may still name the previous position. */
    public static function respond(Employee $employee, ?array $correction): \Illuminate\Http\JsonResponse
    {
        if (! $correction) {
            return response()->json($employee);
        }
        self::audit($employee, $correction);

        return response()->json($employee->toArray() + ['position_correction' => ['contract_document_to_review' => true]]);
    }
}
