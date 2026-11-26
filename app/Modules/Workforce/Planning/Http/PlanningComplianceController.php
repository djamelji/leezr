<?php

namespace App\Modules\Workforce\Planning\Http;

use App\Core\Workforce\Shift;
use App\Http\Controllers\Controller;
use App\Modules\Workforce\Planning\Compliance\PlanningComplianceEngine;
use App\Modules\Workforce\Security\WorkforceAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * C2.2 (ADR-907) — prospective compliance, read only : the alerts of the planned weeks (drafts included) and the preview
 * of a publication (exactly what the server will decide when publishing) with its selective plan (C2.2.1). Bounded to the company and the reader's
 * planning perimeter.
 */
class PlanningComplianceController extends Controller
{
    public function board(Request $request): JsonResponse
    {
        $v = $request->validate(['from' => 'required|date', 'to' => 'required|date|after_or_equal:from', 'employee_ids' => 'nullable|array', 'employee_ids.*' => 'integer']);
        $companyId = (int) $request->attributes->get('company_id');
        if (\Carbon\Carbon::parse($v['from'])->diffInDays(\Carbon\Carbon::parse($v['to'])) > 62) {
            return response()->json(['message' => 'Range too large (62 days maximum).'], 422);
        }
        $ids = $v['employee_ids'] ?? Shift::withoutGlobalScopes()->where('company_id', $companyId)->where('status', '!=', Shift::STATUS_CANCELLED)
            ->whereBetween('date', [$v['from'], $v['to']])->distinct()->pluck('employee_id')->all();

        return response()->json(app(PlanningComplianceEngine::class)->evaluate($companyId, $this->visible($request, $ids), $v['from'], $v['to']));
    }

    public function publishPreview(Request $request): JsonResponse
    {
        $v = $request->validate(['shift_ids' => 'required|array|min:1|max:2000', 'shift_ids.*' => 'integer']);
        $companyId = (int) $request->attributes->get('company_id');
        $shifts = Shift::withoutGlobalScopes()->where('company_id', $companyId)->whereIn('id', $v['shift_ids'])->get(['id', 'employee_id', 'date']);
        if ($shifts->isEmpty()) {
            return response()->json(['message' => 'No shift found.'], 422);
        }

        $visible = $this->visible($request, $shifts->pluck('employee_id')->unique()->all());
        $shifts = $shifts->whereIn('employee_id', $visible);
        if ($shifts->isEmpty()) {
            return response()->json(['message' => 'No shift found.'], 422);
        }
        $ids = $shifts->pluck('id')->all();
        // the planning as it will be published (C2.2.1) — exactly what the server decides ; plus the SELECTIVE plan :
        // what can be published now and what stays a draft, recomputed by the server at publication
        $report = app(PlanningComplianceEngine::class)->evaluate($companyId, $visible,
            $shifts->min(fn ($s) => $s->date->toDateString()), $shifts->max(fn ($s) => $s->date->toDateString()), ['batch' => $ids, 'resulting' => true]);
        $plan = app(\App\Modules\Workforce\Planning\Compliance\PublicationPlanner::class)->plan($companyId, $ids);

        return response()->json($report + ['plan' => ['publish' => $plan['publish'], 'publish_items' => $plan['publish_items'], 'keep_draft' => $plan['keep_draft'],
            'needs_acknowledgement' => $plan['report']['needs_acknowledgement'] ?? false, 'needs_approval' => $plan['report']['needs_approval'] ?? false]]);
    }

    /** @param list<int> $ids */
    private function visible(Request $request, array $ids): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if (WorkforceAccess::hasViewAll($request, 'planning')) {
            return $ids;
        }

        return array_values(array_intersect($ids, WorkforceAccess::visibleEmployeeIds($request, 'employee')));
    }
}
