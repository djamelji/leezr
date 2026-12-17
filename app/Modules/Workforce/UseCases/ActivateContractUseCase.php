<?php

namespace App\Modules\Workforce\UseCases;

use App\Core\Audit\AuditLogger;
use App\Core\Workforce\EmploymentContract;
use Illuminate\Support\Facades\DB;

/**
 * LOT G (ANO-016) — activating a contract enforces the single-active / single-current invariants.
 * Activating a contract supersedes (terminates) any OTHER active contract of the same employee —
 * the succession case (e.g. activating a CDI ends the preceding CDD) — and makes the activated
 * contract the sole `is_current` one. This closes the previously observed bug where two contracts
 * could both be `status=active` with `is_current` decoupled from `status`.
 *
 * NOTE: genuine period overlap between active contracts is already prevented at creation
 * (CreateContractUseCase), so superseding here only ever resolves a non-overlapping succession.
 */
class ActivateContractUseCase
{
    public function execute(EmploymentContract $contract, ?\App\Core\Models\User $actor = null): EmploymentContract
    {
        if (! $contract->canTransitionTo(EmploymentContract::STATUS_ACTIVE)) {
            throw new \DomainException(__('contracts.cannot_activate'));
        }

        $activated = DB::transaction(function () use ($contract, $actor) {
            // DOC-SIGN-01 (round 2) — signatures the replacement may cancel are locked first (request → contract → sequence)
            \App\Modules\Workforce\Locking\WorkforceLockOrder::lockExitScope((int) $contract->company_id, (int) $contract->employee_id); // r3 : employee → requests → contracts → amendments

            // Supersede any other active contract (invariant: at most one active per employee).
            $superseded = EmploymentContract::where('employee_id', $contract->employee_id)
                ->where('id', '!=', $contract->id)
                ->where('status', EmploymentContract::STATUS_ACTIVE)
                ->get();

            foreach ($superseded as $prev) {
                $prev->transitionTo(EmploymentContract::STATUS_TERMINATED);
                $prev->is_current = false;
                $prev->save();
                app(\App\Modules\Workforce\Contract\Amendments\AmendmentService::class)->cancelOpenForContract($prev, 'Contrat remplacé', $actor); // ADR-867 ; the person who activated (DOC-SIGN-01 r2)

                app(AuditLogger::class)->logCompany(
                    companyId: $prev->company_id,
                    action: 'contract.superseded',
                    targetType: 'employment_contract',
                    targetId: (string) $prev->id,
                    options: [
                        'metadata' => [
                            'category' => 'workforce.contract',
                            'superseded_by' => $contract->id,
                        ],
                    ],
                );
            }

            // Demote any other current flag (invariant: at most one is_current per employee).
            EmploymentContract::where('employee_id', $contract->employee_id)
                ->where('id', '!=', $contract->id)
                ->where('is_current', true)
                ->update(['is_current' => false]);

            $contract->transitionTo(EmploymentContract::STATUS_ACTIVE);
            $contract->is_current = true;
            $contract->save();

            app(AuditLogger::class)->logCompany(
                companyId: $contract->company_id,
                action: 'contract.activated',
                targetType: 'employment_contract',
                targetId: (string) $contract->id,
                options: ['metadata' => ['category' => 'workforce.contract']],
            );

            return $contract->fresh();
        });

        // ADR-910 R5 (GA-18) — no credit at hiring any more : the running month is a PROJECTION (shown « being acquired »
        // by the balances), credited once over by the monthly run (prorata of the hiring day, same idempotent key)

        return $activated;
    }
}
