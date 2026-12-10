<?php

namespace App\Modules\Workforce\Discipline\Http;

use App\Core\Audit\AuditLogger;
use App\Core\Workforce\Employee;
use App\Modules\Workforce\Discipline\DisciplineFact;
use App\Modules\Workforce\Discipline\DisciplineFactRegistry;
use App\Modules\Workforce\Discipline\WorkIncident;
use App\Modules\Workforce\Discipline\WorkIncidentDocument;
use App\Modules\Workforce\Discipline\WorkIncidentEvent;
use App\Modules\Workforce\Discipline\WorkIncidentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

/** ADR-962.79 (D4) — professional incidents of a person (declarer / reviewer / disciplinary file). */
class WorkIncidentController
{
    public function __construct(private WorkIncidentService $service, private DisciplineFactRegistry $registry) {}

    public function index(Request $request): JsonResponse
    {
        $employeeId = (int) $request->validate(['employee_id' => ['required', 'integer']])['employee_id'];
        $this->employee($request, $employeeId);
        $full = DisciplineAccess::canView($request, $employeeId);
        abort_unless($full || DisciplineAccess::canDeclare($request, $employeeId), 403);
        $q = WorkIncident::query()->where('company_id', $request->attributes->get('company_id'))->where('employee_id', $employeeId)->orderByDesc('occurred_on')->orderByDesc('id');
        if (! $full) {
            $q->where('declared_by_user_id', $request->user()->id); // a declarer sees what HE declared, nothing else
        }
        $factsVisible = DisciplineAccess::canViewFacts($request, $employeeId); // ADR-962.80 — the Discipline module only
        $facts = $factsVisible ? DisciplineFact::query()->where('company_id', $request->attributes->get('company_id'))->where('employee_id', $employeeId)
            ->orderByDesc('occurred_on')->limit(300)->get() : collect();
        $market = DisciplineFactRegistry::marketKeyOf((int) $request->attributes->get('company_id'));

        $openCase = DisciplineAccess::canOpen($request, $employeeId);

        return response()->json([
            // ADR-962.81 — the company scale, for whoever may open a case (only measures enabled from the validated catalogue)
            'scale' => $openCase ? \App\Modules\Workforce\Discipline\DisciplineSanctions::scale($request->attributes->get('company')) : [],
            'incidents' => $q->limit(300)->get()->map(fn ($i) => self::present($i, false))->values(),
            'facts' => $facts->map(fn ($f) => self::presentFact($f, $market))->values(),
            'can' => ['declare' => DisciplineAccess::canDeclare($request, $employeeId), 'review' => DisciplineAccess::canReview($request, $employeeId), 'view' => $full,
                'facts' => $factsVisible, 'facts_review' => DisciplineAccess::canReviewFacts($request, $employeeId), 'open_case' => $openCase],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'employee_id' => ['required', 'integer'],
            'category' => ['required', Rule::in(WorkIncident::CATEGORIES)],
            'occurred_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'known_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'title' => ['required', 'string', 'max:160'],
            'description' => ['required', 'string', 'max:5000'],
            'employee_summary' => ['required', 'string', 'max:2000'],
            'witnesses' => ['nullable', 'array', 'max:10'],
            'witnesses.*' => ['string', 'max:160'],
            'documents' => ['nullable', 'array', 'max:5'],
            'documents.*.file' => ['file', 'max:10240', 'mimes:pdf,jpg,jpeg,png'],
            'documents.*.communicable' => ['nullable', 'boolean'],
        ]);
        $this->employee($request, (int) $data['employee_id']);
        abort_unless(DisciplineAccess::canDeclare($request, (int) $data['employee_id']), 403);
        $i = $this->service->declare($request->attributes->get('company'), $request->user(), $data, $data['documents'] ?? []);
        app(AuditLogger::class)->logCompany((int) $i->company_id, 'workforce.work_incident_declared', 'work_incident', (string) $i->id, ['metadata' => ['employee_id' => $i->employee_id, 'category' => $i->category]]);

        return response()->json(['incident' => self::present($i->fresh(), true)], 201);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $i = $this->visible($request, $id);

        return response()->json(['incident' => self::present($i, true, true)]);
    }

    public function qualify(Request $request, int $id): JsonResponse
    {
        $i = $this->incident($request, $id);
        abort_unless(DisciplineAccess::canReview($request, (int) $i->employee_id), 403);
        $data = $request->validate(['outcome' => ['required', Rule::in([WorkIncident::STATUS_ESTABLISHED, WorkIncident::STATUS_NO_ACTION])],
            'reason' => ['required', 'string', 'max:2000'], 'expected_version' => ['nullable', 'integer']]);
        $i = $this->domain(fn () => $this->service->qualify($i, $request->user(), $data['outcome'], $data['reason'], $data['expected_version'] ?? null));
        app(AuditLogger::class)->logCompany((int) $i->company_id, 'workforce.work_incident_qualified', 'work_incident', (string) $i->id, ['metadata' => ['outcome' => $i->status]]);

        return response()->json(['incident' => self::present($i->fresh(), true, true)]);
    }

    public function cancel(Request $request, int $id): JsonResponse
    {
        $i = $this->incident($request, $id);
        abort_unless(DisciplineAccess::canReview($request, (int) $i->employee_id), 403);
        $data = $request->validate(['reason' => ['required', 'string', 'max:2000'], 'expected_version' => ['nullable', 'integer']]);
        $i = $this->domain(fn () => $this->service->cancel($i, $request->user(), $data['reason'], $data['expected_version'] ?? null));
        app(AuditLogger::class)->logCompany((int) $i->company_id, 'workforce.work_incident_cancelled', 'work_incident', (string) $i->id, []);

        return response()->json(['incident' => self::present($i->fresh(), true, true)]);
    }

    public function document(Request $request, int $id, int $documentId)
    {
        $i = $this->visible($request, $id);
        $d = WorkIncidentDocument::query()->where('incident_id', $i->id)->findOrFail($documentId);
        app(AuditLogger::class)->logCompany((int) $i->company_id, 'workforce.work_incident_document_viewed', 'work_incident', (string) $i->id, ['metadata' => ['document_id' => $d->id]]);

        return self::documentResponse($d);
    }

    public function factKnownOn(Request $request, int $id): JsonResponse
    {
        $f = $this->fact($request, $id);
        $data = $request->validate(['known_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'], 'reason' => ['required', 'string', 'max:2000']]);
        try {
            $f = $this->registry->correctKnownOn($f, $data['known_on'], $data['reason'], $request->user()->id);
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }

        return response()->json(['fact' => self::presentFact($f, DisciplineFactRegistry::marketKeyOf((int) $f->company_id))]);
    }

    public function factConfirmKnownOn(Request $request, int $id): JsonResponse
    {
        $f = $this->fact($request, $id);
        $f = $this->registry->confirmKnownOn($f, $request->user()->id);

        return response()->json(['fact' => self::presentFact($f, DisciplineFactRegistry::marketKeyOf((int) $f->company_id))]);
    }

    public function factDismiss(Request $request, int $id): JsonResponse
    {
        $f = $this->fact($request, $id);
        $data = $request->validate(['reason' => ['required', 'string', 'max:2000']]);
        try {
            $f = $this->registry->dismiss($f, $request->user()->id, $data['reason']);
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }

        return response()->json(['fact' => self::presentFact($f, DisciplineFactRegistry::marketKeyOf((int) $f->company_id))]);
    }

    public function factResolveContest(Request $request, int $id): JsonResponse
    {
        $f = $this->fact($request, $id);
        $data = $request->validate(['upheld' => ['required', 'boolean'], 'resolution' => ['required', 'string', 'max:2000']]);
        $f = $this->domain(fn () => $this->registry->resolveContest($f, $request->user()->id, (bool) $data['upheld'], $data['resolution']));

        return response()->json(['fact' => self::presentFact($f, DisciplineFactRegistry::marketKeyOf((int) $f->company_id))]);
    }

    /** @param  bool  $internal  the reviewer / declarer view (description, witnesses) — never the employee's */
    public static function present(WorkIncident $i, bool $internal, bool $detail = false): array
    {
        $employee = Employee::withoutGlobalScopes()->where('company_id', $i->company_id)->find($i->employee_id);
        $out = ['id' => $i->id, 'employee' => ['id' => $i->employee_id, 'name' => $employee ? trim($employee->first_name.' '.$employee->last_name) : null],
            'category' => $i->category, 'category_label' => __('discipline.category.'.$i->category), 'occurred_on' => $i->occurred_on->toDateString(),
            'known_on' => $i->known_on->toDateString(), 'title' => $i->title, 'employee_summary' => $i->employee_summary, 'status' => $i->status,
            'status_label' => __('discipline.status.'.$i->status), 'qualified_at' => $i->qualified_at?->toIso8601String(), 'qualification_reason' => $i->qualification_reason,
            'lock_version' => (int) $i->lock_version, 'observations_count' => WorkIncidentEvent::query()->where('incident_id', $i->id)->where('event', 'observation')->count()];
        if ($internal) {
            $out += ['description' => $i->description, 'witnesses' => $i->witnesses ?? []];
        }
        if ($detail) {
            $out['documents'] = $i->documents()->get()->filter(fn ($d) => $internal || $d->side === 'employee' || $d->communicable)
                ->map(fn ($d) => ['id' => $d->id, 'name' => $d->name, 'size' => (int) $d->size, 'side' => $d->side, 'communicable' => (bool) $d->communicable])->values();
            $out['events'] = WorkIncidentEvent::query()->where('incident_id', $i->id)->orderBy('id')->get()
                ->filter(fn ($e) => $internal || in_array($e->event, ['declared', 'observation', 'qualified', 'cancelled'], true))
                ->map(fn ($e) => ['event' => $e->event, 'event_label' => __('discipline.event.'.$e->event), 'actor_kind' => $e->actor_kind, 'at' => $e->created_at?->toIso8601String(),
                    'text' => $e->event === 'observation' ? ($e->payload['text'] ?? null) : ($internal ? ($e->payload['reason'] ?? null) : ($e->event === 'qualified' ? ($e->payload['reason'] ?? null) : null))])->values();
        }

        return $out;
    }

    public static function presentFact(DisciplineFact $f, ?string $marketKey): array
    {
        return ['id' => $f->id, 'source_type' => $f->source_type, 'source_id' => $f->source_id, 'nature' => $f->nature, 'nature_label' => self::natureLabel($f->nature),
            'occurred_on' => $f->occurred_on->toDateString(), 'known_on' => $f->known_on->toDateString(), 'known_on_origin' => $f->known_on_origin,
            'state' => $f->state, 'state_label' => __('discipline.fact_state.'.$f->state), 'state_reason' => $f->state_reason,
            'contest' => ['status' => $f->contest_status, 'reason' => $f->contest_reason, 'resolution' => $f->contest_resolution, 'at' => $f->contested_at?->toIso8601String()],
            'regulatory' => DisciplineFactRegistry::regulatory($f, $marketKey), 'lock_version' => (int) $f->lock_version,
            // ADR-962.81 — the date of knowledge confirmed by a person ; why the fact may not found a case (null : it may)
            'known_on_confirmed' => $f->known_on_confirmed_at !== null, 'case_id' => $f->procedure_id,
            'opening_refusal' => DisciplineFactRegistry::openingRefusal($f, $marketKey)];
    }

    public static function natureLabel(string $nature): string
    {
        $parts = explode('.', $nature);

        return $parts[0] === 'presence'
            ? __('discipline.nature.presence', ['what' => __('presence.type.'.($parts[1] ?? ''))])
            : __('discipline.nature.work_incident', ['what' => __('discipline.category.'.($parts[1] ?? 'other'))]);
    }

    public static function documentResponse(WorkIncidentDocument $d)
    {
        abort_unless(Storage::disk('local')->exists($d->path), 404);

        return response()->file(Storage::disk('local')->path($d->path), ['Content-Type' => $d->mime ?: 'application/octet-stream',
            'Content-Disposition' => 'inline; filename="'.addslashes($d->name).'"', 'X-Content-Type-Options' => 'nosniff']);
    }

    private function visible(Request $request, int $id): WorkIncident
    {
        $i = $this->incident($request, $id);
        $ok = DisciplineAccess::canView($request, (int) $i->employee_id)
            || ((int) $i->declared_by_user_id === (int) $request->user()->id && DisciplineAccess::canDeclare($request, (int) $i->employee_id));
        abort_unless($ok, 404);

        return $i;
    }

    private function incident(Request $request, int $id): WorkIncident
    {
        return WorkIncident::query()->where('company_id', $request->attributes->get('company_id'))->findOrFail($id);
    }

    private function fact(Request $request, int $id): DisciplineFact
    {
        $f = DisciplineFact::query()->where('company_id', $request->attributes->get('company_id'))->findOrFail($id);
        abort_unless(DisciplineAccess::canReviewFacts($request, (int) $f->employee_id), 403);

        return $f;
    }

    private function employee(Request $request, int $id): Employee
    {
        return Employee::withoutGlobalScopes()->where('company_id', $request->attributes->get('company_id'))->findOrFail($id);
    }

    private function domain(callable $fn)
    {
        try {
            return $fn();
        } catch (\DomainException $e) {
            abort(response()->json(['message' => $e->getMessage()], 409));
        }
    }
}
