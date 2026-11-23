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
    public static function at(Employee $employee, string|\DateTimeInterface $date, bool $includeSigned = false): ?array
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
        $orig = $contract->metadata['original_terms'] ?? [];
        $values = [
            'contract_type' => $contract->contract_type,
            'work_model_key' => $orig['work_model_key'] ?? $contract->work_model_key,
            'weekly_hours' => array_key_exists('weekly_hours', $orig) ? ($orig['weekly_hours'] !== null ? (float) $orig['weekly_hours'] : null) : ($contract->weekly_hours !== null ? (float) $contract->weekly_hours : null),
            'start_date' => $contract->start_date?->toDateString(),
            'end_date' => array_key_exists('end_date', $orig) ? $orig['end_date'] : $contract->end_date?->toDateString(),
            'convention_collective_id' => array_key_exists('convention_collective_id', $orig) ? $orig['convention_collective_id'] : $contract->convention_collective_id,
            'job_role_id' => $orig['job_role_id'] ?? $employee->job_role_id,
            'work_location_id' => $contract->metadata['work_location_id'] ?? null,
            'classification' => $contract->metadata['classification'] ?? null,
            'conditions' => $contract->metadata['conditions'] ?? null,
        ];
        $origin = 'contract:'.$contract->id;
        $origins = array_fill_keys(array_keys($values), $origin);

        $plan = CompensationPlan::withoutGlobalScopes()->where('contract_id', $contract->id)
            ->where(fn ($q) => $q->whereNull('effective_from')->orWhereDate('effective_from', '<=', $day))
            ->where(fn ($q) => $q->whereNull('effective_until')->orWhereDate('effective_until', '>=', $day))
            ->orderByDesc('effective_from')->orderByDesc('id')->first();
        foreach (['compensation_type', 'base_salary_cents', 'hourly_rate_cents', 'daily_rate_cents'] as $k) {
            $values[$k] = $plan?->{$k};
            $origins[$k] = $plan ? ($plan->metadata['amendment_id'] ?? null ? 'amendment:'.$plan->metadata['amendment_id'] : $origin) : $origin;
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

        return ['contract' => $contract, 'values' => $values, 'origins' => $origins, 'amendments' => $amendments->pluck('id')->all()];
    }
}
