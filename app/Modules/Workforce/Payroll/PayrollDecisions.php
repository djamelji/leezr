<?php

namespace App\Modules\Workforce\Payroll;

use App\Core\Decisions\DecisionProvider;
use App\Core\Home\HomeContext;
use App\Core\Workforce\PayrollLine;
use App\Core\Workforce\PayrollRun;

/**
 * ADR-926 — the payroll lines blocked by hours no validated rule values (overtime without rate — e.g. the IDCC 16 hours
 * between 35 h and its scale —, premiums whose rate is unknown) are PRIORITY decisions of whoever validates the payroll.
 * Read only : one row per open run, the decision itself is made on the run (existing hours decision, note, audit).
 */
class PayrollDecisions implements \App\Core\Home\HomeSource, DecisionProvider
{
    public function appliesTo(\App\Core\Home\HomeContext $ctx): bool
    {
        return $ctx->can('workforce.payroll_validate');
    }

    public function decisions(HomeContext $ctx): array
    {
        if (! $this->appliesTo($ctx)) {
            return [];
        }

        return PayrollRun::withoutGlobalScopes()->where('company_id', $ctx->company->id)->whereIn('status', [PayrollRun::STATUS_DRAFT, PayrollRun::STATUS_COMPUTED])
            ->orderBy('period_start')->limit(12)->get()
            ->map(function (PayrollRun $run) {
                $decisions = PayrollPopulation::hoursDecisions($run);
                $lines = PayrollLine::withoutGlobalScopes()->where('company_id', $run->company_id)->where('payroll_run_id', $run->id)->get(['employee_id', 'anomalies'])
                    ->filter(function ($l) use ($decisions) {
                        $minutes = PayrollPopulation::hoursToDecide((array) $l->anomalies);

                        return $minutes > 0 && (int) ($decisions[$l->employee_id]['minutes'] ?? -1) !== $minutes;
                    });
                if ($lines->isEmpty()) {
                    return null;
                }
                $types = $lines->flatMap(fn ($l) => collect((array) $l->anomalies)->whereIn('type', PayrollPopulation::HOURS_TO_DECIDE)->pluck('type'))->unique()->values()->all();

                return ['type' => 'payroll_hours_to_decide', 'id' => (int) $run->id, 'employee' => null, 'priority' => true, 'weight' => $lines->count(),
                    'summary' => ['period' => $run->period_start?->format('Y-m'), 'people' => $lines->count(), 'reasons' => $types],
                    'since' => $run->updated_at?->toIso8601String(), 'link' => '/company/workforce/payroll/'.$run->id];
            })->filter()->values()->all();
    }
}
