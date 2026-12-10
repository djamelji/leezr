<?php

namespace App\Modules\Workforce\ReadModels;

use App\Core\Workforce\LeaveType;
use Illuminate\Support\Collection;

class LeaveTypeReadModel
{
    public static function forCompany(int $companyId): Collection
    {
        return LeaveType::withoutCompanyScope()
            ->where('company_id', $companyId)
            ->where('enabled', true)
            ->when(\App\Core\System\SchemaGate::ready('absences'), fn ($q) => $q->whereNull('archived_at'))
            ->orderBy('sort_order')
            ->get(array_merge(['id', 'code', 'name', 'description', 'accrual_mode',
                    'annual_entitlement_hundredths', 'max_balance_hundredths',
                    'carry_over_hundredths', 'requires_approval', 'is_paid',
                    'is_system', 'sort_order'], \App\Core\System\SchemaGate::ready('absences') // Finalisation 2 : the policy, for the forms
                    ? ['category', 'durations', 'counting_unit', 'justification_policy', 'justification_delay_hours', 'min_notice_days', 'extendable', 'declarable_by'] : []));
    }

    public static function allForCompany(int $companyId): Collection
    {
        return LeaveType::withoutCompanyScope()
            ->where('company_id', $companyId)
            ->orderBy('sort_order')
            ->get();
    }
}
