<?php

namespace App\Modules\Workforce\Requests;

use App\Core\Workforce\Employee;
use App\Core\Workforce\EmploymentContractAmendment;
use App\Core\Workforce\LeaveRequest;
use App\Core\Workforce\ShiftSwap;
use App\Core\Workforce\TimesheetPeriod;
use App\Modules\Workforce\Security\WorkforceAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/**
 * ADR-869 — « Demandes & validations »: ONE inbox aggregating what already waits in each module (no new request
 * table). Each item points to the module's own action endpoint (same use case, same rules, same audit). Visibility
 * per type = the right to decide it AND the perimeter of the corresponding domain (never one's own request).
 */
class RequestsInboxController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        foreach (['workforce_requests', 'time_policies'] as $feature) { // ADR-889
            if (! \App\Core\System\SchemaGate::ready($feature)) {
                return \App\Core\System\SchemaGate::pendingResponse($feature);
            }
        }
        $companyId = (int) $request->attributes->get('company_id');
        $self = Employee::withoutGlobalScopes()->where('company_id', $companyId)->where('user_id', $request->user()->id)->value('id');
        $items = [];
        $company = $request->attributes->get('company');
        // A decision right counts only if its module is ACTIVE (a dormant right of an inactive module lists nothing).
        $active = fn (string $m) => \App\Core\Modules\ModuleGate::isActive($company, $m);
        $can = fn (string $p) => $request->user()->hasCompanyPermission($company, $p);
        $name = fn ($e) => $e ? trim($e->first_name.' '.$e->last_name) : null;
        $scope = function (string $domain) use ($request): ?array {
            return WorkforceAccess::hasViewAll($request, $domain) ? null : WorkforceAccess::visibleEmployeeIds($request, 'employee');
        };
        $inScope = fn (?array $visible, int $employeeId) => $employeeId !== (int) $self && ($visible === null || in_array($employeeId, $visible, true));

        if ($active('workforce_leave') && $can('workforce.leave_approve')) {
            $visible = $scope('leave');
            LeaveRequest::withoutGlobalScopes()->where('company_id', $companyId)->where('status', LeaveRequest::STATUS_PENDING)
                ->with('employee:id,first_name,last_name')->orderBy('created_at')->limit(100)->get()
                ->filter(fn ($l) => $inScope($visible, (int) $l->employee_id))
                ->each(function ($l) use (&$items, $name) {
                    $items[] = ['type' => 'leave', 'id' => $l->id, 'employee' => ['id' => $l->employee_id, 'name' => $name($l->employee)],
                        'summary' => ['start' => optional($l->date_from)->toDateString(), 'end' => optional($l->date_to)->toDateString()], 'since' => $l->created_at?->toIso8601String(),
                        'actions' => [['key' => 'approve', 'method' => 'POST', 'url' => "/workforce/leaves/{$l->id}/approve"], ['key' => 'reject', 'method' => 'POST', 'url' => "/workforce/leaves/{$l->id}/reject", 'reason_field' => 'review_note', 'reason_required' => false]]];
                });
        }

        if ($can('workforce.timesheet_approve') || $can('workforce.timesheet_approve_team')) {
            $visible = $can('workforce.timesheet_approve') ? $scope('time') : WorkforceAccess::visibleEmployeeIds($request, 'employee');
            TimesheetPeriod::withoutGlobalScopes()->where('company_id', $companyId)->where('status', TimesheetPeriod::STATUS_SUBMITTED)
                ->with('employee:id,first_name,last_name')->orderBy('updated_at')->limit(100)->get()
                ->filter(fn ($t) => $inScope($visible, (int) $t->employee_id))
                ->each(function ($t) use (&$items, $name) {
                    $items[] = ['type' => 'timesheet', 'id' => $t->id, 'employee' => ['id' => $t->employee_id, 'name' => $name($t->employee)],
                        'summary' => ['start' => optional($t->period_start ?? null)->toDateString(), 'end' => optional($t->period_end ?? null)->toDateString()], 'since' => $t->updated_at?->toIso8601String(),
                        'actions' => [['key' => 'approve', 'method' => 'POST', 'url' => "/workforce/timesheets/{$t->id}/approve"], ['key' => 'reject', 'method' => 'POST', 'url' => "/workforce/timesheets/{$t->id}/reject", 'reason_field' => 'rejection_reason', 'reason_required' => true]]];
                });
        }

        // ADR-870 — mode B daily declarations waiting for a decision (same rights as timesheets).
        if ($can('workforce.timesheet_approve') || $can('workforce.timesheet_approve_team')) {
            $visible = $can('workforce.timesheet_approve') ? $scope('time') : WorkforceAccess::visibleEmployeeIds($request, 'employee');
            \App\Core\Workforce\DayDeclaration::withoutGlobalScopes()->where('company_id', $companyId)->where('status', 'declared')
                ->with('employee:id,first_name,last_name')->orderBy('date')->limit(100)->get()
                ->filter(fn ($d) => $inScope($visible, (int) $d->employee_id))
                ->each(function ($d) use (&$items, $name) {
                    $items[] = ['type' => 'day_declaration', 'id' => $d->id, 'version' => (int) $d->lock_version, 'employee' => ['id' => $d->employee_id, 'name' => $name($d->employee)],
                        'summary' => ['kind' => $d->kind, 'date' => $d->date?->toDateString()], 'since' => $d->created_at?->toIso8601String(),
                        'actions' => [['key' => 'approve', 'method' => 'POST', 'url' => "/workforce/day-declarations/{$d->id}/decide", 'body' => ['approve' => true]], ['key' => 'reject', 'method' => 'POST', 'url' => "/workforce/day-declarations/{$d->id}/decide", 'body' => ['approve' => false], 'reason_field' => 'reason', 'reason_required' => false]]];
                });
        }

        // ADR-873 — expense reports
        if ($can('workforce.expenses_approve')) {
            $visible = $scope('employee');
            \App\Core\Workforce\Expense::withoutGlobalScopes()->where('company_id', $companyId)->where('status', 'submitted')
                ->with('employee:id,first_name,last_name')->orderBy('created_at')->limit(100)->get()
                ->filter(fn ($x) => $inScope($visible, (int) $x->employee_id))
                ->each(function ($x) use (&$items, $name) {
                    $items[] = ['type' => 'expense', 'id' => $x->id, 'version' => (int) $x->lock_version, 'employee' => ['id' => $x->employee_id, 'name' => $name($x->employee)],
                        'summary' => ['amount' => $x->amount_cents / 100, 'currency' => $x->currency, 'category' => $x->category, 'date' => $x->spent_on?->toDateString(), 'receipt' => $x->receipt_status === 'clean'],
                        'attachment' => $x->receipt_status === 'clean' ? "/workforce/expenses/{$x->id}/receipt" : null, 'since' => $x->created_at?->toIso8601String(),
                        'actions' => [['key' => 'approve', 'method' => 'POST', 'url' => "/workforce/expenses/{$x->id}/decide", 'body' => ['approve' => true]], ['key' => 'reject', 'method' => 'POST', 'url' => "/workforce/expenses/{$x->id}/decide", 'body' => ['approve' => false], 'reason_field' => 'reason', 'reason_required' => false]]];
                });
        }

        if ($active('workforce_planning') && ($can('workforce.planning_publish') || $can('workforce.planning_publish_team'))) { // ADR-910 R2
            $all = WorkforceAccess::hasViewAll($request, 'planning');
            $visible = $all ? null : WorkforceAccess::visibleEmployeeIds($request, 'employee');
            ShiftSwap::withoutGlobalScopes()->where('company_id', $companyId)->where('status', 'accepted')
                ->with(['requester:id,first_name,last_name', 'target:id,first_name,last_name', 'shift:id,date,start_at,end_at'])->orderBy('accepted_at')->limit(100)->get()
                ->filter(fn ($s) => $visible === null || (in_array((int) $s->requester_employee_id, $visible, true) && in_array((int) $s->target_employee_id, $visible, true)))
                ->each(function ($s) use (&$items, $name) {
                    $items[] = ['type' => 'shift_swap', 'id' => $s->id, 'version' => (int) $s->lock_version, 'employee' => ['id' => $s->requester_employee_id, 'name' => $name($s->requester)],
                        'summary' => ['kind' => $s->type, 'with' => $name($s->target), 'date' => $s->shift?->date?->toDateString(), 'start' => $s->shift?->start_at?->format('H:i'), 'end' => $s->shift?->end_at?->format('H:i')],
                        'since' => $s->accepted_at?->toIso8601String(),
                        'actions' => [['key' => 'approve', 'method' => 'POST', 'url' => "/workforce/planning/shift-swaps/{$s->id}/decide", 'body' => ['approve' => true]], ['key' => 'reject', 'method' => 'POST', 'url' => "/workforce/planning/shift-swaps/{$s->id}/decide", 'body' => ['approve' => false], 'reason_field' => 'reason', 'reason_required' => false]]];
                });
        }

        if ($active('workforce_contract') && $can('workforce.contracts')) {
            EmploymentContractAmendment::withoutGlobalScopes()->where('company_id', $companyId)->where('status', EmploymentContractAmendment::STATUS_TO_SIGN)
                ->with('employee:id,first_name,last_name')->orderBy('updated_at')->limit(100)->get()
                ->each(function ($a) use (&$items, $name) {
                    $items[] = ['type' => 'amendment', 'id' => $a->id, 'version' => (int) $a->lock_version, 'employee' => ['id' => $a->employee_id, 'name' => $name($a->employee)],
                        'summary' => ['kind' => $a->type, 'effective_date' => $a->effective_date?->toDateString()], 'since' => $a->updated_at?->toIso8601String(),
                        'link' => "/company/people/employee-{$a->employee_id}/documents"];
                });
        }

        // ADR-881 — punches to correct (open for more than 12 h) in the time perimeter: a link to the correction screen
        // (the correction itself stays the existing guided flow with a mandatory reason).
        $incidentEntries = [];
        if (($can('workforce.time_manage') || $can('workforce.timesheet_approve_team')) && \Illuminate\Support\Facades\Schema::hasTable('workforce_presence_incidents')) {
            // ADR-904 — open presence incidents of the perimeter : the work box of lateness / absence / forgotten punch
            // (time_manage : everyone ; timesheet_approve_team : the own team). A forgotten clock-out that has its
            // incident is listed once (as the incident), not twice.
            $visible = $scope('time');
            {
                \App\Modules\Workforce\Presence\PresenceIncident::withoutGlobalScopes()->where('company_id', $companyId)
                    ->whereIn('status', \App\Modules\Workforce\Presence\PresenceIncident::OPEN)->where('fact_active', true)
                    ->with('employee:id,first_name,last_name')->orderBy('detected_at')->limit(200)->get()
                    ->filter(fn ($i) => $inScope($visible, (int) $i->employee_id))
                    ->each(function ($i) use (&$items, &$incidentEntries, $name) {
                        if ($i->time_entry_id) {
                            $incidentEntries[$i->time_entry_id] = true;
                        }
                        $items[] = ['type' => 'presence_incident', 'id' => $i->id, 'employee' => ['id' => $i->employee_id, 'name' => $name($i->employee)],
                            'summary' => ['kind' => $i->type, 'status' => $i->status, 'date' => $i->local_date?->toDateString(), 'start' => $i->expected_start?->format('H:i'),
                                'end' => $i->expected_end?->format('H:i'), 'minutes' => $i->minutes, 'justified' => $i->justified_at !== null, 'blocks_timesheet' => (bool) $i->blocks_timesheet],
                            'since' => $i->detected_at?->toIso8601String(), 'presence_incident_id' => $i->id];
                    });
            }
        }
        if ($can('workforce.time_manage')) {
            $visible = $scope('time');
            // P1-4 — the same « punch to correct » as the Vue RH and Temps & pointages (PunchAnomalies)
            \App\Modules\Workforce\Presence\PunchAnomalies::open($companyId)->pluck('entry')->take(100)
                ->filter(fn ($t) => $inScope($visible, (int) $t->employee_id) && ! isset($incidentEntries[$t->id]))
                ->each(function ($t) use (&$items, $name) {
                    $items[] = ['type' => 'time_correction', 'id' => $t->id, 'employee' => ['id' => $t->employee_id, 'name' => $name($t->employee)],
                        'summary' => ['date' => $t->date?->toDateString(), 'since' => $t->clock_in?->toIso8601String()], 'since' => $t->clock_in?->toIso8601String(),
                        'link' => '/company/workforce/time/entries?date='.$t->date?->toDateString()];
                });
        }

        // ADR-881 — documents submitted and waiting for review (documents.manage): ONE grouped line opening the review
        // queue (the review itself is the documents module's own flow), never a flood of rows.
        if ($can('documents.manage')) {
            $docs = \App\Core\Documents\DocumentRequest::withoutGlobalScopes()->where('company_id', $companyId)->where('status', \App\Core\Documents\DocumentRequest::STATUS_SUBMITTED);
            $n = (clone $docs)->count();
            if ($n > 0) {
                $oldest = (clone $docs)->min('updated_at');
                $items[] = ['type' => 'document', 'id' => 0, 'employee' => null, 'summary' => ['count' => $n], 'since' => $oldest ? \Carbon\Carbon::parse($oldest)->toIso8601String() : null,
                    'link' => '/company/documents/todo'];
            }
        }

        usort($items, fn ($a, $b) => strcmp((string) $a['since'], (string) $b['since']));

        return response()->json(['items' => $items, 'counts' => array_count_values(array_column($items, 'type'))]);
    }
}
