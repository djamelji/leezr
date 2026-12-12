<?php

namespace App\Core\Devices\Contracts;

/**
 * ADR-967.1 — whether an operator holds a permission TODAY, for one owner scope. The Platform module provides the
 * implementation (Platform users and roles) ; the Core never knows a user model. Declared in
 * config('devices.coverage_policies') per owner scope.
 */
interface DeviceCoveragePolicy
{
    /** false when the operator is unknown, deleted or disabled. */
    public function operatorHolds(?int $operatorId, string $permission): bool;

    /** ADR-967.2 — the operator exists and can act today (not deleted, not a pending invitation). */
    public function operatorIsActive(?int $operatorId): bool;
}
