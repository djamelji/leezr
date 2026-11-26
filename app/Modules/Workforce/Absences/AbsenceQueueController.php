<?php

namespace App\Modules\Workforce\Absences;

use App\Modules\Workforce\Security\WorkforceAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** ADR-910 R3 (GA-09) — the queue of absence files to handle, within the reader's perimeter (never his own). */
class AbsenceQueueController
{
    public function index(Request $request): JsonResponse
    {
        abort_unless(\App\Core\System\SchemaGate::ready('absences'), 404);
        $d = $request->validate(['state' => 'nullable|in:'.implode(',', AbsenceQueueReadModel::STATES)]);
        $ids = WorkforceAccess::hasViewAll($request, 'leave') ? null : WorkforceAccess::visibleEmployeeIds($request, 'employee');

        return response()->json(AbsenceQueueReadModel::forCompany((int) $request->attributes->get('company_id'), $ids,
            WorkforceAccess::requesterEmployee($request)?->id, WorkforceAccess::can($request, 'workforce.leave_manage'), $d['state'] ?? null));
    }
}
