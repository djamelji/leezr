<?php

namespace App\Modules\Workforce\Presence\Http;

use App\Core\Models\User;
use App\Http\Controllers\Controller;
use App\Modules\Workforce\Http\Concerns\RespondsToDomainRefusals;
use App\Modules\Workforce\Presence\PresenceEvaluator;
use App\Modules\Workforce\Presence\PresenceIncident;
use App\Modules\Workforce\Presence\PresenceIncidentService;
use App\Modules\Workforce\Security\WorkforceAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * ADR-904 — the Company side of presence incidents : list and detail inside the reader's TIME perimeter (everyone with
 * time_manage / timesheet_approve, else self + direct reports), request a justification and decide (time_manage, or
 * timesheet_approve_team for the own team only ; an
 * absence recorded by the decision also needs leave_approve). The employee never sees this controller.
 */
class PresenceIncidentController extends Controller
{
    use RespondsToDomainRefusals;

    public function index(Request $request): JsonResponse
    {
        $q = $this->scoped($request)
            ->when($request->query('status', 'open') === 'open', fn ($q) => $q->whereIn('status', PresenceIncident::OPEN)->where('fact_active', true))
            ->when($request->query('status') === 'closed', fn ($q) => $q->whereIn('status', PresenceIncident::CLOSED))
            ->when($request->query('date'), fn ($q, $d) => $q->whereDate('local_date', $d))
            ->when($request->query('from'), fn ($q, $d) => $q->whereDate('local_date', '>=', $d))
            ->when($request->query('to'), fn ($q, $d) => $q->whereDate('local_date', '<=', $d))
            ->when($request->integer('employee_id'), fn ($q, $id) => $q->where('employee_id', $id))
            ->with('employee:id,first_name,last_name')->orderByDesc('local_date')->orderBy('expected_start')->limit(300);

        return response()->json(['incidents' => $q->get()->map(fn ($i) => self::present($i))->values()]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $i = $this->scoped($request)->with('employee:id,first_name,last_name,user_id')->findOrFail($id);
        $day = PresenceEvaluator::day((int) $i->company_id, $i->local_date->toDateString(), [(int) $i->employee_id]);
        $users = User::query()->whereIn('id', $i->events->pluck('actor_user_id')->filter()->unique())->get()->keyBy('id');
        $company = $request->attributes->get('company');

        return response()->json(['incident' => self::present($i) + [
            'events' => $i->events->map(fn ($e) => ['event' => $e->event, 'from_status' => $e->from_status, 'to_status' => $e->to_status, 'from_type' => $e->from_type,
                'to_type' => $e->to_type, 'actor_kind' => $e->actor_kind, 'actor' => $users->get($e->actor_user_id)?->name, 'payload' => $e->payload, 'at' => $e->created_at?->toIso8601String()])->values(),
            'day' => $day['employees'][$i->employee_id] ?? null,
            'qualifications' => PresenceIncident::QUALIFICATIONS[$i->type] ?? [],
            'can' => ['decide' => \App\Modules\Workforce\Security\WorkforceAccess::canQualifyPresence($request, (int) $i->employee_id), 'record_absence' => $request->user()->hasCompanyPermission($company, 'workforce.leave_approve'),
                'replace' => \App\Modules\Workforce\Security\WorkforceAccess::canPublishPlanning($request) && $i->shift_id && in_array($i->type, ['not_arrived', 'presumed_absence'], true) && $i->isOpen()],
            'has_account' => (bool) $i->employee?->user_id,
            'absence_types' => \App\Core\Workforce\LeaveType::withoutCompanyScope()->where('company_id', $i->company_id)->where('enabled', true)->where('accrual_mode', 'none')->orderBy('sort_order')->get(['id', 'code', 'name']),
        ]]);
    }

    public function requestJustification(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['message' => 'nullable|string|max:1000']);
        $i = $this->scoped($request)->findOrFail($id);

        return $this->domain(fn () => ['incident' => self::present(app(PresenceIncidentService::class)->requestJustification($i, $request->user(), $data['message'] ?? null))]);
    }

    public function decide(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['qualification' => 'required|string|max:40', 'reason' => 'required|string|max:1000', 'leave_type_id' => 'nullable|integer',
            'clock_in' => 'nullable|string|max:40', 'clock_out' => 'nullable|string|max:40', 'expected_version' => 'nullable|integer']);
        $i = $this->scoped($request)->findOrFail($id);
        abort_unless(\App\Modules\Workforce\Security\WorkforceAccess::canQualifyPresence($request, (int) $i->employee_id), 403, __('presence.errors.not_in_perimeter'));
        if (! empty($data['leave_type_id']) && ! $request->user()->hasCompanyPermission($request->attributes->get('company'), 'workforce.leave_approve')) {
            return response()->json(['message' => __('presence.errors.decision_needs_manage')], 403);
        }

        return $this->domain(fn () => ['incident' => self::present(app(PresenceIncidentService::class)->decide($i, $request->user(), $data))]);
    }

    /** Incidents of the company, inside the reader's time perimeter, never his own (a manager does not decide for himself). */
    private function scoped(Request $request)
    {
        $companyId = (int) $request->attributes->get('company_id');
        $self = WorkforceAccess::requesterEmployee($request)?->id;
        $visible = WorkforceAccess::hasViewAll($request, 'time') ? null : WorkforceAccess::visibleEmployeeIds($request, 'employee');

        return PresenceIncident::withoutGlobalScopes()->where('company_id', $companyId)
            ->when($visible !== null, fn ($q) => $q->whereIn('employee_id', $visible))
            ->when($self, fn ($q) => $q->where('employee_id', '!=', $self));
    }

    /** ADR-962.76 — the supporting document : only who may QUALIFY the incident, in their perimeter (never a mere reader) */
    public function document(Request $request, int $id)
    {
        $i = $this->scoped($request)->findOrFail($id);
        abort_unless(WorkforceAccess::canQualifyPresence($request, (int) $i->employee_id), 403);

        return self::documentResponse($i);
    }

    public static function documentResponse(PresenceIncident $i)
    {
        $d = $i->justification_document;
        abort_unless($d && \Illuminate\Support\Facades\Storage::disk('local')->exists($d['path'] ?? ''), 404);

        return response()->file(\Illuminate\Support\Facades\Storage::disk('local')->path($d['path']), ['Content-Type' => $d['mime'] ?? 'application/octet-stream',
            'Content-Disposition' => 'inline; filename="'.addslashes((string) ($d['name'] ?? 'document')).'"', 'X-Content-Type-Options' => 'nosniff']);
    }

    public static function present(PresenceIncident $i): array
    {
        return ['id' => $i->id, 'employee' => ['id' => $i->employee_id, 'name' => $i->employee ? trim($i->employee->first_name.' '.$i->employee->last_name) : null],
            'type' => $i->type, 'type_label' => __('presence.type.'.$i->type), 'status' => $i->status, 'status_label' => __('presence.status.'.$i->status),
            'qualification' => $i->qualification, 'qualification_label' => $i->qualification ? __('presence.qualification.'.$i->qualification) : null,
            'severity' => $i->severity, 'date' => $i->local_date?->toDateString(), 'start' => $i->expected_start?->format('Y-m-d\TH:i:s'), 'end' => $i->expected_end?->format('Y-m-d\TH:i:s'),
            'timezone' => $i->timezone, 'minutes' => $i->minutes, 'observed_at' => $i->observed_at?->toIso8601String(), 'fact_active' => (bool) $i->fact_active,
            'blocks_timesheet' => (bool) $i->blocks_timesheet, 'shift_id' => $i->shift_id, 'time_entry_id' => $i->time_entry_id, 'leave_request_id' => $i->leave_request_id,
            'justification_kind' => $i->justification_kind, 'justification' => $i->justification, 'justified_at' => $i->justified_at?->toIso8601String(),
            'justification_document' => $i->justification_document ? ['name' => $i->justification_document['name'] ?? null, 'size' => $i->justification_document['size'] ?? null] : null, // ADR-962.76 : never the path
            'proposed_clock_in' => $i->proposed_clock_in?->toIso8601String(), 'proposed_clock_out' => $i->proposed_clock_out?->toIso8601String(),
            'decision_reason' => $i->decision_reason, 'decided_at' => $i->decided_at?->toIso8601String(), 'detected_at' => $i->detected_at?->toIso8601String(),
            'rules' => $i->policy_snapshot, 'version' => (int) $i->lock_version];
    }

    /** C3.1 (ADR-907) — read-only health of the automatic detection for THIS company (installed · executed · active). */
    public function detectionHealth(Request $request): JsonResponse
    {
        return response()->json(app(\App\Modules\Workforce\Presence\PresenceDetectionHealth::class)->report((int) $request->attributes->get('company_id')));
    }
}
