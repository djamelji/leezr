<?php

namespace App\Modules\Logistics\Shipments;

use App\Core\Modules\Capabilities;
use App\Core\Modules\ModuleDefinition;
use App\Core\Modules\ModuleManifest;

class ShipmentsModule implements ModuleDefinition
{
    public static function manifest(): ModuleManifest
    {
        return new ModuleManifest(
            key: 'logistics_shipments',
            domain: 'logistics', // R2.4 — functional domain (catalogue facets, presentation only)
            name: 'Shipments',
            description: 'Manage logistics shipments with status workflow',
            surface: 'operations',
            sortOrder: 100,
            capabilities: new Capabilities(
                priorityProviders: [\App\Modules\Logistics\Shipments\Home\ShipmentsHomePriorities::class], // ADR-776
                navItems: [
                    ['key' => 'shipments', 'title' => 'Shipments', 'to' => ['name' => 'company-shipments'], 'icon' => 'tabler-truck', 'permission' => 'shipments.view', 'surface' => 'operations', 'spaceLabel' => 'nav.groups.logistics'],
                    ['key' => 'my-deliveries', 'title' => 'My Deliveries', 'to' => ['name' => 'company-my-deliveries'], 'icon' => 'tabler-truck-delivery', 'permission' => 'shipments.view_own', 'excludePermission' => 'shipments.view', 'surface' => 'operations', 'spaceLabel' => 'nav.groups.logistics'], // ADR-391: nav only for drivers (excludePermission hides when user has full view)
                ],
                routeNames: ['company-shipments', 'company-shipments-create', 'company-shipments-id', 'company-my-deliveries', 'company-my-deliveries-id'],
                globalSearchSources: [\App\Modules\Logistics\Shipments\Search\ShipmentsGlobalSearchSource::class], // ADR-935
                searchEntries: [ // ADR-935
                    ['key' => 'search-shipment-create', 'kind' => 'action', 'title' => 'New shipment', 'to' => ['name' => 'company-shipments-create'], 'icon' => 'tabler-truck-delivery', 'permission' => 'shipments.create', 'surface' => 'operations', 'group' => 'activity'],
                ],
                middlewareKey: 'logistics_shipments',
            ),
            permissions: [
                ['key' => 'shipments.view', 'label' => 'View Shipments', 'hint' => 'See the shipments list and details.'],
                ['key' => 'shipments.create', 'label' => 'Create Shipments', 'hint' => 'Add new shipments to the system.'],
                ['key' => 'shipments.manage_status', 'label' => 'Manage Shipment Status', 'hint' => 'Update shipment status and workflow.'],
                ['key' => 'shipments.assign', 'label' => 'Assign Shipments', 'hint' => 'Assign shipments to team members.'],
                ['key' => 'shipments.view_own', 'label' => 'View Own Deliveries', 'hint' => 'See only shipments assigned to you.'],
                ['key' => 'shipments.manage_fields', 'inert' => true /* ADR-807 : guards nothing (ADR-800/806) — kept, see ADR-807 §2 */, 'label' => 'Manage Shipment Fields', 'is_admin' => true, 'hint' => 'Configure custom fields on shipments.'],
                ['key' => 'shipments.delete', 'inert' => true /* ADR-807 : guards nothing (ADR-800/806) — kept, see ADR-807 §2 */, 'label' => 'Delete Shipments', 'is_admin' => true, 'hint' => 'Permanently remove shipments from the system.'],
            ],
            bundles: [
                [
                    'key' => 'shipments.operations',
                    'label' => 'Shipment Operations',
                    'hint' => 'View, create, manage status, and assign shipments.',
                    'permissions' => ['shipments.view', 'shipments.create', 'shipments.manage_status', 'shipments.assign'],
                ],
                [
                    'key' => 'shipments.administration',
                    'label' => 'Shipment Administration',
                    'hint' => 'Configure custom fields and delete shipments.',
                    'permissions' => ['shipments.manage_fields', 'shipments.delete'],
                    'is_admin' => true,
                    'unwired' => true, // ADR-806 : no route, no screen uses these permissions (ADR-800) — advanced mode only
                ],
                [
                    'key' => 'shipments.delivery',
                    'label' => 'Delivery Operations',
                    'hint' => 'View assigned shipments and update their status.',
                    'permissions' => ['shipments.view_own', 'shipments.manage_status'],
                    'scope' => 'own', // ADR-806 : only shipments assigned to the person (status of others needs shipments.view)
                ],
            ],
            scope: 'company',
            type: 'addon',
            commercialStatus: 'available', // COM-FIX-01 (CF2) — qualifié à la vente : déclaration explicite (défaut = non vendable)
            compatibleJobdomains: ['logistique'],
            // ADR-806 — common module assistant : access only (the module executes no setting).
            setup: ['steps' => ['access', 'data'], 'readiness' => \App\Modules\Logistics\Shipments\Setup\ShipmentsSetupReadiness::class,
                'first_use' => \App\Modules\Logistics\Shipments\Setup\FirstShipmentFirstUse::class], // ADR-962.7
            // ADR-820 — l'exploitation identifie chaque chauffeur par l'identifiant que lui donne le client
            // donneur d'ordre (ex. un identifiant transporteur). Le module ne présume aucun nom de champ.
            dataNeeds: [[
                'key' => 'driver_identifier', 'label' => 'Driver identifier', 'type' => 'string',
                'hint' => 'Identifier of the driver used on delivery rounds and partner exports.',
                'population' => ['permission' => 'shipments.view_own'], 'unique' => true, 'blocks' => 'assign',
            ]],
            dataExtract: [\App\Modules\Logistics\Shipments\Extract\ShipmentsExtract::class], // P1a — Data Extract Engine
        );
    }
}
