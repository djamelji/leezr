<?php

namespace App\Modules\Workforce\Planning\Swaps;

use App\Core\Workforce\Employee;
use App\Core\Workforce\Shift;
use App\Core\Workforce\ShiftSwap;
use App\Modules\Workforce\Security\WorkforceAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/**
 * ADR-869 — shift swaps. Self-service (/workforce/me/…): the requester proposes / cancels, the colleague accepts or
 * declines. Management (/workforce/planning/…): a manager whose planning authority covers BOTH employees approves
 * (applied through the replacement engine) or rejects. All writes carry `expected_version` (409 on a stale read).
 */
class ShiftSwapController extends Controller
{
    public function __construct(private readonly ShiftSwapService $service) {}

    // ── self-service ────────────────────────────────────────────────────

    public function mine(Request $request): JsonResponse
    {
        $me = $this->me($request);
        $rows = ShiftSwap::withoutGlobalScopes()->where('company_id', $me->company_id)
            ->where(fn ($q) => $q->where('requester_employee_id', $me->id)->orWhere('target_employee_id', $me->id))
            ->with(['shift:id,date,start_at,end_at', 'targetShift:id,date,start_at,end_at', 'requester:id,first_name,last_name', 'target:id,first_name,last_name'])
            ->orderByDesc('id')->limit(50)->get();

        return response()->json(['swaps' => $rows->map(fn ($s) => $this->present($s, $me))->values()]);
    }

    public function candidates(Request $request, int $id): JsonResponse
    {
        $me = $this->me($request);
        $shift = Shift::withoutGlobalScopes()->where('company_id', $me->company_id)->where('employee_id', $me->id)->where('id', $id)->firstOrFail();

        return response()->json(['candidates' => $this->service->candidates($shift, $me)->map(fn ($e) => ['id' => $e->id, 'name' => trim($e->first_name.' '.$e->last_name)])->values()]);
    }

    /** Colleagues' published upcoming shifts of the same week (date + times only) — exchange targets. */
    public function targets(Request $request, int $id): JsonResponse
    {
        $me = $this->me($request);
        $shift = Shift::withoutGlobalScopes()->where('company_id', $me->company_id)->where('employee_id', $me->id)->where('id', $id)->firstOrFail();
        $from = $shift->date->copy()->startOfWeek()->toDateString();
        $to = $shift->date->copy()->endOfWeek()->toDateString();
        $rows = Shift::withoutGlobalScopes()->where('company_id', $me->company_id)->where('employee_id', '!=', $me->id)->where('status', Shift::STATUS_PUBLISHED)
            ->whereBetween('date', [$from, $to])->where('start_at', '>', \App\Core\Workforce\ShiftTime::wallNow($shift->timezone))
            ->whereNotIn('id', Shift::withoutGlobalScopes()->where('company_id', $me->company_id)->whereNotNull('replaces_shift_id')->pluck('replaces_shift_id'))
            ->with('employee:id,first_name,last_name,status')->orderBy('start_at')->limit(100)->get()
            ->filter(fn ($x) => $x->employee?->status === 'active');

        return response()->json(['targets' => $rows->map(fn ($x) => ['shift_id' => $x->id, 'employee_id' => $x->employee_id, 'name' => trim($x->employee->first_name.' '.$x->employee->last_name),
            'date' => $x->date->toDateString(), 'start' => $x->start_at->format('H:i'), 'end' => $x->end_at->format('H:i')])->values()]);
    }

    public function propose(Request $request): JsonResponse
    {
        $me = $this->me($request);
        $data = $request->validate(['shift_id' => 'required|integer', 'type' => 'required|in:give,swap', 'target_employee_id' => 'required|integer', 'target_shift_id' => 'nullable|integer', 'message' => 'nullable|string|max:300']);
        $shift = Shift::withoutGlobalScopes()->where('company_id', $me->company_id)->where('id', $data['shift_id'])->firstOrFail();
        $target = Employee::withoutGlobalScopes()->where('company_id', $me->company_id)->where('id', $data['target_employee_id'])->firstOrFail();
        $targetShift = isset($data['target_shift_id']) ? Shift::withoutGlobalScopes()->where('company_id', $me->company_id)->where('id', $data['target_shift_id'])->firstOrFail() : null;

        return $this->run(fn () => $this->service->propose($me, $shift, $data['type'], $target, $targetShift, $data['message'] ?? null), $me, 201);
    }

    public function respond(Request $request, int $id): JsonResponse
    {
        $me = $this->me($request);
        $data = $request->validate(['accept' => 'required|boolean', 'expected_version' => 'required|integer']);

        return $this->run(fn () => $this->service->respond($this->swap($me->company_id, $id), $me, (bool) $data['accept'], (int) $data['expected_version']), $me);
    }

    public function cancel(Request $request, int $id): JsonResponse
    {
        $me = $this->me($request);
        $data = $request->validate(['expected_version' => 'required|integer']);

        return $this->run(fn () => $this->service->cancel($this->swap($me->company_id, $id), $me, (int) $data['expected_version']), $me);
    }

    // ── management ──────────────────────────────────────────────────────

    public function pending(Request $request): JsonResponse
    {
        $companyId = (int) $request->attributes->get('company_id');
        $rows = ShiftSwap::withoutGlobalScopes()->where('company_id', $companyId)->where('status', 'accepted')
            ->with(['shift:id,date,start_at,end_at', 'targetShift:id,date,start_at,end_at', 'requester:id,first_name,last_name', 'target:id,first_name,last_name'])
            ->orderBy('accepted_at')->get()
            ->filter(fn ($s) => $this->covers($request, $s));

        return response()->json(['swaps' => $rows->map(fn ($s) => $this->present($s, null))->values()]);
    }

    public function decide(Request $request, int $id): JsonResponse
    {
        $companyId = (int) $request->attributes->get('company_id');
        $data = $request->validate(['approve' => 'required|boolean', 'expected_version' => 'required|integer', 'reason' => 'nullable|string|max:300', 'acknowledge_unverifiable' => 'nullable|boolean']);
        $swap = $this->swap($companyId, $id);
        abort_unless($this->covers($request, $swap), 403, __('swaps.outside_perimeter'));

        return $this->run(fn () => $this->service->decide($swap, $request->user(), (bool) $data['approve'], (int) $data['expected_version'], $data['reason'] ?? null, (bool) ($data['acknowledge_unverifiable'] ?? false)), null);
    }

    // ── helpers ─────────────────────────────────────────────────────────

    /** The manager's planning perimeter must include BOTH employees (same rule as ShiftController::planningScope). */
    private function covers(Request $request, ShiftSwap $s): bool
    {
        if (WorkforceAccess::hasViewAll($request, 'planning')) {
            return true;
        }
        $visible = WorkforceAccess::visibleEmployeeIds($request, 'employee');

        return in_array((int) $s->requester_employee_id, $visible, true) && in_array((int) $s->target_employee_id, $visible, true);
    }

    private function run(callable $op, ?Employee $me, int $status = 200): JsonResponse
    {
        try {
            return response()->json(['swap' => $this->present($op()->load(['shift:id,date,start_at,end_at', 'targetShift:id,date,start_at,end_at', 'requester:id,first_name,last_name', 'target:id,first_name,last_name']), $me)], $status);
        } catch (SwapException $e) {
            return response()->json(['message' => $e->getMessage(), 'errors' => ['swap' => [$e->getMessage()]]] + ($e->refusal ? ['code' => $e->refusal] : []), 422);
        }
    }

    private function me(Request $request): Employee
    {
        return Employee::withoutGlobalScopes()->where('company_id', $request->attributes->get('company_id'))->where('user_id', $request->user()->id)->firstOrFail();
    }

    private function swap(int $companyId, int $id): ShiftSwap
    {
        return ShiftSwap::withoutGlobalScopes()->where('company_id', $companyId)->where('id', $id)->firstOrFail();
    }

    private function present(ShiftSwap $s, ?Employee $me): array
    {
        $shift = fn ($x) => $x ? ['id' => $x->id, 'date' => $x->date?->toDateString(), 'start' => $x->start_at?->format('H:i'), 'end' => $x->end_at?->format('H:i')] : null;
        $name = fn ($e) => $e ? trim($e->first_name.' '.$e->last_name) : null;

        return [
            'id' => $s->id, 'type' => $s->type, 'status' => $s->status, 'version' => (int) $s->lock_version, 'message' => $s->message,
            'shift' => $shift($s->shift), 'target_shift' => $shift($s->targetShift),
            'requester' => ['id' => $s->requester_employee_id, 'name' => $name($s->requester)],
            'target' => ['id' => $s->target_employee_id, 'name' => $name($s->target)],
            'role' => $me ? ((int) $me->id === (int) $s->requester_employee_id ? 'requester' : 'target') : 'manager',
            'decision_reason' => $s->decision_reason, 'accepted_at' => $s->accepted_at?->toIso8601String(), 'decided_at' => $s->decided_at?->toIso8601String(),
        ];
    }
}
