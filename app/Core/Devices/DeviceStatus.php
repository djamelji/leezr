<?php

namespace App\Core\Devices;

/**
 * ADR-967 — device lifecycle. revoked is terminal : a revoked device is paired again as a NEW device, never revived.
 */
final class DeviceStatus
{
    public const PENDING = 'pending';
    public const ACTIVE = 'active';
    public const SUSPENDED = 'suspended';
    public const REVOKED = 'revoked';

    public const ALL = [self::PENDING, self::ACTIVE, self::SUSPENDED, self::REVOKED];

    /** @var array<string, list<string>> allowed target states per current state */
    public const TRANSITIONS = [
        self::PENDING => [self::ACTIVE, self::REVOKED],
        self::ACTIVE => [self::SUSPENDED, self::REVOKED],
        self::SUSPENDED => [self::ACTIVE, self::REVOKED],
        self::REVOKED => [],
    ];

    public static function canTransition(string $from, string $to): bool
    {
        return in_array($to, self::TRANSITIONS[$from] ?? [], true);
    }

    public static function assertTransition(string $from, string $to): void
    {
        if (! self::canTransition($from, $to)) {
            throw new \DomainException("Device transition « $from » → « $to » is not allowed.");
        }
    }
}
