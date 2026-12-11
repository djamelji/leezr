<?php

namespace App\Modules\Workforce\Acts;

use App\Core\Workforce\Employee;
use App\Modules\Workforce\Security\WorkforceAccess;
use App\Modules\Workforce\Time\Policies\TimePolicyResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Lot 1 (ADR-907) — acts / services : catalogue and dated rates (workforce.manage), acts of a person (perimeter),
 * my acts (self-service), decisions (approval permission, never oneself), exports split payroll / settlement.
 */
class ActController
{
    public function __construct(private readonly ActService $acts) {}

    public function catalogue(Request $request): JsonResponse
    {
        if (! \App\Core\System\SchemaGate::ready('acts')) {
            return response()->json(['schema_pending' => true, 'types' => [], 'rates' => [], 'presets' => [], 'currency' => null]);
        }
        $cid = (int) $request->attributes->get('company_id');
        $company = $request->attributes->get('company');

        return response()->json([
            'types' => ActType::withoutGlobalScopes()->where('company_id', $cid)->orderBy('name')->get(),
            'rates' => ActRate::withoutGlobalScopes()->where('company_id', $cid)->orderByDesc('effective_from')->get(),
            'presets' => array_values(array_filter(ActPresets::for($company?->jobdomain_key), fn ($p) => ! ActType::withoutGlobalScopes()->where('company_id', $cid)->where('key', $p['key'])->exists())),
            'currency' => \App\Core\Markets\MarketCurrency::ofCompany($cid),
        ]);
    }

    public function storeType(Request $request, ?int $id = null): JsonResponse
    {
        $d = $request->validate(['name' => 'required|string|max:120', 'unit' => 'nullable|string|max:40', 'description' => 'nullable|string|max:500',
            'is_active' => 'nullable|boolean', 'key' => 'nullable|string|max:40|regex:/^[a-z0-9_]+$/', 'preset' => 'nullable|boolean']);

        return $this->run(fn () => $this->acts->saveType((int) $request->attributes->get('company_id'), $id, $d), 'type', $id ? 200 : 201);
    }

    public function storeRate(Request $request): JsonResponse
    {
        $cid = (int) $request->attributes->get('company_id');
        $d = $request->validate(['act_type_id' => 'required|integer', 'scope' => 'required|in:company,job_role,employee', 'scope_id' => 'nullable|integer',
            'amount' => 'required|numeric|min:0|max:100000', 'currency' => 'nullable|string|size:3', 'effective_from' => 'required|date', 'reason' => 'nullable|string|max:500']);
        ActType::withoutGlobalScopes()->where('company_id', $cid)->where('id', $d['act_type_id'])->firstOrFail();
        match ($d['scope']) {
            'employee' => Employee::withoutGlobalScopes()->where('company_id', $cid)->where('id', (int) ($d['scope_id'] ?? 0))->firstOrFail(),
            'job_role' => \App\Core\Workforce\JobRole::withoutGlobalScopes()->where('company_id', $cid)->where('id', (int) ($d['scope_id'] ?? 0))->firstOrFail(),
            default => null,
        };

        return $this->run(fn () => $this->acts->saveRate($cid, $d, $request->user()), 'rate', 201);
    }

    public function forEmployee(Request $request, int $employeeId): JsonResponse
    {
        $e = $this->visible($request, $employeeId);
        $self = (int) $e->user_id === (int) $request->user()->id;
        [$from, $to] = $this->window($request);

        return response()->json($this->payload($e, $from, $to) + ['rights' => [
            'declare_for' => ! $self && WorkforceAccess::can($request, 'workforce.time_manage'),
            'decide' => ! $self && WorkforceAccess::canApproveTimesheet($request, $e->id),
            'rectify' => ! $self && WorkforceAccess::can($request, 'workforce.time_manage'),
            'set_status' => WorkforceAccess::can($request, 'workforce.manage'),
        ]]);
    }

    public function mine(Request $request): JsonResponse
    {
        $e = $this->me($request);
        [$from, $to] = $this->window($request);

        return response()->json($this->payload($e, $from, $to));
    }

    public function declareFor(Request $request, int $employeeId): JsonResponse
    {
        $e = $this->visible($request, $employeeId);
        abort_if((int) $e->user_id === (int) $request->user()->id, 403, __('acts.not_self'));

        return $this->declareFrom($request, $e);
    }

    public function declareMine(Request $request): JsonResponse
    {
        return $this->declareFrom($request, $this->me($request));
    }

    public function decide(Request $request, int $id): JsonResponse
    {
        $r = $this->record($request, $id);
        abort_unless(WorkforceAccess::canApproveTimesheet($request, (int) $r->employee_id), 403);
        $d = $request->validate(['approve' => 'required|boolean', 'reason' => 'nullable|string|max:500', 'version' => 'required|integer']);

        return $this->run(fn () => $this->acts->decide($r, $request->user(), (bool) $d['approve'], $d['reason'] ?? null, (int) $d['version']));
    }

    public function contest(Request $request, int $id): JsonResponse
    {
        $r = $this->record($request, $id, own: true);

        return $this->run(fn () => $this->acts->contest($r, $request->user(), (string) $request->validate(['reason' => 'required|string|min:3|max:500'])['reason']));
    }

    public function cancel(Request $request, int $id): JsonResponse
    {
        $r = $this->record($request, $id, own: null);
        $manager = WorkforceAccess::can($request, 'workforce.time_manage') && (int) Employee::withoutGlobalScopes()->where('id', $r->employee_id)->value('user_id') !== (int) $request->user()->id;

        return $this->run(fn () => $this->acts->cancel($r, $request->user(), $manager, $request->input('reason')));
    }

    public function rectify(Request $request, int $id): JsonResponse
    {
        $r = $this->record($request, $id);
        abort_unless(WorkforceAccess::can($request, 'workforce.time_manage'), 403);
        $d = $request->validate(['quantity' => 'required|numeric|min:0.01|max:10000', 'reason' => 'required|string|min:3|max:500']);

        return $this->run(fn () => $this->acts->rectify($r, $request->user(), (float) $d['quantity'], $d['reason']));
    }

    /** CSV of a period : `payroll` (salaried people, variables) or `settlement` (independents / contractors, to settle). */
    public function export(Request $request)
    {
        $d = $request->validate(['from' => 'required|date', 'to' => 'required|date|after_or_equal:from', 'kind' => 'required|in:payroll,settlement', 'format' => 'nullable|in:csv,json']);
        $rows = $this->acts->export((int) $request->attributes->get('company_id'), $d['from'], $d['to'], $d['kind'], WorkforceAccess::scopeIdsOrNull($request, 'employee'));
        app(\App\Core\Audit\AuditLogger::class)->logCompany((int) $request->attributes->get('company_id'), 'workforce.acts_exported', 'acts_export', $d['kind'], ['metadata' => ['from' => $d['from'], 'to' => $d['to'], 'rows' => count($rows)]]);
        if (($d['format'] ?? 'csv') === 'json') {
            return response()->json(['rows' => $rows, 'kind' => $d['kind']]);
        }
        $out = fopen('php://temp', 'r+');
        fputcsv($out, array_map(fn ($k) => __('acts.export_cols.'.$k), ['employee_number', 'name', 'status', 'date', 'act', 'act_name', 'quantity', 'unit_amount', 'total', 'currency', 'reference', 'record_id']), ';');
        foreach ($rows as $r) {
            fputcsv($out, \App\Core\Exports\CsvCell::row(array_values($r)), ';'); // ADR-964.5 : CSV formula injection guard
        }
        rewind($out);

        return response(stream_get_contents($out), 200, ['Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.($d['kind'] === 'payroll' ? 'variables-actes' : 'prestations-a-regler').'-'.$d['from'].'-'.$d['to'].'.csv"']);
    }

    /** Lot 1 — the person's STATUS (employee / independent / contractor) ; incompatibilities with the contract are said. */
    public function setStatus(Request $request, int $employeeId): JsonResponse
    {
        $e = $this->visible($request, $employeeId);
        $d = $request->validate(['worker_status' => 'required|in:employee,independent,contractor', 'reason' => 'nullable|string|max:500', 'confirm_incoherence' => 'nullable|boolean']);
        $this->acts->setStatus($e, $d['worker_status'], $d['reason'] ?? null, (bool) ($d['confirm_incoherence'] ?? false), $request->user()?->id);
        $e = $e->fresh();

        return response()->json(['worker_status' => $e->worker_status, 'effective_status' => $e->workerStatus(), 'warnings' => self::statusWarnings($e)]);
    }

    public static function statusWarnings(Employee $e): array
    {
        $c = $e->currentContract;
        $w = [];
        $status = $e->worker_status ?: 'employee';
        if ($status === 'employee' && $c?->contract_type === 'freelance') {
            $w[] = 'employee_with_freelance_contract';
        }
        if ($status !== 'employee' && $c && in_array($c->contract_type, ['cdi', 'cdd', 'alternance', 'stage'], true)) {
            $w[] = 'independent_with_employment_contract';
        }

        return $w;
    }

    // ── helpers ──
    private function payload(Employee $e, string $from, string $to): array
    {
        if (! \App\Core\System\SchemaGate::ready('acts')) { // migration pending : the panel says so, never a 500
            return ['schema_pending' => true, 'worker_status' => 'employee', 'status_warnings' => [], 'acts_tracked' => false, 'tracking' => 'clock', 'compensation_type' => null, 'from' => $from, 'to' => $to, 'types' => [], 'records' => [], 'summary' => ['by_type' => [], 'total_by_currency' => [], 'pending' => 0, 'contested' => 0, 'unpriced' => 0]];
        }
        $p = TimePolicyResolver::at($e);
        $plan = $e->currentContract ? \App\Core\Workforce\CompensationPlan::withoutGlobalScopes()->where('contract_id', $e->currentContract->id)->orderByDesc('effective_from')->first() : null;

        return [
            'worker_status' => $e->worker_status ?: 'employee', 'effective_status' => $e->workerStatus(), 'status_warnings' => self::statusWarnings($e), 'acts_tracked' => (bool) ($p['acts'] ?? false), 'tracking' => $p['tracking'] ?? 'clock',
            'compensation_type' => $plan?->compensation_type, 'from' => $from, 'to' => $to,
            'types' => ActType::withoutGlobalScopes()->where('company_id', $e->company_id)->where('is_active', true)->orderBy('name')->get(['id', 'key', 'name', 'unit'])
                ->map(fn ($t) => $t->toArray() + ['rate' => ($r = $this->acts->rateAt($e, $t->id, now()->toDateString())) ? ['amount_cents' => $r->amount_cents, 'currency' => $r->currency, 'scope' => $r->scope] : null])->values(),
            'records' => ActRecord::withoutGlobalScopes()->with('type:id,name,unit')->where('company_id', $e->company_id)->where('employee_id', $e->id)
                ->whereBetween('date', [$from, $to])->orderByDesc('date')->orderByDesc('id')->limit(200)->get(),
            'summary' => $this->acts->summary((int) $e->company_id, $e->id, $from, $to),
        ];
    }

    private function declareFrom(Request $request, Employee $e): JsonResponse
    {
        $d = $request->validate(['act_type_id' => 'required|integer', 'date' => 'required|date', 'quantity' => 'required|numeric|min:0.01|max:10000',
            'reference' => 'nullable|string|max:80', 'note' => 'nullable|string|max:500']);

        try {
            $r = $this->acts->declare($e, (int) $d['act_type_id'], $d['date'], (float) $d['quantity'], $d['reference'] ?? null, $d['note'] ?? null, $request->user());
        } catch (ActException $x) {
            return response()->json(['message' => $x->getMessage(), 'errors' => [$x->field => [$x->getMessage()]]], 422);
        }

        return response()->json(['record' => $r['record']->load('type:id,name,unit'), 'possible_duplicate' => $r['possible_duplicate']], 201);
    }

    private function run(\Closure $f, string $key = 'record', int $status = 200): JsonResponse
    {
        try {
            $out = $f();

            return response()->json([$key => $out instanceof ActRecord ? $out->load('type:id,name,unit') : $out], $status);
        } catch (ActException $x) {
            return response()->json(['message' => $x->getMessage(), 'errors' => [$x->field => [$x->getMessage()]]], $x->field === 'version' ? 409 : 422);
        }
    }

    private function window(Request $request): array
    {
        $from = $request->query('from') ?: now()->startOfMonth()->toDateString();
        $to = $request->query('to') ?: now()->endOfMonth()->toDateString();

        return [\Carbon\CarbonImmutable::parse($from)->toDateString(), \Carbon\CarbonImmutable::parse($to)->toDateString()];
    }

    private function visible(Request $request, int $employeeId): Employee
    {
        $e = Employee::withoutGlobalScopes()->where('company_id', $request->attributes->get('company_id'))->where('id', $employeeId)->firstOrFail();
        abort_unless(WorkforceAccess::hasViewAll($request, 'employee') || in_array($e->id, WorkforceAccess::visibleEmployeeIds($request, 'employee'), true), 404);

        return $e;
    }

    private function me(Request $request): Employee
    {
        return Employee::withoutGlobalScopes()->where('company_id', $request->attributes->get('company_id'))->where('user_id', $request->user()->id)->firstOrFail();
    }

    /** own = true : the record must be mine ; null : mine or within my perimeter ; false : within my perimeter. */
    private function record(Request $request, int $id, ?bool $own = false): ActRecord
    {
        $r = ActRecord::withoutGlobalScopes()->where('company_id', $request->attributes->get('company_id'))->findOrFail($id);
        $mine = (int) Employee::withoutGlobalScopes()->where('id', $r->employee_id)->value('user_id') === (int) $request->user()->id;
        if ($own === true) {
            abort_unless($mine, 404);
        } elseif (! ($own === null && $mine)) {
            $this->visible($request, (int) $r->employee_id);
        }

        return $r;
    }
}
