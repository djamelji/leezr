<?php

namespace App\Modules\Workforce\Absences;

use App\Core\Decisions\DecisionProvider;
use App\Core\Home\HomeContext;
use App\Modules\Workforce\Security\WorkforceAccess;

/**
 * ADR-962.27 (C-059, H3.3) — the absence files waiting for a decision join the ONE queue « À traiter » : supporting
 * documents sent and not yet reviewed, authorizations not decided. Same reader, same perimeter, same exclusion of
 * one's own absences as the absence files queue (AbsenceQueueController) — nothing more is read. Grouped rows (as
 * documents) : the row opens THAT queue filtered on its state, where each file is decided with its documents.
 */
class AbsenceFileDecisions implements \App\Core\Home\HomeSource, DecisionProvider
{
    public function appliesTo(\App\Core\Home\HomeContext $ctx): bool
    {
        return $ctx->moduleActive('workforce_leave') && \App\Core\System\SchemaGate::ready('absences')
            && ($ctx->can('workforce.leave_approve') || $ctx->can('workforce.leave_manage'));
    }

    public function decisions(HomeContext $ctx): array
    {
        if (! $this->appliesTo($ctx)) {
            return [];
        }
        $request = $ctx->request;
        $ids = WorkforceAccess::hasViewAll($request, 'leave') ? null : WorkforceAccess::visibleEmployeeIds($request, 'employee');
        $self = WorkforceAccess::requesterEmployee($request)?->id;
        $base = \App\Core\Workforce\LeaveRequest::withoutGlobalScopes()->where('company_id', $ctx->company->id)
            ->whereNotIn('status', [\App\Core\Workforce\LeaveRequest::STATUS_CANCELLED, \App\Core\Workforce\LeaveRequest::STATUS_REJECTED])
            ->when($ids !== null, fn ($q) => $q->whereIn('employee_id', $ids))
            ->when($self, fn ($q) => $q->where('employee_id', '!=', $self));
        // an authorization « requested » IS a pending leave request — already the `leave` decision : never counted twice ;
        // only an absence recorded and left « to review » is a decision of its own
        $counts = [
            'to_review' => (clone $base)->where('justification_status', 'submitted')->count(),
            'undecided' => (clone $base)->where('authorization_status', 'to_review')->where('status', '!=', \App\Core\Workforce\LeaveRequest::STATUS_PENDING)->count(),
        ];

        $rows = [];
        foreach (['to_review' => 'absence_justification', 'undecided' => 'absence_authorization'] as $state => $type) {
            if (($n = (int) ($counts[$state] ?? 0)) > 0) {
                $rows[] = ['type' => $type, 'id' => 0, 'employee' => null, 'weight' => $n, 'summary' => ['count' => $n],
                    'since' => null, 'link' => "/company/workforce/leave/files?state={$state}"];
            }
        }

        return $rows;
    }
}
