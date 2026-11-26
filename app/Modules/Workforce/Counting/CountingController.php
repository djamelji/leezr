<?php

namespace App\Modules\Workforce\Counting;

use App\Core\Workforce\Employee;
use App\Modules\Workforce\Security\WorkforceAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * C4 (ADR-908 Lot 5) — the counting of a person (explained), the comparative simulation of a period, the dated switch
 * of the Company (workforce.manage). Read-only except the switch ; never a recomputation of a locked period.
 */
class CountingController
{
    public function forEmployee(Request $request, int $employeeId): JsonResponse
    {
        $e = Employee::withoutGlobalScopes()->where('company_id', $request->attributes->get('company_id'))->where('id', $employeeId)->firstOrFail();
        abort_unless(WorkforceAccess::canViewEmployeeData($request, $e->id, 'time'), 404);
        $d = $request->validate(['from' => 'required|date', 'to' => 'required|date|after_or_equal:from']);

        return response()->json(app(TimeCountingEngine::class)->forPeriod($e, $d['from'], $d['to']));
    }

    public function state(Request $request): JsonResponse
    {
        return response()->json(CountingSwitch::state((int) $request->attributes->get('company_id')));
    }

    public function simulate(Request $request): JsonResponse
    {
        $d = $request->validate(['from' => 'required|date', 'to' => 'required|date|after_or_equal:from']);
        abort_if(\Carbon\Carbon::parse($d['from'])->diffInDays(\Carbon\Carbon::parse($d['to'])) > 93, 422, __('counting.no_past'));

        return response()->json(app(CountingSwitch::class)->simulate((int) $request->attributes->get('company_id'), $d['from'], $d['to'], WorkforceAccess::scopeIdsOrNull($request, 'time')));
    }

    public function switch(Request $request): JsonResponse
    {
        $d = $request->validate(['engine' => 'required|in:c4,legacy', 'from' => 'required|date', 'reason' => 'required|string|min:3|max:500']);

        try {
            return response()->json(app(CountingSwitch::class)->switchTo((int) $request->attributes->get('company_id'), $d['engine'], $d['from'], $d['reason']));
        } catch (\DomainException $x) {
            return response()->json(['message' => $x->getMessage(), 'errors' => ['from' => [$x->getMessage()]]], 422);
        }
    }
}
