<?php

namespace App\Modules\Workforce\UseCases;

use App\Core\Audit\AuditLogger;
use App\Core\Documents\GeneratedDocument;
use App\Core\Models\User;
use App\Core\Workforce\EmploymentContract;
use App\Modules\Workforce\Signature\UseCases\CancelSignatureRequestUseCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * ADR-773 — a DRAFT contract can be abandoned (`cancelled`) by an authorised person.
 *
 * A draft never took effect : it is neither « terminated » (that is the end of a contract in force)
 * nor activated just to be closed. Abandoning it is a minimal, additive, audited transition :
 *   draft → cancelled (terminal), `is_current` cleared.
 * Nothing is deleted : the contract stays in the history, its generated documents stay in the file,
 * and a signature still in progress on them is cancelled THROUGH the signature engine (traceable).
 * A contract in force is refused here — it follows the termination rules. Payroll is not touched :
 * it only reads contracts in force.
 */
class CancelDraftContractUseCase
{
    public function execute(EmploymentContract $contract, ?User $actor, string $reason): EmploymentContract
    {
        if (! $contract->canTransitionTo(EmploymentContract::STATUS_CANCELLED)) {
            throw ValidationException::withMessages([
                'contract' => ["Seul un contrat en brouillon peut être abandonné (statut actuel : « {$contract->status} »)."],
            ]);
        }

        return DB::transaction(function () use ($contract, $actor, $reason) {
            // DOC-SIGN-01 r3 — employee → requests → contracts → amendments before the contract is written
            \App\Modules\Workforce\Locking\WorkforceLockOrder::lockExitScope((int) $contract->company_id, (int) $contract->employee_id);
            $contract->transitionTo(EmploymentContract::STATUS_CANCELLED);
            $contract->is_current = false;
            $contract->save();

            // Signatures still in progress on the documents of this contract : cancelled by the engine's single path —
            // also when the system abandons the draft (departure, termination : no human actor) and for draft requests
            // (DOC-SIGN-01 : both used to be skipped, the request stayed signable).
            $documentIds = GeneratedDocument::withoutGlobalScopes()->where('company_id', $contract->company_id)
                ->where('subject_type', 'contract')->where('subject_id', $contract->id)->pluck('id');
            $cancelled = app(CancelSignatureRequestUseCase::class)->cancelActiveFor(
                (int) $contract->company_id, $actor?->id, $documentIds->map(fn ($id) => (int) $id)->all(), 'contract', (int) $contract->id, 'Contrat abandonné : '.$reason,
            );

            app(AuditLogger::class)->logCompany($contract->company_id, 'contract.cancelled', 'contract', (string) $contract->id, [
                'actorId' => $actor?->id, 'actorType' => $actor ? 'user' : 'system', 'severity' => 'warning',
                'metadata' => ['employee_id' => $contract->employee_id, 'reason' => $reason, 'signature_requests_cancelled' => $cancelled, 'documents' => $documentIds->all()],
            ]);

            return $contract;
        });
    }
}
