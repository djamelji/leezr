<?php

// ADR-967.2 — test application for the device races (loaded by every race process).
if (! class_exists('DeviceRaceApplication')) {
    class DeviceRaceApplication implements \App\Core\Devices\Contracts\DeviceApplication
    {
        public function key(): string { return 'race'; }
        public function label(): string { return 'race'; }
        public function ownerScopes(): array { return ['platform']; }
        public function capabilities(): array { return ['race.finance' => ['label' => 'Finance', 'permission' => 'view_billing']]; }
        public function configRules(): array { return []; }
    }
}
config(['devices.applications' => [DeviceRaceApplication::class]]);
app()->forgetInstance(\App\Core\Devices\DeviceApplicationRegistry::class);

/** Wait for the common start instant so that both processes really overlap. */
function race_barrier(): void
{
    $at = (float) (getenv('RACE_AT') ?: 0);
    while (microtime(true) < $at) {
        usleep(500);
    }
}
