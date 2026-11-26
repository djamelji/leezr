<?php

namespace App\Modules\Workforce\WorkDay\Http;

use App\Core\Workforce\Employee;
use App\Http\Controllers\Controller;
use App\Modules\Workforce\Security\WorkforceAccess;
use App\Modules\Workforce\WorkDay\WorkDayBuilder;
use App\Modules\Workforce\WorkDay\WorkDayService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * C3 (ADR-907) — the canonical day : read by the manager (time scope of the employee) or by the employee himself,
 * absence declared by a manager (leave approval right + leave scope), regularisation after validation (time management
 * right + time scope). Tenant-isolated : the employee is always looked up in the requesting company.
 */
class WorkDayController extends Controller
{
    public function __construct(private readonly WorkDayBuilder $days, private readonly WorkDayService $service) {}

    public function show(Request $request, int $employeeId): JsonResponse
    {
        $employee = $this->employee($request, $employeeId);
        $self = WorkforceAccess::requesterEmployee($request)?->id === $employee->id;
        abort_unless($self || WorkforceAccess::canViewEmployeeData($request, $employee->id, 'time') || WorkforceAccess::canQualifyPresence($request, $employee->id), 403);

        return response()->json($this->days->build((int) $employee->company_id, (int) $employee->id, $this->date($request)) + ['can' => $this->can($request, $employee),
            // the types a manager may record without the employee's own request (no balance consumed)
            'absence_types' => \App\Core\Workforce\LeaveType::withoutCompanyScope()->where('company_id', $employee->company_id)->where('enabled', true)
                ->where('accrual_mode', \App\Core\Workforce\LeaveType::ACCRUAL_NONE)->orderBy('sort_order')->get()
                // ADR-910 R2 / GA-36 — never an archived type ; only the types THIS reader may declare (server rule)
                ->filter(fn ($t) => ! \App\Core\System\SchemaGate::ready('absences') || ($t->archived_at === null && \App\Modules\Workforce\Absences\AbsenceDecisionPolicy::canDeclare($request->user(), $request->attributes->get('company'), $t)))
                ->map(fn ($t) => ['id' => $t->id, 'code' => $t->code, 'name' => $t->name] + (\App\Core\System\SchemaGate::ready('absences') // Finalisation 2 : the policy shown when choosing
                    ? array_intersect_key(app(\App\Modules\Workforce\Absences\AbsenceFileService::class)->policy($t), array_flip(['category', 'durations', 'counting_unit', 'justification', 'delay_hours'])) : []))->values()]);
    }

    public function mine(Request $request): JsonResponse
    {
        $employee = WorkforceAccess::requesterEmployee($request) ?? abort(404);

        return response()->json($this->days->build((int) $employee->company_id, (int) $employee->id, $this->date($request)) + ['can' => ['self' => true]]);
    }

    public function declareAbsence(Request $request, int $employeeId): JsonResponse
    {
        $employee = $this->employee($request, $employeeId);
        abort_unless(WorkforceAccess::canViewEmployeeData($request, $employee->id, 'leave'), 403);
        $data = $request->validate(['date' => 'required|date_format:Y-m-d', 'leave_type_id' => 'required|integer', 'from' => 'nullable|date_format:H:i|required_with:to',
            'to' => 'nullable|date_format:H:i|required_with:from', 'reason' => 'required|string|min:3|max:500', 'date_to' => 'nullable|date_format:Y-m-d']); // Lot 3 : a range of days
        try {
            $leave = $this->service->declareAbsence($request->user(), $employee, $data['date'], (int) $data['leave_type_id'], $data['from'] ?? null, $data['to'] ?? null, trim($data['reason']), $data['date_to'] ?? null);
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $day = $this->days->build((int) $employee->company_id, (int) $employee->id, $data['date']);

        return response()->json(['leave_request_id' => $leave->id, 'status' => $leave->status, 'pending_validation' => (bool) ($leave->metadata['pending_validation'] ?? false),
            // ADR-910 R3 (GA-27) — said when the absence removes no planned time (outside any shift, or a day without one)
            'outside_planning' => $leave->status === 'approved' && ! collect($day['segments'])->contains(fn ($x) => $x['kind'] === 'absence' && (int) ($x['leave_request_id'] ?? 0) === (int) $leave->id),
            'day' => $day], 201);
    }

    public function regularize(Request $request, int $employeeId): JsonResponse
    {
        $employee = $this->employee($request, $employeeId);
        abort_unless(WorkforceAccess::canViewEmployeeData($request, $employee->id, 'time'), 403);
        $data = $request->validate(['date' => 'required|date_format:Y-m-d', 'kind' => 'required|string', 'from' => 'required|date_format:H:i', 'to' => 'required|date_format:H:i',
            'reason' => 'required|string|min:3|max:500']);
        $r = $this->service->regularize($request->user(), $employee, $data['date'], $data['kind'], $data['from'], $data['to'], trim($data['reason']));

        return response()->json(['regularization_id' => $r->id, 'day' => $this->days->build((int) $employee->company_id, (int) $employee->id, $data['date'])], 201);
    }

    private function employee(Request $request, int $id): Employee
    {
        return Employee::withoutGlobalScopes()->where('company_id', $request->attributes->get('company_id'))->findOrFail($id);
    }

    private function date(Request $request): string
    {
        return $request->validate(['date' => 'required|date_format:Y-m-d'])['date'];
    }

    /** What the requester may do on this day (the routes check again). */
    private function can(Request $request, Employee $employee): array
    {
        return [
            'declare_absence' => WorkforceAccess::can($request, 'workforce.leave_approve') && WorkforceAccess::canViewEmployeeData($request, $employee->id, 'leave'),
            'qualify' => WorkforceAccess::canQualifyPresence($request, $employee->id), // C3.1 : the same server rule as the decision
            'regularize' => WorkforceAccess::can($request, 'workforce.time_manage'),
            'replace' => WorkforceAccess::canPublishPlanning($request), // ADR-910 R2 : company or team publisher (perimeter checked on the action)
        ];
    }
}
