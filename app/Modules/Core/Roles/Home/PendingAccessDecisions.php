<?php

namespace App\Modules\Core\Roles\Home;

use App\Core\Decisions\DecisionProvider;
use App\Core\Home\HomeContext;
use App\Core\Modules\Setup\PendingModuleAccess;

/**
 * ADR-809 → ADR-912 (U1) — « Accès à confirmer » is a decision of whoever may manage roles (roles.manage) : one row per
 * role whose rights wait for a confirmation, opening the roles screen (the confirmation keeps its own flow).
 */
class PendingAccessDecisions implements \App\Core\Home\HomeSource, DecisionProvider
{
    public function appliesTo(\App\Core\Home\HomeContext $ctx): bool
    {
        return $ctx->can('roles.manage');
    }

    public function decisions(HomeContext $ctx): array
    {
        if (! $this->appliesTo($ctx)) {
            return [];
        }

        // the static per-company cache must never outlive the request (long-running workers, reused ids)
        PendingModuleAccess::flush();

        // ADR-953.2 (P1-7) — only the roles THIS viewer may confirm (same delegation rule as the roles screen) : a manager
        // never meets a decision that ends on « you cannot confirm this role yourself »
        return collect(PendingModuleAccess::summary($ctx->company, $ctx->user)['roles'] ?? [])->reject(fn ($r) => in_array($r['blocked'] ?? null, ['own_role', 'beyond_your_rights'], true))->values()
            ->map(fn ($r) => ['type' => 'access', 'id' => (int) $r['id'], 'employee' => null,
                'summary' => ['role' => $r['name']], 'since' => null, 'link' => '/company/roles'])
            ->all();
    }
}
