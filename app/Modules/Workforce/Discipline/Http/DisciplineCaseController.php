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
    use ResolvesDisciplineCase;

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
            ->map(fn ($c) => DisciplineCasePresenter::present($c, false))->values()]);
    }

    /** ADR-962.83 — the « to handle » queue (operational alerts, never one's own file). */
    public function queue(Request $request): JsonResponse
    {
        $self = \App\Modules\Workforce\Security\WorkforceAccess::requesterEmployee($request)?->id;
        $today = now()->toDateString(); // the application clock, as the checks before pronouncing (no company time zone exists)

        return response()->json(['items' => app(\App\Modules\Workforce\Discipline\DisciplineQueue::class)->for($request->attributes->get('company'), $today, $self),
            'thresholds' => ['days' => \App\Modules\Workforce\Discipline\DisciplineQueue::THRESHOLD_DAYS, 'receipt_days' => \App\Modules\Workforce\Discipline\DisciplineQueue::RECEIPT_DAYS]]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $c = $this->case($request, $id);

        $e = (int) $c->employee_id;

        return response()->json(['case' => DisciplineCasePresenter::present($c, true), 'can' => ['conduct' => DisciplineAccess::canOpen($request, $e),
            'decide' => DisciplineAccess::canDecide($request, $e), 'notify' => DisciplineAccess::canNotify($request, $e), 'me' => $request->user()->id]]);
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

        return response()->json(['case' => DisciplineCasePresenter::present($c->fresh(), true)], 201);
    }

    public function convoke(Request $request, int $id): JsonResponse
    {
        $c = $this->conducted($request, $id);
        $data = $request->validate(['sent_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'], 'mode' => ['required', Rule::in(DisciplineCase::CONVOCATION_MODES)],
            'interview_on' => ['required', 'date_format:Y-m-d'], 'expected_version' => ['nullable', 'integer'], 'prepared_letter_id' => ['nullable', 'integer']]);
        $c = $this->domain(fn () => $this->service->convoke($c, $data['sent_on'], $data['mode'], $data['interview_on'], $request->user()->id, $data['expected_version'] ?? null,
            isset($data['prepared_letter_id']) ? (int) $data['prepared_letter_id'] : null));

        return $this->after($c, 'workforce.discipline_case_convoked');
    }

    /** ADR-962.83 — remove one fact from a draft case, motivated. */
    public function removeFact(Request $request, int $id): JsonResponse
    {
        $c = $this->conducted($request, $id);
        $data = $request->validate(['fact_id' => ['required', 'integer'], 'reason' => ['required', 'string', 'max:2000'], 'expected_version' => ['nullable', 'integer']]);
        $c = $this->domain(fn () => $this->service->removeFact($c, (int) $data['fact_id'], $data['reason'], $request->user()->id, $data['expected_version'] ?? null));

        return $this->after($c, 'workforce.discipline_case_fact_removed');
    }

    public function interview(Request $request, int $id): JsonResponse
    {
        $c = $this->conducted($request, $id);
        $data = $request->validate(['held_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'], 'report' => ['required', 'string', 'max:5000'], 'expected_version' => ['nullable', 'integer']]);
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

}
