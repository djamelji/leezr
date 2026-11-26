<?php

namespace App\Modules\Workforce\Time\Policies;

use App\Core\Audit\AuditLogger;
use App\Core\Workforce\DayDeclaration;
use App\Core\Workforce\Employee;
use App\Core\Workforce\JobRole;
use App\Core\Workforce\TimeEntryPosition;
use App\Core\Workforce\TimePolicy;
use App\Core\Workforce\TimePolicyAssignment;
use App\Core\Workforce\WorkLocation;
use App\Modules\Workforce\Security\WorkforceAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/** ADR-870 — time-tracking policies (settings), effective policy, mode B declarations, positions, site QR codes. */
class TimePolicyController extends Controller
{
    public function __construct(private readonly TimePolicyService $policies, private readonly DayDeclarationService $days) {}

    // ── settings (workforce.view to read, workforce.manage to write) ─────────────

    public function index(Request $request): JsonResponse
    {
        $company = $request->attributes->get('company');
        $policies = TimePolicy::withoutGlobalScopes()->where('company_id', $company->id)->orderByDesc('is_default')->orderBy('name')->get();
        $today = now()->toDateString();
        $assignments = TimePolicyAssignment::withoutGlobalScopes()->where('company_id', $company->id)->whereIn('scope', ['job_role', 'employee', 'work_model'])
            ->where(fn ($q) => $q->whereNull('effective_to')->orWhereDate('effective_to', '>=', $today))->orderBy('effective_from')->get();
        $roles = JobRole::withoutGlobalScopes()->where('company_id', $company->id)->orderBy('title')->get(['id', 'title']);
        $roleCounts = Employee::withoutGlobalScopes()->where('company_id', $company->id)->where('status', 'active')->whereNotNull('job_role_id')
            ->selectRaw('job_role_id, count(*) as n')->groupBy('job_role_id')->pluck('n', 'job_role_id');
        $empNames = Employee::withoutGlobalScopes()->where('company_id', $company->id)->whereIn('id', $assignments->where('scope', 'employee')->pluck('scope_id'))
            ->get(['id', 'first_name', 'last_name'])->mapWithKeys(fn ($e) => [$e->id => trim($e->first_name.' '.$e->last_name)]);

        return response()->json([
            'policies' => $policies->map(fn ($p) => $this->presentPolicy($p))->values(),
            'positions' => $roles->map(fn ($r) => ['id' => $r->id, 'title' => $r->title, 'employees' => (int) ($roleCounts[$r->id] ?? 0),
                'assignments' => $assignments->where('scope', 'job_role')->where('scope_id', $r->id)->map(fn ($a) => $this->presentAssignment($a))->values()])->values(),
            // C2.3 — a policy per contract regime (dated) ; null until the C2.3 schema is migrated
            'regimes' => \App\Core\System\SchemaGate::ready('tracking_modes') ? collect(\App\Core\Workforce\EmploymentContract::WORK_MODELS)->map(fn ($k) => ['key' => $k,
                'assignments' => $assignments->where('scope', 'work_model')->where('scope_key', $k)->map(fn ($a) => $this->presentAssignment($a))->values()])->values() : null,
            'exceptions' => $assignments->where('scope', 'employee')->map(fn ($a) => $this->presentAssignment($a) + ['employee' => ['id' => $a->scope_id, 'name' => $empNames[$a->scope_id] ?? null]])->values(),
            'substitutes' => TimePolicyResolver::substitutesFor($company),
            'channels' => collect(TimePolicy::CHANNELS)->map(fn ($c) => ['key' => $c, 'available' => ! in_array($c, TimePolicyResolver::PROVIDER_CHANNELS, true) || TimePolicyResolver::providerConfigured($c)])->values(),
            'retention_days' => TimePolicyResolver::marketRules((string) $company->market_key, $today)['geo_retention_days'],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $p = $this->policies->upsert($request->attributes->get('company'), $request->user(), $this->input($request));

        return response()->json(['policy' => $this->presentPolicy($p)], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $company = $request->attributes->get('company');
        $policy = TimePolicy::withoutGlobalScopes()->where('company_id', $company->id)->where('id', $id)->firstOrFail();
        $p = $this->policies->upsert($company, $request->user(), $this->input($request), $policy, $request->has('expected_version') ? (int) $request->input('expected_version') : null);

        return response()->json(['policy' => $this->presentPolicy($p)]);
    }

    public function makeDefault(Request $request, int $id): JsonResponse
    {
        $company = $request->attributes->get('company');
        $policy = TimePolicy::withoutGlobalScopes()->where('company_id', $company->id)->where('id', $id)->firstOrFail();
        $this->policies->makeDefault($company, $policy);

        return response()->json(['ok' => true]);
    }

    public function assign(Request $request): JsonResponse
    {
        $company = $request->attributes->get('company');
        $d = $request->validate(['scope' => 'required|in:job_role,employee,work_model', 'scope_id' => 'required_unless:scope,work_model|nullable|integer',
            'scope_key' => 'required_if:scope,work_model|nullable|string|max:40', 'policy_id' => 'nullable|integer',
            'effective_from' => 'required|date', 'reason' => 'nullable|string|max:300']);
        $policy = isset($d['policy_id']) ? TimePolicy::withoutGlobalScopes()->where('company_id', $company->id)->where('id', $d['policy_id'])->firstOrFail() : null;
        try { // C2.3 — scope work_model : a policy per contract regime (dated)
            $a = $this->policies->assign($company, $request->user(), $d['scope'], isset($d['scope_id']) ? (int) $d['scope_id'] : null, $policy, $d['effective_from'], $d['reason'] ?? null, $d['scope_key'] ?? null);
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['assignment' => $a ? $this->presentAssignment($a) : null], $a ? 201 : 200);
    }

    /** Effective policy of one employee (fiche, cockpit) — within the reader's employee perimeter. */
    public function effective(Request $request, int $employeeId): JsonResponse
    {
        $companyId = (int) $request->attributes->get('company_id');
        $e = Employee::withoutGlobalScopes()->where('company_id', $companyId)->where('id', $employeeId)->firstOrFail();
        abort_unless(WorkforceAccess::hasViewAll($request, 'employee') || in_array($e->id, WorkforceAccess::visibleEmployeeIds($request, 'employee'), true), 404);

        $day = (string) ($request->query('date') ?: now()->toDateString());

        return response()->json(['policy' => TimePolicyResolver::at($e, $request->query('date')),
            'presence' => \App\Modules\Workforce\Presence\PresenceRules::for($e, \Carbon\CarbonImmutable::parse($day)->toDateString())]); // ADR-903 : effective presence rules + origin
    }

    // ── self-service ─────────────────────────────────────────────────────────

    public function mine(Request $request): JsonResponse
    {
        $me = $this->me($request);
        $p = TimePolicyResolver::at($me);
        $days = DayDeclaration::withoutGlobalScopes()->where('company_id', $me->company_id)->where('employee_id', $me->id)
            ->whereDate('date', '>=', now()->subDays(14)->toDateString())->orderByDesc('date')->get();

        return response()->json(['policy' => $p, 'declarations' => $days->map(fn ($d) => $this->presentDay($d))->values()]);
    }

    public function declare(Request $request): JsonResponse
    {
        $me = $this->me($request);
        $d = $request->validate(['date' => 'required|date', 'kind' => 'required|string', 'note' => 'nullable|string|max:300',
            'start_time' => 'nullable|string|max:5', 'end_time' => 'nullable|string|max:5', 'break_minutes' => 'nullable|integer|min:0|max:720']); // C2.3 : declared hours
        try {
            return response()->json(['declaration' => $this->presentDay($this->days->declare($me, $d['date'], $d['kind'], $d['note'] ?? null,
                array_intersect_key($d, array_flip(['start_time', 'end_time', 'break_minutes']))))], 201);
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    // ── management: declarations, positions, site QR ─────────────────────────

    public function decideDay(Request $request, int $id): JsonResponse
    {
        $companyId = (int) $request->attributes->get('company_id');
        $d = DayDeclaration::withoutGlobalScopes()->where('company_id', $companyId)->where('id', $id)->firstOrFail();
        $company = $request->attributes->get('company');
        $companyWide = $request->user()->hasCompanyPermission($company, 'workforce.timesheet_approve');
        abort_unless($companyWide || $request->user()->hasCompanyPermission($company, 'workforce.timesheet_approve_team'), 403);
        abort_unless(($companyWide && WorkforceAccess::hasViewAll($request, 'time')) || in_array((int) $d->employee_id, WorkforceAccess::visibleEmployeeIds($request, 'employee'), true), 404);
        abort_if((int) $d->employee_id === (int) Employee::withoutGlobalScopes()->where('company_id', $companyId)->where('user_id', $request->user()->id)->value('id'), 403);
        $v = $request->validate(['approve' => 'required|boolean', 'expected_version' => 'required|integer', 'reason' => 'nullable|string|max:300']);
        try {
            return response()->json(['declaration' => $this->presentDay($this->days->decide($d, $request->user(), (bool) $v['approve'], (int) $v['expected_version'], $v['reason'] ?? null))]);
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    /** Coordinates of a punch: dedicated right + perimeter, every consultation logged. Others only see the verdict. */
    public function position(Request $request, int $entryId): JsonResponse
    {
        $companyId = (int) $request->attributes->get('company_id');
        $rows = TimeEntryPosition::withoutGlobalScopes()->where('company_id', $companyId)->where('time_entry_id', $entryId)->orderBy('id')->get();
        abort_if($rows->isEmpty(), 404);
        $employeeId = (int) \App\Core\Workforce\TimeEntry::withoutGlobalScopes()->where('company_id', $companyId)->where('id', $entryId)->value('employee_id');
        abort_unless(WorkforceAccess::hasViewAll($request, 'time') || in_array($employeeId, WorkforceAccess::visibleEmployeeIds($request, 'employee'), true), 404);
        app(AuditLogger::class)->logCompany($companyId, 'workforce.time_position.viewed', 'time_entry', (string) $entryId, ['metadata' => ['category' => 'workforce.time']]);

        return response()->json(['positions' => $rows->map(fn ($p) => ['event' => $p->event, 'zone_status' => $p->zone_status, 'latitude' => $p->latitude, 'longitude' => $p->longitude,
            'accuracy_m' => $p->accuracy_m, 'work_location_id' => $p->work_location_id, 'received_at' => $p->received_at?->toIso8601String(), 'purge_after' => $p->purge_after?->toDateString()])->values()]);
    }

    /** (Re)generate the printed QR of a site: a new secret invalidates the previous poster. */
    public function siteQr(Request $request, int $locationId): JsonResponse
    {
        $companyId = (int) $request->attributes->get('company_id');
        $site = WorkLocation::withoutGlobalScopes()->where('company_id', $companyId)->where('id', $locationId)->firstOrFail();
        $token = app(SelfClockService::class)->regenerateSiteQr($site);
        app(AuditLogger::class)->logCompany($companyId, 'workforce.site_qr.generated', 'work_location', (string) $site->id, []);

        return response()->json(['token' => $token, 'url' => rtrim(config('app.url'), '/').'/company/workforce/me?site='.$token]);
    }

    // ── helpers ──────────────────────────────────────────────────────────────

    private function input(Request $request): array
    {
        return $request->validate(['name' => 'required|string|max:100', 'mode' => 'required|in:A,B,C,D', 'substitution' => 'nullable|string|max:40', 'acts_tracking' => 'nullable|boolean',
            'half_day_allowed' => 'nullable|boolean', 'validation' => 'nullable|in:auto,manager,hr', 'channels' => 'nullable|array', 'channels.*' => 'string',
            'geolocation' => 'nullable|in:off,conditional,required', 'geo_justification' => 'nullable|string|max:1000', 'geo_radius_m' => 'nullable|integer|min:50|max:5000',
            'correction_delay_days' => 'nullable|integer|min:0|max:62', 'as_default' => 'nullable|boolean',
            // ADR-903 — presence rules (null key = inherited : company rule, Market, product default)
            'presence_rules' => 'nullable|array',
            'presence_rules.arrival_tolerance_minutes' => 'nullable|integer|min:0|max:120',
            'presence_rules.departure_tolerance_minutes' => 'nullable|integer|min:0|max:120',
            'presence_rules.employee_reminder_after_minutes' => 'nullable|integer|min:0|max:240',
            'presence_rules.manager_alert_after_minutes' => 'nullable|integer|min:0|max:480',
            'presence_rules.escalation_after_minutes' => 'nullable|integer|min:0|max:720',
            'presence_rules.missing_clock_out_after_minutes' => 'nullable|integer|min:0|max:720',
            'presence_rules.employee_reminder_enabled' => 'nullable|boolean',
            'presence_rules.flag_unplanned_work' => 'nullable|boolean']);
    }

    private function me(Request $request): Employee
    {
        return Employee::withoutGlobalScopes()->where('company_id', $request->attributes->get('company_id'))->where('user_id', $request->user()->id)->firstOrFail();
    }

    private function presentPolicy(TimePolicy $p): array
    {
        return $p->only(['id', 'name', 'is_default', 'mode', 'substitution', 'half_day_allowed', 'validation', 'channels', 'geolocation', 'geo_justification', 'geo_radius_m', 'correction_delay_days', 'presence_rules']) + ['version' => (int) $p->lock_version];
    }

    private function presentAssignment(TimePolicyAssignment $a): array
    {
        return ['id' => $a->id, 'scope' => $a->scope, 'scope_id' => $a->scope_id, 'scope_key' => $a->scope_key ?? null, 'policy_id' => $a->policy_id, 'from' => $a->effective_from?->toDateString(), 'to' => $a->effective_to?->toDateString(), 'reason' => $a->reason];
    }

    public function presentDay(DayDeclaration $d): array
    {
        return ['id' => $d->id, 'date' => $d->date?->toDateString(), 'kind' => $d->kind, 'note' => $d->note, 'status' => $d->status, 'days' => $d->days(), 'version' => (int) $d->lock_version, 'decision_reason' => $d->decision_reason,
            // C2.3 — declared hours (hourly contract) / counting, and who declared when it was not the employee
            'start_time' => $d->start_time ? substr((string) $d->start_time, 0, 5) : null, 'end_time' => $d->end_time ? substr((string) $d->end_time, 0, 5) : null,
            'break_minutes' => $d->break_minutes, 'worked_minutes' => $d->worked_minutes, 'counting' => $d->counting, 'declared_by' => $d->declared_by];
    }
}
