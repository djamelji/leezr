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
            if (\App\Core\System\SchemaGate::ready('absences')) { // the file : a versioned document, reviewed by HR
                app(AbsenceFileService::class)->attach($l, $request->file('file'), $request->user());
                $l = $l->fresh();

                return response()->json(['absence_state' => AbsenceState::of($l), 'justification' => ['name' => $l->metadata['justification']['name'] ?? null]], 201);
            }
            $l = $this->service->attach($l, $request->file('file'), (int) $request->user()->id);
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['absence_state' => $l->metadata['absence_state'], 'justification' => ['name' => $l->metadata['justification']['name']]], 201);
    }

    public function show(Request $request, int $leaveId)
    {
        $l = $this->leave($request, $leaveId);
        if (\App\Core\System\SchemaGate::ready('absences')) { // content : the person and HR only, never a manager as such
            abort_unless(AbsenceFileService::canReadDocuments($request->attributes->get('company'), $request->user(), $l), 403);
            $doc = AbsenceDocument::withoutGlobalScopes()->where('company_id', $l->company_id)->where('leave_request_id', $l->id)->orderByDesc('id')->first();
            if ($doc) {
                return response()->file(\Illuminate\Support\Facades\Storage::disk('local')->path($doc->path), ['Content-Type' => $doc->mime, 'Content-Disposition' => 'inline; filename="'.addslashes($doc->name).'"']);
            }
        }
        $f = $this->service->file($l) ?? abort(404);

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
