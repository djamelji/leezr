<?php

namespace App\Core\Devices;

use App\Core\Audit\AuditAction;
use App\Core\Devices\Contracts\DeviceCoveragePolicy;
use App\Core\Devices\Models\Device;
use Illuminate\Support\Facades\Log;

/**
 * ADR-967.1 — are a device's capabilities still covered by its responsible operator ? (ChatGPT review B)
 *
 * Two protections :
 * 1. at EVERY device request (DeviceBearerAuthenticator) : an uncovered device is refused, even if no event arrived ;
 * 2. proactively, after an RBAC change (afterRbacChange, called after commit by Roles / Users) : uncovered devices
 *    are suspended by the system. Rights given back later never reactivate a device.
 */
final class DeviceCoverage
{
    /** @var array<string, DeviceCoveragePolicy> */
    private array $policies = [];

    public function __construct(private readonly DeviceCapabilities $capabilities, private readonly DeviceLifecycle $lifecycle) {}

    /** @return list<string> capabilities no longer covered */
    public function uncovered(Device $device): array
    {
        $policy = $this->policy($device->owner_scope);

        return $this->capabilities->uncovered($device, fn (string $permission) => $policy->operatorHolds($device->responsible_user_id, $permission));
    }

    public function covers(Device $device): bool
    {
        return $this->uncovered($device) === [];
    }

    /**
     * ADR-967.2 — may credentials be issued NOW for this grant ? Application still declared, responsible operator
     * still existing and active, every capability still covered. An approval never outlives the rights behind it.
     */
    public function grantStillValid(string $ownerScope, ?int $responsibleId, ?string $applicationKey, array $capabilities): bool
    {
        if ($applicationKey === null || app(DeviceApplicationRegistry::class)->find($applicationKey) === null || $responsibleId === null) {
            return false;
        }
        $policy = $this->policy($ownerScope);
        if (! $policy->operatorIsActive($responsibleId)) {
            return false;
        }

        return $this->capabilities->uncoveredGrant($applicationKey, $capabilities, fn (string $p) => $policy->operatorHolds($responsibleId, $p)) === [];
    }

    public function deviceStillValid(Device $device): bool
    {
        return $this->grantStillValid($device->owner_scope, $device->responsible_user_id, $device->application_key, $device->capabilities ?? []);
    }

    /**
     * Called by every Platform RBAC mutation path (role permissions, operator roles, operator deletion), AFTER its
     * commit and outside its transaction. Never throws : the RBAC change itself must never fail because of devices.
     * Proactive only — the effective control is the per-request coverage check.
     */
    public static function afterRbacCommit(): void
    {
        try {
            \Illuminate\Support\Facades\DB::afterCommit(fn () => app(self::class)->afterRbacChange());
        } catch (\Throwable $e) {
            Log::warning('[devices] could not schedule the coverage re-evaluation', ['error' => $e->getMessage()]);
        }
    }

    /** Suspend every usable device that is no longer covered. Never throws : an RBAC mutation must never fail because of devices. */
    public function afterRbacChange(): int
    {
        $suspended = 0;
        try {
            Device::query()->where('status', DeviceStatus::ACTIVE)->each(function (Device $device) use (&$suspended) {
                $uncovered = $this->uncovered($device);
                if ($uncovered !== []) {
                    $this->lifecycle->suspend($device, 'Capabilities no longer covered : '.implode(', ', $uncovered), DeviceActor::system(),
                        AuditAction::DEVICE_COVERAGE_LOST);
                    $suspended++;
                }
            });
        } catch (\Throwable $e) {
            Log::warning('[devices] coverage re-evaluation failed (the per-request check still applies)', ['error' => $e->getMessage()]);
        }

        return $suspended;
    }

    private function policy(string $ownerScope): DeviceCoveragePolicy
    {
        if (! isset($this->policies[$ownerScope])) {
            $class = config("devices.coverage_policies.$ownerScope") ?? throw new \DomainException("No device coverage policy for scope « $ownerScope ».");
            $this->policies[$ownerScope] = app($class);
        }

        return $this->policies[$ownerScope];
    }
}
