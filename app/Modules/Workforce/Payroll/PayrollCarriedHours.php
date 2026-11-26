<?php

namespace App\Modules\Workforce\Payroll;

use App\Core\Workforce\PayrollRun;

/**
 * ADR-910 R1.1 — hours an earlier CLOSED period (validated or exported) decided to carry forward : they reach the next
 * period as hours still owed and still to qualify. Only the latest closed period before counts : its decision already
 * covered what it had itself received (a chain, never a double count).
 */
final class PayrollCarriedHours
{
    /** @return array{minutes: int, run_id: int, period: string}|null */
    public static function for(int $companyId, int $employeeId, string $periodStart): ?array
    {
        $prev = PayrollRun::withoutGlobalScopes()->where('company_id', $companyId)
            ->whereIn('status', [PayrollRun::STATUS_VALIDATED, PayrollRun::STATUS_EXPORTED])
            ->whereDate('period_end', '<', $periodStart)->orderByDesc('period_end')->first(['id', 'period_start', 'period_end', 'metadata']);
        $d = $prev ? ((array) (($prev->metadata ?? [])['hours_decisions'] ?? []))[$employeeId] ?? null : null;

        return $d && ($d['decision'] ?? null) === 'carry_over' && (int) $d['minutes'] > 0
            ? ['minutes' => (int) $d['minutes'], 'run_id' => (int) $prev->id, 'period' => $prev->period_start->format('m/Y')]
            : null;
    }
}
