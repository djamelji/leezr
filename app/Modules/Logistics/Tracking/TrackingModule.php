<?php

namespace App\Modules\Logistics\Tracking;

use App\Core\Modules\Capabilities;
use App\Core\Modules\ModuleDefinition;
use App\Core\Modules\ModuleManifest;

class TrackingModule implements ModuleDefinition
{
    public static function manifest(): ModuleManifest
    {
        return new ModuleManifest(
            key: 'logistics_tracking',
            domain: 'logistics', // R2.4 — functional domain (catalogue facets, presentation only)
            name: 'Real-Time Tracking',
            description: 'Real-time shipment tracking and notifications',
            surface: 'operations',
            sortOrder: 110,
            capabilities: new Capabilities(
                navItems: [],
                routeNames: [],
            ),
            permissions: [],
            bundles: [],
            scope: 'company',
            type: 'addon',
            requires: ['logistics_shipments'],
            compatibleJobdomains: ['logistique'],
            // ADR-732 (P0-A) : déclaré mais NON livré (aucune capacité) → « En préparation », jamais vendable.
            commercialStatus: 'preview',
        );
    }
}
