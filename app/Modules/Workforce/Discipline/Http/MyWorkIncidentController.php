<?php

namespace App\Modules\Workforce\Discipline\Http;

use App\Core\Workforce\Employee;
use App\Modules\Workforce\Discipline\DisciplineFact;
use App\Modules\Workforce\Discipline\DisciplineFactRegistry;
use App\Modules\Workforce\Discipline\WorkIncident;
use App\Modules\Workforce\Discipline\WorkIncidentDocument;
use App\Modules\Workforce\Discipline\WorkIncidentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * ADR-962.79 (D4) — my professional incidents : told at once (owner's decision), I answer before the qualification.
 * Never the witnesses, the internal description, nor an employer piece not marked communicable.
 */
class MyWorkIncidentController
{
    public function __construct(private WorkIncidentService $service, private DisciplineFactRegistry $registry) {}

    public function index(Request $request): JsonResponse
    {
        $me = $this->me($request);
        $incidents = WorkIncident::query()->where('company_id', $me->company_id)->where('employee_id', $me->id)->orderByDesc('occurred_on')->orderByDesc('id')->limit(100)->get();
        $facts = ! DisciplineAccess::disciplineActive($request) ? collect() : DisciplineFact::query()->where('company_id', $me->company_id)->where('employee_id', $me->id)
            ->whereIn('state', [DisciplineFact::STATE_ELIGIBLE, DisciplineFact::STATE_RESERVED, DisciplineFact::STATE_SANCTIONED])->orderByDesc('occurred_on')->limit(100)->get();

        // ADR-962.82 — his convocations (recorded) and his NOTIFIED sanctions with the letter ; never drafts, approvals,
        // internal grounds. Showing them here is not a legal notification.
        $active = DisciplineAccess::disciplineActive($request);
        $convocations = ! $active ? collect() : \App\Modules\Workforce\Discipline\DisciplineCase::query()->where('company_id', $me->company_id)->where('employee_id', $me->id)
            ->whereNotNull('convocation_sent_on')->orderByDesc('convocation_sent_on')->limit(20)->get()
            ->map(fn ($c) => ['id' => $c->id, 'sent_on' => $c->convocation_sent_on->toDateString(), 'mode_label' => __('discipline.notification_mode.'.$c->convocation_mode),
                'interview_on' => $c->interview_on?->toDateString(), 'interview_held_on' => $c->interview_held_on?->toDateString(),
                'letter' => \App\Modules\Workforce\Discipline\DisciplineCaseDocument::query()->where('case_id', $c->id)->where('kind', 'convocation_letter')->exists()])->values();
        $sanctions = ! $active ? collect() : \App\Modules\Workforce\Discipline\DisciplineSanction::query()->where('company_id', $me->company_id)->where('employee_id', $me->id)
            ->whereNotNull('notified_on')->orderByDesc('notified_on')->limit(20)->get() // notified, or cancelled after it was notified ; never the internal category nor explanation
            ->map(fn ($s) => ['id' => $s->id, 'label' => $s->label, 'notified_on' => $s->notified_on->toDateString(), 'mode_label' => __('discipline.notification_mode.'.$s->notification_mode),
                'cancelled' => $s->status === \App\Modules\Workforce\Discipline\DisciplineSanction::STATUS_CANCELLED, 'cancelled_on' => $s->cancelled_at?->toDateString(),
                'letter_id' => \App\Modules\Workforce\Discipline\DisciplineCaseDocument::query()->where('case_id', $s->case_id)->where('kind', 'letter')->value('id'),
                'cancellation_letter_id' => \App\Modules\Workforce\Discipline\DisciplineCaseDocument::query()->where('case_id', $s->case_id)->where('kind', 'cancellation_letter')->value('id')])->values();

        return response()->json([
            // EMP-FIX-01 (Option A) — a former employee consults ; the client shows no action (the server refuses them)
            'read_only' => self::former($me),
            'convocations' => $convocations,
            'sanctions' => $sanctions,
            'incidents' => $incidents->map(fn ($i) => WorkIncidentController::present($i, false, true))->values(),
            'facts' => $facts->map(fn ($f) => ['id' => $f->id, 'nature_label' => WorkIncidentController::natureLabel($f->nature), 'occurred_on' => $f->occurred_on->toDateString(),
                'state' => $f->state, 'state_label' => __('discipline.fact_state.'.$f->state), 'contest' => ['status' => $f->contest_status, 'resolution' => $f->contest_resolution]])->values(),
        ]);
    }

    /** ADR-962.82 — the letter of a sanction NOTIFIED to me, nothing else (no proof, no draft). */
    public function sanctionLetter(Request $request, int $sanctionId)
    {
        abort_unless(DisciplineAccess::disciplineActive($request), 404);
        $me = $this->me($request);
        $s = \App\Modules\Workforce\Discipline\DisciplineSanction::query()->where('company_id', $me->company_id)->where('employee_id', $me->id)
            ->whereNotNull('notified_on')->findOrFail($sanctionId);
        $kind = $request->query('kind') === 'cancellation_letter' ? 'cancellation_letter' : 'letter'; // ADR-962.83 : the cancellation letter is communicable too
        $d = \App\Modules\Workforce\Discipline\DisciplineCaseDocument::query()->where('case_id', $s->case_id)->where('kind', $kind)->firstOrFail();

        return DisciplineSanctionController::file($d);
    }

    /** ADR-962.83 — the letter of MY convocation, nothing else. */
    public function convocationLetter(Request $request, int $caseId)
    {
        abort_unless(DisciplineAccess::disciplineActive($request), 404);
        $me = $this->me($request);
        $c = \App\Modules\Workforce\Discipline\DisciplineCase::query()->where('company_id', $me->company_id)->where('employee_id', $me->id)->whereNotNull('convocation_sent_on')->findOrFail($caseId);
        $d = \App\Modules\Workforce\Discipline\DisciplineCaseDocument::query()->where('case_id', $c->id)->where('kind', 'convocation_letter')->firstOrFail();

        return DisciplineSanctionController::file($d);
    }

    public function observe(Request $request, int $id): JsonResponse
    {
        $me = $this->me($request);
        abort_if(self::former($me), 403, __('discipline.mine_read_only'));
        $i = WorkIncident::query()->where('company_id', $me->company_id)->where('employee_id', $me->id)->findOrFail($id);
        $data = $request->validate(['text' => ['required', 'string', 'max:5000'], 'documents' => ['nullable', 'array', 'max:5'],
            'documents.*.file' => ['file', 'max:10240', 'mimes:pdf,jpg,jpeg,png']]);
        try {
            $this->service->observe($i, $request->user(), $data['text'], $data['documents'] ?? []);
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }

        return response()->json(['incident' => WorkIncidentController::present($i->fresh(), false, true)]);
    }

    public function document(Request $request, int $id, int $documentId)
    {
        $me = $this->me($request);
        $i = WorkIncident::query()->where('company_id', $me->company_id)->where('employee_id', $me->id)->findOrFail($id);
        $d = WorkIncidentDocument::query()->where('incident_id', $i->id)->where(fn ($q) => $q->where('side', 'employee')->orWhere('communicable', true))->findOrFail($documentId);

        return WorkIncidentController::documentResponse($d);
    }

    public function contest(Request $request, int $factId): JsonResponse
    {
        $me = $this->me($request);
        abort_if(self::former($me), 403, __('discipline.mine_read_only'));
        abort_unless(DisciplineAccess::disciplineActive($request), 404);
        $f = DisciplineFact::query()->where('company_id', $me->company_id)->where('employee_id', $me->id)->findOrFail($factId);
        $data = $request->validate(['reason' => ['required', 'string', 'max:2000']]);
        try {
            $f = $this->registry->contest($f, $request->user()->id, $data['reason']);
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }

        return response()->json(['fact' => ['id' => $f->id, 'contest' => ['status' => $f->contest_status]]]);
    }

    /**
     * EMP-FIX-01 (Option A) — a former employee (contract ended) whose access to the company is still authorised keeps a
     * READ-ONLY access to his own communicable items : no observation, no contest. Reads stay what they were (never the
     * witnesses, the internal description, a draft, an unnotified sanction nor a non-communicable piece). A revoked access
     * (no membership) never reaches this controller.
     */
    private static function former(Employee $me): bool
    {
        return $me->status === Employee::STATUS_TERMINATED;
    }

    private function me(Request $request): Employee
    {
        return Employee::withoutGlobalScopes()->where('company_id', $request->attributes->get('company_id'))->where('user_id', $request->user()->id)->firstOrFail();
    }
}
