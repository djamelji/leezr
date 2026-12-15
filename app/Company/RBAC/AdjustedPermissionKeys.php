<?php

namespace App\Company\RBAC;

/**
 * MF-5 — which permission keys carry an individual exception, per membership, read ONCE per request (scoped binding,
 * reset per request / job) : a page that checks several permissions for the same member no longer queries the
 * adjustments table at every check. Any write to an adjustment forgets the membership, so a grant or a revocation is
 * still seen by the very next check.
 */
class AdjustedPermissionKeys
{
    /** @var array<int, array<string, true>> */
    private array $keys = [];

    public function has(int $membershipId, string $key): bool
    {
        $this->keys[$membershipId] ??= array_fill_keys(
            MembershipPermissionAdjustment::withoutGlobalScopes()->where('membership_id', $membershipId)
                ->distinct()->pluck('permission_key')->all(), true);

        return isset($this->keys[$membershipId][$key]);
    }

    public function forget(int $membershipId): void
    {
        unset($this->keys[$membershipId]);
    }
}
