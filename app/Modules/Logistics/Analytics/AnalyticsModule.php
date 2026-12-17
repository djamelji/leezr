<?php

namespace App\Modules\Logistics\Analytics;

use App\Core\Modules\Capabilities;
use App\Core\Modules\ModuleDefinition;
use App\Core\Modules\ModuleManifest;

class AnalyticsModule implements ModuleDefinition
{
    public static function manifest(): ModuleManifest
    {
        return new ModuleManifest(
            key: 'logistics_analytics',
            domain: 'logistics', // R2.4 — functional domain (catalogue facets, presentation only)
            name: 'Logistics Analytics',
            description: 'Advanced analytics and reporting for logistics operations',
            surface: 'operations',
            sortOrder: 130,
            capabilities: new Capabilities(
                navItems: [],
                routeNames: [],
            ),
            permissions: [],
            bundles: [],
            scope: 'company',
            type: 'addon',
            requires: ['logistics_shipments'],
            minPlan: 'business',
            compatibleJobdomains: ['logistique'],
            // ADR-732 (P0-A) : déclaré mais NON livré (aucune capacité) → « En préparation », jamais vendable.
            commercialStatus: 'preview',
        );
    }
}
