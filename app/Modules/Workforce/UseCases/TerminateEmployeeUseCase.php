<?php

namespace App\Modules\Workforce\UseCases;

use App\Core\Audit\AuditLogger;
use App\Core\Workforce\Employee;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class TerminateEmployeeUseCase
{
    public function execute(Employee $employee, string $reason, ?Carbon $terminationDate = null, array $notice = []): Employee
    {
        $terminationDate ??= now();
        // ADR-928 — the notice : a resignation / dismissal ending before notified date + notice needs an explicit decision
        $n = \App\Modules\Workforce\Compliance\NoticeControl::assess($employee, (string) ($notice['end_kind'] ?? 'other'), $notice['notified_at'] ?? null, $terminationDate->toDateString());
        if ($n['shortened'] && ! in_array($notice['notice_decision'] ?? null, \App\Modules\Workforce\Compliance\NoticeControl::DECISIONS, true)) {
            throw \Illuminate\Validation\ValidationException::withMessages(['termination_date' => [__('contracts.notice_shortened', ['date' => $n['required_end']])]]);
        }

        // ADR-772 : les refus métier sont des erreurs explicites (422), plus des exceptions non gérées (500).
        if (! $employee->canTransitionTo(Employee::STATUS_TERMINATED)) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'status' => ["La fin de collaboration ne peut pas être enregistrée pour un collaborateur au statut « {$employee->status} »."],
            ]);
        }

        return DB::transaction(function () use ($employee, $reason, $terminationDate, $n, $notice) {
            // DOC-SIGN-01 (round 2) — lock order employee → signature requests → … → live sequence : the employee save below
            // records a live event (sequence lock) ; the signatures this exit cancels are locked BEFORE it (as DepartureService).
            Employee::withoutGlobalScopes()->where('company_id', $employee->company_id)->where('id', $employee->id)->lockForUpdate()->first(['id']);
            app(\App\Modules\Workforce\Signature\UseCases\CancelSignatureRequestUseCase::class)->lockActiveForEmployee((int) $employee->company_id, (int) $employee->id);
            $actor = auth()->user() instanceof \App\Core\Models\User ? auth()->user() : null;

            $employee->transitionTo(Employee::STATUS_TERMINATED);
            $employee->termination_date = $terminationDate;
            if ($n['status'] !== 'not_applicable') { // the notice computed and the decision taken, kept with the person
                $employee->metadata = array_merge((array) $employee->metadata, ['termination_notice' => $n + ['decision' => $notice['notice_decision'] ?? null, 'notified_at' => $notice['notified_at'] ?? null]]);
            }
            $employee->save();

            // Terminate current contract if exists
            $currentContract = $employee->currentContract;
            // ADR-773 : un contrat EN VIGUEUR se termine ; un BROUILLON (jamais entré en vigueur) est
            // abandonné — jamais activé artificiellement, jamais « terminé ». La sortie n'est plus bloquée.
            if ($currentContract && $currentContract->status === \App\Core\Workforce\EmploymentContract::STATUS_DRAFT) {
                app(CancelDraftContractUseCase::class)->execute($currentContract, $actor, 'Fin de collaboration : '.$reason);
            } elseif ($currentContract && $currentContract->canTransitionTo('terminated')) {
                $currentContract->transitionTo('terminated');
                $currentContract->is_current = false;
                $currentContract->save();
                // ADR-867 — unsigned amendments of an ended contract are cancelled with a reason (never applied later).
                app(\App\Modules\Workforce\Contract\Amendments\AmendmentService::class)->cancelOpenForContract($currentContract, 'Fin de collaboration : '.$reason, $actor);
            }
            // Autres brouillons éventuels du collaborateur sortant : abandonnés eux aussi.
            foreach (\App\Core\Workforce\EmploymentContract::withoutGlobalScopes()->where('company_id', $employee->company_id)
                ->where('employee_id', $employee->id)->where('status', \App\Core\Workforce\EmploymentContract::STATUS_DRAFT)->get() as $draft) {
                app(CancelDraftContractUseCase::class)->execute($draft, $actor, 'Fin de collaboration : '.$reason);
            }

            app(AuditLogger::class)->logCompany(
                companyId: $employee->company_id,
                action: 'employee.terminated',
                targetType: 'employee',
                targetId: (string) $employee->id,
                options: [
                    'metadata' => [
                        'category' => 'workforce.employee',
                        'reason' => $reason,
                        'termination_date' => $terminationDate->toDateString(),
                        'description' => "Employee {$employee->full_name} terminated",
                    ],
                ],
            );

            return $employee;
        });
    }
}
