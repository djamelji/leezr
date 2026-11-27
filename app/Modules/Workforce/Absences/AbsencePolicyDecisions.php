<?php

namespace App\Modules\Workforce\Absences;

use App\Core\Decisions\DecisionProvider;
use App\Core\Home\HomeContext;
use App\Core\Workforce\LeaveType;

/**
 * ADR-914 phase A (FA-32, foundation) — an absence type whose policy was never confirmed (state `absent` or `proposed`
 * of AbsencePolicyReview) is a decision of whoever configures absences (`workforce.leave_manage`) : without it, no
 * supporting document is required and no extension is possible for that type.
 *
 * READ ONLY : nothing is proposed as a rule, nothing is written (AbsencePolicyReview::state only reads the type and the
 * validated Market floor) ; the row opens the absence types, where the existing confirmation (author, date, audit) is
 * made. One row per type, tenant-scoped.
 */
class AbsencePolicyDecisions implements DecisionProvider
{
    public function decisions(HomeContext $ctx): array
    {
        if (! $ctx->can('workforce.leave_manage')) {
            return [];
        }

        return LeaveType::withoutGlobalScopes()
            ->where('company_id', $ctx->company->id)
            ->where('enabled', true)
            ->whereNull('archived_at')
            ->orderBy('sort_order')->orderBy('id')
            ->get()
            ->filter(fn (LeaveType $t) => in_array(AbsencePolicyReview::state($t)['state'], ['absent', 'proposed'], true))
            ->map(fn (LeaveType $t) => ['type' => 'absence_policy', 'id' => (int) $t->id, 'employee' => null,
                'summary' => ['leave_type' => $t->name], 'since' => null, 'link' => '/company/workforce/leave/config'])
            ->values()->all();
    }
}
