<?php

namespace App\Modules\Workforce\Contract\Amendments;

use App\Core\Workforce\CompensationPlan;
use App\Core\Workforce\Employee;
use App\Core\Workforce\EmploymentContract;
use App\Core\Workforce\EmploymentContractAmendment;
use Carbon\CarbonImmutable;

/**
 * ADR-867 — THE single reader of an employee's contractual situation at a date:
 *   principal contract covering the date
 *   + amendments EFFECTIVE (status effective) with effective_date <= date, applied in effective_date order
 *   + the compensation plan in force at the date.
 * Every value carries its origin ("contract #12" or "amendment #3"). Nothing is ever rewritten: the contract keeps
 * its original terms, amendments stack by date — any past situation can be rebuilt.
 */
final class ContractSituation
{
    /**
     * @return array{contract: ?EmploymentContract, values: array<string, mixed>, origins: array<string, string>, amendments: int[]}|null
     */
    public static function at(Employee $employee, string|\DateTimeInterface $date, bool $includeSigned = false, bool $originalOnly = false): ?array
    {
        $day = CarbonImmutable::parse($date)->toDateString();
        $contract = EmploymentContract::withoutGlobalScopes()->where('company_id', $employee->company_id)->where('employee_id', $employee->id)
            ->whereNotIn('status', [EmploymentContract::STATUS_CANCELLED, EmploymentContract::STATUS_DRAFT])
            ->whereDate('start_date', '<=', $day)
            ->where(fn ($q) => $q->whereNull('end_date')->orWhereDate('end_date', '>=', $day))
            ->orderByDesc('start_date')->first();
        if (! $contract) {
            return null;
        }

        // Original terms frozen when the first amendment was applied (live columns then follow the amendments).
        // C2 : fields not frozen by an older application (metadata terms, C2 columns) are rebuilt from the `before` of the
        // first amendment that changed them — never read from the live value an amendment may already have rewritten.
        $orig = $contract->metadata['original_terms'] ?? [];
        $applied = EmploymentContractAmendment::withoutGlobalScopes()->where('contract_id', $contract->id)
            ->where('status', EmploymentContractAmendment::STATUS_EFFECTIVE)->orderBy('effective_date')->orderBy('id')->get(['id', 'changes']);
        $original = function (string $field, mixed $live) use ($orig, $applied) {
            if (array_key_exists($field, $orig)) {
                return $orig[$field];
            }
            foreach ($applied as $a) {
                foreach ($a->changes ?? [] as $c) {
                    if (($c['field'] ?? null) === $field) {
                        return $c['before'] ?? null;
                    }
                }
            }

            return $live;
        };
        $meta = $contract->metadata ?? [];
        $values = [
            'contract_type' => $contract->contract_type,
            'work_model_key' => $original('work_model_key', $contract->work_model_key),
            'weekly_hours' => ($w = $original('weekly_hours', $contract->weekly_hours)) !== null ? (float) $w : null,
            'start_date' => $contract->start_date?->toDateString(),
            'end_date' => $original('end_date', $contract->end_date?->toDateString()),
            'convention_collective_id' => $original('convention_collective_id', $contract->convention_collective_id),
            'job_role_id' => $original('job_role_id', $employee->job_role_id),
            'work_location_id' => $original('work_location_id', $meta['work_location_id'] ?? null),
            'classification' => $original('classification', $meta['classification'] ?? null),
            'conditions' => $original('conditions', $meta['conditions'] ?? null),
            // C2 (ADR-907)
            'time_basis' => $original('time_basis', $contract->time_basis),
            'forfait_days' => ($d = $original('forfait_days', $contract->forfait_days)) !== null ? (int) $d : null,
            // Lot 4 — the CONTRACTUAL reference period / volume of a package (never a legal value)
            'forfait_reference_start' => $original('forfait_reference_start', $contract->forfait_reference_start ?? null),
            'forfait_hours_volume' => ($hv = $original('forfait_hours_volume', $contract->forfait_hours_volume ?? null)) !== null ? (float) $hv : null,
            'forfait_hours_period' => $original('forfait_hours_period', $contract->forfait_hours_period ?? null),
            'professional_category' => $original('professional_category', $contract->professional_category),
            'classification_coefficient' => $original('classification_coefficient', $contract->classification_coefficient),
            'establishment_id' => ($e = $original('establishment_id', $contract->establishment_id)) !== null ? (int) $e : null,
            'category_ref_id' => ($cr = $original('category_ref_id', $contract->category_ref_id)) !== null ? (int) $cr : null, // C2.1
        ];
        $origin = 'contract:'.$contract->id;
        $origins = array_fill_keys(array_keys($values), $origin);

        $plan = CompensationPlan::withoutGlobalScopes()->where('contract_id', $contract->id)
            ->where(fn ($q) => $q->whereNull('effective_from')->orWhereDate('effective_from', '<=', $day))
            ->where(fn ($q) => $q->whereNull('effective_until')->orWhereDate('effective_until', '>=', $day))
            ->orderByDesc('effective_from')->orderByDesc('id')->first();
        foreach (['compensation_type', 'base_salary_cents', 'hourly_rate_cents', 'daily_rate_cents', 'benefits'] as $k) {
            $values[$k] = $plan?->{$k};
            $origins[$k] = $plan ? ($plan->metadata['amendment_id'] ?? null ? 'amendment:'.$plan->metadata['amendment_id'] : $origin) : $origin;
        }

        if ($originalOnly) { // the signed terms, before any amendment (C2 : frozen once at the first application)
            return ['contract' => $contract, 'values' => $values, 'origins' => $origins, 'amendments' => []];
        }
        $statuses = $includeSigned ? [EmploymentContractAmendment::STATUS_EFFECTIVE, EmploymentContractAmendment::STATUS_SIGNED] : [EmploymentContractAmendment::STATUS_EFFECTIVE];
        $amendments = EmploymentContractAmendment::withoutGlobalScopes()->where('contract_id', $contract->id)
            ->whereIn('status', $statuses)->whereDate('effective_date', '<=', $day)
            ->orderBy('effective_date')->orderBy('id')->get();
        foreach ($amendments as $a) {
            foreach ($a->changes ?? [] as $change) {
                $field = $change['field'] ?? null;
                if ($field === null || ! array_key_exists($field, EmploymentContractAmendment::FIELDS)) {
                    continue;
                }
                $values[$field] = $change['after'] ?? null;
                $origins[$field] = 'amendment:'.$a->id;
            }
        }

        // C2 : one type per term, whatever its source (an amendment stores JSON numbers)
        foreach (['weekly_hours' => 'float', 'forfait_hours_volume' => 'float', 'forfait_days' => 'int', 'establishment_id' => 'int', 'category_ref_id' => 'int', 'convention_collective_id' => 'int', 'job_role_id' => 'int', 'work_location_id' => 'int'] as $k => $type) {
            if (isset($values[$k]) && is_numeric($values[$k])) {
                $values[$k] = $type === 'float' ? (float) $values[$k] : (int) $values[$k];
            }
        }

        return ['contract' => $contract, 'values' => $values, 'origins' => $origins, 'amendments' => $amendments->pluck('id')->all()];
    }
}
