<?php

namespace App\Modules\Workforce\Discipline\Http;

use App\Core\Audit\AuditLogger;
use App\Core\Workforce\Employee;
use App\Modules\Workforce\Discipline\DisciplineCase;
use App\Modules\Workforce\Discipline\DisciplineCaseEvent;
use App\Modules\Workforce\Discipline\DisciplineCaseService;
use App\Modules\Workforce\Discipline\DisciplineFact;
use App\Modules\Workforce\Discipline\DisciplineFactRegistry;
use App\Modules\Workforce\Discipline\DisciplineSanctions;
use App\Modules\Workforce\Discipline\DisciplineSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * ADR-962.81 (D5a) — disciplinary cases (preparation only : nothing pronounced) and the Discipline module settings
 * (the company scale confirmed from the VALIDATED Market catalogue ; advanced : four-eyes validation).
 */
class DisciplineCaseController
{
    public function __construct(private DisciplineCaseService $service) {}

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['employee_id' => ['nullable', 'integer'], 'status' => ['nullable', Rule::in(['open', 'closed', 'all'])]]);
        $q = DisciplineCase::query()->where('company_id', $request->attributes->get('company_id'))->orderByDesc('id');
        if (! empty($data['employee_id'])) {
            $q->where('employee_id', (int) $data['employee_id']);
        }
        match ($data['status'] ?? 'open') {
            'open' => $q->whereIn('status', DisciplineCase::OPEN),
            'closed' => $q->whereNotIn('status', DisciplineCase::OPEN),
            default => null,
        };
        $self = \App\Modules\Workforce\Security\WorkforceAccess::requesterEmployee($request)?->id;

        return response()->json(['cases' => $q->limit(300)->get()->reject(fn ($c) => (int) $c->employee_id === $self) // never one's own
            ->map(fn ($c) => $this->present($c, false))->values()]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $c = $this->case($request, $id);

        return response()->json(['case' => $this->present($c, true), 'can' => ['conduct' => DisciplineAccess::canOpen($request, (int) $c->employee_id)]]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'employee_id' => ['required', 'integer'],
            'fact_ids' => ['required', 'array', 'min:1', 'max:50'],
            'fact_ids.*' => ['integer'],
            'path' => ['required', Rule::in(DisciplineCase::PATHS)],
            'planned_sanction' => ['nullable', 'string', 'max:50'],
            'summary' => ['required', 'string', 'max:5000'],
        ]);
        Employee::withoutGlobalScopes()->where('company_id', $request->attributes->get('company_id'))->findOrFail((int) $data['employee_id']);
        abort_unless(DisciplineAccess::canOpen($request, (int) $data['employee_id']), 403);
        $c = $this->domain(fn () => $this->service->open($request->attributes->get('company'), (int) $data['employee_id'], $data['fact_ids'], $data['path'],
            $data['planned_sanction'] ?? null, $data['summary'], $request->user()->id));
        app(AuditLogger::class)->logCompany((int) $c->company_id, 'workforce.discipline_case_opened', 'discipline_case', (string) $c->id, ['metadata' => ['employee_id' => $c->employee_id, 'facts' => count($data['fact_ids'])]]);

        return response()->json(['case' => $this->present($c->fresh(), true)], 201);
    }

    public function convoke(Request $request, int $id): JsonResponse
    {
        $c = $this->conducted($request, $id);
        $data = $request->validate(['sent_on' => ['required', 'date', 'before_or_equal:today'], 'mode' => ['required', Rule::in(DisciplineCase::CONVOCATION_MODES)],
            'interview_on' => ['required', 'date'], 'expected_version' => ['nullable', 'integer']]);
        $c = $this->domain(fn () => $this->service->convoke($c, $data['sent_on'], $data['mode'], $data['interview_on'], $request->user()->id, $data['expected_version'] ?? null));

        return $this->after($c, 'workforce.discipline_case_convoked');
    }

    public function interview(Request $request, int $id): JsonResponse
    {
        $c = $this->conducted($request, $id);
        $data = $request->validate(['held_on' => ['required', 'date', 'before_or_equal:today'], 'report' => ['required', 'string', 'max:5000'], 'expected_version' => ['nullable', 'integer']]);
        $c = $this->domain(fn () => $this->service->recordInterview($c, $data['held_on'], $data['report'], $request->user()->id, $data['expected_version'] ?? null));

        return $this->after($c, 'workforce.discipline_case_interview_held');
    }

    public function abandon(Request $request, int $id): JsonResponse
    {
        $c = $this->conducted($request, $id);
        $data = $request->validate(['reason' => ['required', 'string', 'max:2000'], 'expected_version' => ['nullable', 'integer']]);
        $c = $this->domain(fn () => $this->service->abandon($c, $data['reason'], $request->user()->id, $data['expected_version'] ?? null));

        return $this->after($c, 'workforce.discipline_case_abandoned');
    }

    public function close(Request $request, int $id): JsonResponse
    {
        $c = $this->conducted($request, $id);
        $data = $request->validate(['reason' => ['required', 'string', 'max:2000'], 'expected_version' => ['nullable', 'integer']]);
        $c = $this->domain(fn () => $this->service->closeWithoutSanction($c, $data['reason'], $request->user()->id, $data['expected_version'] ?? null));

        return $this->after($c, 'workforce.discipline_case_closed');
    }

    public function settings(Request $request): JsonResponse
    {
        abort_unless(DisciplineAccess::canSettings($request), 403);
        $company = $request->attributes->get('company');
        $s = DisciplineSettings::query()->where('company_id', $company->id)->first();
        $catalog = DisciplineSanctions::catalog($company->market_key);
        $scale = collect($s?->scale ?? [])->keyBy('code');

        return response()->json([
            'catalog' => $catalog ? ['version_id' => $catalog['version_id'], 'sanctions' => collect($catalog['sanctions'])->map(fn ($e) => $e + [
                'label' => $scale[$e['code']]['label'] ?? $e['name'], 'enabled' => (bool) ($scale[$e['code']]['enabled'] ?? false)])->values()] : null,
            'confirmed' => $s?->scale_confirmed_at ? ['at' => $s->scale_confirmed_at->toIso8601String(), 'catalog_version_id' => $s->scale_catalog_version_id,
                'outdated' => $catalog && (int) $s->scale_catalog_version_id !== $catalog['version_id']] : null,
            'four_eyes' => (bool) ($s?->four_eyes ?? false),
            'lock_version' => (int) ($s?->lock_version ?? 0),
        ]);
    }

    public function saveSettings(Request $request): JsonResponse
    {
        abort_unless(DisciplineAccess::canSettings($request), 403);
        $company = $request->attributes->get('company');
        $data = $request->validate([
            'scale' => ['required', 'array', 'max:30'],
            'scale.*.code' => ['required', 'string', 'max:50'],
            'scale.*.label' => ['nullable', 'string', 'max:100'],
            'scale.*.enabled' => ['required', 'boolean'],
            'four_eyes' => ['required', 'boolean'],
        ]);
        $s = app(\App\Modules\Workforce\Discipline\DisciplineSettingsService::class)->confirm($company, $data['scale'], (bool) $data['four_eyes'], $request->user()->id);
        $scale = collect($s->scale);
        app(AuditLogger::class)->logCompany((int) $company->id, 'workforce.discipline_settings_saved', 'discipline_settings', (string) $s->id,
            ['metadata' => ['enabled' => $scale->where('enabled', true)->pluck('code')->values(), 'catalog_version_id' => $s->scale_catalog_version_id, 'four_eyes' => (bool) $data['four_eyes']]]);

        return $this->settings($request);
    }

    private function present(DisciplineCase $c, bool $detail): array
    {
        $e = Employee::withoutGlobalScopes()->where('company_id', $c->company_id)->find($c->employee_id);
        $company = \App\Core\Models\Company::find($c->company_id);
        $planned = $c->planned_sanction ? collect(DisciplineSanctions::scale($company))->firstWhere('code', $c->planned_sanction) : null;
        $out = ['id' => $c->id, 'employee' => ['id' => $c->employee_id, 'name' => $e ? trim($e->first_name.' '.$e->last_name) : null],
            'status' => $c->status, 'status_label' => __('discipline.case_status.'.$c->status), 'path' => $c->path, 'path_label' => __('discipline.case_path.'.$c->path),
            'planned_sanction' => $c->planned_sanction, 'planned_label' => $planned['label'] ?? $c->planned_sanction,
            'opened_at' => $c->created_at?->toIso8601String(), 'convocation_sent_on' => $c->convocation_sent_on?->toDateString(),
            'interview_on' => $c->interview_on?->toDateString(), 'interview_held_on' => $c->interview_held_on?->toDateString(), 'lock_version' => (int) $c->lock_version];
        if ($detail) {
            $market = $company?->market_key;
            // facts it holds now, or held (released / dismissed with this case's reason)
            $factIds = collect(DisciplineCaseEvent::query()->where('case_id', $c->id)->where('event', 'opened')->value('payload')['facts'] ?? []);
            $out += ['summary' => $c->summary, 'convocation_mode' => $c->convocation_mode, 'interview_report' => $c->interview_report,
                'close_reason' => $c->close_reason, 'closed_at' => $c->closed_at?->toIso8601String(),
                'facts' => DisciplineFact::query()->where('company_id', $c->company_id)->whereIn('id', $factIds)->orderBy('occurred_on')->get()
                    ->map(fn ($f) => WorkIncidentController::presentFact($f, $market))->values(),
                'events' => DisciplineCaseEvent::query()->where('case_id', $c->id)->orderBy('id')->get()->map(fn ($ev) => ['event' => $ev->event,
                    'event_label' => __('discipline.case_event.'.$ev->event), 'at' => $ev->created_at?->toIso8601String(), 'reason' => $ev->payload['reason'] ?? null])->values(),
                'regulatory_available' => DisciplineSanctions::catalog($market) !== null];
        }

        return $out;
    }

    private function after(DisciplineCase $c, string $action): JsonResponse
    {
        app(AuditLogger::class)->logCompany((int) $c->company_id, $action, 'discipline_case', (string) $c->id, []);

        return response()->json(['case' => $this->present($c->fresh(), true)]);
    }

    private function case(Request $request, int $id): DisciplineCase
    {
        $c = DisciplineCase::query()->where('company_id', $request->attributes->get('company_id'))->findOrFail($id);
        abort_unless(DisciplineAccess::canOpen($request, (int) $c->employee_id) || DisciplineAccess::canViewFacts($request, (int) $c->employee_id), 404);

        return $c;
    }

    private function conducted(Request $request, int $id): DisciplineCase
    {
        $c = $this->case($request, $id);
        abort_unless(DisciplineAccess::canOpen($request, (int) $c->employee_id), 403);

        return $c;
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
