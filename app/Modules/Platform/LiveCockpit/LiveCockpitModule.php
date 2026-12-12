<?php

namespace App\Modules\Platform\LiveCockpit;

use App\Core\Modules\Capabilities;
use App\Core\Modules\ModuleDefinition;
use App\Core\Modules\ModuleManifest;

/**
 * ADR-967.6 (LC-1) — LEEZR Live Cockpit, Platform scope. LC-1 : the metric registry and its administration section
 * Platform › Live Cockpit › Indicators. Access needs view_live_cockpit AND, for every metric, the permission of its
 * source screen (double filter) : access to the cockpit never grants the data it can present.
 *
 * Stores nothing (metrics are read from their owner modules, values only cached) : no table, no Data Extract provider.
 */
class LiveCockpitModule implements ModuleDefinition
{
    public static function manifest(): ModuleManifest
    {
        return new ModuleManifest(
            key: 'platform.live_cockpit',
            name: 'Live Cockpit',
            description: 'Real-time supervision of Leezr : canonical metrics, their definitions, sources and freshness',
            surface: 'structure',
            sortOrder: 11,
            capabilities: new Capabilities(
                navItems: [
                    // LC-1.3 (ADR-967.9) : fallback entry, only while the Device Manager (which offers the shared entry) is off
                    ['key' => 'liveCockpitMetrics', 'title' => 'Live Cockpit', 'to' => ['name' => 'platform-live-cockpit-metrics'], 'icon' => 'tabler-device-desktop-analytics', 'permission' => 'view_live_cockpit', 'group' => 'cockpit', 'sort' => 12, 'unlessModule' => 'platform.devices'],
                ],
                routeNames: ['platform-live-cockpit-metrics'],
            ),
            permissions: [
                ['key' => 'view_live_cockpit', 'label' => 'View Live Cockpit'],
            ],
            bundles: [
                [
                    'key' => 'live_cockpit.view',
                    'label' => 'Live Cockpit',
                    'hint' => 'Open the Live Cockpit ; each metric still requires the permission of its source.',
                    'permissions' => ['view_live_cockpit'],
                ],
            ],
            scope: 'admin',
            type: 'platform',
            iconRef: 'tabler-device-desktop-analytics',
        );
    }
}
