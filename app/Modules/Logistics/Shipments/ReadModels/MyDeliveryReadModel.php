<?php

namespace App\Modules\Logistics\Shipments\ReadModels;

use App\Core\Models\Company;
use App\Core\Models\Shipment;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

class MyDeliveryReadModel
{
    /**
     * Paginated list of shipments assigned to a specific user within a company.
     */
    public static function list(
        Company $company,
        int $userId,
        ?string $status = null,
        int $perPage = 15,
    ): LengthAwarePaginator {
        $query = Shipment::where('company_id', $company->id)
            ->forUser($userId) // ADR-956 : assigned to this account or to its person
            ->with('createdBy:id,first_name,last_name')
            ->orderBy('scheduled_at');

        if ($status) {
            $query->where('status', $status);
        }

        return $query->paginate($perPage);
    }

    /**
     * Single shipment by ID, scoped to company + assignment.
     */
    public static function find(Company $company, int $userId, int $id): Shipment
    {
        $shipment = Shipment::where('company_id', $company->id)
            ->forUser($userId) // ADR-956
            ->with('createdBy:id,first_name,last_name', 'assignedTo:id,first_name,last_name', 'assignedEmployee')
            ->findOrFail($id);
        ShipmentReadModel::present($company, [$shipment]); // ADR-822 : le livreur voit SON identifiant

        return $shipment;
    }
}
