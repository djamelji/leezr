<?php

namespace App\Core\Devices;

/**
 * ADR-967.1 — who acts on a device, always explicit (ChatGPT review G). Controllers, commands, scheduled tasks and
 * listeners pass one ; nothing is inferred from an HTTP request or from the last user known to a singleton.
 */
final class DeviceActor
{
    private function __construct(public readonly string $type, public readonly ?int $id) {}

    /** A Platform operator (audit category « admin »). */
    public static function operator(int $platformUserId): self
    {
        return new self('admin', $platformUserId);
    }

    public static function system(): self
    {
        return new self('system', null);
    }

    public static function device(int $deviceId): self
    {
        return new self('device', $deviceId);
    }

    /** @return array{actorType: string, actorId: ?int} AuditLogger options */
    public function auditOptions(): array
    {
        return ['actorType' => $this->type, 'actorId' => $this->id];
    }

    public function operatorId(): ?int
    {
        return $this->type === 'admin' ? $this->id : null;
    }
}
