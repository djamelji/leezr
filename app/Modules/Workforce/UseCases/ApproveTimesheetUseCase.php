<?php

namespace App\Modules\Workforce\UseCases;

use App\Core\Audit\AuditLogger;
use App\Core\Workforce\TimesheetPeriod;
use Illuminate\Support\Facades\DB;

class ApproveTimesheetUseCase
{
    /**
     * Approve a submitted timesheet.
     * CORR #8: If error anomalies exist, approval_note is required.
     * B3-checkpoint (ADR-699) — ATOMICITÉ : transaction + verrou de ligne + re-check de l'état DANS le
     * verrou. Deux requêtes concurrentes (double approve, approve vs reject) se sérialisent → pas de
     * double transition ni de double événement d'audit. Aucune règle métier modifiée.
     */
    public function execute(
        TimesheetPeriod $period,
        int $approvedBy,
        ?string $approvalNote = null,
    ): TimesheetPeriod {
        // ADR-905 — the days are evaluated BEFORE the transaction (a refusal must not roll the incidents back)
        $presenceGuard = app(\App\Modules\Workforce\Presence\PresenceTimesheetGuard::class);
        $presenceGuard->evaluatePeriod($period);

        return DB::transaction(function () use ($period, $approvedBy, $approvalNote, $presenceGuard) {
            $locked = TimesheetPeriod::withoutGlobalScopes()->whereKey($period->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->status !== TimesheetPeriod::STATUS_SUBMITTED) {
                throw new \DomainException("Cannot approve timesheet: status is '{$locked->status}', expected 'submitted'.");
            }

            \App\Modules\Workforce\Time\TimesheetPeriodClock::assertDecidable($locked); // ADR-910 R1 (GA-14)

            // ADR-905 — a day that needs a business qualification (planned, nothing recorded, no absence, no decision ;
            // punch left open ; presence during an approved absence) blocks the approval : refused, with the days.
            $blocking = $presenceGuard->openBlocking($locked);
            if ($blocking->isNotEmpty()) {
                throw new \App\Modules\Workforce\Presence\TimesheetBlockedByPresence($blocking);
            }
            // ADR-905 — generated before a regularisation (punch, absence) of its days : the hours would be stale
            $outdated = \App\Modules\Workforce\Presence\PresenceTimesheetGuard::outdatedDays($locked);
            if ($outdated !== []) {
                throw new \App\Modules\Workforce\Presence\TimesheetOutdated($outdated);
            }

            // CORR #8: Error anomalies require acknowledgment
            $hasErrors = $locked->lines()->get()->contains(fn ($line) => $line->hasErrorAnomalies());
            if ($hasErrors && empty($approvalNote)) {
                throw new \DomainException(
                    'This timesheet has error-level anomalies. An approval note is required to acknowledge them.'
                );
            }

            $locked->transitionTo(TimesheetPeriod::STATUS_APPROVED);
            $locked->approved_by = $approvedBy;
            $locked->approved_at = now();
            $locked->approval_note = $approvalNote;
            $locked->save();
            \App\Modules\Workforce\Requests\RequestDecisionNotifier::afterCommit((int) $locked->company_id, (int) $locked->employee_id, 'timesheet', true, null, ['from' => \App\Modules\Workforce\Requests\RequestDecisionNotifier::day($locked->period_start), 'to' => \App\Modules\Workforce\Requests\RequestDecisionNotifier::day($locked->period_end)], 'timesheet:'.$locked->id); // ADR-895

            app(AuditLogger::class)->logCompany(
                companyId: $locked->company_id,
                action: 'timesheet.approved',
                targetType: 'timesheet_period',
                targetId: (string) $locked->id,
                options: [
                    'metadata' => [
                        'category' => 'workforce.timesheet',
                        'employee_id' => $locked->employee_id,
                        'approved_by' => $approvedBy,
                        'had_error_anomalies' => $hasErrors,
                        'approval_note' => $approvalNote,
                    ],
                ],
            );

            return $locked;
        });
    }
}
