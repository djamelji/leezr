<?php

namespace App\Core\Devices;

use App\Core\Audit\AuditAction;
use App\Core\Devices\Contracts\DeviceCoveragePolicy;
use App\Core\Devices\Models\Device;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * ADR-967.1 — are a device's capabilities still covered by its responsible operator ? (ChatGPT review B)
 *
 * ADR-967.15 (owner arbitration, after the P0 diagnosis) — GRANULAR withdrawal :
 * - the device's FUNDAMENTAL authorisation is its application still declared and its responsible operator still existing
 *   and active. Lost : strict, as before — refused at every request, suspended proactively (DEVICE_COVERAGE_LOST) ;
 * - a business right lost : only the capabilities it covered are withdrawn from the device (audited, config_version
 *   moves, the screen recomposes) ; the device stays authenticated and keeps the rest. Nothing left of its application :
 *   it becomes the scope's generic display (the Leezr waiting screen), still active ;
 * - checked at EVERY device request (DeviceBearerAuthenticator, DeviceTokens::refresh) and proactively after an RBAC
 *   change (afterRbacChange). Rights given back later never restore a withdrawn capability, nor reactivate a device.
 * The data a withdrawn capability gave access to is gone at once : the device endpoints read the capabilities from the
 * device row at each request.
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

    /**
     * ADR-967.15 — at every device request : the fundamental authorisation must hold (else refused, strict) ; capabilities
     * no longer covered are withdrawn on the spot and the device goes on with the rest. A pairing grant (not yet a
     * device) stays all-or-nothing : grantStillValid().
     */
    public function deviceStillValid(Device $device): bool
    {
        if (! $this->fundamentalValid($device)) {
            return false;
        }
        if ($this->uncovered($device) !== []) {
            $this->withdrawUncovered($device);
        }

        return true;
    }

    /** The device's fundamental authorisation : application still declared, responsible operator existing and active. */
    public function fundamentalValid(Device $device): bool
    {
        if ($device->application_key === null || app(DeviceApplicationRegistry::class)->find($device->application_key) === null
            || $device->responsible_user_id === null) {
            return false;
        }

        return $this->policy($device->owner_scope)->operatorIsActive($device->responsible_user_id);
    }

    /**
     * ADR-967.15 — withdraw from the device the capabilities its responsible operator no longer covers (system actor,
     * audited, config_version moves, revision recorded). Nothing left of its application's own capabilities : the device
     * becomes the scope's generic display (devices.generic_applications), its presentation reset. Never restored later.
     *
     * @return list<string> the capabilities withdrawn
     */
    public function withdrawUncovered(Device $device): array
    {
        $result = DB::transaction(function () use ($device) {
            $locked = Device::query()->whereKey($device->getKey())->lockForUpdate()->firstOrFail();
            if ($locked->status !== DeviceStatus::ACTIVE) {
                return null;
            }
            $withdrawn = $this->uncovered($locked);
            if ($withdrawn === []) {
                return null;
            }
            $before = ['application' => $locked->application_key, 'capabilities' => array_values($locked->capabilities ?? [])];
            $kept = array_values(array_diff($before['capabilities'], $withdrawn));
            $generic = config("devices.generic_applications.{$locked->owner_scope}");
            $emptied = array_diff($kept, DeviceCapabilities::INTRINSIC) === [];
            $switch = $emptied && $generic !== null && $generic !== $locked->application_key
                && app(DeviceApplicationRegistry::class)->find($generic) !== null;
            if ($switch) {
                $kept = DeviceCapabilities::INTRINSIC;
            }
            sort($kept);
            $locked->forceFill(['capabilities' => $kept, 'config_version' => (int) $locked->config_version + 1,
                ...($switch ? ['application_key' => $generic, 'profile_id' => null, 'config_overrides' => null] : []),
            ])->save();
            DeviceConfigHistory::record($locked, DeviceActor::system(), $switch ? 'application' : 'capabilities');
            $device->setRawAttributes($locked->getAttributes(), true);

            return [$before, ['application' => $locked->application_key, 'capabilities' => $kept], $withdrawn];
        });
        if ($result === null) {
            return [];
        }
        [$before, $after, $withdrawn] = $result;
        app(\App\Core\Audit\AuditLogger::class)->logPlatform(AuditAction::DEVICE_CAPABILITIES_WITHDRAWN, 'device', $device->public_id, [
            ...DeviceActor::system()->auditOptions(), 'diffBefore' => $before, 'diffAfter' => $after, 'severity' => 'warning',
            'metadata' => ['withdrawn' => $withdrawn, 'reason' => 'responsible_rights_withdrawn', 'generic' => $before['application'] !== $after['application']],
        ]);

        return $withdrawn;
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

    /**
     * ADR-967.15 — after an RBAC change : a device whose FUNDAMENTAL authorisation is lost is suspended (strict) ; a device
     * that only lost some business rights has those capabilities withdrawn and stays active. Returns the number of devices
     * suspended. Never throws : an RBAC mutation must never fail because of devices.
     */
    public function afterRbacChange(): int
    {
        $suspended = 0;
        try {
            Device::query()->where('status', DeviceStatus::ACTIVE)->each(function (Device $device) use (&$suspended) {
                if (! $this->fundamentalValid($device)) {
                    $this->lifecycle->suspend($device, 'Responsible operator or application no longer valid', DeviceActor::system(),
                        AuditAction::DEVICE_COVERAGE_LOST);
                    $suspended++;
                } elseif ($this->uncovered($device) !== []) {
                    $this->withdrawUncovered($device);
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
