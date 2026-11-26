<?php

namespace App\Modules\Workforce\Absences;

use App\Core\Workforce\Employee;
use App\Core\Workforce\LeaveRequest;
use App\Modules\Workforce\Security\WorkforceAccess;
use Illuminate\Http\Request;

/**
 * Lot 3 (ADR-907) — attach / read the supporting document of an absence : the person for their own absence, or a
 * reader of leaves within the perimeter (`canViewEmployeeData` leave) for a colleague's.
 */
class AbsenceJustificationController
{
    public function __construct(private readonly AbsenceJustificationService $service) {}

    public function store(Request $request, int $leaveId)
    {
        $l = $this->leave($request, $leaveId);
        $request->validate(['file' => 'required|file|max:10240|mimetypes:'.implode(',', AbsenceJustificationService::MIMES)]);

        try {
            $l = $this->service->attach($l, $request->file('file'), (int) $request->user()->id);
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['absence_state' => $l->metadata['absence_state'], 'justification' => ['name' => $l->metadata['justification']['name']]], 201);
    }

    public function show(Request $request, int $leaveId)
    {
        $f = $this->service->file($this->leave($request, $leaveId)) ?? abort(404);

        return response()->file($f[0], ['Content-Type' => $f[2], 'Content-Disposition' => 'inline; filename="'.addslashes($f[1]).'"']);
    }

    private function leave(Request $request, int $leaveId): LeaveRequest
    {
        $l = LeaveRequest::withoutGlobalScopes()->where('company_id', $request->attributes->get('company_id'))->where('id', $leaveId)->firstOrFail();
        $own = (int) Employee::withoutGlobalScopes()->where('company_id', $l->company_id)->where('id', $l->employee_id)->value('user_id') === (int) $request->user()->id;
        abort_unless($own || WorkforceAccess::canViewEmployeeData($request, (int) $l->employee_id, 'leave'), 404);

        return $l;
    }
}
