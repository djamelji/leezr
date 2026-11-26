<?php

namespace App\Modules\Workforce\UseCases;

use App\Core\Audit\AuditLogger;
use App\Core\Workforce\TimesheetPeriod;
use Illuminate\Support\Facades\DB;

class RejectTimesheetUseCase
{
    // B3-checkpoint (ADR-699) — atomicité : transaction + verrou + re-check d'état dans le verrou.
    public function execute(
        TimesheetPeriod $period,
        int $rejectedBy,
        string $rejectionReason,
    ): TimesheetPeriod {
        if (empty(trim($rejectionReason))) {
            throw new \DomainException(__('workforce_errors.a_rejection_reason_is_required'));
        }

        return DB::transaction(function () use ($period, $rejectedBy, $rejectionReason) {
            $locked = TimesheetPeriod::withoutGlobalScopes()->whereKey($period->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->status !== TimesheetPeriod::STATUS_SUBMITTED) {
                throw new \DomainException(__('workforce_errors.cannot_reject_timesheet_status_is_expected_submitted', ['p1' => $locked->status]));
            }

            $locked->transitionTo(TimesheetPeriod::STATUS_REJECTED);
            $locked->rejected_by = $rejectedBy;
            $locked->rejected_at = now();
            $locked->rejection_reason = $rejectionReason;
            $locked->save();
            \App\Modules\Workforce\Requests\RequestDecisionNotifier::afterCommit((int) $locked->company_id, (int) $locked->employee_id, 'timesheet', false, $rejectionReason, ['from' => \App\Modules\Workforce\Requests\RequestDecisionNotifier::day($locked->period_start), 'to' => \App\Modules\Workforce\Requests\RequestDecisionNotifier::day($locked->period_end)], 'timesheet:'.$locked->id); // ADR-895

            app(AuditLogger::class)->logCompany(
                companyId: $locked->company_id,
                action: 'timesheet.rejected',
                targetType: 'timesheet_period',
                targetId: (string) $locked->id,
                options: [
                    'metadata' => [
                        'category' => 'workforce.timesheet',
                        'employee_id' => $locked->employee_id,
                        'rejected_by' => $rejectedBy,
                        'rejection_reason' => $rejectionReason,
                    ],
                ],
            );

            return $locked;
        });
    }
}
