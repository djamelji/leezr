<?php

namespace App\Modules\Logistics\Shipments\Search;

use App\Core\Home\HomeContext;
use App\Core\Models\Shipment;
use App\Core\Search\GlobalSearchSource;
use App\Core\Search\SearchTerm;

/**
 * ADR-935 — shipments, with the module's two explicit scopes (ADR-806/807) : COLLECTIVE (shipments.view, any
 * shipment of the company, opens the management screen) or OWN (shipments.view_own, assigned to the viewer only,
 * opens « my deliveries »). Never both widened : a driver never finds another driver's delivery.
 */
class ShipmentsGlobalSearchSource implements GlobalSearchSource
{
    public function key(): string
    {
        return 'shipments';
    }

    public function search(HomeContext $viewer, SearchTerm $term, int $limit): array
    {
        $collective = $viewer->can('shipments.view');
        if (! $collective && ! $viewer->can('shipments.view_own')) {
            return [];
        }
        $like = $term->like();

        return Shipment::where('company_id', $viewer->company->id)
            ->when(! $collective, fn ($q) => $q->where('assigned_to_user_id', $viewer->user->id))
            ->where(fn ($q) => $q->where('reference', 'like', $like)->orWhere('destination_address', 'like', $like))
            ->latest('id')->limit($limit)->get(['id', 'reference', 'status', 'destination_address'])
            ->map(fn (Shipment $s) => ['id' => 'shipment-'.$s->id, 'title' => (string) $s->reference,
                'subtitle' => mb_strimwidth((string) $s->destination_address, 0, 60, '…') ?: null, 'icon' => 'tabler-truck', 'status' => $s->status,
                'to' => ['name' => $collective ? 'company-shipments-id' : 'company-my-deliveries-id', 'params' => ['id' => $s->id]]])
            ->all();
    }
}
