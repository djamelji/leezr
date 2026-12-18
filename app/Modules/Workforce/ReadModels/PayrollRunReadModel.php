<?php

namespace App\Modules\Workforce\ReadModels;

use App\Core\Workforce\PayrollRun;
use App\Modules\Workforce\Payroll\PayrollCalendar;
use App\Modules\Workforce\Payroll\PayrollPopulation;
use App\Modules\Workforce\Payroll\PayrollStaleness;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

class PayrollRunReadModel
{
    public static function forCompany(int $companyId, array $filters = [], int $perPage = 15): LengthAwarePaginator
    {
        $query = PayrollRun::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->with(['computedByUser:id,name', 'validatedByUser:id,name', 'exportedByUser:id,name']);

        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        if (! empty($filters['period_start'])) {
            $query->where('period_start', '>=', $filters['period_start']);
        }

        if (! empty($filters['period_end'])) {
            $query->where('period_end', '<=', $filters['period_end']);
        }

        $page = $query->orderByDesc('period_start')->paginate($perPage);
        // ADR-912 (U5, UX-21) — the list says « à recalculer » instead of proposing to validate stale figures
        $page->getCollection()->transform(function (PayrollRun $run) {
            $display = self::forDisplay($run);
            if ($run->status === PayrollRun::STATUS_COMPUTED && ! $display->staleness['stale']) {
                $population = PayrollPopulation::summary($run, includeCarryDetails: false);
                $display->setAttribute('population_complete', $population['complete']);
                $display->setAttribute('population_counts', $population['counts']);
            }

            return $display;
        });

        return $page;
    }

    public static function forDisplay(PayrollRun $run): PayrollRun
    {
        $display = clone $run;
        // The live, permission-scoped targets are returned by PayrollPopulationController only.
        if ($run->anomalies) {
            $display->anomalies = array_map(static function ($issue) {
                unset($issue['pending']);

                return $issue;
            }, $run->anomalies);
        }
        $state = PayrollStaleness::of($run);
        $display->setAttribute('staleness', $state);
        if ($state['stale'] || ($state['line_count'] ?? null) === 0) {
            $display->employee_count = $state['line_count'];
            $display->total_gross_cents = null;
            $display->total_worked_minutes = null;
            $display->total_overtime_minutes = null;
            $display->total_leave_days_hundredths = null;
        }

        return $display;
    }

    public static function detail(PayrollRun $run): array
    {
        $display = self::forDisplay($run);
        $summary = PayrollLineReadModel::summary($run->id);
        if ($display->staleness['stale'] || ! $summary['employee_count']) {
            $summary['total_gross_basis_cents'] = null;
            $summary['avg_gross_basis_cents'] = null;
        }

        return [
            'run' => $display,
            'lines_summary' => $summary,
            'calculation_totals' => PayrollCalculationReadModel::runTotals($run->id, $display->staleness['stale']),
            'anomaly_work_models' => self::anomalyWorkModels($run),
            'staleness' => $display->staleness,
        ];
    }

    public static function forPeriod(int $companyId, string $periodStart, string $periodEnd): ?PayrollRun
    {
        return PayrollRun::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->forPeriod($periodStart, $periodEnd)
            ->with('lines')
            ->first();
    }

    /**
     * ADR-825 — diagnostic only (read side, nothing computed) : the work model of the current contract of each
     * employee named in the run anomalies, so HR sees WHY a person is excluded (e.g. a « forfait jours »
     * contract without a locked timesheet). @return array<int, ?string> employee_id => work_model_key
     */
    public static function anomalyWorkModels(PayrollRun $run): array
    {
        $ids = collect($run->anomalies ?? [])->pluck('employee_id')->filter()->unique()->values();
        if ($ids->isEmpty()) {
            return [];
        }

        return \App\Core\Workforce\EmploymentContract::withoutGlobalScopes()->where('company_id', $run->company_id)
            ->whereIn('employee_id', $ids)->where('is_current', true)->pluck('work_model_key', 'employee_id')->all();
    }

    public static function statistics(int $companyId): array
    {
        $runs = PayrollRun::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->selectRaw('status, COUNT(*) as count, SUM(total_gross_cents) as total_gross, SUM(employee_count) as total_employees')
            ->groupBy('status')
            ->get()
            ->keyBy('status');

        $computed = PayrollRun::STATUS_COMPUTED;
        if (isset($runs[$computed])) {
            $periods = PayrollRun::withoutGlobalScopes()->where('company_id', $companyId)
                ->where('status', $computed)->get()->map(self::forDisplay(...));
            $runs[$computed]->total_gross = $periods->containsStrict('total_gross_cents', null) ? null : $periods->sum('total_gross_cents');
            $runs[$computed]->total_employees = $periods->sum('employee_count');
        }

        return [
            'calendar' => PayrollCalendar::forCompany($companyId),
            'by_status' => $runs->map(fn ($r) => [
                'count' => (int) $r->count,
                'total_gross_cents' => $r->total_gross === null ? null : (int) $r->total_gross,
                'total_employees' => (int) ($r->total_employees ?? 0),
            ])->toArray(),
            'total_runs' => $runs->sum('count'),
        ];
    }
}
