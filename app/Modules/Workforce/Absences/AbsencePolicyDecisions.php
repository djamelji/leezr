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
 * made. One row for a single type ; several types = ONE grouped row (ADR-959). Tenant-scoped.
 */
class AbsencePolicyDecisions implements \App\Core\Home\HomeSource, DecisionProvider
{
    public function appliesTo(\App\Core\Home\HomeContext $ctx): bool
    {
        return $ctx->can('workforce.leave_manage');
    }

    public function decisions(HomeContext $ctx): array
    {
        if (! $this->appliesTo($ctx)) {
            return [];
        }

        $pending = LeaveType::withoutGlobalScopes()
            ->where('company_id', $ctx->company->id)
            ->where('enabled', true)
            ->whereNull('archived_at')
            ->orderBy('sort_order')->orderBy('id')
            ->get()
            ->filter(fn (LeaveType $t) => in_array(AbsencePolicyReview::state($t)['state'], ['absent', 'proposed'], true))->values();
        // ADR-959 — several unconfirmed types are ONE configuration step (« set up absences »), not one decision per type ;
        // the row lists the types and counts as ONE step ; it opens the same screen, where each type
        // is chosen and confirmed explicitly — nothing adopted here
        // ADR-962.73 — the changes of a validated Market catalog awaiting the Company's decision join the SAME step (read only)
        $names = $pending->pluck('name')->merge(collect(app(\App\Modules\Workforce\Leave\ReferenceCatalogReview::class)->rows($ctx->company))->pluck('name'))->unique()->values();
        if ($names->count() > 1 || $names->count() > $pending->count()) {
            return [['type' => 'absence_policy', 'id' => 0, 'employee' => null, 'weight' => 1,
                'summary' => ['count' => $names->count(), 'types' => $names->all()], 'since' => null, 'link' => '/company/workforce/leave/config']];
        }

        return $pending->map(fn (LeaveType $t) => ['type' => 'absence_policy', 'id' => (int) $t->id, 'employee' => null,
            'summary' => ['leave_type' => $t->name], 'since' => null, 'link' => '/company/workforce/leave/config'])->all();
    }
}
