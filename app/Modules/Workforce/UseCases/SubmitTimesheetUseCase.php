<?php

namespace App\Modules\Workforce\UseCases;

use App\Core\Audit\AuditLogger;
use App\Core\Policies\CompanyPolicyResolver;
use App\Core\Workforce\Employee;
use App\Core\Workforce\TimesheetPeriod;
use Illuminate\Support\Facades\DB;

class SubmitTimesheetUseCase
{
    // B3-checkpoint (ADR-699) — atomicité : transaction + verrou + re-check d'état dans le verrou.
    public function execute(TimesheetPeriod $period, int $submittedBy): TimesheetPeriod
    {
        // ADR-905 — the days are evaluated on submission, so the validator sees at once what is still to qualify
        // (the submission itself is never blocked : only the approval is)
        try {
            app(\App\Modules\Workforce\Presence\PresenceTimesheetGuard::class)->evaluatePeriod($period);
        } catch (\Throwable $e) {
            report($e);
        }

        return DB::transaction(function () use ($period, $submittedBy) {
            $locked = TimesheetPeriod::withoutGlobalScopes()->whereKey($period->getKey())->lockForUpdate()->firstOrFail();

            // I3: Must be draft
            if ($locked->status !== TimesheetPeriod::STATUS_DRAFT) {
                throw new \DomainException(__('workforce_errors.cannot_submit_timesheet_status_is_expected_draft', ['p1' => $locked->status]));
            }

            // I10: Employee not terminated
            $employee = Employee::withoutGlobalScopes()->find($locked->employee_id);
            if ($employee && $employee->status === Employee::STATUS_TERMINATED) {
                throw new \DomainException(__('workforce_errors.cannot_submit_timesheet_for_a_terminated_employee'));
            }

            // Must have at least one line
            if ($locked->lines()->count() === 0) {
                throw new \DomainException(__('workforce_errors.cannot_submit_an_empty_timesheet_generate_lines'));
            }

            // I5: Capture policy snapshot at submission
            $policyResolver = app(CompanyPolicyResolver::class);
            $policySnapshot = $policyResolver->snapshot($locked->company_id, 'workforce');

            $locked->transitionTo(TimesheetPeriod::STATUS_SUBMITTED);
            $locked->submitted_by = $submittedBy;
            $locked->submitted_at = now();
            $locked->policy_snapshot = $policySnapshot;
            $locked->save();

            app(AuditLogger::class)->logCompany(
                companyId: $locked->company_id,
                action: 'timesheet.submitted',
                targetType: 'timesheet_period',
                targetId: (string) $locked->id,
                options: [
                    'metadata' => [
                        'category' => 'workforce.timesheet',
                        'employee_id' => $locked->employee_id,
                        'submitted_by' => $submittedBy,
                        'anomaly_count' => $locked->anomaly_count,
                    ],
                ],
            );

            return $locked;
        });
    }
}
