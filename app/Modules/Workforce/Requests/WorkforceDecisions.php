<?php

namespace App\Modules\Workforce\Requests;

use App\Core\Decisions\DecisionProvider;
use App\Core\Home\HomeContext;
use App\Core\Workforce\Employee;
use App\Core\Workforce\EmploymentContractAmendment;
use App\Core\Workforce\LeaveRequest;
use App\Core\Workforce\ShiftSwap;
use App\Core\Workforce\TimesheetPeriod;
use App\Modules\Workforce\Security\WorkforceAccess;

/**
 * ADR-869 → ADR-912 (U1) — the Workforce decisions of « À décider » (moved unchanged from RequestsInboxController).
 * What already waits in each Workforce module (no new request table). Each item points to the module's own action
 * endpoint (same use case, same rules, same audit). Visibility per type = the right to decide it AND the perimeter of
 * the corresponding domain (never one's own request).
 */
class WorkforceDecisions implements \App\Core\Home\HomeSource, DecisionProvider
{
    /** the gates of each decision type below (module active when named) — ONE definition, used by decisions() and appliesTo() */
    private function gate(HomeContext $ctx, string $type): bool
    {
        $can = fn (string $p) => $ctx->request->user()->hasCompanyPermission($ctx->company, $p);
        $active = fn (string $m) => \App\Core\Modules\ModuleGate::isActive($ctx->company, $m);

        return match ($type) {
            'leave' => $active('workforce_leave') && $can('workforce.leave_approve'),
            'timesheet' => $can('workforce.timesheet_approve') || $can('workforce.timesheet_approve_team'),
            'expenses' => $can('workforce.expenses_approve'),
            'planning' => $active('workforce_planning') && ($can('workforce.planning_publish') || $can('workforce.planning_publish_team')),
            'contract' => $active('workforce_contract') && $can('workforce.contracts'),
            'presence' => ($can('workforce.time_manage') || $can('workforce.timesheet_approve_team')) && \Illuminate\Support\Facades\Schema::hasTable('workforce_presence_incidents'),
            'time' => $can('workforce.time_manage'),
        };
    }

    public function appliesTo(HomeContext $ctx): bool
    {
        foreach (['leave', 'timesheet', 'expenses', 'planning', 'contract', 'presence', 'time'] as $type) {
            if ($this->gate($ctx, $type)) {
                return true;
            }
        }

        return false;
    }

    public function decisions(HomeContext $ctx): array
    {
        foreach (['workforce_requests', 'time_policies'] as $feature) { // ADR-889 — the builder names the module unavailable
            if (! \App\Core\System\SchemaGate::ready($feature)) {
                throw new \RuntimeException("schema pending: {$feature}");
            }
        }
        $request = $ctx->request;
        $companyId = (int) $request->attributes->get('company_id');
        $self = Employee::withoutGlobalScopes()->where('company_id', $companyId)->where('user_id', $request->user()->id)->value('id');
        $items = [];
        $company = $request->attributes->get('company');
        // A decision right counts only if its module is ACTIVE (a dormant right of an inactive module lists nothing).
        $can = fn (string $p) => $request->user()->hasCompanyPermission($company, $p);
        $name = fn ($e) => $e ? trim($e->first_name.' '.$e->last_name) : null;
        $scope = function (string $domain) use ($request): ?array {
            return WorkforceAccess::hasViewAll($request, $domain) ? null : WorkforceAccess::visibleEmployeeIds($request, 'employee');
        };
        $inScope = fn (?array $visible, int $employeeId) => $employeeId !== (int) $self && ($visible === null || in_array($employeeId, $visible, true));

        if ($this->gate($ctx, 'leave')) {
            $visible = $scope('leave');
            LeaveRequest::withoutGlobalScopes()->where('company_id', $companyId)->where('status', LeaveRequest::STATUS_PENDING)
                ->with(['employee:id,first_name,last_name', 'leaveType'])->orderBy('created_at')->limit(100)->get()
                ->filter(fn ($l) => $inScope($visible, (int) $l->employee_id))
                ->each(function ($l) use (&$items, $name, $companyId, $visible) {
                    // ADR-953.4 (P1-9) — what one needs to decide, on the row : the kind of leave, the days asked, the balance
                    // left (a type that consumes a counter) and how many OTHER people of the reader's perimeter are already
                    // off on those days (approved) — read from the existing ledger and requests, nothing recomputed
                    $type = $l->leaveType;
                    $ledger = $type && $type->consumesBalance() ? \App\Core\Workforce\Services\LeaveLedger::computeBalance($companyId, (int) $l->employee_id, (int) $type->id) : null;
                    $balance = $ledger !== null ? (int) $ledger['available'] : null;
                    // nothing ever credited (no accrual, grant or carry-over) : said as such, not as a « short » balance — the
                    // cause is the acquisition (not run yet, or no right set up), not the request
                    $overlap = LeaveRequest::withoutGlobalScopes()->where('company_id', $companyId)->where('status', LeaveRequest::STATUS_APPROVED)
                        ->where('employee_id', '!=', $l->employee_id)->when($visible !== null, fn ($q) => $q->whereIn('employee_id', $visible ?: [-1]))
                        ->whereDate('date_from', '<=', $l->date_to)->whereDate('date_to', '>=', $l->date_from)->distinct()->count('employee_id');
                    $items[] = ['type' => 'leave', 'id' => $l->id, 'employee' => ['id' => $l->employee_id, 'name' => $name($l->employee)],
                        'summary' => ['start' => optional($l->date_from)->toDateString(), 'end' => optional($l->date_to)->toDateString(),
                            'leave_type' => $type?->name, 'days' => $l->days_count_hundredths !== null ? $l->days_count_hundredths / 100 : null,
                            'available' => $balance !== null ? $balance / 100 : null, 'short' => $balance !== null && $l->days_count_hundredths !== null && $balance < (int) $l->days_count_hundredths,
                            'none_acquired' => $ledger !== null && (int) $ledger['accrued'] === 0 && (int) $ledger['adjusted'] <= 0,
                            'others_off' => $overlap], 'since' => $l->created_at?->toIso8601String(),
                        'actions' => [['key' => 'approve', 'method' => 'POST', 'url' => "/workforce/leaves/{$l->id}/approve"], ['key' => 'reject', 'method' => 'POST', 'url' => "/workforce/leaves/{$l->id}/reject", 'reason_field' => 'review_note', 'reason_required' => false]]];
                });
        }

        if ($this->gate($ctx, 'timesheet')) {
            $visible = $can('workforce.timesheet_approve') ? $scope('time') : WorkforceAccess::visibleEmployeeIds($request, 'employee');
            TimesheetPeriod::withoutGlobalScopes()->where('company_id', $companyId)->where('status', TimesheetPeriod::STATUS_SUBMITTED)
                ->with('employee:id,first_name,last_name')->orderBy('updated_at')->limit(100)->get()
                ->filter(fn ($t) => $inScope($visible, (int) $t->employee_id))
                ->each(function ($t) use (&$items, $name) {
                    $items[] = ['type' => 'timesheet', 'id' => $t->id, 'employee' => ['id' => $t->employee_id, 'name' => $name($t->employee)],
                        // ADR-953.4 (P1-9) — the figures of the sheet on the row : hours worked, planned, overtime, anomalies
                        'summary' => ['start' => optional($t->period_start ?? null)->toDateString(), 'end' => optional($t->period_end ?? null)->toDateString(),
                            'worked_minutes' => $t->total_worked_minutes !== null ? (int) $t->total_worked_minutes : null, 'planned_minutes' => $t->total_planned_minutes !== null ? (int) $t->total_planned_minutes : null,
                            'overtime_minutes' => (int) ($t->total_overtime_minutes ?? 0), 'anomalies' => (int) ($t->anomaly_count ?? 0)], 'since' => $t->updated_at?->toIso8601String(),
                        'actions' => [['key' => 'approve', 'method' => 'POST', 'url' => "/workforce/timesheets/{$t->id}/approve"], ['key' => 'reject', 'method' => 'POST', 'url' => "/workforce/timesheets/{$t->id}/reject", 'reason_field' => 'rejection_reason', 'reason_required' => true]]];
                });
        }

        // ADR-870 — mode B daily declarations waiting for a decision (same rights as timesheets).
        if ($this->gate($ctx, 'timesheet')) {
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
        if ($this->gate($ctx, 'expenses')) {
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

        if ($this->gate($ctx, 'planning')) { // ADR-910 R2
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

        if ($this->gate($ctx, 'contract')) {
            // ADR-912 U1 — the perimeter of the HR file (as the cockpit counted it) and never one's own amendment
            $visible = $scope('employee');
            EmploymentContractAmendment::withoutGlobalScopes()->where('company_id', $companyId)->where('status', EmploymentContractAmendment::STATUS_TO_SIGN)
                ->with('employee:id,first_name,last_name')->orderBy('updated_at')->limit(100)->get()
                ->filter(fn ($a) => $inScope($visible, (int) $a->employee_id))
                ->each(function ($a) use (&$items, $name) {
                    $items[] = ['type' => 'amendment', 'id' => $a->id, 'version' => (int) $a->lock_version, 'employee' => ['id' => $a->employee_id, 'name' => $name($a->employee)],
                        'summary' => ['kind' => $a->type, 'effective_date' => $a->effective_date?->toDateString()], 'since' => $a->updated_at?->toIso8601String(),
                        'link' => "/company/people/employee-{$a->employee_id}/documents"];
                });
        }

        // ADR-881 — punches to correct (open for more than 12 h) in the time perimeter: a link to the correction screen
        // (the correction itself stays the existing guided flow with a mandatory reason).
        $incidentEntries = [];
        if ($this->gate($ctx, 'presence')) {
            // ADR-904 — open presence incidents of the perimeter : the work box of lateness / absence / forgotten punch
            // (time_manage : everyone ; timesheet_approve_team : the own team). A forgotten clock-out that has its
            // incident is listed once (as the incident), not twice.
            $visible = $scope('time');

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
        if ($this->gate($ctx, 'time')) {
            $visible = $scope('time');
            // P1-4 — the same « punch to correct » as the Vue RH and Temps & pointages (PunchAnomalies)
            \App\Modules\Workforce\Presence\PunchAnomalies::open($companyId)->pluck('entry')->take(100)
                ->filter(fn ($t) => $inScope($visible, (int) $t->employee_id) && ! isset($incidentEntries[$t->id]))
                ->each(function ($t) use (&$items, $name) {
                    $items[] = ['type' => 'time_correction', 'id' => $t->id, 'employee' => ['id' => $t->employee_id, 'name' => $name($t->employee)],
                        'summary' => ['date' => $t->date?->toDateString(), 'since' => $t->clock_in?->toIso8601String()], 'since' => $t->clock_in?->toIso8601String(),
                        'link' => '/company/workforce/time/entries?'.http_build_query(['date' => $t->date?->toDateString(), 'employee' => $t->employee_id, 'entry' => $t->id])]; // ADR-912 U0 (UX-08) — opens THIS punch
                });
        }

        return $items;
    }
}
