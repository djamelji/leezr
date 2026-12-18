<?php

namespace App\Modules\Workforce\Payroll;

use App\Core\Audit\AuditLogger;
use App\Core\Models\User;
use App\Core\Workforce\PayrollRun;
use Illuminate\Support\Facades\DB;

/**
 * ADR-910 R1.1 — a PARTIAL export : only the people whose line is calculated, explicitly labelled as such (n of the
 * expected population), while the period stays open. It never validates, never closes, never locks anyone : the other
 * people keep being prepared, and the final export of the period marks the lines already sent (and whether they
 * changed since). Only lines without blocking anomaly are sent ; incomplete amounts stay labelled incomplete.
 */
final class PayrollPartialExport
{
    public function execute(PayrollRun $run, User $actor, array $employeeIds): array
    {
        return DB::transaction(function () use ($run, $actor, $employeeIds) {
            $current = PayrollRun::withoutGlobalScopes()->where('company_id', $run->company_id)->lockForUpdate()->findOrFail($run->id);

            return $this->export($current, $actor, $employeeIds);
        });
    }

    private function export(PayrollRun $run, User $actor, array $employeeIds): array
    {
        if ($run->status !== PayrollRun::STATUS_COMPUTED) {
            throw new \DomainException(__('payroll_population.partial.status'));
        }
        PayrollStaleness::assertUsable($run);
        $summary = PayrollPopulation::summary($run);
        $ready = collect($summary['people'])->where('state', 'calculated')->keyBy('employee_id');
        $ids = array_values(array_unique(array_map('intval', $employeeIds)));
        $refused = array_values(array_filter($ids, fn ($id) => ! $ready->has($id)));
        if (! $ids || $refused) {
            throw new \DomainException(__('payroll_population.partial.only_calculated', ['count' => count($refused)]));
        }
        $lines = $run->lines()->with('employee')->whereIn('employee_id', $ids)->get();
        $meta = $run->metadata ?? [];
        $n = count($meta['partial_exports'] ?? []) + 1;
        $export = ['ref' => "P{$n}", 'kind' => 'partial', 'at' => now()->toIso8601String(), 'by' => $actor->id,
            'covers' => count($ids), 'expected' => $summary['counts']['expected'],
            'lines' => $lines->map(fn ($l) => $l->buildExportPayload() + ['amount_status' => $ready[$l->employee_id]['amount_status'] ?? 'complete',
                'hours_not_valued_minutes' => $ready[$l->employee_id]['hours_not_valued']['minutes'] ?? 0])->values()->all()];
        $meta['partial_exports'][] = $export;
        $run->metadata = $meta;
        $run->save();
        app(AuditLogger::class)->logCompany(companyId: (int) $run->company_id, action: 'payroll_run.partial_exported', targetType: 'payroll_run', targetId: (string) $run->id,
            options: ['actorId' => $actor->id, 'metadata' => ['category' => 'workforce.payroll', 'ref' => $export['ref'], 'covers' => $export['covers'], 'expected' => $export['expected'], 'employee_ids' => $ids]]);

        return $export;
    }

    /** employee_id → {ref, at, gross_basis_cents} of the latest partial export that sent the line. */
    public static function sentLines(PayrollRun $run): array
    {
        $out = [];
        foreach ((array) (($run->metadata ?? [])['partial_exports'] ?? []) as $x) {
            foreach ($x['lines'] ?? [] as $l) {
                $out[(int) $l['employee_id']] = ['ref' => $x['ref'], 'at' => $x['at'], 'gross_basis_cents' => (int) ($l['gross_basis_cents'] ?? 0)];
            }
        }

        return $out;
    }
}
