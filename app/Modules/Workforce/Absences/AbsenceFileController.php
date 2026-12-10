<?php

namespace App\Modules\Workforce\Absences;

use App\Core\Workforce\Employee;
use App\Core\Workforce\LeaveRequest;
use App\Core\Workforce\LeaveType;
use App\Modules\Workforce\Security\WorkforceAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Finalisation 2 (ADR-908) — the absence FILE : read (the person, or a leave reader within the perimeter), documents
 * (upload by the person or HR ; CONTENT readable by the person and HR only), review (HR), extra document request and
 * authorization (leave approval within the perimeter), extension, stoppage / AT-MP file (HR), « my absences ».
 */
class AbsenceFileController
{
    public function __construct(private readonly AbsenceFileService $files) {}

    public function show(Request $request, int $leaveId): JsonResponse
    {
        [$l, $own] = $this->leave($request, $leaveId);

        return response()->json($this->present($request, $l, $own));
    }

    public function mine(Request $request): JsonResponse
    {
        $e = WorkforceAccess::requesterEmployee($request) ?? abort(404);
        $rows = LeaveRequest::withoutGlobalScopes()->with('leaveType')->where('company_id', $e->company_id)->where('employee_id', $e->id)
            ->whereNotIn('status', ['cancelled'])->orderByDesc('date_from')->limit(60)->get();

        return response()->json(['absences' => $rows->map(fn ($l) => $this->summary($l))->values(),
            'expected' => $rows->whereIn('justification_status', ['expected', 'late', 'refused'])->count()]);
    }

    public function upload(Request $request, int $leaveId): JsonResponse
    {
        [$l, $own] = $this->leave($request, $leaveId);
        abort_unless($own || WorkforceAccess::can($request, 'workforce.leave_manage'), 403);
        $d = $request->validate(['file' => 'required|file|max:10240|mimetypes:'.implode(',', AbsenceJustificationService::MIMES), 'kind' => 'nullable|in:initial,replacement,complement', 'comment' => 'nullable|string|max:500']);

        try {
            $doc = $this->files->attach($l, $request->file('file'), $request->user(), $d['kind'] ?? 'initial', $d['comment'] ?? null);
        } catch (\DomainException $x) {
            return response()->json(['message' => $x->getMessage()], 422);
        }

        return response()->json(['document' => $doc, 'file' => $this->present($request, $l->fresh(), $own)], 201);
    }

    public function document(Request $request, int $leaveId, int $docId)
    {
        [$l] = $this->leave($request, $leaveId);
        abort_unless(AbsenceFileService::canReadDocuments($request->attributes->get('company'), $request->user(), $l), 403);
        $doc = AbsenceDocument::withoutGlobalScopes()->where('company_id', $l->company_id)->where('leave_request_id', $l->id)->where('id', $docId)->firstOrFail();
        abort_unless(\Illuminate\Support\Facades\Storage::disk('local')->exists($doc->path), 404);
        $this->files->event($l, 'document_viewed', $request->user(), null, ['document_id' => $doc->id], false);

        return response()->file(\Illuminate\Support\Facades\Storage::disk('local')->path($doc->path), ['Content-Type' => $doc->mime, 'Content-Disposition' => 'inline; filename="'.addslashes($doc->name).'"']);
    }

    public function review(Request $request, int $leaveId, int $docId): JsonResponse
    {
        [$l] = $this->leave($request, $leaveId);
        abort_unless(WorkforceAccess::can($request, 'workforce.leave_manage'), 403);
        $doc = AbsenceDocument::withoutGlobalScopes()->where('company_id', $l->company_id)->where('leave_request_id', $l->id)->where('id', $docId)->firstOrFail();
        $d = $request->validate(['accept' => 'required|boolean', 'reason' => 'nullable|string|max:500']);

        return $this->run(fn () => $this->files->review($doc, $request->user(), (bool) $d['accept'], $d['reason'] ?? null), $request);
    }

    public function requestDocument(Request $request, int $leaveId): JsonResponse
    {
        [$l] = $this->leave($request, $leaveId);
        $this->assertApprover($request, $l);
        $d = $request->validate(['reason' => 'required|string|min:3|max:500', 'delay_hours' => 'nullable|integer|min:1|max:2160']);

        return $this->run(fn () => $this->files->requestDocument($l, $request->user(), $d['reason'], $d['delay_hours'] ?? null), $request);
    }

    public function authorization(Request $request, int $leaveId): JsonResponse
    {
        [$l] = $this->leave($request, $leaveId);
        $this->assertApprover($request, $l);
        $d = $request->validate(['status' => 'required|in:authorized,unauthorized,to_review', 'reason' => 'required|string|min:3|max:500']);

        return $this->run(fn () => $this->files->setAuthorization($l, $request->user(), $d['status'], $d['reason']), $request);
    }

    public function extend(Request $request, int $leaveId): JsonResponse
    {
        [$l, $own] = $this->leave($request, $leaveId);
        if (! $own) {
            $this->assertApprover($request, $l);
        }
        $d = $request->validate(['date_to' => 'required|date_format:Y-m-d', 'reason' => 'required|string|min:3|max:500']);

        try {
            $n = $this->files->extend($l, $request->user(), $d['date_to'], $d['reason'], ! $own);
        } catch (\DomainException $x) {
            return response()->json(['message' => $x->getMessage(), 'errors' => ['date_to' => [$x->getMessage()]]], 422);
        }

        return response()->json(['extension' => $this->summary($n->load('leaveType'))], 201);
    }

    public function stoppage(Request $request, int $leaveId): JsonResponse
    {
        [$l] = $this->leave($request, $leaveId);
        abort_unless(WorkforceAccess::can($request, 'workforce.leave_manage'), 403);
        $d = $request->validate(['return_date' => 'nullable|date', 'accident_date' => 'nullable|date', 'accident_time' => 'nullable|string|max:5', 'accident_place' => 'nullable|string|max:200',
            'circumstances' => 'nullable|string|max:1000', 'witness' => 'nullable|string|max:200', 'employer_informed_at' => 'nullable|date', 'formalities' => 'nullable|array']);

        return $this->run(fn () => $this->files->updateStoppage($l, $request->user(), $d), $request);
    }

    // ── helpers ──
    private function run(\Closure $f, Request $request): JsonResponse
    {
        try {
            $l = $f();
        } catch (\DomainException $x) {
            return response()->json(['message' => $x->getMessage()], 422);
        }
        $own = (int) Employee::withoutGlobalScopes()->where('company_id', $l->company_id)->where('id', $l->employee_id)->value('user_id') === (int) $request->user()->id;

        return response()->json($this->present($request, $l->fresh(), $own));
    }

    private function assertApprover(Request $request, LeaveRequest $l): void
    {
        $self = WorkforceAccess::requesterEmployee($request);
        abort_if($self && (int) $self->id === (int) $l->employee_id, 403, __('absences.not_self'));
        abort_unless(WorkforceAccess::can($request, 'workforce.leave_approve') && WorkforceAccess::canViewEmployeeData($request, (int) $l->employee_id, 'leave'), 403);
    }

    /** @return array{0: LeaveRequest, 1: bool} */
    private function leave(Request $request, int $id): array
    {
        abort_unless(\App\Core\System\SchemaGate::ready('absences'), 404);
        $l = LeaveRequest::withoutGlobalScopes()->with('leaveType')->where('company_id', $request->attributes->get('company_id'))->where('id', $id)->firstOrFail();
        $own = (int) Employee::withoutGlobalScopes()->where('company_id', $l->company_id)->where('id', $l->employee_id)->value('user_id') === (int) $request->user()->id;
        abort_unless($own || WorkforceAccess::canViewEmployeeData($request, (int) $l->employee_id, 'leave'), 404);

        return [$l, $own];
    }

    private function summary(LeaveRequest $l): array
    {
        $p = $l->leaveType ? $this->files->policy($l->leaveType) : null;

        return ['id' => $l->id, 'type' => $l->leaveType?->name, 'category' => $p['category'] ?? null, 'date_from' => $l->date_from?->toDateString(), 'date_to' => $l->date_to?->toDateString(),
            'start_time' => $l->start_time ? substr((string) $l->start_time, 0, 5) : null, 'end_time' => $l->end_time ? substr((string) $l->end_time, 0, 5) : null,
            'status' => $l->status, 'authorization' => $l->authorization_status, 'justification' => $l->justification_status,
            'due' => $l->justification_due_at?->toIso8601String(), 'late' => $l->justification_late_at !== null, 'extends' => $l->extends_leave_request_id, 'extendable' => (bool) ($p['extendable'] ?? false)];
    }

    private function present(Request $request, LeaveRequest $l, bool $own): array
    {
        $company = $request->attributes->get('company');
        $read = AbsenceFileService::canReadDocuments($company, $request->user(), $l);
        $p = $l->leaveType ? $this->files->policy($l->leaveType) : null;
        $docs = AbsenceDocument::withoutGlobalScopes()->where('company_id', $l->company_id)->where('leave_request_id', $l->id)->orderBy('id')->get()
            ->map(fn ($d) => ['id' => $d->id, 'kind' => $d->kind, 'name' => $read ? $d->name : null, 'review_status' => $d->review_status, 'review_reason' => $d->review_reason,
                'reviewed_at' => $d->reviewed_at?->toIso8601String(), 'created_at' => $d->created_at?->toIso8601String(), 'comment' => $read ? $d->comment : null, 'readable' => $read]);
        $events = AbsenceEvent::withoutGlobalScopes()->where('company_id', $l->company_id)->where('leave_request_id', $l->id)
            ->when($own && ! WorkforceAccess::can($request, 'workforce.leave_manage'), fn ($q) => $q->where('visible_to_employee', true))->orderBy('id')->get(['event', 'actor_kind', 'payload', 'created_at']);
        $category = $p['category'] ?? null;
        $isApprover = ! $own && WorkforceAccess::can($request, 'workforce.leave_approve');

        return ['file' => $this->summary($l), 'policy' => $p, 'documents' => $docs, 'events' => $events,
            'scanner_ready' => ! (\App\Core\Documents\Scanning\FileScannerManager::driver() instanceof \App\Core\Documents\Scanning\UnavailableScanner), // ADR-910 R3 (GA-11)
            'stoppage' => \App\Modules\Workforce\Absences\AbsenceCategory::isStoppageValue($category) && ($own || WorkforceAccess::can($request, 'workforce.leave_manage'))
                ? ['data' => $l->stoppage ?? [], 'formalities' => AbsenceFileService::formalities($category), 'deadlines' => $this->files->formalityDeadlines($l, $category)] : null,
            'rights' => ['upload' => $own || WorkforceAccess::can($request, 'workforce.leave_manage'), 'review' => WorkforceAccess::can($request, 'workforce.leave_manage'),
                'request_document' => $isApprover, 'authorize' => $isApprover, 'extend' => ($own || $isApprover) && ($p['extendable'] ?? false),
                'stoppage' => WorkforceAccess::can($request, 'workforce.leave_manage') && \App\Modules\Workforce\Absences\AbsenceCategory::isStoppageValue($category), 'read_documents' => $read]];
    }
}
