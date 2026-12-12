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
                    // ADR-967.5 (DM-3) : Platform › Devices ; readers and managers alike
                    ['key' => 'devices', 'title' => 'Devices', 'to' => ['name' => 'platform-devices'], 'icon' => 'tabler-device-tablet', 'anyPermission' => ['view_devices', 'manage_devices'], 'group' => 'system', 'sort' => 64],
                ],
                routeNames: ['platform-devices', 'platform-devices-id', 'platform-devices-pair'],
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
