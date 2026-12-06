<?php

namespace App\Modules\Workforce\UseCases;

use App\Core\Audit\AuditLogger;
use App\Core\Workforce\PayrollRun;

class ExportPayrollUseCase
{
    public function execute(PayrollRun $run, int $actorId, string $exportFormat = 'json', ?int $acknowledgedExclusions = null): PayrollRun
    {
        // Guard: status must be validated
        if ($run->status !== PayrollRun::STATUS_VALIDATED) {
            throw new \DomainException(__('workforce_errors.cannot_export_payrollrun_status_is_expected_validated', ['p1' => $run->status]));
        }

        // ADR-910 R0 (GA-01) — re-checked at export from the CURRENT data : complete population, every timesheet read
        // still locked (a reopened sheet means the computed hours may be stale)
        \App\Modules\Workforce\Payroll\PayrollPopulation::assertComplete($run, 'export');
        // R1.1 — the consequences are shown BEFORE exporting : with excluded people, the export states that it was seen
        $population = \App\Modules\Workforce\Payroll\PayrollPopulation::summary($run);
        if ($population['counts']['excluded'] > 0 && $acknowledgedExclusions !== $population['counts']['excluded']) {
            throw new \DomainException(__('payroll_population.export_acknowledge', ['lines' => $population['counts']['calculated'], 'expected' => $population['counts']['expected'], 'excluded' => $population['counts']['excluded']]));
        }
        $byEmployee = collect($population['people'])->keyBy('employee_id');
        $partials = \App\Modules\Workforce\Payroll\PayrollPartialExport::sentLines($run);
        $stale = [];
        foreach ($run->lines()->get(['id', 'timesheet_period_id', 'timesheet_snapshot']) as $l) {
            $ids = (array) (($l->timesheet_snapshot ?? [])['timesheet_period_ids'] ?? [$l->timesheet_period_id]);
            if (\App\Core\Workforce\TimesheetPeriod::withoutGlobalScopes()->whereIn('id', array_filter($ids))->where('status', '!=', \App\Core\Workforce\TimesheetPeriod::STATUS_LOCKED)->exists()) {
                $stale['timesheet'] = __('payroll_population.stale_timesheet');
            }
        }
        if ($stale) {
            throw new \DomainException(__('payroll_population.export_stale', ['list' => implode(', ', $stale)]));
        }

        // Build export_payload for each line
        $lines = $run->lines()->with('employee')->get();
        foreach ($lines as $line) {
            $p = $byEmployee->get($line->employee_id) ?? [];
            // R1.1 — never a definitive amount while hours are not valued ; a line already sent in a partial export says so
            $sent = $partials[$line->employee_id] ?? null;
            $line->export_payload = $line->buildExportPayload() + [
                'amount_status' => $p['amount_status'] ?? 'complete',
                'hours_not_valued_minutes' => $p['hours_not_valued']['minutes'] ?? 0,
                'hours_decision' => $p['hours_not_valued']['decision']['decision'] ?? null,
                'partial_export' => $sent ? $sent + ['changed_since' => (int) $sent['gross_basis_cents'] !== (int) $line->gross_basis_cents] : null,
            ];
            // Bypass boot immutability: parent is still validated at this point,
            // so we use saveQuietly via direct update
            \Illuminate\Support\Facades\DB::table('workforce_payroll_lines')
                ->where('id', $line->id)
                ->update(['export_payload' => json_encode($line->export_payload)]);
        }

        // Build exported_snapshot
        $exportedSnapshot = [
            'format' => $exportFormat,
            'exported_at' => now()->toIso8601String(),
            'employee_count' => $run->employee_count,
            'total_gross_cents' => $run->total_gross_cents,
            'lines' => $lines->map(fn ($l) => [
                'employee_id' => $l->employee_id,
                'gross_basis_cents' => $l->gross_basis_cents,
                'amount_status' => $l->export_payload['amount_status'],
                'hours_not_valued_minutes' => $l->export_payload['hours_not_valued_minutes'],
            ])->toArray(),
            // ADR-942 — the validated end-of-contract items transmitted to this period (gross, each once)
            'exit_settlement' => \App\Modules\Workforce\Departures\Settlement\ExitSettlementService::forRun((int) $run->company_id, (int) $run->id),
            // R1.1 — who the file does NOT cover, why, on what evidence
            'population' => ['counts' => $population['counts'], 'excluded' => collect($population['people'])->where('state', 'excluded')
                ->map(fn ($p) => ['employee_id' => $p['employee_id'], 'reason' => $p['exclusion']['reason'], 'evidence' => $p['exclusion']['evidence'] ?? []])->values()->all()],
        ];

        $run->transitionTo(PayrollRun::STATUS_EXPORTED);
        \App\Modules\Workforce\Departures\Settlement\ExitSettlementService::markExported((int) $run->company_id, (int) $run->id);
        $run->exported_by = $actorId;
        $run->exported_at = now();
        $run->export_format = $exportFormat;
        $run->exported_snapshot = $exportedSnapshot;
        $run->save();

        app(AuditLogger::class)->logCompany(
            companyId: $run->company_id,
            action: 'payroll_run.exported',
            targetType: 'payroll_run',
            targetId: (string) $run->id,
            options: [
                'actorId' => $actorId,
                'metadata' => [
                    'category' => 'workforce.payroll',
                    'export_format' => $exportFormat,
                    'employee_count' => $run->employee_count,
                    'description' => "PayrollRun exported in format '{$exportFormat}'",
                ],
            ],
        );

        return $run;
    }
}
