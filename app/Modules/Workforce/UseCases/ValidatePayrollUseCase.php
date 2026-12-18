<?php

namespace App\Modules\Workforce\UseCases;

use App\Core\Audit\AuditLogger;
use App\Core\Workforce\PayrollCalculation;
use App\Core\Workforce\PayrollRun;
use App\Modules\Workforce\Payroll\PayrollStaleness;
use Illuminate\Support\Facades\DB;

class ValidatePayrollUseCase
{
    public const BLOCKING_LINE_ANOMALIES = ['presence_to_qualify', 'absence_authorization_undecided'];

    public function execute(PayrollRun $run, int $actorId, ?string $validationNote = null): PayrollRun
    {
        $validationNote = $validationNote !== null && trim($validationNote) !== '' ? trim($validationNote) : null;
        $run = DB::transaction(function () use ($run, $actorId, $validationNote) {
            $current = PayrollRun::withoutGlobalScopes()->where('company_id', $run->company_id)->lockForUpdate()->findOrFail($run->id);
            $this->assertReady($current);
            PayrollStaleness::assertUsable($current);
            $current->transitionTo(PayrollRun::STATUS_VALIDATED);
            $current->validated_by = $actorId;
            $current->validated_at = now();
            $current->validation_note = $validationNote;
            $current->save();

            PayrollCalculation::withoutGlobalScopes()
                ->whereIn('payroll_line_id', $current->lines()->pluck('id'))
                ->update(['status' => PayrollCalculation::STATUS_VALIDATED]);

            return $current;
        });

        app(AuditLogger::class)->logCompany(
            companyId: $run->company_id,
            action: 'payroll_run.validated',
            targetType: 'payroll_run',
            targetId: (string) $run->id,
            options: [
                'actorId' => $actorId,
                'metadata' => [
                    'category' => 'workforce.payroll',
                    'has_validation_note' => ! empty($validationNote),
                    'anomaly_count' => $run->anomaly_count,
                    'employee_count' => $run->employee_count,
                ],
            ],
        );

        return $run;
    }

    private function assertReady(PayrollRun $run): void
    {
        // Guard: status must be computed
        if ($run->status !== PayrollRun::STATUS_COMPUTED) {
            throw new \DomainException(__('workforce_errors.cannot_validate_payrollrun_status_is_expected_computed', ['p1' => $run->status]));
        }

        // Guard I14: cannot validate if employee_count = 0
        if ($run->employee_count === 0) {
            throw new \DomainException(__('workforce_errors.cannot_validate_payrollrun_with_zero_employees'));
        }

        // ADR-910 R0 (GA-01) — a note NEVER waives an excluded or blocked person : the period must be complete (every
        // expected person prepared without blocking anomaly, or excluded by a named decision with a reason). The note
        // stays an optional comment of the validation.
        // C6 (ADR-909) — line decisions that BLOCK : a day still to qualify, an absence whose authorization is not decided.
        // They are decided where they live (presence / absence file), never waved through by a note.
        $blocking = [];
        foreach ($run->lines()->get(['id', 'employee_id', 'anomalies']) as $line) {
            foreach ((array) $line->anomalies as $a) {
                if (in_array($a['type'] ?? null, self::BLOCKING_LINE_ANOMALIES, true)) {
                    $blocking[$a['type']] = ($blocking[$a['type']] ?? 0) + 1;
                }
            }
        }
        if ($blocking) {
            throw new \DomainException(__('payroll_period.blocking_line_anomalies', ['list' => collect($blocking)->map(fn ($n, $k) => __("payroll_period.blocking.{$k}").' ('.$n.')')->implode(', ')]));
        }

        \App\Modules\Workforce\Payroll\PayrollPopulation::assertComplete($run, 'validate');

        // Guard: all lines must have calculations (Phase 3 — ADR-496)
        $linesWithoutCalc = $run->lines()
            ->whereDoesntHave('calculation')
            ->count();

        if ($linesWithoutCalc > 0) {
            throw new \DomainException(__('workforce_errors.cannot_validate_payroll_line_s_have_no', ['p1' => $linesWithoutCalc]));
        }

        // Guard: no blocking anomalies in calculations (Phase 3 — ADR-496)
        $blockingCount = PayrollCalculation::withoutGlobalScopes()
            ->whereIn('payroll_line_id', $run->lines()->pluck('id'))
            ->whereNotNull('blocking_anomalies')
            ->count();

        if ($blockingCount > 0) {
            throw new \DomainException(__('workforce_errors.cannot_validate_calculation_s_have_blocking_anomalies', ['p1' => $blockingCount]));
        }
    }
}
