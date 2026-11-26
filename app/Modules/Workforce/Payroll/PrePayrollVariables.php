<?php

namespace App\Modules\Workforce\Payroll;

use App\Core\System\SchemaGate;
use App\Core\Workforce\LeaveRequest;

/**
 * C6 (ADR-909) — what the pre-payroll must know beyond the timesheet, for ONE salaried person and a period :
 *  - absences whose AUTHORIZATION is not decided (to_review) or refused (unauthorized) → an ERROR (a written decision is
 *    required to validate ; nothing is deducted from a presumption) ;
 *  - absences whose supporting document is still expected / late / refused → a WARNING (never « unjustified » by itself) ;
 *  - the pay effect declared by the Company type (paid / unpaid / variable to transmit) ;
 *  Acts are NOT repeated here : ComputePayrollUseCase already counts approved acts (acts_cents) and flags pending ones.
 * Independents never reach this point (excluded before, their acts are services to settle).
 */
class PrePayrollVariables
{
    /** @return array{anomalies: array<int, array>, variables: array<string, mixed>} */
    public static function forEmployee(int $companyId, int $employeeId, string $from, string $to): array
    {
        $anomalies = [];
        $vars = ['absences' => []];
        if (SchemaGate::ready('absences')) {
            $leaves = LeaveRequest::withoutGlobalScopes()->with('leaveType')->where('company_id', $companyId)->where('employee_id', $employeeId)
                ->whereIn('status', [LeaveRequest::STATUS_APPROVED, LeaveRequest::STATUS_CONSUMED])
                ->whereDate('date_from', '<=', $to)->whereDate('date_to', '>=', $from)->orderBy('date_from')->get();
            $undecided = $leaves->whereIn('authorization_status', ['to_review', 'unauthorized']);
            if ($undecided->isNotEmpty()) {
                $anomalies[] = ['type' => 'absence_authorization_undecided', 'severity' => 'error', 'leave_request_ids' => $undecided->pluck('id')->values()->all(),
                    'message' => __('absences.payroll_authorization', ['count' => $undecided->count()])];
            }
            $docs = $leaves->whereIn('justification_status', ['expected', 'late', 'refused']);
            if ($docs->isNotEmpty()) {
                $anomalies[] = ['type' => 'absence_document_missing', 'severity' => 'warning', 'leave_request_ids' => $docs->pluck('id')->values()->all(),
                    'message' => __('absences.payroll_documents', ['count' => $docs->count()])];
            }
            foreach ($leaves as $l) { // the variable as declared by the Company type ; no nature beyond the type's name
                $vars['absences'][] = ['leave_request_id' => $l->id, 'type' => $l->leaveType?->code, 'from' => $l->date_from->toDateString(), 'to' => $l->date_to->toDateString(),
                    'hours' => $l->start_time ? round(((int) $l->hours_count_hundredths) / 100, 2) : null, 'payroll_effect' => $l->leaveType?->payroll_effect ?? ($l->leaveType?->is_paid ? 'paid' : 'unpaid'),
                    'authorization' => $l->authorization_status, 'justification' => $l->justification_status];
            }
        }
        return ['anomalies' => $anomalies, 'variables' => $vars];
    }
}
