<?php

namespace App\Modules\Workforce\Time\Tracking;

use App\Core\Audit\AuditLogger;
use App\Core\System\SchemaGate;
use App\Core\Workforce\DayDeclaration;
use App\Core\Workforce\Employee;
use App\Core\Workforce\WorkloadReview;
use App\Modules\Workforce\Security\WorkforceAccess;
use App\Modules\Workforce\Time\Policies\DayDeclarationService;
use App\Modules\Workforce\Time\Policies\TimePolicyController;
use App\Modules\Workforce\Time\Policies\TimePolicyResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/**
 * C2.3 (ADR-907) — the tracking of ONE person : effective mode, origin, history (past and scheduled), what the reader may
 * do (rights), declarations, the forfait counter and workload reviews of a person counted in days ; declaring for a
 * colleague (`workforce.time_manage`, within the perimeter, never for oneself) ; my week of declared hours.
 * Until the C2.3 migration is applied the declared hours, regime policies and reviews answer « upgrade pending ».
 */
class TrackingModeController extends Controller
{
    public function __construct(private readonly DayDeclarationService $days) {}

    public function show(Request $request, int $employeeId): JsonResponse
    {
        $e = $this->visible($request, $employeeId);
        $company = $request->attributes->get('company');
        $user = $request->user();
        $self = (int) $e->user_id === (int) $user->id;
        $now = TimePolicyResolver::at($e);
        $ready = SchemaGate::ready('tracking_modes');
        $history = TrackingModeHistory::for($e);
        $daysEver = collect($history)->contains(fn ($s) => in_array($s['counting'], ['days', 'unknown'], true)); // C2.3.1 : a declared days package too

        return response()->json([
            'effective' => $now, 'history' => $history, 'schema_ready' => $ready,
            'rights' => [
                'declare_for' => ! $self && $user->hasCompanyPermission($company, 'workforce.time_manage'),
                'review' => ! $self && ($user->hasCompanyPermission($company, 'workforce.time_manage') || $user->hasCompanyPermission($company, 'workforce.manage')),
                'set_exception' => $user->hasCompanyPermission($company, 'workforce.manage'),
                'approve' => ! $self && ($user->hasCompanyPermission($company, 'workforce.timesheet_approve') || $user->hasCompanyPermission($company, 'workforce.timesheet_approve_team')),
            ],
            'declarations' => DayDeclaration::withoutGlobalScopes()->where('company_id', $e->company_id)->where('employee_id', $e->id)
                ->whereDate('date', '>=', now()->subDays(35)->toDateString())->orderByDesc('date')->get()
                ->map(fn ($d) => app(TimePolicyController::class)->presentDay($d))->values(),
            'counter' => $daysEver ? ForfaitDaysCounter::for($e, (int) ($request->query('year') ?: now()->year)) : null,
            // Lot 4 — an hours package : contractual volume and period, hours worked, overrun to qualify
            'hours_counter' => ($now['work_model'] ?? null) === 'forfait_heures' ? ForfaitHoursCounter::for($e) : null,
            'reviews' => $daysEver && $ready ? WorkloadReview::withoutGlobalScopes()->where('company_id', $e->company_id)->where('employee_id', $e->id)
                ->orderByDesc('review_date')->limit(20)->get()->map(fn ($r) => $this->presentReview($r))->values() : null,
        ]);
    }

    /** Declare for a colleague (one day or a week) : `workforce.time_manage`, within the perimeter, never for oneself. */
    public function declareFor(Request $request, int $employeeId): JsonResponse
    {
        $e = $this->visible($request, $employeeId);
        abort_unless($request->user()->hasCompanyPermission($request->attributes->get('company'), 'workforce.time_manage'), 403);
        abort_if((int) $e->user_id === (int) $request->user()->id, 403, __('time_policy.not_own_declaration'));
        if (! SchemaGate::ready('tracking_modes')) {
            return response()->json(['message' => __('time_policy.tracking_pending'), 'code' => 'schema_pending'], 503);
        }

        return $this->week($request, $e, (int) $request->user()->id);
    }

    /** My week of declarations (hours or days, per my contract), all or nothing. */
    public function myWeek(Request $request): JsonResponse
    {
        $me = Employee::withoutGlobalScopes()->where('company_id', $request->attributes->get('company_id'))->where('user_id', $request->user()->id)->firstOrFail();
        if (! SchemaGate::ready('tracking_modes')) {
            return response()->json(['message' => __('time_policy.tracking_pending'), 'code' => 'schema_pending'], 503);
        }

        return $this->week($request, $me, null);
    }

    /** My tracking : effective mode, history, my forfait counter (days) — read only. */
    public function mine(Request $request): JsonResponse
    {
        $me = Employee::withoutGlobalScopes()->where('company_id', $request->attributes->get('company_id'))->where('user_id', $request->user()->id)->firstOrFail();
        $p = TimePolicyResolver::at($me);

        // my approved leaves around today : a leave day is reflected (nothing to declare that day)
        $leaves = \App\Core\Workforce\LeaveRequest::withoutGlobalScopes()->where('company_id', $me->company_id)->where('employee_id', $me->id)
            ->whereIn('status', [\App\Core\Workforce\LeaveRequest::STATUS_APPROVED, \App\Core\Workforce\LeaveRequest::STATUS_CONSUMED])
            ->whereDate('date_to', '>=', now()->subDays(21)->toDateString())->whereDate('date_from', '<=', now()->addDays(21)->toDateString())->with('leaveType:id,name')->get();
        $leaveDays = [];
        foreach ($leaves as $l) {
            for ($d = \Carbon\CarbonImmutable::parse($l->date_from); $d->lte(\Carbon\CarbonImmutable::parse($l->date_to)); $d = $d->addDay()) {
                $leaveDays[$d->toDateString()] = $l->leaveType?->name;
            }
        }

        return response()->json(['effective' => $p, 'history' => TrackingModeHistory::for($me), 'leave_days' => (object) $leaveDays,
            'counter' => in_array($p['counting'] ?? 'hours', ['days', 'unknown'], true) ? ForfaitDaysCounter::for($me, (int) now()->year) : null,
            'hours_counter' => ($p['work_model'] ?? null) === 'forfait_heures' ? ForfaitHoursCounter::for($me) : null]);
    }

    public function storeReview(Request $request, int $employeeId): JsonResponse
    {
        $e = $this->visible($request, $employeeId);
        $company = $request->attributes->get('company');
        abort_unless($request->user()->hasCompanyPermission($company, 'workforce.time_manage') || $request->user()->hasCompanyPermission($company, 'workforce.manage'), 403);
        abort_if((int) $e->user_id === (int) $request->user()->id, 403);
        if (! SchemaGate::ready('tracking_modes')) {
            return response()->json(['message' => __('time_policy.tracking_pending'), 'code' => 'schema_pending'], 503);
        }
        $v = $request->validate(['review_date' => 'required|date|before_or_equal:today', 'period_from' => 'nullable|date', 'period_to' => 'nullable|date|after_or_equal:period_from',
            'workload' => 'required|in:'.implode(',', WorkloadReview::WORKLOADS), 'rest_respected' => 'required|boolean', 'balance_ok' => 'required|boolean',
            'notes' => 'nullable|string|max:1000', 'actions' => 'nullable|string|max:1000']);
        $r = WorkloadReview::withoutGlobalScopes()->create($v + ['company_id' => $e->company_id, 'employee_id' => $e->id, 'reviewer_id' => $request->user()->id]);
        app(AuditLogger::class)->logCompany((int) $e->company_id, 'workforce.workload_review.created', 'workload_review', (string) $r->id,
            ['metadata' => ['category' => 'workforce.time', 'employee_id' => $e->id, 'workload' => $r->workload]]);

        return response()->json(['review' => $this->presentReview($r)], 201);
    }

    private function week(Request $request, Employee $e, ?int $declaredBy): JsonResponse
    {
        $v = $request->validate(['days' => 'required|array|min:1|max:7', 'days.*.date' => 'required|date', 'days.*.kind' => 'required|string',
            'days.*.note' => 'nullable|string|max:300', 'days.*.start_time' => 'nullable|string|max:5', 'days.*.end_time' => 'nullable|string|max:5',
            'days.*.break_minutes' => 'nullable|integer|min:0|max:720']);
        try {
            $saved = $this->days->declareWeek($e, $v['days'], $declaredBy);
        } catch (\DomainException $x) {
            return response()->json(['message' => $x->getMessage()], 422);
        }

        return response()->json(['declarations' => array_map(fn ($d) => app(TimePolicyController::class)->presentDay($d), $saved)], 201);
    }

    private function visible(Request $request, int $employeeId): Employee
    {
        $e = Employee::withoutGlobalScopes()->where('company_id', $request->attributes->get('company_id'))->where('id', $employeeId)->firstOrFail();
        abort_unless(WorkforceAccess::hasViewAll($request, 'employee') || in_array($e->id, WorkforceAccess::visibleEmployeeIds($request, 'employee'), true), 404);

        return $e;
    }

    private function presentReview(WorkloadReview $r): array
    {
        return ['id' => $r->id, 'review_date' => $r->review_date?->toDateString(), 'period_from' => $r->period_from?->toDateString(), 'period_to' => $r->period_to?->toDateString(),
            'workload' => $r->workload, 'rest_respected' => $r->rest_respected, 'balance_ok' => $r->balance_ok, 'notes' => $r->notes, 'actions' => $r->actions,
            'reviewer' => $r->reviewer_id ? \App\Core\Models\User::query()->find($r->reviewer_id)?->display_name : null];
    }
}
