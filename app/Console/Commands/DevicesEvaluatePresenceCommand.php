<?php

namespace App\Console\Commands;

use App\Core\Devices\DeviceAvailability;
use App\Core\Modules\ModuleGate;
use Illuminate\Console\Command;

/**
 * ADR-967.3 — devices availability sweep (every minute) : closes silent sessions, raises / resolves device.offline.
 * Module platform.devices off : nothing to supervise (no device can authenticate) ; the sweep pauses, and on
 * reactivation the supervision-gap grace prevents a burst of alerts for devices that could not report.
 */
class DevicesEvaluatePresenceCommand extends Command
{
    protected $signature = 'devices:evaluate-presence';

    protected $description = 'Device supervision: close silent sessions, raise and resolve availability alerts';

    public function handle(DeviceAvailability $availability): int
    {
        if (! ModuleGate::isEnabledGlobally('platform.devices')) {
            $this->info('platform.devices inactive : supervision paused.');

            return self::SUCCESS;
        }
        $r = $availability->evaluate();
        $this->info(sprintf('sessions closed %d, alerts raised %d, resolved %d, never seen %d%s%s', $r['sessions_closed'], $r['alerts_raised'],
            $r['alerts_resolved'], $r['never_seen'], $r['mass'] ? ', MASS' : '', $r['grace'] ? ', grace (supervision gap)' : ''));

        return self::SUCCESS;
    }
}
