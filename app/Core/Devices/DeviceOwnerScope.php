<?php

namespace App\Core\Devices;

/**
 * ADR-967 — who a device belongs to. V1 implements the Platform scope only. The Company scope is reserved : it will
 * bring its own perimeter (company_id, tenant isolation, Company rights, Data Extract provider) in a dedicated lot.
 * Until then, any attempt to use it fails loudly instead of creating a device without isolation.
 */
final class DeviceOwnerScope
{
    public const PLATFORM = 'platform';
    public const COMPANY = 'company';

    public const SUPPORTED = [self::PLATFORM];

    public static function assertSupported(string $scope): void
    {
        if (! in_array($scope, self::SUPPORTED, true)) {
            throw new \DomainException("Device owner scope « $scope » is not supported yet (V1 : platform only).");
        }
    }
}
