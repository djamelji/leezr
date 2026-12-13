<?php

namespace App\Modules\Workforce\UseCases;

use App\Core\Audit\AuditLogger;
use App\Core\Workforce\PayrollCalculation;
use App\Core\Workforce\PayrollRun;
use Illuminate\Support\Facades\DB;

/**
 * C6 (ADR-909) — CONTROLLED reopening of a validated pre-payroll : only while it is not exported (an exported period is
 * corrected by a regularization in a later period, never rewritten), with a written reason, by a validator ; the run
 * goes back to « computed » (recompute, then validate again) and the decision joins the history.
 */
class ReopenPayrollUseCase
{
    public function execute(PayrollRun $run, int $actorId, string $reason): PayrollRun
    {
        $reason = trim($reason);
        if (mb_strlen($reason) < 5) {
            throw new \DomainException(__('payroll_period.reopen_reason'));
        }
        if ($run->status === PayrollRun::STATUS_EXPORTED || $run->exported_at !== null) {
            throw new \DomainException(__('payroll_period.reopen_exported'));
        }
        if ($run->status !== PayrollRun::STATUS_VALIDATED) {
            throw new \DomainException(__('payroll_period.reopen_not_validated'));
        }
        // a DSN built from this run beyond the draft stage freezes it (correct it by a later regularization)
        // ADR-981 — HISTORY on purpose : a run that ever produced a declaration beyond draft (current or replaced) stays closed
        if (\App\Core\Workforce\DsnDeclaration::withoutGlobalScopes()->where('company_id', $run->company_id)->where('payroll_run_id', $run->id)
            ->where('status', '!=', \App\Core\Workforce\DsnDeclaration::STATUS_DRAFT)->exists()) {
            throw new \DomainException(__('payroll_period.reopen_dsn'));
        }
        $previous = ['validated_by' => $run->validated_by, 'validated_at' => $run->validated_at?->toIso8601String(), 'validation_note' => $run->validation_note];
        DB::transaction(function () use ($run) {
            $run->forceFill(['status' => PayrollRun::STATUS_COMPUTED, 'validated_by' => null, 'validated_at' => null])->save();
            PayrollCalculation::withoutGlobalScopes()->whereIn('payroll_line_id', $run->lines()->pluck('id'))->update(['status' => PayrollCalculation::STATUS_CALCULATED]);
        });
        app(AuditLogger::class)->logCompany(companyId: $run->company_id, action: 'payroll_run.reopened', targetType: 'payroll_run', targetId: (string) $run->id,
            options: ['actorId' => $actorId, 'metadata' => ['category' => 'workforce.payroll', 'reason' => $reason, 'previous_validation' => $previous]]);

        return $run;
    }
}
