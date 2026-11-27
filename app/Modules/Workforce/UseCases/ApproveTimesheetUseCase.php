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

            $hasErrors = $this->assertApprovable($locked, $approvalNote, $presenceGuard);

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

    /**
     * ADR-912 (U4) — THE approval rules of one sheet, shared by the single approval and the batch (preview included) :
     * submitted, decidable period, no presence day to qualify, not stale, error anomalies only with a note.
     * Throws the domain refusal ; returns whether error anomalies were acknowledged.
     */
    private function assertApprovable(TimesheetPeriod $locked, ?string $approvalNote, \App\Modules\Workforce\Presence\PresenceTimesheetGuard $presenceGuard): bool
    {
        if ($locked->status !== TimesheetPeriod::STATUS_SUBMITTED) {
            throw new \DomainException(__('workforce_errors.cannot_approve_timesheet_status_is_expected_submitted', ['p1' => $locked->status]));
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
            throw new \App\Modules\Workforce\Time\TimesheetAnomaliesNeedNote(__('workforce_errors.this_timesheet_has_error_level_anomalies_an'));
        }

        return $hasErrors;
    }

    /**
     * ADR-912 (U4) — would this sheet be approved WITHOUT a note (the batch never acknowledges anomalies) ?
     * null = yes ; otherwise the refusal (code + message + payload).
     * ADR-913 (step 0) — STRICTLY READ-ONLY : it reads the incidents already recorded and never runs the presence
     * detection (a preview must not create incidents). The detection belongs to its executor (scheduled command) and
     * to the explicit write actions (submit, approve) ; an approval still evaluates the days first and refuses then.
     */
    public function refusal(TimesheetPeriod $period): ?array
    {
        $presenceGuard = app(\App\Modules\Workforce\Presence\PresenceTimesheetGuard::class);
        try {
            $this->assertApprovable($period->fresh(), null, $presenceGuard);

            return null;
        } catch (\DomainException $e) {
            return self::describe($e);
        }
    }

    /** @return array{code: string, message: string, details?: array} */
    public static function describe(\DomainException $e): array
    {
        $code = match (true) {
            $e instanceof \App\Modules\Workforce\Presence\TimesheetBlockedByPresence => 'presence_to_qualify',
            $e instanceof \App\Modules\Workforce\Presence\TimesheetOutdated => 'outdated',
            $e instanceof \App\Modules\Workforce\Time\TimesheetAnomaliesNeedNote => 'anomalies',
            default => 'refused',
        };

        return ['code' => $code, 'message' => $e->getMessage()] + (method_exists($e, 'toPayload') ? ['details' => $e->toPayload()] : []);
    }
}
