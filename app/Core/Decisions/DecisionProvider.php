<?php

namespace App\Core\Decisions;

use App\Core\Home\HomeContext;

/**
 * ADR-912 (U1) — a module CONTRIBUTES the decisions waiting for the viewer to « À décider ». Declared in the module
 * manifest (`Capabilities::$decisionProviders`), same pattern as the home priorities (ADR-776).
 *
 * Contract of a contribution :
 *   - DECIDABLE  : only what THIS viewer may decide — the decision permission AND the perimeter of the corresponding
 *                  domain, exactly as the module's own action endpoint checks it (never one's own request) ;
 *   - ONE ROW    : one item per decision ; a grouped row (`weight` > 1) counts as the decisions it stands for ;
 *   - ACTIONABLE : `actions` call the module's OWN endpoints (same use case, rules, audit), or `link` opens the
 *                  element itself — never a module home ;
 *   - TENANT-SAFE: scoped to `$ctx->company`.
 *
 * Item shape : type, id, employee {id,name}|null, summary, since, actions[]|link, optional version, weight.
 */
interface DecisionProvider
{
    /** @return array<int, array<string, mixed>> */
    public function decisions(HomeContext $ctx): array;
}
