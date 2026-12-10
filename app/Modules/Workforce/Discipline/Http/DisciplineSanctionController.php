<?php

namespace App\Modules\Workforce\Discipline\Http;

use App\Core\Audit\AuditLogger;
use App\Modules\Workforce\Discipline\DisciplineCase;
use App\Modules\Workforce\Discipline\DisciplineDecisionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** ADR-962.82 (D5b1) — decision (four eyes), pronouncement, notification, receipt and the pieces of a case. */
class DisciplineSanctionController
{
    use ResolvesDisciplineCase;

    public function __construct(private DisciplineDecisionService $decisions) {}

    public function decide(Request $request, int $id): JsonResponse
    {
        $c = $this->decided($request, $id);
        $data = $request->validate(['sanction' => ['required', 'string', 'max:50'], 'decision_text' => ['required', 'string', 'max:5000'], 'expected_version' => ['nullable', 'integer']]);
        $c = $this->domain(fn () => $this->decisions->draft($c, $request->attributes->get('company'), $data['sanction'], $data['decision_text'], $request->user()->id, $data['expected_version'] ?? null));

        return $this->after($c, 'workforce.discipline_decision_drafted');
    }

    public function approve(Request $request, int $id): JsonResponse
    {
        $c = $this->decided($request, $id);
        $data = $request->validate(['decision_version' => ['required', 'integer']]);
        $c = $this->domain(fn () => $this->decisions->approve($c, $request->attributes->get('company'), $request->user()->id, (int) $data['decision_version']));

        return $this->after($c, 'workforce.discipline_decision_approved');
    }

    public function pronounce(Request $request, int $id): JsonResponse
    {
        $c = $this->decided($request, $id);
        $together = $c->path === 'simplified'; // the simplified path : pronounced and notified together
        abort_if($together && ! DisciplineAccess::canNotify($request, (int) $c->employee_id), 403);
        $data = $request->validate(['pronounced_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:today']] + ($together ? [
            'mode' => ['required', Rule::in(DisciplineCase::CONVOCATION_MODES)], 'sent_on' => ['required', 'date_format:Y-m-d'],
            'letter' => ['required_without:prepared_letter_id', 'file', 'max:10240', 'mimes:pdf'], 'prepared_letter_id' => ['nullable', 'integer'], 'send_proof' => ['nullable', 'file', 'max:10240', 'mimes:pdf,jpg,jpeg,png'],
        ] : []));
        $notification = $together ? ['mode' => $data['mode'], 'sent_on' => $data['sent_on'], 'letter' => $request->file('letter'), 'send_proof' => $request->file('send_proof'),
            'prepared_letter_id' => isset($data['prepared_letter_id']) ? (int) $data['prepared_letter_id'] : null] : null;
        $this->domain(fn () => $this->decisions->pronounce($c, $request->attributes->get('company'), $data['pronounced_on'], $request->user()->id, $notification));

        return $this->after($c->fresh(), 'workforce.discipline_sanction_pronounced');
    }

    public function notify(Request $request, int $id): JsonResponse
    {
        $c = $this->case($request, $id);
        abort_unless(DisciplineAccess::canNotify($request, (int) $c->employee_id), 403);
        $s = \App\Modules\Workforce\Discipline\DisciplineSanction::query()->where('case_id', $c->id)->firstOrFail();
        $data = $request->validate(['mode' => ['required', Rule::in(DisciplineCase::CONVOCATION_MODES)], 'sent_on' => ['required', 'date_format:Y-m-d'],
            'letter' => ['required_without:prepared_letter_id', 'file', 'max:10240', 'mimes:pdf'], 'prepared_letter_id' => ['nullable', 'integer'], 'send_proof' => ['nullable', 'file', 'max:10240', 'mimes:pdf,jpg,jpeg,png']]);
        $this->domain(fn () => $this->decisions->notify($s, $request->attributes->get('company'), $data['mode'], $data['sent_on'],
            ['letter' => $request->file('letter'), 'send_proof' => $request->file('send_proof')], $request->user()->id, isset($data['prepared_letter_id']) ? (int) $data['prepared_letter_id'] : null));

        return $this->after($c->fresh(), 'workforce.discipline_sanction_notified');
    }

    public function receipt(Request $request, int $id): JsonResponse
    {
        $c = $this->case($request, $id);
        abort_unless(DisciplineAccess::canNotify($request, (int) $c->employee_id), 403);
        $s = \App\Modules\Workforce\Discipline\DisciplineSanction::query()->where('case_id', $c->id)->firstOrFail();
        $data = $request->validate(['received_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'], 'proof' => ['nullable', 'file', 'max:10240', 'mimes:pdf,jpg,jpeg,png']]);
        $this->domain(fn () => $this->decisions->receipt($s, $data['received_on'], $request->file('proof'), $request->user()->id));

        return $this->after($c->fresh(), 'workforce.discipline_receipt_recorded');
    }

    /** ADR-962.83 — cancel a pronounced or notified sanction : closed category + explanation, optional cancellation letter. */
    public function cancel(Request $request, int $id): JsonResponse
    {
        $c = $this->decided($request, $id);
        $s = \App\Modules\Workforce\Discipline\DisciplineSanction::query()->where('case_id', $c->id)->firstOrFail();
        $data = $request->validate(['category' => ['required', Rule::in(\App\Modules\Workforce\Discipline\DisciplineSanction::CANCEL_CATEGORIES)],
            'explanation' => ['required', 'string', 'max:5000'], 'letter' => ['nullable', 'file', 'max:10240', 'mimes:pdf'], 'expected_version' => ['nullable', 'integer'], 'prepared_letter_id' => ['nullable', 'integer']]);
        $this->domain(fn () => app(\App\Modules\Workforce\Discipline\DisciplineSanctionCancellation::class)->cancel($s, $request->attributes->get('company'), $data['category'],
            $data['explanation'], $request->file('letter'), $request->user()->id, isset($data['expected_version']) ? (int) $data['expected_version'] : null,
            isset($data['prepared_letter_id']) ? (int) $data['prepared_letter_id'] : null));

        return $this->after($c->fresh(), 'workforce.discipline_sanction_cancelled');
    }

    /** ADR-962.83 — preview a disciplinary letter (same rendering as the generated PDF ; nothing recorded). */
    public function letterPreview(Request $request, int $id): JsonResponse
    {
        [$c, $purpose, $input] = $this->letterInput($request, $id);
        $html = $this->domain(fn () => app(\App\Modules\Workforce\Discipline\DisciplineLetterService::class)->preview($c, $request->attributes->get('company'), $purpose, $input));

        return response()->json(['html' => $html]);
    }

    /** ADR-962.83 — generate the letter : a frozen PDF from the template version, fingerprinted, a piece of the case. */
    public function letterPrepare(Request $request, int $id): JsonResponse
    {
        [$c, $purpose, $input] = $this->letterInput($request, $id);
        $this->domain(fn () => app(\App\Modules\Workforce\Discipline\DisciplineLetterService::class)->prepare($c, $request->attributes->get('company'), $purpose, $input, $request->user()->id));

        return $this->after($c->fresh(), 'workforce.discipline_letter_prepared');
    }

    /** @return array{0: DisciplineCase, 1: string, 2: array<string, string>} */
    private function letterInput(Request $request, int $id): array
    {
        $data = $request->validate(['purpose' => ['required', Rule::in(\App\Modules\Workforce\Discipline\DisciplineLetterService::PURPOSES)],
            'place' => ['nullable', 'string', 'max:120'], 'signatory_name' => ['nullable', 'string', 'max:120'], 'signatory_title' => ['nullable', 'string', 'max:120'],
            'interview_on' => ['nullable', 'date_format:Y-m-d'], 'interview_time' => ['nullable', 'string', 'max:20'], 'interview_place' => ['nullable', 'string', 'max:300'],
            'motivation' => ['nullable', 'string', 'max:5000']]);
        $c = $this->case($request, $id);
        $allowed = $data['purpose'] === 'convocation' ? DisciplineAccess::canOpen($request, (int) $c->employee_id) : DisciplineAccess::canDecide($request, (int) $c->employee_id);
        abort_unless($allowed, 403);

        return [$c, $data['purpose'], collect($data)->except('purpose')->all()];
    }

    public function document(Request $request, int $id, int $documentId)
    {
        $c = $this->case($request, $id);
        $d = \App\Modules\Workforce\Discipline\DisciplineCaseDocument::query()->where('case_id', $c->id)->findOrFail($documentId);
        app(AuditLogger::class)->logCompany((int) $c->company_id, 'workforce.discipline_document_viewed', 'discipline_case', (string) $c->id, ['metadata' => ['document_id' => $d->id]]);

        return self::file($d);
    }

    public static function file(\App\Modules\Workforce\Discipline\DisciplineCaseDocument $d)
    {
        abort_unless(\Illuminate\Support\Facades\Storage::disk('local')->exists($d->path), 404);

        return response()->file(\Illuminate\Support\Facades\Storage::disk('local')->path($d->path), ['Content-Type' => $d->mime ?: 'application/octet-stream',
            'Content-Disposition' => 'inline; filename="'.addslashes($d->name).'"', 'X-Content-Type-Options' => 'nosniff']);
    }

    private function decided(Request $request, int $id): DisciplineCase
    {
        $c = $this->case($request, $id);
        abort_unless(DisciplineAccess::canDecide($request, (int) $c->employee_id), 403);

        return $c;
    }

}
