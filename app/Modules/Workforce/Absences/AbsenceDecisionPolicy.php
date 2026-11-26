<?php

namespace App\Modules\Workforce\Absences;

use App\Core\Models\User;
use App\Core\Workforce\Employee;
use App\Core\Workforce\LeaveRequest;
use App\Core\Workforce\LeaveType;

/**
 * ADR-910 R2 (GA-05, GA-31) — WHO may decide an absence, applied by the server (approve, reject, a declaration that
 * approves at once) :
 *  - never one's own absence (except the company owner, the employer himself — traced like any decision) ;
 *  - the type's « validated by » : `hr` = holds `workforce.leave_manage` ; `manager` = an approver whose perimeter
 *    includes the person (the perimeter itself is checked by the caller) ;
 *  - the type's « declarable by » for a declaration on behalf of someone (`manager` / `hr`).
 */
final class AbsenceDecisionPolicy
{
    /** null when allowed, the refusal message otherwise. */
    public static function decisionRefusal(User $actor, \App\Core\Models\Company $company, LeaveRequest $leave): ?string
    {
        $own = (int) Employee::withoutGlobalScopes()->where('company_id', $leave->company_id)->where('id', $leave->employee_id)->value('user_id') === (int) $actor->id;
        $owner = $actor->isOwnerOf($company);
        if ($own && ! $owner) {
            return __('absences.not_self');
        }
        if ($owner) {
            return null;
        }
        $type = LeaveType::withoutGlobalScopes()->where('company_id', $leave->company_id)->where('id', $leave->leave_type_id)->first();

        return self::allowed($type?->validated_by ?: ['manager', 'hr'], $actor, $company) ? null : __('absences.validator_required', ['who' => self::who($type?->validated_by ?: ['manager', 'hr'])]);
    }

    /** May this actor declare the type for someone else ? */
    public static function canDeclare(User $actor, \App\Core\Models\Company $company, LeaveType $type): bool
    {
        return $actor->isOwnerOf($company) || self::allowed($type->declarable_by ?: ['employee', 'manager', 'hr'], $actor, $company);
    }

    /** May a declaration by this actor be approved at once (the declarer also validates this type) ? */
    public static function canValidateType(User $actor, \App\Core\Models\Company $company, LeaveType $type): bool
    {
        return $actor->isOwnerOf($company) || self::allowed($type->validated_by ?: ['manager', 'hr'], $actor, $company);
    }

    private static function allowed(array $roles, User $actor, \App\Core\Models\Company $company): bool
    {
        $hr = $actor->hasCompanyPermission($company, 'workforce.leave_manage');

        return (in_array('hr', $roles, true) && $hr) || (in_array('manager', $roles, true) && $actor->hasCompanyPermission($company, 'workforce.leave_approve'));
    }

    private static function who(array $roles): string
    {
        return collect($roles)->map(fn ($r) => __('absences.actors.'.$r))->implode(' / ');
    }
}
