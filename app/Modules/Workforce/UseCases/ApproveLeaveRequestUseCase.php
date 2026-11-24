<?php

namespace App\Modules\Workforce\UseCases;

use App\Core\Audit\AuditLogger;
use App\Core\Workforce\LeaveLedgerEntry;
use App\Core\Workforce\LeaveRequest;
use App\Core\Workforce\Services\LeaveLedger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ApproveLeaveRequestUseCase
{
    /**
     * Approve a pending leave request.
     *
     * Guards:
     *  - Request must be in pending status
     *  - Available balance must be >= days_count_hundredths
     *
     * Creates a reservation debit entry in the ledger and sets
     * the ledger_correlation_id on the request.
     */
    public function execute(
        LeaveRequest $request,
        ?int $reviewerId = null,
        ?string $reviewNote = null,
    ): LeaveRequest {
        // Guard: must be pending
        if ($request->status !== LeaveRequest::STATUS_PENDING) {
            throw new \DomainException(
                __('leave.not_pending')
            );
        }

        // Guard: sufficient balance — only for a type that consumes a counter (P0 présence, see RequestLeaveUseCase).
        $type = \App\Core\Workforce\LeaveType::withoutCompanyScope()->where('company_id', $request->company_id)->find($request->leave_type_id);
        if (! $type || $type->consumesBalance()) {
            $balance = LeaveLedger::computeBalance(
                $request->company_id,
                $request->employee_id,
                $request->leave_type_id,
            );

            if ($balance['available'] < $request->days_count_hundredths) {
                throw new \DomainException(__('leave.insufficient_balance_approval', ['available' => RequestLeaveUseCase::days($balance['available']), 'requested' => RequestLeaveUseCase::days($request->days_count_hundredths)]));
            }
        }

        $periodKey = $request->date_from->format('Y-m');
        $correlationId = (string) Str::uuid();

        return DB::transaction(function () use ($request, $reviewerId, $reviewNote, $periodKey, $correlationId) {
            // Transition state
            $request->transitionTo(LeaveRequest::STATUS_APPROVED);
            $request->reviewer_id = $reviewerId;
            $request->review_note = $reviewNote;
            $request->reviewed_at = now();
            $request->ledger_correlation_id = $correlationId;
            $request->save();
            \App\Modules\Workforce\Requests\RequestDecisionNotifier::afterCommit((int) $request->company_id, (int) $request->employee_id, 'leave', true, null, ['type' => $request->leaveType?->name ?? '', 'from' => \App\Modules\Workforce\Requests\RequestDecisionNotifier::day($request->date_from), 'to' => \App\Modules\Workforce\Requests\RequestDecisionNotifier::day($request->date_to)], 'leave_request:'.$request->id); // ADR-895

            // Create reservation debit in ledger
            LeaveLedger::debit(
                companyId: $request->company_id,
                employeeId: $request->employee_id,
                leaveTypeId: $request->leave_type_id,
                amount: $request->days_count_hundredths,
                entryType: LeaveLedgerEntry::TYPE_RESERVATION,
                periodKey: $periodKey,
                correlationId: $correlationId,
                referenceType: 'leave_request',
                referenceId: $request->id,
                description: "Reservation for leave request #{$request->id}",
                actorType: $reviewerId ? 'user' : 'system',
                actorId: $reviewerId,
                auditCategory: 'workforce.leave.request',
            );

            app(AuditLogger::class)->logCompany(
                companyId: $request->company_id,
                action: 'leave_request.approved',
                targetType: 'leave_request',
                targetId: (string) $request->id,
                options: [
                    'metadata' => [
                        'category' => 'workforce.leave.request',
                        'employee_id' => $request->employee_id,
                        'reviewer_id' => $reviewerId,
                        'days_count_hundredths' => $request->days_count_hundredths,
                        'correlation_id' => $correlationId,
                    ],
                ],
            );

            return $request;
        });
    }
}
