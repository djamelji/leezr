<?php

namespace App\Modules\Workforce\Signature\UseCases;

use App\Modules\Workforce\Signature\Models\SignatureEvent;
use App\Modules\Workforce\Signature\Models\SignatureRequest;
use App\Modules\Workforce\Signature\Models\SignatureSigner;
use App\Modules\Workforce\Signature\Services\SignatureEventRecorder;
use App\Modules\Workforce\Signature\Services\SignatureProviderCancellation;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * W-SIGNATURE-1 (ADR-651) — annulation d'une demande active (révoque tous les liens restants).
 *
 * DOC-SIGN-01 — THE single cancellation path of a signature request, whatever the surface (signature drawer, amendment,
 * draft contract, departure, termination) :
 *  - idempotent : a request already cancelled is returned as it is (no second event, no second audit line, first reason
 *    kept) — two tabs, a retried click, or the source cancelled after the request alone ;
 *  - a COMPLETED / declined / expired / failed request is never turned into a cancellation (evidence is preserved) :
 *    refused when asked explicitly, skipped by the source cascades ;
 *  - the actor may be the system (departure, termination : no human click) — recorded as such ;
 *  - the provider is told AFTER commit (SignatureProviderCancellation) : its state is pending → confirmed | failed,
 *    shown as such, never announced as done before the provider confirmed it.
 * Every state change emits the live event `signature.cancelled` (WorkforceLive observer) : open screens refresh.
 */
class CancelSignatureRequestUseCase
{
    public function __construct(
        private readonly SignatureEventRecorder $events,
        private readonly SignatureProviderCancellation $provider,
    ) {}

    public function execute(int $companyId, ?int $actorId, int $requestId, ?string $reason = null): SignatureRequest
    {
        return DB::transaction(function () use ($companyId, $actorId, $requestId, $reason) {
            \App\Modules\Workforce\Locking\WorkforceLockOrder::lockEmployeeOfRequest($requestId, $companyId); // r3 : employee → request
            $request = SignatureRequest::withoutGlobalScopes()
                ->where('company_id', $companyId)
                ->where('id', $requestId)
                ->lockForUpdate()
                ->firstOrFail();

            if ($request->status === SignatureRequest::STATUS_CANCELLED) {
                return $request->fresh('signers'); // idempotent
            }
            if (! $request->canTransitionTo(SignatureRequest::STATUS_CANCELLED)) {
                throw ValidationException::withMessages(['status' => 'This request can no longer be cancelled.']);
            }

            $this->cancelLocked($request, $actorId, $reason);

            return $request->fresh('signers');
        });
    }

    /**
     * Cascade from a SOURCE (generated document(s) and/or business subject) : every still-active request is cancelled,
     * terminal ones (completed, declined…) are left untouched. Returns the number of requests cancelled now.
     *
     * @param  int[]  $documentIds
     */
    public function cancelActiveFor(int $companyId, ?int $actorId, array $documentIds, ?string $subjectType, ?int $subjectId, string $reason): int
    {
        $bySubject = $subjectType !== null && $subjectId !== null;
        if ($documentIds === [] && ! $bySubject) {
            return 0;
        }

        return DB::transaction(function () use ($companyId, $actorId, $documentIds, $subjectType, $subjectId, $bySubject, $reason) {
            if ($bySubject) { // r3 : employee → requests (the exit / amendment callers already hold it)
                \App\Modules\Workforce\Locking\WorkforceLockOrder::lockEmployee($companyId, \App\Modules\Workforce\Locking\WorkforceLockOrder::employeeOfSubject($companyId, $subjectType, $subjectId));
            }
            $requests = SignatureRequest::withoutGlobalScopes()->where('company_id', $companyId)
                ->where(function ($q) use ($documentIds, $subjectType, $subjectId, $bySubject) {
                    if ($documentIds !== []) {
                        $q->whereIn('generated_document_id', $documentIds);
                    }
                    if ($bySubject) {
                        $q->orWhere(fn ($s) => $s->where('subject_type', $subjectType)->where('subject_id', $subjectId));
                    }
                })
                ->whereNotIn('status', SignatureRequest::TERMINAL_STATUSES)
                ->orderBy('id')->lockForUpdate()->get();

            $count = 0;
            foreach ($requests as $request) {
                if ($request->canTransitionTo(SignatureRequest::STATUS_CANCELLED)) {
                    $this->cancelLocked($request, $actorId, $reason);
                    $count++;
                }
            }

            return $count;
        });
    }

    /**
     * DOC-SIGN-01 (round 2) — LOCK ORDER. Every signature write records a live event (WorkforceLive observer →
     * LiveEvents::record), which locks the company's event sequence row until commit ; the signature paths therefore lock
     * « request → (contract → amendment) → sequence ». A transaction that cascades into signature cancellations AFTER
     * having recorded a live event (employee saved on a termination / departure, first contract of a departure closed…)
     * would take « sequence → request » : the inverse order, a deadlock with a concurrent signature write. Such a
     * transaction calls this FIRST (right after its employee row lock, before any write) : every still-active request that
     * the termination / departure / contract replacement may cancel is locked in id order up front ; the later locks in
     * the cascade only re-lock rows already held.
     *
     * Scope = the employee's contracts and amendments (as subject) and the documents generated for them.
     *
     * @return int[] ids of the locked requests
     */
    public function lockActiveForEmployee(int $companyId, int $employeeId): array
    {
        $contracts = \App\Core\Workforce\EmploymentContract::withoutGlobalScopes()->where('company_id', $companyId)->where('employee_id', $employeeId)->select('id');
        $amendments = \App\Core\Workforce\EmploymentContractAmendment::withoutGlobalScopes()->where('company_id', $companyId)->where('employee_id', $employeeId)->select('id');
        $documents = \App\Core\Documents\GeneratedDocument::withoutGlobalScopes()->where('company_id', $companyId)
            ->where(fn ($d) => $d->where(fn ($c) => $c->where('subject_type', 'contract')->whereIn('subject_id', $contracts))
                ->orWhere(fn ($a) => $a->where('subject_type', 'contract_amendment')->whereIn('subject_id', $amendments)))
            ->select('id');

        return SignatureRequest::withoutGlobalScopes()->where('company_id', $companyId)
            ->where(fn ($q) => $q->where(fn ($c) => $c->where('subject_type', 'contract')->whereIn('subject_id', $contracts))
                ->orWhere(fn ($a) => $a->where('subject_type', 'contract_amendment')->whereIn('subject_id', $amendments))
                ->orWhereIn('generated_document_id', $documents))
            ->whereNotIn('status', SignatureRequest::TERMINAL_STATUSES)
            ->orderBy('id')->lockForUpdate()->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    private function cancelLocked(SignatureRequest $request, ?int $actorId, ?string $reason): void
    {
        $actorType = $actorId !== null ? SignatureEvent::ACTOR_USER : SignatureEvent::ACTOR_SYSTEM;

        $request->transitionTo(SignatureRequest::STATUS_CANCELLED);
        $request->cancelled_at = now();
        $request->cancelled_reason = $reason;
        $this->provider->markPending($request);
        $request->save();

        $request->signers()
            ->whereNotIn('status', [SignatureSigner::STATUS_SIGNED, SignatureSigner::STATUS_DECLINED])
            ->whereNull('token_revoked_at')
            ->update(['token_revoked_at' => now()]);

        $this->events->record($request, SignatureEvent::TYPE_CANCELLED, [
            'actorType' => $actorType,
            'actorId' => $actorId,
            'payload' => ['reason' => $reason],
        ]);

        app(\App\Core\Audit\AuditLogger::class)->logCompany(
            $request->company_id, \App\Core\Audit\AuditAction::SIGNATURE_CANCELLED,
            'signature_request', (string) $request->id,
            ['actorId' => $actorId, 'actorType' => $actorType, 'metadata' => ['reason' => $reason, 'document_id' => $request->generated_document_id]],
        );

        $this->provider->dispatchAfterCommit($request);
    }
}
