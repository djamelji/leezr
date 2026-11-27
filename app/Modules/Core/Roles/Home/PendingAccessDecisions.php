<?php

namespace App\Modules\Core\Roles\Home;

use App\Core\Decisions\DecisionProvider;
use App\Core\Home\HomeContext;
use App\Core\Modules\Setup\PendingModuleAccess;

/**
 * ADR-809 → ADR-912 (U1) — « Accès à confirmer » is a decision of whoever may manage roles (roles.manage) : one row per
 * role whose rights wait for a confirmation, opening the roles screen (the confirmation keeps its own flow).
 */
class PendingAccessDecisions implements DecisionProvider
{
    public function decisions(HomeContext $ctx): array
    {
        if (! $ctx->can('roles.manage')) {
            return [];
        }

        // the static per-company cache must never outlive the request (long-running workers, reused ids)
        PendingModuleAccess::flush();

        return collect(PendingModuleAccess::summary($ctx->company, null)['roles'] ?? [])->values()
            ->map(fn ($r) => ['type' => 'access', 'id' => (int) $r['id'], 'employee' => null,
                'summary' => ['role' => $r['name']], 'since' => null, 'link' => '/company/people/roles'])
            ->all();
    }
}
