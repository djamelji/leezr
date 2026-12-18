<?php

namespace App\Modules\Workforce\UseCases;

use App\Core\Audit\AuditLogger;
use App\Core\Workforce\PayrollRun;
use Illuminate\Support\Facades\DB;

class RecomputePayrollUseCase
{
    public function execute(PayrollRun $run, int $actorId): PayrollRun
    {
        // Keep the last coherent snapshot (including calculations) if rebuilding fails.
        return DB::transaction(function () use ($run, $actorId) {
            $locked = PayrollRun::withoutGlobalScopes()->where('company_id', $run->company_id)->lockForUpdate()->findOrFail($run->id);

            return $this->rebuild($locked, $actorId);
        });
    }

    private function rebuild(PayrollRun $run, int $actorId): PayrollRun
    {
        // Guard: only from computed status
        if ($run->status !== PayrollRun::STATUS_COMPUTED) {
            throw new \DomainException(__('workforce_errors.cannot_recompute_payrollrun_status_is_expected_computed', ['p1' => $run->status]));
        }

        // Audit old snapshot summary before deletion
        $oldSummary = [
            'employee_count' => $run->employee_count,
            'total_gross_cents' => $run->total_gross_cents,
            'total_worked_minutes' => $run->total_worked_minutes,
            'total_overtime_minutes' => $run->total_overtime_minutes,
            'anomaly_count' => $run->anomaly_count,
            'computed_at' => $run->computed_at?->toIso8601String(),
        ];

        $run->transitionTo(PayrollRun::STATUS_DRAFT);
        $run->computed_by = null;
        $run->computed_at = null;
        $run->total_gross_cents = 0;
        $run->total_worked_minutes = 0;
        $run->total_overtime_minutes = 0;
        $run->total_leave_days_hundredths = 0;
        $run->employee_count = 0;
        $run->anomalies = null;
        $run->anomaly_count = 0;
        $run->policy_snapshot = null;
        $run->pay_frequency_scope = null;
        $run->save();

        app(AuditLogger::class)->logCompany(
            companyId: $run->company_id,
            action: 'payroll_run.recompute_initiated',
            targetType: 'payroll_run',
            targetId: (string) $run->id,
            options: [
                'actorId' => $actorId,
                'metadata' => [
                    'category' => 'workforce.payroll',
                    'old_summary' => $oldSummary,
                    'description' => 'PayrollRun reverted to draft for recompute',
                ],
            ],
        );

        // Now compute fresh
        return app(ComputePayrollUseCase::class)->execute($run, $actorId);
    }
}
