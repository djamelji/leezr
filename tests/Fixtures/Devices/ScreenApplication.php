<?php

namespace Tests\Fixtures\Devices;

use App\Core\Devices\Contracts\DeviceApplication;

/** Test device application (ADR-967.x tests) : two capabilities mapped to Platform permissions. */
class ScreenApplication implements DeviceApplication
{
    public function key(): string
    {
        return 'screen';
    }

    public function label(): string
    {
        return 'devices.apps.screen';
    }

    public function ownerScopes(): array
    {
        return ['platform'];
    }

    public function capabilities(): array
    {
        return [
            'screen.finance' => ['label' => 'Finance', 'permission' => 'view_billing'],
            'screen.health' => ['label' => 'Health', 'permission' => 'view_system_health'],
        ];
    }

    public function configRules(): array
    {
        return [];
    }
}
