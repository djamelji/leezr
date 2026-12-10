<?php

namespace App\Modules\Workforce\Presence\Http;

use App\Core\Workforce\Employee;
use App\Http\Controllers\Controller;
use App\Modules\Workforce\Http\Concerns\RespondsToDomainRefusals;
use App\Modules\Workforce\Presence\PresenceIncident;
use App\Modules\Workforce\Presence\PresenceIncidentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * ADR-904 — the EMPLOYEE side : his own incidents (why he is flagged, the planned time, the treatment, the decision and
 * its reason) and his justification (forgotten punch with the real times, absence with its type, other). He can neither
 * change a punch nor delete an incident.
 */
class MyPresenceIncidentController extends Controller
{
    use RespondsToDomainRefusals;

    public function index(Request $request): JsonResponse
    {
        $me = $this->me($request);
        $rows = PresenceIncident::withoutGlobalScopes()->where('company_id', $me->company_id)->where('employee_id', $me->id)
            ->where('local_date', '>=', now()->subDays(31)->toDateString())
            ->whereNotIn('type', ['unplanned_work']) // an internal check of the manager, not something to justify
            ->orderByRaw("CASE WHEN status IN ('detected','awaiting_justification','awaiting_decision') THEN 0 ELSE 1 END")->orderByDesc('local_date')->limit(60)->get();

        return response()->json([
            'incidents' => $rows->map(fn ($i) => array_diff_key(PresenceIncidentController::present($i), array_flip(['rules', 'employee'])) + [
                'can_justify' => $i->isOpen() && $i->justified_at === null && $i->fact_active,
            ])->values(),
            'absence_types' => \App\Core\Workforce\LeaveType::withoutCompanyScope()->where('company_id', $me->company_id)->where('enabled', true)->where('accrual_mode', 'none')->orderBy('sort_order')->get(['id', 'code', 'name']),
        ]);
    }

    public function justify(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['kind' => 'required|in:forgotten_punch,absence,other', 'text' => 'required|string|max:2000',
            'clock_in' => 'nullable|date_format:Y-m-d\TH:i', 'clock_out' => 'nullable|date_format:Y-m-d\TH:i', 'leave_type_id' => 'nullable|integer',
            'document' => 'nullable|file|max:10240|mimetypes:'.implode(',', \App\Modules\Workforce\Absences\AbsenceJustificationService::MIMES)]); // ADR-962.76
        $me = $this->me($request);
        $i = PresenceIncident::withoutGlobalScopes()->where('company_id', $me->company_id)->where('employee_id', $me->id)->findOrFail($id);

        return $this->domain(fn () => ['incident' => PresenceIncidentController::present(app(PresenceIncidentService::class)->justify($i, $request->user(), $data))]);
    }

    /** ADR-962.76 — the person's own supporting document */
    public function document(Request $request, int $id)
    {
        $me = $this->me($request);
        $i = PresenceIncident::withoutGlobalScopes()->where('company_id', $me->company_id)->where('employee_id', $me->id)->findOrFail($id);

        return PresenceIncidentController::documentResponse($i);
    }

    private function me(Request $request): Employee
    {
        return Employee::withoutGlobalScopes()->where('company_id', $request->attributes->get('company_id'))->where('user_id', $request->user()->id)->firstOrFail();
    }
}
