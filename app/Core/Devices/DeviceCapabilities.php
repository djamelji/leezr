<?php

namespace App\Core\Devices;

use App\Core\Devices\Contracts\DeviceApplication;
use App\Core\Devices\Models\Device;

/**
 * ADR-967 — the closed capability catalog of a device and its ceiling.
 *
 * - Intrinsic capabilities (heartbeat, reading its own configuration) belong to every active device.
 * - Application capabilities come ONLY from the DeviceApplication declaration, and each one can be granted only by an
 *   approver who holds the permission it names (no privilege created by a machine identity).
 * - The approver check is a callable : the Core never depends on a Platform or Company user model.
 * - reevaluate() lists what a device holds that is no longer covered (capability withdrawn from the catalog, approver
 *   who lost the permission, left the team or was disabled — ChatGPT review B). The caller suspends the device.
 */
final class DeviceCapabilities
{
    public const INTRINSIC = ['device.heartbeat', 'device.config.read'];

    public function __construct(private readonly DeviceApplicationRegistry $applications) {}

    /**
     * Validate a grant at approval time.
     *
     * @param  list<string>  $requested
     * @param  callable(string): bool  $approverHolds  permission key => whether the approver holds it now
     * @return list<string> the capabilities to store (intrinsic + requested, sorted, unique)
     */
    public function grant(DeviceApplication $application, array $requested, callable $approverHolds): array
    {
        $catalog = $application->capabilities();
        foreach (array_unique($requested) as $capability) {
            if (in_array($capability, self::INTRINSIC, true)) {
                continue;
            }
            if (! isset($catalog[$capability])) {
                throw new \DomainException("Capability « $capability » is not declared by application « {$application->key()} ».");
            }
            if (! $approverHolds($catalog[$capability]['permission'])) {
                throw new \DomainException("The approver does not hold « {$catalog[$capability]['permission']} », required to grant « $capability ».");
            }
        }

        $granted = array_values(array_unique([...self::INTRINSIC, ...$requested]));
        sort($granted);

        return $granted;
    }

    /**
     * Capabilities the device holds that are no longer covered.
     *
     * @param  callable(string): bool  $approverHolds  evaluated against the approver as they are TODAY (false if gone)
     * @return list<string>
     */
    public function uncovered(Device $device, callable $approverHolds): array
    {
        return $this->uncoveredGrant($device->application_key, $device->capabilities ?? [], $approverHolds);
    }

    /** Same check on a grant that is not yet a device (ADR-967.2 : re-checked when credentials are issued). */
    public function uncoveredGrant(?string $applicationKey, array $capabilities, callable $approverHolds): array
    {
        $application = $applicationKey ? $this->applications->find($applicationKey) : null;
        $catalog = $application?->capabilities() ?? [];
        $uncovered = [];
        foreach ($capabilities as $capability) {
            if (in_array($capability, self::INTRINSIC, true)) {
                continue;
            }
            if (! isset($catalog[$capability]) || ! $approverHolds($catalog[$capability]['permission'])) {
                $uncovered[] = $capability;
            }
        }

        return $uncovered;
    }
}
