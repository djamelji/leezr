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
            ->with('createdBy:id,first_name,last_name');

        // ADR-962.34 (H4.2) — « open » = what the driver still has to finish : the delivery under way first, then the
        // planned ones by date (read filter only : the same assignment scope, no rule changed)
        if ($status === 'open') {
            $query->whereIn('status', [Shipment::STATUS_IN_TRANSIT, Shipment::STATUS_PLANNED])
                ->orderByRaw('CASE WHEN status = ? THEN 0 ELSE 1 END', [Shipment::STATUS_IN_TRANSIT]);
        } elseif ($status) {
            $query->where('status', $status);
        }
        $query->orderBy('scheduled_at');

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
