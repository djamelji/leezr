<?php

namespace App\Modules\Platform\Devices;

use App\Core\Devices\Contracts\DeviceCoveragePolicy;
use App\Platform\Models\PlatformUser;

/**
 * ADR-967.1 — Platform devices : the responsible operator's rights TODAY. A deleted operator covers nothing.
 * A super-admin covers what the super-admin bypass covers (they could grant it in the first place).
 */
final class PlatformDeviceCoveragePolicy implements DeviceCoveragePolicy
{
    /** @var array<int, PlatformUser|false> per-request memo */
    private array $operators = [];

    public function operatorHolds(?int $operatorId, string $permission): bool
    {
        if ($operatorId === null) {
            return false;
        }
        $operator = $this->operators[$operatorId] ??= (PlatformUser::query()->find($operatorId) ?? false);

        return $operator !== false && $operator->hasPermission($permission);
    }
}
