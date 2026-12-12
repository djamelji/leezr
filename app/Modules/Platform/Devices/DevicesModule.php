<?php

namespace App\Modules\Platform\Devices;

use App\Core\Modules\Capabilities;
use App\Core\Modules\ModuleDefinition;
use App\Core\Modules\ModuleManifest;

/**
 * ADR-967 — Device Manager (Platform scope). DM-1A : manifest and rights ; DM-2 pairing ; DM-3 screens (ADR-967.5). manage_devices approves, suspends and revokes devices : explicit grant only
 * (PlatformPermissionCatalog::EXPLICIT_GRANT_ONLY), never offered automatically to a role.
 *
 * Its tables (platform_devices*) carry no company_id and no foreign key to a tenant table : outside the Data Extract
 * tenant invariant, hence no dataExtract provider. Retention : config/devices.php.
 */
class DevicesModule implements ModuleDefinition
{
    public static function manifest(): ModuleManifest
    {
        return new ModuleManifest(
            key: 'platform.devices',
            name: 'Device Manager',
            description: 'Paired devices (screens, tablets, dedicated hardware) : identity, approval, revocation, supervision',
            surface: 'structure',
            sortOrder: 64,
            capabilities: new Capabilities(
                navItems: [
                    // LC-1.3 (ADR-967.9) : ONE entry, Platform › Live Cockpit (overview, devices, metrics). The Device
                    // Manager offers it, so switching the Live Cockpit off never makes a device unmanageable ; each
                    // section keeps its own permissions (the entry shows when at least one section is allowed).
                    ['key' => 'liveCockpit', 'title' => 'Live Cockpit', 'to' => ['name' => 'platform-live-cockpit-overview'], 'icon' => 'tabler-device-desktop-analytics', 'anyPermission' => ['view_devices', 'manage_devices', 'view_live_cockpit'], 'group' => 'cockpit', 'sort' => 12],
                ],
                routeNames: ['platform-live-cockpit-overview', 'platform-live-cockpit-devices', 'platform-live-cockpit-devices-id', 'platform-live-cockpit-devices-id-content', 'platform-live-cockpit-devices-pair'],
            ),
            permissions: [
                ['key' => 'view_devices', 'label' => 'View Devices'],
                ['key' => 'manage_devices', 'label' => 'Approve, Suspend & Revoke Devices'],
            ],
            bundles: [
                [
                    'key' => 'devices.full',
                    'label' => 'Device Management',
                    'hint' => 'See devices, approve pairings, suspend and revoke devices.',
                    'permissions' => ['view_devices', 'manage_devices'],
                ],
                [
                    'key' => 'devices.readonly',
                    'label' => 'Devices Read-Only',
                    'hint' => 'See devices, their state and their history.',
                    'permissions' => ['view_devices'],
                ],
            ],
            scope: 'admin',
            type: 'platform',
            iconRef: 'tabler-device-tablet',
        );
    }
}
