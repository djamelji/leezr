<?php

namespace App\Core\Devices;

use App\Core\Audit\AuditAction;
use App\Core\Audit\AuditLogger;
use App\Core\Devices\Models\Device;
use App\Core\Devices\Models\DeviceSession;
use App\Core\Devices\Models\DeviceToken;
use Illuminate\Support\Facades\DB;

/**
 * ADR-967 — state changes of a device after approval (approval itself belongs to the DM-2 pairing flow).
 *
 * Every change is checked against DeviceStatus::TRANSITIONS, done under a row lock, and audited on the Platform log
 * (V1 devices are Platform devices : never the Company log). Suspending or revoking cuts every live credential at once :
 * tokens revoked, open sessions closed. A suspended device keeps its identity and is reactivated without re-pairing ;
 * a revoked one never comes back.
 *
 * $actor : null = the Platform operator of the current request (role captured by AuditLogger) ;
 *          ['type' => 'system'|'device', 'id' => ?int] otherwise.
 */
final class DeviceLifecycle
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function suspend(Device $device, string $reason, ?array $actor = null): Device
    {
        return $this->transition($device, DeviceStatus::SUSPENDED, AuditAction::DEVICE_SUSPENDED, $actor, ['suspend_reason' => mb_substr($reason, 0, 300)], 'revoked');
    }

    public function reactivate(Device $device, ?array $actor = null): Device
    {
        return $this->transition($device, DeviceStatus::ACTIVE, AuditAction::DEVICE_REACTIVATED, $actor, ['suspend_reason' => null]);
    }

    /** $operatorId : the Platform operator who revokes (kept on the device) ; the Core never reads a user guard itself. */
    public function revoke(Device $device, string $reason, ?array $actor = null, ?int $operatorId = null): Device
    {
        return $this->transition($device, DeviceStatus::REVOKED, AuditAction::DEVICE_REVOKED, $actor,
            ['revoked_at' => now(), 'revoked_by' => $operatorId, 'revoke_reason' => mb_substr($reason, 0, 300)], 'revoked');
    }

    private function transition(Device $device, string $to, string $action, ?array $actor, array $attributes, ?string $cutCredentials = null): Device
    {
        $from = DB::transaction(function () use ($device, $to, $attributes, $cutCredentials) {
            $locked = Device::query()->whereKey($device->getKey())->lockForUpdate()->firstOrFail();
            DeviceStatus::assertTransition($locked->status, $to);
            $from = $locked->status;
            $locked->forceFill(['status' => $to, ...$attributes])->save();

            if ($cutCredentials !== null) {
                DeviceToken::query()->where('device_id', $locked->id)->whereNull('revoked_at')->update(['revoked_at' => now()]);
                DeviceSession::query()->where('device_id', $locked->id)->whereNull('ended_at')
                    ->update(['ended_at' => now(), 'end_reason' => $cutCredentials]);
            }
            $device->setRawAttributes($locked->getAttributes(), true);

            return $from;
        });

        $options = ['diffBefore' => ['status' => $from], 'diffAfter' => ['status' => $to],
            'severity' => $to === DeviceStatus::REVOKED ? 'warning' : 'info'];
        if ($actor !== null) {
            $options['actorType'] = $actor['type'];
            $options['actorId'] = $actor['id'] ?? null;
        }
        $this->audit->logPlatform($action, 'device', $device->public_id, $options);

        return $device;
    }
}
