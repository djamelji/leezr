<?php

namespace App\Core\Workforce\Conventions;

use App\Core\Models\Company;
use App\Core\Workforce\EmploymentContract;
use App\Core\Workforce\Establishment;

/**
 * C2.1 (ADR-907) — THE resolution of the convention applicable to an employee, shared by the working-time and payroll
 * engines. Read on the contract AS IT STANDS at the date (DatedContract). Order : a justified exception on the contract →
 * the convention of the contract's establishment (its real activity, justified) → the convention confirmed by the
 * company. Never deduced from the JobDomain nor from the position.
 *
 * @return array{id: ?int, origin: string, reason: ?string, establishment_id: ?int, activity: ?string}
 */
final class ApplicableConvention
{
    public static function resolve(Company $company, ?EmploymentContract $contract): array
    {
        if ($contract?->convention_collective_id) {
            return ['id' => (int) $contract->convention_collective_id, 'origin' => $contract->convention_exception_reason ? 'contract_exception' : 'contract_unjustified',
                'reason' => $contract->convention_exception_reason, 'establishment_id' => null, 'activity' => null];
        }
        if ($contract?->establishment_id) {
            $est = Establishment::withoutGlobalScopes()->where('company_id', $company->id)->where('id', $contract->establishment_id)->first(['id', 'convention_collective_id', 'activity_label', 'convention_justification']);
            if ($est?->convention_collective_id) {
                return ['id' => (int) $est->convention_collective_id, 'origin' => 'establishment', 'reason' => $est->convention_justification,
                    'establishment_id' => (int) $est->id, 'activity' => $est->activity_label];
            }
        }
        if ($company->default_convention_collective_id) {
            return ['id' => (int) $company->default_convention_collective_id, 'origin' => $company->convention_confirmed_at ? 'company_confirmed' : 'company_unconfirmed',
                'reason' => null, 'establishment_id' => null, 'activity' => null];
        }

        return ['id' => null, 'origin' => $company->convention_confirmed_at ? 'company_none' : 'company_unconfirmed', 'reason' => null, 'establishment_id' => null, 'activity' => null];
    }
}
