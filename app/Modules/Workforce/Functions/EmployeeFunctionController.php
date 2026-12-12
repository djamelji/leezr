<?php

namespace App\Modules\Workforce\Functions;

use App\Core\Workforce\Employee;
use App\Modules\Workforce\Security\WorkforceAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Lot 2 (ADR-907) — complementary functions of a person : read (perimeter), add / suspend / resume / end (workforce.manage). */
class EmployeeFunctionController
{
    public function __construct(private readonly EmployeeFunctionService $functions) {}

    public function index(Request $request, int $employeeId): JsonResponse
    {
        $e = $this->visible($request, $employeeId);
        if (! \App\Core\System\SchemaGate::ready('functions')) { // migration pending : the card says so, never a 500
            return response()->json(['schema_pending' => true, 'main' => null, 'functions' => [], 'held_today' => [], 'profile_conflicts' => [], 'planned_by_function' => [], 'requirements' => [], 'rights' => ['manage' => false], 'amendments' => []]);
        }

        return response()->json($this->functions->present($e) + ['rights' => ['manage' => WorkforceAccess::can($request, 'workforce.manage')],
            'amendments' => \App\Core\Workforce\EmploymentContractAmendment::withoutGlobalScopes()->where('company_id', $e->company_id)
                ->whereIn('contract_id', $e->contracts()->pluck('id'))->orderByDesc('id')->limit(20)->get(['id', 'effective_date', 'status'])]);
    }

    public function store(Request $request, int $employeeId): JsonResponse
    {
        $e = $this->visible($request, $employeeId);
        $d = $request->validate(['job_role_id' => 'required|integer', 'starts_on' => 'required|date', 'ends_on' => 'nullable|date', 'permanent' => 'nullable|boolean',
            'allowance' => 'nullable|numeric|min:0|max:100000', 'currency' => 'nullable|string|size:3', 'amendment_id' => 'nullable|integer', 'document_id' => 'nullable|integer',
            'reason' => 'nullable|string|max:500']);
        // P1c-4 (ADR-966.30) — a linked document is one of THIS company's member documents (it was any integer, never checked)
        if (! empty($d['document_id'])) {
            abort_unless(\App\Core\Documents\MemberDocument::withoutGlobalScopes()->where('company_id', $e->company_id)->where('id', $d['document_id'])->exists(), 422, __('functions.bad_document'));
        }
        if (! empty($d['amendment_id'])) {
            abort_unless(\App\Core\Workforce\EmploymentContractAmendment::withoutGlobalScopes()->where('company_id', $e->company_id)->where('id', $d['amendment_id'])
                ->whereIn('contract_id', $e->contracts()->pluck('id'))->exists(), 422, __('functions.bad_amendment'));
        }

        try {
            $f = $this->functions->add($e, $request->user(), $d);
        } catch (\DomainException $x) {
            return response()->json(['message' => $x->getMessage(), 'errors' => ['job_role_id' => [$x->getMessage()]]], 422);
        }

        return response()->json(['function' => $f], 201);
    }

    public function transition(Request $request, int $id, string $action): JsonResponse
    {
        abort_unless(in_array($action, ['suspend', 'resume', 'end'], true), 404);
        $f = EmployeeFunction::withoutGlobalScopes()->where('company_id', $request->attributes->get('company_id'))->findOrFail($id);
        $this->visible($request, (int) $f->employee_id);
        $d = $request->validate(['date' => 'nullable|date', 'reason' => 'required|string|min:3|max:500']);

        try {
            return response()->json(['function' => $this->functions->transition($f, $request->user(), $action, $d['date'] ?? null, $d['reason'])]);
        } catch (\DomainException $x) {
            return response()->json(['message' => $x->getMessage(), 'errors' => ['function' => [$x->getMessage()]]], 422);
        }
    }

    /** the functions a person holds on a day (for the shift form) */
    public function heldAt(Request $request, int $employeeId): JsonResponse
    {
        $e = $this->visible($request, $employeeId, 'planning');
        $date = $request->query('date') ?: now()->toDateString();
        $roles = \App\Core\Workforce\JobRole::withoutGlobalScopes()->where('company_id', $e->company_id)->pluck('title', 'id');
        if (! \App\Core\System\SchemaGate::ready('functions')) {
            return response()->json(['functions' => []]);
        }

        return response()->json(['functions' => collect($this->functions->heldAt($e, $date))->map(fn ($h) => $h + ['title' => $roles[$h['job_role_id']] ?? null])->values()]);
    }

    private function visible(Request $request, int $employeeId, string $domain = 'employee'): Employee
    {
        $e = Employee::withoutGlobalScopes()->where('company_id', $request->attributes->get('company_id'))->where('id', $employeeId)->firstOrFail();
        abort_unless(WorkforceAccess::hasViewAll($request, $domain) || in_array($e->id, WorkforceAccess::visibleEmployeeIds($request, $domain), true), 404);

        return $e;
    }
}
