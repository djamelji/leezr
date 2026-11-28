<?php

namespace App\Modules\Integrations\Api\Http\V1;

use App\Core\Live\DomainEvent;
use App\Core\Live\LiveEvents;
use App\Core\Workforce\Department;
use App\Core\Workforce\Employee;
use App\Core\Workforce\JobRole;
use App\Core\Workforce\LeaveRequest;
use App\Core\Workforce\LeaveType;
use App\Core\Workforce\Shift;
use App\Core\Workforce\TimeEntry;
use App\Modules\Integrations\Api\ApiProblem;
use App\Modules\Integrations\Api\PublicId;
use App\Modules\Integrations\Models\IntegrationExternalId;
use App\Modules\Workforce\Services\LeaveDeductionCalculator;
use App\Modules\Workforce\UseCases\RequestLeaveUseCase;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/**
 * ADR-871 — public API v1 resources. Reads are tenant-scoped by the bound company (identity), cursor-paginated
 * (`?cursor=&limit=` ≤ 500, `updated_since`), opaque ids, never a personal or sensitive field (no address, birth
 * date, NIR, IBAN: no scope grants them in v1). Writes go through the business use cases (same rules and audit as the
 * UI) and are traced with origin `api:{client}`; a leave created by the API is « pending » — the decision stays human.
 */
class V1Controller extends Controller
{
    private const MAX = 500;

    public function employees(Request $request): JsonResponse
    {
        $q = Employee::query()->with(['department:id,name', 'jobRole:id,title'])->whereIn('status', ['active', 'terminated', 'inactive']);
        if ($s = $request->query('status')) {
            $q->where('status', $s);
        }

        return $this->page($request, $q, 'emp', fn (Employee $e) => $this->employee($e));
    }

    public function showEmployee(Request $request, string $id): JsonResponse
    {
        $e = ($key = PublicId::decode('emp', $id)) ? Employee::query()->with(['department:id,name', 'jobRole:id,title'])->where('id', $key)->first() : null;

        return $e ? response()->json(['data' => $this->employee($e)], 200, ['ETag' => '"'.((int) ($e->lock_version ?? 0)).'"'])
            : ApiProblem::make(404, 'Not found', 'No employee with this id in your company.');
    }

    private function employee(Employee $e): array
    {
        $ext = IntegrationExternalId::query()->where('integration_external_ids.resource_type', 'employee')->where('integration_external_ids.resource_id', $e->id)
            ->join('integration_connections as c', 'c.id', '=', 'integration_external_ids.integration_connection_id')->pluck('integration_external_ids.external_id', 'c.provider_key');

        return [
            'id' => PublicId::encode('emp', $e->id), 'external_ids' => (object) $ext->all(),
            'first_name' => $e->first_name, 'last_name' => $e->last_name, 'status' => $e->status,
            'department' => $e->department ? ['id' => PublicId::encode('dep', $e->department->id), 'name' => $e->department->name] : null,
            'job_role' => $e->jobRole ? ['id' => PublicId::encode('job', $e->jobRole->id), 'title' => $e->jobRole->title] : null,
            'hire_date' => $e->hire_date?->toDateString(), 'termination_date' => $e->termination_date?->toDateString(),
            'updated_at' => $e->updated_at?->toIso8601String(), 'version' => (int) ($e->lock_version ?? 0),
        ];
    }

    public function organization(Request $request): JsonResponse
    {
        return response()->json(['data' => [
            'departments' => Department::query()->orderBy('name')->get(['id', 'name'])->map(fn ($d) => ['id' => PublicId::encode('dep', $d->id), 'name' => $d->name]),
            'job_roles' => JobRole::query()->orderBy('title')->get(['id', 'title'])->map(fn ($r) => ['id' => PublicId::encode('job', $r->id), 'title' => $r->title]),
        ]]);
    }

    /** Published shifts only (drafts never leave Leezr). */
    public function schedules(Request $request): JsonResponse
    {
        $q = Shift::query()->where('status', Shift::STATUS_PUBLISHED);
        $this->window($request, $q, 'date');

        return $this->page($request, $q, 'shf', fn (Shift $s) => [
            'id' => PublicId::encode('shf', $s->id), 'employee_id' => PublicId::encode('emp', $s->employee_id),
            'date' => $s->date?->toDateString(), 'start_at' => $s->start_at?->toIso8601String(), 'end_at' => $s->end_at?->toIso8601String(),
            'replaces_id' => $s->replaces_shift_id ? PublicId::encode('shf', $s->replaces_shift_id) : null,
            'updated_at' => $s->updated_at?->toIso8601String(), 'version' => (int) ($s->lock_version ?? 0),
        ]);
    }

    /** Completed punches (no position: geolocation never leaves Leezr through the API). */
    public function time(Request $request): JsonResponse
    {
        $q = TimeEntry::query()->whereNotNull('clock_out');
        $this->window($request, $q, 'date');

        return $this->page($request, $q, 'tim', fn (TimeEntry $t) => [
            'id' => PublicId::encode('tim', $t->id), 'employee_id' => PublicId::encode('emp', $t->employee_id), 'date' => $t->date?->toDateString(),
            'clock_in' => $t->clock_in?->toIso8601String(), 'clock_out' => $t->clock_out?->toIso8601String(),
            'worked_minutes' => (int) $t->total_worked_minutes, 'break_minutes' => (int) $t->total_break_minutes, 'source' => $t->source, 'status' => $t->status,
            'updated_at' => $t->updated_at?->toIso8601String(),
        ]);
    }

    /** Absences: the type and the period — never the reason (may be medical). */
    public function absences(Request $request): JsonResponse
    {
        $q = LeaveRequest::query()->with('leaveType:id,code');
        $this->window($request, $q, 'date_from');

        return $this->page($request, $q, 'abs', fn (LeaveRequest $l) => $this->absence($l));
    }

    public function createAbsence(Request $request): JsonResponse
    {
        $v = $request->validate(['employee_id' => 'required|string', 'type' => 'required|string|max:50', 'start_date' => 'required|date', 'end_date' => 'required|date|after_or_equal:start_date']);
        $employee = ($id = PublicId::decode('emp', $v['employee_id'])) ? Employee::query()->where('id', $id)->first() : null;
        $type = LeaveType::query()->where('code', $v['type'])->first();
        if (! $employee || ! $type) {
            return ApiProblem::make(422, 'Validation failed', '', array_values(array_filter([! $employee ? ['field' => 'employee_id', 'message' => 'Unknown employee.'] : null, ! $type ? ['field' => 'type', 'message' => 'Unknown absence type code.'] : null])));
        }
        $contract = $employee->currentContract;
        if (! $contract) {
            return ApiProblem::make(422, 'Validation failed', 'The employee has no active contract.');
        }
        $client = $request->attributes->get('api_client');
        try {
            $leave = LiveEvents::as('api:'.$client->id, fn () => app(RequestLeaveUseCase::class)->execute(
                employee: $employee, leaveTypeId: $type->id, dateFrom: $v['start_date'], dateTo: $v['end_date'],
                daysCountHundredths: app(LeaveDeductionCalculator::class)->suggest($contract, $v['start_date'], $v['end_date'], null, null, $type)['days_count_hundredths'],
            ));
        } catch (\DomainException $e) {
            return ApiProblem::make(422, 'Business rule refused', $e->getMessage());
        }

        return response()->json(['data' => $this->absence($leave->load('leaveType:id,code'))], 201);
    }

    /** Business events the identity may see (light: type + resource + version), cursor = sequence. */
    public function events(Request $request): JsonResponse
    {
        $since = (int) $request->query('since', 0);
        $limit = min(self::MAX, max(1, (int) $request->query('limit', 100)));
        $rows = DomainEvent::query()->where('company_id', $request->attributes->get('company_id'))->where('seq', '>', $since)
            ->where(fn ($q) => $q->where('type', 'like', 'leave.%')->orWhere('type', 'like', 'shift.%')->orWhere('type', 'like', 'employee.%')->orWhere('type', 'like', 'time.%'))
            ->orderBy('seq')->limit($limit + 1)->get();

        return response()->json([
            'data' => $rows->take($limit)->map(fn ($e) => ['id' => $e->uuid, 'seq' => $e->seq, 'type' => $e->type, 'occurred_at' => $e->occurred_at?->toIso8601String(),
                'resource' => ['type' => $e->resource_type, 'version' => $e->version], 'origin' => str_starts_with((string) $e->origin, 'user:') ? 'user' : $e->origin])->values(),
            'next_since' => $rows->take($limit)->last()?->seq ?? $since, 'has_more' => $rows->count() > $limit,
        ]);
    }

    // ── helpers ─────────────────────────────────────────────────────────

    private function absence(LeaveRequest $l): array
    {
        return ['id' => PublicId::encode('abs', $l->id), 'employee_id' => PublicId::encode('emp', $l->employee_id), 'type' => $l->leaveType?->code,
            'start_date' => $l->date_from?->toDateString(), 'end_date' => $l->date_to?->toDateString(), 'days' => round(((int) $l->days_count_hundredths) / 100, 2),
            'status' => $l->status, 'updated_at' => $l->updated_at?->toIso8601String(), 'version' => (int) ($l->lock_version ?? 0)];
    }

    private function window(Request $request, $q, string $column): void
    {
        if ($from = $request->query('from')) {
            $q->whereDate($column, '>=', $from);
        }
        if ($to = $request->query('to')) {
            $q->whereDate($column, '<=', $to);
        }
    }

    /** Cursor pagination on the id (stable), with `updated_since` for incremental sync. */
    private function page(Request $request, $q, string $prefix, callable $map): JsonResponse
    {
        $limit = min(self::MAX, max(1, (int) $request->query('limit', 100)));
        if ($since = $request->query('updated_since')) {
            try {
                $q->where('updated_at', '>=', \Carbon\Carbon::parse($since));
            } catch (\Throwable) {
                return ApiProblem::make(400, 'Bad parameter', 'updated_since must be an ISO-8601 date-time.');
            }
        }
        if ($cursor = $request->query('cursor')) {
            $after = PublicId::decode('cur', $cursor);
            if ($after === null) {
                return ApiProblem::make(400, 'Bad parameter', 'Invalid cursor.');
            }
            $q->where($q->getModel()->getTable().'.id', '>', $after);
        }
        $rows = $q->orderBy($q->getModel()->getTable().'.id')->limit($limit + 1)->get();
        $page = $rows->take($limit);

        return response()->json(['data' => $page->map($map)->values(), 'next_cursor' => $rows->count() > $limit ? PublicId::encode('cur', (int) $page->last()->id) : null]);
    }
}
