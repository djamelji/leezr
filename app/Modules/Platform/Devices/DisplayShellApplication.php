<?php

namespace App\Modules\Platform\Devices;

use App\Core\Devices\Contracts\DeviceApplication;

/**
 * ADR-967.5 (DM-3) — the generic display shell (/display) : pairing, token rotation, heartbeat, reconnection,
 * re-pairing. It shows no business content and reads nothing beyond the device's own state, so it declares NO
 * capability : the intrinsic ones (device.heartbeat, device.config.read) are all it needs (ChatGPT DM-3 arbitration C).
 * Not a sellable shell (ADR-566) : it is the technical client on which LC-1 and later applications will be loaded.
 */
class DisplayShellApplication implements DeviceApplication
{
    public function key(): string
    {
        return 'display_shell';
    }

    public function label(): string
    {
        return 'devices.applications.display_shell';
    }

    public function ownerScopes(): array
    {
        return ['platform'];
    }

    public function capabilities(): array
    {
        return [];
    }

    public function configRules(): array
    {
        return [];
    }
}
