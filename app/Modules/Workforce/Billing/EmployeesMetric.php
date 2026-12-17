<?php

namespace App\Modules\Workforce\Billing;

use App\Core\Billing\Metrics\BusinessMetric;
use App\Core\Billing\Metrics\MetricCount;
use App\Core\Models\Company;
use App\Core\Workforce\Employee;
use App\Core\Workforce\EmploymentSituation;
use Carbon\CarbonImmutable;

/**
 * BILL-SEAT-01 — the « employees » metric (per-seat price of Workforce and Payroll), DECISIONS Q2 → Q5.
 *
 * Counted on day D : the company's employee files whose canonical situation on D counts in the workforce
 * (EmploymentSituation::countsInWorkforce : in post, absent, departing until the effective end — a mutual termination
 * awaiting approval stays departing, Q4 ; a future or not finalised hire is « arriving », not counted, Q3) and whose
 * EFFECTIVE worker status is not independent nor contractor (Q2) ; a status to confirm counts only on an employment
 * contract (ruling 2026-12-17, I2). An administrator counts only through an employee file
 * of the population (Q5) : accounts, memberships and invitations are never read (MemberQuota is not a billing source).
 *
 * Tenant scope : explicit company_id, no ambient tenant context. Cost : SQL pre-filter, then the exact PHP rule on the
 * candidates with their current contract eager-loaded (the pre-filter removes the « arriving » files, the only ones for
 * which EmploymentSituation::of reads contracts) — no query per row.
 */
final class EmployeesMetric implements BusinessMetric
{
    public function key(): string
    {
        return 'employees';
    }

    public function definition(): string
    {
        return 'Salariés de la société en poste, absents ou en départ jusqu\'à la fin effective du contrat, hors prestataires et indépendants';
    }

    public function source(): string
    {
        return 'workforce_employees + EmploymentSituation::countsInWorkforce + Employee::workerStatus';
    }

    public function tenantScope(): string
    {
        return 'company';
    }

    public function referenceDate(): string
    {
        return 'day';
    }

    public function count(Company $company, CarbonImmutable $at): MetricCount
    {
        $day = $at->startOfDay();
        $breakdown = ['active' => 0, 'absent' => 0, 'departing' => 0, 'excluded_non_employee' => 0];

        Employee::withoutGlobalScopes()->where('company_id', $company->id)
            ->whereNull('preparatory_at')
            ->where(fn ($q) => $q->whereNull('hire_date')->orWhereDate('hire_date', '<=', $day->toDateString()))
            ->where('status', '!=', Employee::STATUS_INACTIVE)
            ->with('currentContract')
            ->chunkById(500, function ($employees) use ($day, &$breakdown) {
                foreach ($employees as $e) {
                    $situation = EmploymentSituation::of($e, $day)['situation'];
                    if (! EmploymentSituation::countsInWorkforce($situation)) {
                        continue;
                    }
                    $status = $e->workerStatus();
                    // ruling 2026-12-17 (I2) : a status « to confirm » counts ONLY when the file is an effective employment
                    // relationship (its current contract is an employment contract) — the status alone is not enough
                    $employment = in_array($e->currentContract?->contract_type, Employee::EMPLOYMENT_CONTRACTS, true);
                    if (in_array($status, ['independent', 'contractor'], true) || ($status === 'to_confirm' && ! $employment)) {
                        $breakdown['excluded_non_employee']++;

                        continue;
                    }
                    $breakdown[$situation]++;
                }
            });

        return new MetricCount('employees', (int) $company->id, $day->toDateString(),
            $breakdown['active'] + $breakdown['absent'] + $breakdown['departing'], $breakdown);
    }
}
