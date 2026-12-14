<?php

namespace App\Modules\Logistics\Shipments;

use App\Core\Fields\FunctionActivityEvidence;
use App\Core\Models\Shipment;

/**
 * ADR-861 — who actually drives : people with a delivery in progress, or assigned a delivery in the last 90 days
 * (the manager who drives now and then counts ; an old delivery from last year does not).
 */
final class ShipmentsDrivingEvidence implements FunctionActivityEvidence
{
    public const WINDOW_DAYS = 90;

    /** M-D.3 — the evidence counts only for a company where this module is active */
    public const MODULE = 'logistics_shipments';

    public static function holders(int $companyId): array
    {
        // ADR-956 — the employee is the reference : its CURRENT account (if any), else the legacy account mirror
        return Shipment::withoutGlobalScopes()->from('shipments')->where('shipments.company_id', $companyId)
            ->leftJoin('workforce_employees as e', fn ($j) => $j->on('e.id', '=', 'shipments.assigned_employee_id')->on('e.company_id', '=', 'shipments.company_id'))
            ->where(fn ($q) => $q->whereIn('shipments.status', [Shipment::STATUS_PLANNED, Shipment::STATUS_IN_TRANSIT])
                ->orWhere(fn ($r) => $r->where('shipments.status', '!=', Shipment::STATUS_CANCELED)->where('shipments.updated_at', '>=', now()->subDays(self::WINDOW_DAYS))))
            ->selectRaw('CASE WHEN shipments.assigned_employee_id IS NULL THEN shipments.assigned_to_user_id ELSE e.user_id END AS uid')
            ->pluck('uid')->filter()->map(fn ($v) => (int) $v)->unique()->values()->all();
    }
}
