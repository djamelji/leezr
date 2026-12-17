<?php

namespace App\Modules\Workforce\Cockpit;

use App\Core\Documents\DocumentRequest;
use App\Core\Documents\Payslip\PublishedPayslip;
use App\Core\Workforce\Employee;
use App\Core\Workforce\EmploymentContractAmendment;
use App\Core\Workforce\LeaveRequest;
use App\Core\Workforce\Shift;
use App\Core\Workforce\TimeEntry;
use App\Core\Workforce\TimeEntryPosition;
use App\Modules\Workforce\Security\WorkforceAccess;
use Carbon\Carbon;
use Illuminate\Http\Request;

/**
 * ADR-874 — « Vue RH », the operational HR cockpit: what is happening NOW in the reader's perimeter, from real records
 * only (never an estimate or a decorative counter): present (working / on break), absent today (approved leave), late
 * (published shift started beyond the effective tolerance without a punch), anomalies (punch to correct — PunchAnomalies —, punch out of zone / without
 * position), today's planning (published shifts), documents to review, payslips published this month (integration health
 * left the HR cockpit, ADR-962.27 : integrations are not offered to companies, ADR-914 DP-16). Perimeter = the domain « see all » authority, otherwise one's own team (same rule as every other screen).
 */
final class HrCockpitReadModel
{
    /** @deprecated P0 présence — the lateness threshold is the effective tolerance (PresenceRules), no constant. */
    public const LATE_MINUTES = 15;

    public static function build(Request $request): array
    {
        $companyId = (int) $request->attributes->get('company_id');
        $now = Carbon::now();
        // ADR-892 — shifts are stored in WALL-CLOCK time of their time zone (start_at 13:00 + timezone Europe/Paris). The
        // day, the lateness and the states are therefore computed in wall-clock time of the company's market zone (was:
        // server UTC — one hour off in France), and shift times are returned without offset (« 13:00 », as the planning).
        $tz = \App\Core\Markets\Market::query()->where('key', $request->attributes->get('company')?->market_key)->value('timezone') ?: config('app.timezone');
        $wallNow = fn (?string $shiftTz = null) => Carbon::parse(Carbon::now($shiftTz ?: $tz)->format('Y-m-d H:i:s'), 'UTC');
        $wall = fn ($dt) => $dt?->format('Y-m-d\TH:i:s');
        $today = Carbon::now($tz)->toDateString();
        $all = WorkforceAccess::hasViewAll($request, 'employee');
        $summary = $request->query('view') === 'summary';
        $visible = $all ? null : WorkforceAccess::visibleEmployeeIds($request, 'employee');

        // ADR-892 — optional filters, always INSIDE the reader's perimeter: a team (service) and a site (the people
        // planned on that site today). They only narrow the employee set; every list below follows the same set.
        $departmentId = $request->integer('department_id') ?: null;
        $locationId = $request->integer('location_id') ?: null;
        if ($departmentId || $locationId) {
            $ids = Employee::query()->where('company_id', $companyId)->where('status', 'active')
                ->when($visible !== null, fn ($q) => $q->whereIn('id', $visible))
                ->when($departmentId, fn ($q) => $q->where('department_id', $departmentId))
                ->when($locationId, fn ($q) => $q->whereIn('id', Shift::query()->where('company_id', $companyId)->where('status', Shift::STATUS_PUBLISHED)
                    ->whereDate('date', $today)->where('work_location_id', $locationId)->select('employee_id')))
                ->pluck('id')->all();
            $visible = $ids;
        }
        $scope = fn ($q, string $col = 'employee_id') => $visible === null ? $q : $q->whereIn($col, $visible);

        $employees = $scope(Employee::query()->where('company_id', $companyId)->where('status', 'active'), 'id')
            ->get(['id', 'first_name', 'last_name', 'job_role_id', 'department_id'])->keyBy('id');
        $name = fn ($id) => ($e = $employees->get($id)) ? trim($e->first_name.' '.$e->last_name) : null;
        $person = fn ($id, array $extra = []) => ['employee_id' => $id, 'name' => $name($id)] + $extra;

        $active = $scope(TimeEntry::query()->where('company_id', $companyId)->whereNull('clock_out')->whereIn('status', [TimeEntry::STATUS_WORKING, TimeEntry::STATUS_ON_BREAK]))->get();
        // P1-4 — « punch to correct » = ONE definition (PunchAnomalies, the presence engine's clock-out deadline), the
        // same set as Temps & pointages and Demandes & validations ; a person still within her shift is present.
        $openIds = \App\Modules\Workforce\Presence\PunchAnomalies::open($companyId, null, $now)->pluck('entry.id')->all();
        $stale = $scope(TimeEntry::query()->where('company_id', $companyId)->whereIn('id', $openIds ?: [0]))->get();
        $present = $active->filter(fn ($t) => $t->clock_in && $t->clock_in->gt($now->copy()->subHours(14)) && ! in_array($t->id, $openIds, true));

        $leaves = $scope(LeaveRequest::query()->where('company_id', $companyId)->whereIn('status', [LeaveRequest::STATUS_APPROVED, LeaveRequest::STATUS_CONSUMED])
            ->whereDate('date_from', '<=', $today)->whereDate('date_to', '>=', $today))->with('leaveType:id,name,code')->get();

        // P1-4 — a REPLACED shift stays in the reading : its holder is still expected and his absence still has to be
        // qualified (ADR-905, same as the presence engine and Temps & pointages) ; the line says it was replaced.
        $shifts = $scope(Shift::query()->where('company_id', $companyId)->where('status', Shift::STATUS_PUBLISHED)->whereDate('date', $today))
            ->orderBy('start_at')->get(['id', 'employee_id', 'start_at', 'end_at', 'timezone', 'lock_version']);
        // R2.3 (G2) — only TODAY's shifts can be read as replaced here : bounded to them (was : every replacement ever made)
        $replaced = $shifts->isEmpty() ? [] : Shift::query()->where('company_id', $companyId)->whereIn('replaces_shift_id', $shifts->pluck('id'))
            ->where('status', '!=', 'cancelled')->pluck('replaces_shift_id')->all();
        $punchedToday = $scope(TimeEntry::query()->where('company_id', $companyId)->whereDate('date', $today))->pluck('employee_id')->unique()->all();
        // ADR-953.1 (A) — an hours-only leave on THIS day (start on its first day, end on its last day) is a PARTIAL
        // absence : the person is still expected around it, so she is never counted « absent » for the day (she would be
        // counted present AND absent). A partial leave that covers the whole shift still reads « absent » through the
        // presence engine (state on_leave). The categories never overlap.
        [$partialLeaves, $fullLeaves] = $leaves->partition(fn ($l) => ($l->start_time !== null && $l->date_from?->toDateString() === $today)
            || ($l->end_time !== null && $l->date_to?->toDateString() === $today));
        $onLeave = $fullLeaves->pluck('employee_id')->all();
        // P0 présence — states and lateness come from THE canonical reading (PresenceEvaluator) : effective tolerance of
        // each employee, instants compared in the shift's zone, never « done » without a punch.
        $presence = \App\Modules\Workforce\Presence\PresenceEvaluator::day($companyId, $today, $visible === null ? null : array_map('intval', $visible));
        $shiftState = [];
        foreach ($presence['employees'] as $p) {
            foreach ($p['shifts'] as $row) {
                $shiftState[$row['shift_id']] = $row;
            }
        }
        // ADR-904 — the open incident of each person today (the most severe), so the row offers « Traiter »
        $openIncidents = ! $summary && \Illuminate\Support\Facades\Schema::hasTable('workforce_presence_incidents')
            ? \App\Modules\Workforce\Presence\PresenceIncident::withoutGlobalScopes()->where('company_id', $companyId)->whereDate('local_date', $today)
                ->whereIn('status', \App\Modules\Workforce\Presence\PresenceIncident::OPEN)->where('fact_active', true)
                ->when($visible !== null, fn ($q) => $q->whereIn('employee_id', $visible))->get(['id', 'employee_id', 'type', 'status', 'severity'])
                ->sortBy(fn ($i) => ['high' => 0, 'medium' => 1, 'low' => 2][$i->severity] ?? 3)->groupBy('employee_id')
            : collect();
        $late = $shifts->filter(fn ($s) => ($shiftState[$s->id]['state'] ?? null) === 'not_arrived');
        $presumed = $shifts->filter(fn ($s) => ($shiftState[$s->id]['state'] ?? null) === 'presumed_absence');

        // R2.3 (Q6, G2) — the company home's « Votre journée » and its day timeline : the SAME reading (perimeter,
        // presence engine, states), without the lists, filters, deadlines, documents and per-person states it does not show.
        if ($summary) {
            return [
                'view' => 'summary',
                'at' => $now->toIso8601String(),
                'scope' => $all ? 'company' : 'team',
                'headcount' => $employees->count(),
                'expected' => $shifts->pluck('employee_id')->unique()->count(),
                'present_count' => $present->count(),
                'late_count' => $late->count(),
                'absent_count' => $fullLeaves->count(),
                'today' => $shifts->map(fn ($s) => ['shift_id' => $s->id, 'start' => $wall($s->start_at), 'end' => $wall($s->end_at),
                    'state' => self::legacyState($shiftState[$s->id]['state'] ?? null, in_array($s->employee_id, $onLeave, true)), 'replaced' => in_array($s->id, $replaced, true)])->values(),
                'now_wall' => $wall($wallNow()),
                'timezone' => $tz,
            ];
        }

        $flagged = TimeEntryPosition::query()->where('company_id', $companyId)->whereIn('zone_status', ['out_of_zone', 'no_position'])->whereDate('received_at', $today)
            ->get(['time_entry_id', 'zone_status'])->keyBy('time_entry_id');
        $flaggedEntries = $flagged->isEmpty() ? collect() : $scope(TimeEntry::query()->where('company_id', $companyId)->whereIn('id', $flagged->keys()))->get(['id', 'employee_id', 'clock_in']);

        $company = $request->attributes->get('company');
        $docs = $request->user()->hasCompanyPermission($company, 'documents.manage')
            ? DocumentRequest::query()->where('company_id', $companyId)->where('status', DocumentRequest::STATUS_SUBMITTED)->count() : null;
        $amendmentsToSign = $scope(EmploymentContractAmendment::query()->where('company_id', $companyId)->where('status', EmploymentContractAmendment::STATUS_TO_SIGN))->count();
        $payslips = PublishedPayslip::query()->where('company_id', $companyId)->where('created_at', '>=', $now->copy()->startOfMonth())->whereNull('revoked_at')->count();


        // ADR-892 — what needs watching (dated, from real records, inside the same set) and pending signatures
        $deadlines = collect()
            ->concat($scope(\App\Core\Workforce\EmploymentContract::query()->where('company_id', $companyId)->where('status', 'active')
                ->whereNotNull('end_date')->whereBetween('end_date', [$today, $now->copy()->addDays(30)->toDateString()]))->get(['employee_id', 'end_date'])
                ->map(fn ($c) => $person($c->employee_id, ['kind' => 'contract_end', 'date' => $c->end_date->toDateString()])))
            ->concat($scope(\App\Core\Workforce\EmploymentContract::query()->where('company_id', $companyId)->where('status', 'active')
                ->whereNotNull('probation_end_date')->whereBetween('probation_end_date', [$today, $now->copy()->addDays(14)->toDateString()]))->get(['employee_id', 'probation_end_date'])
                ->map(fn ($c) => $person($c->employee_id, ['kind' => 'probation_end', 'date' => $c->probation_end_date->toDateString()])))
            ->concat($scope(EmploymentContractAmendment::query()->where('company_id', $companyId)->whereIn('status', [EmploymentContractAmendment::STATUS_TO_SIGN, EmploymentContractAmendment::STATUS_SIGNED])
                ->whereBetween('effective_date', [$today, $now->copy()->addDays(14)->toDateString()]))->get(['employee_id', 'effective_date', 'status'])
                ->map(fn ($a) => $person($a->employee_id, ['kind' => 'amendment_effective', 'date' => $a->effective_date->toDateString(), 'signed' => $a->status === EmploymentContractAmendment::STATUS_SIGNED])))
            ->filter(fn ($d) => $d['name'] !== null)->sortBy('date')->values();
        $signatures = null;
        if ($request->user()->hasCompanyPermission($company, 'workforce_signature.view')) {
            $pending = \App\Modules\Workforce\Signature\ReadModels\SignatureReadModel::scopedQuery($request, $companyId)
                ->whereIn('status', [\App\Modules\Workforce\Signature\Models\SignatureRequest::STATUS_PENDING, \App\Modules\Workforce\Signature\Models\SignatureRequest::STATUS_PARTIALLY_SIGNED]);
            $signatures = ['pending' => (clone $pending)->count(), 'oldest' => (clone $pending)->min('created_at')];
        }

        return [
            'at' => $now->toIso8601String(),
            'filters' => [
                'department_id' => $departmentId, 'location_id' => $locationId,
                'departments' => \App\Core\Workforce\Department::query()->where('company_id', $companyId)->orderBy('name')->get(['id', 'name']),
                'locations' => \App\Core\Workforce\WorkLocation::query()->where('company_id', $companyId)->orderBy('name')->get(['id', 'name']),
            ],
            'expected' => $shifts->pluck('employee_id')->unique()->count(),
            'deadlines' => $deadlines->take(12)->all(),
            'signatures' => $signatures,
            'scope' => $all ? 'company' : 'team',
            'headcount' => $employees->count(),
            'present' => $present->map(fn ($t) => $person($t->employee_id, ['since' => $t->clock_in?->toIso8601String(), 'on_break' => $t->status === TimeEntry::STATUS_ON_BREAK, 'source' => $t->source]))->values(),
            'absent' => $fullLeaves->map(fn ($l) => $person($l->employee_id, ['type' => $l->leaveType?->name ?? $l->leaveType?->code, 'until' => $l->date_to?->toDateString()]))->values(),
            'partial_absent' => $partialLeaves->map(fn ($l) => $person($l->employee_id, ['type' => $l->leaveType?->name ?? $l->leaveType?->code,
                'from' => $l->date_from?->toDateString() === $today && $l->start_time ? substr((string) $l->start_time, 0, 5) : null,
                'to' => $l->date_to?->toDateString() === $today && $l->end_time ? substr((string) $l->end_time, 0, 5) : null,
                'present' => $present->contains('employee_id', $l->employee_id)]))->values(),
            'late' => $late->map(fn ($s) => $person($s->employee_id, ['shift_id' => $s->id, 'start' => $wall($s->start_at), 'minutes' => (int) ($shiftState[$s->id]['minutes_late'] ?? 0)]))->values(),
            'presumed_absence' => $presumed->map(fn ($s) => $person($s->employee_id, ['shift_id' => $s->id, 'start' => $wall($s->start_at), 'end' => $wall($s->end_at)]))->values(),
            // P0 présence — one state per person (server-side, the client never recomputes a state from the clock)
            'people_state' => collect($presence['employees'])->mapWithKeys(fn ($p) => [$p['employee_id'] => ['state' => $p['state'],
                'facts' => array_map(fn ($f) => ['type' => $f['type'], 'minutes' => $f['minutes'], 'shift_id' => $f['shift_id']], $p['facts']),
                'incident' => ($oi = $openIncidents->get($p['employee_id'])?->first()) ? ['id' => $oi->id, 'type' => $oi->type, 'status' => $oi->status, 'count' => $openIncidents->get($p['employee_id'])->count()] : null]])->all(),
            'open_incidents' => $openIncidents->flatten()->count(),
            'presence_counters' => $presence['counters'],
            'anomalies' => $stale->map(fn ($t) => $person($t->employee_id, ['kind' => 'open_punch', 'since' => $t->clock_in?->toIso8601String(), 'entry_id' => $t->id]))
                ->concat($flaggedEntries->map(fn ($t) => $person($t->employee_id, ['kind' => $flagged[$t->id]->zone_status, 'since' => $t->clock_in?->toIso8601String(), 'entry_id' => $t->id])))->values(),
            'today' => $shifts->map(fn ($s) => $person($s->employee_id, ['shift_id' => $s->id, 'start' => $wall($s->start_at), 'end' => $wall($s->end_at),
                'state' => self::legacyState($shiftState[$s->id]['state'] ?? null, in_array($s->employee_id, $onLeave, true)), 'presence' => $shiftState[$s->id]['state'] ?? null, 'replaced' => in_array($s->id, $replaced, true)]))->values(),
            'now_wall' => $wall($wallNow()),
            'timezone' => $tz,
            'documents_to_review' => $docs,
            'amendments_to_sign' => $amendmentsToSign,
            'payslips_this_month' => $payslips,
        ];
    }

    /** The day board's vocabulary (absent, present, late, done, upcoming) + the states it lacked, from the canonical state. */
    private static function legacyState(?string $state, bool $onLeave): string
    {
        if ($onLeave || $state === 'on_leave') {
            return 'absent';
        }

        return match ($state) {
            'present', 'on_break', 'open_punch' => 'present',
            'not_arrived' => 'late',
            'presumed_absence' => 'presumed_absence',
            'awaiting_arrival' => 'awaiting',
            'completed' => 'done',
            'no_obligation' => 'no_obligation',
            'outside_contract' => 'outside_contract',
            default => 'upcoming',
        };
    }
}
