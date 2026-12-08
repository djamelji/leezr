<?php

namespace App\Modules\Logistics\Shipments\UseCases;

use App\Core\Models\Company;
use App\Core\Models\Membership;
use App\Core\Models\Shipment;
use App\Core\Workforce\Employee;

class AssignShipment
{
    /**
     * ADR-956 (lot D) — assign (or unassign) a shipment to a PERSON : an employee of the company, with or without an
     * account (the Employee is the person, the Membership only the access to the software — no account is ever
     * created). The account of that person, when there is one, is kept in `assigned_to_user_id` so that the driver's
     * own space keeps working. Legacy : a member WITHOUT an employee record can still be assigned by account.
     *
     * @throws \InvalidArgumentException if the person is not an active employee / member of the company
     */
    public static function handle(Company $company, int $shipmentId, ?int $userId, ?int $employeeId = null): Shipment
    {
        $shipment = Shipment::where('company_id', $company->id)->findOrFail($shipmentId);
        $needs = new \App\Core\Modules\Data\ModuleDataNeeds($company);

        if ($employeeId !== null) {
            $employee = Employee::withoutGlobalScopes()->where('company_id', $company->id)->find($employeeId);
            if (! $employee || $employee->status === Employee::STATUS_TERMINATED) {
                throw new \InvalidArgumentException(__('shipments.assignee_not_in_company'));
            }
            // ADR-820 : seule l'affectation dépend de l'identifiant chauffeur, et seulement si la société l'a associé.
            $needs->assertAvailableForEmployee('logistics_shipments', 'assign', $employee);
            $shipment->update(['assigned_employee_id' => $employee->id, 'assigned_to_user_id' => $employee->user_id]);
        } elseif ($userId !== null) {
            if (! Membership::where('company_id', $company->id)->where('user_id', $userId)->exists()) {
                throw new \InvalidArgumentException(__('shipments.assignee_not_in_company'));
            }
            $needs->assertAvailable('logistics_shipments', 'assign', $userId);
            $employee = Employee::withoutGlobalScopes()->where('company_id', $company->id)->where('user_id', $userId)->first();
            $shipment->update(['assigned_employee_id' => $employee?->id, 'assigned_to_user_id' => $userId]);
        } else {
            $shipment->update(['assigned_employee_id' => null, 'assigned_to_user_id' => null]);
        }

        return $shipment;
    }
}
