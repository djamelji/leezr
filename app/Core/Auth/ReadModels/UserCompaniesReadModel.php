<?php

namespace App\Core\Auth\ReadModels;

use App\Core\Auth\WorkspaceResolver;
use App\Core\Billing\CompanyEntitlements;
use App\Core\Models\User;

class UserCompaniesReadModel
{
    /**
     * Build the list of companies a user belongs to,
     * with RBAC role, permissions, plan key, and admin status.
     */
    public static function forUser(User $user): array
    {
        $memberships = $user->memberships()
            ->with('companyRole.permissions', 'company.market')
            // SECURITY-1 (ADR-688): a suspended membership is hidden from the company switcher
            // (access is blocked server-side anyway; this avoids a dead selector entry).
            ->whereNull('suspended_at')
            // ADR-818 (chantier K) : une invitation non encore acceptée n'est pas une société active : la
            // proposer comme société courante donnait des écrans vides et des 400 (nav, modules). Elle reste
            // listée dans /my-invitations ; la connexion dirige vers l'acceptation.
            ->whereNull('acceptance_pending_at')
            ->get();

        return $memberships->map(function ($membership) {
            $isAdministrative = $membership->isAdmin();

            // ADR-435: Include market data for frontend market-aware formatting
            $market = $membership->company->market;

            $data = [
                'id' => $membership->company->id,
                'name' => $membership->company->name,
                'slug' => $membership->company->slug,
                // ADR-847 : the SPA opens only billing / support / data recovery while suspended (server stays the authority)
                'suspended' => $membership->company->status === 'suspended',
                // P4-a (D-P4-2) — the recovery window after the end of the contract is over : same restricted shell, its own words
                'contract_closed' => \App\Core\Billing\Closure\ContractClosureService::phase($membership->company) === \App\Core\Billing\Closure\ContractClosure::CLOSED,
                // EMP-FIX-01 (round 3) — a departed person whose access is kept (ADR-940.1) : the server serves only the personal
                // read-only surface ; the SPA then calls nothing else (no modules, no live config, no realtime stream)
                'departed' => \App\Modules\Workforce\Departures\DepartureAccess::state((int) $membership->company_id, (int) $membership->user_id) === 'personal',
                'role' => $membership->role,
                'is_administrative' => $isAdministrative,
                'plan_key' => CompanyEntitlements::planKey($membership->company),
                'market_key' => $membership->company->market_key,
                'market' => $market ? [
                    'key' => $market->key,
                    'currency' => $market->currency,
                    'locale' => $market->locale,
                    'timezone' => $market->timezone,
                    'dial_code' => $market->dial_code,
                ] : null,
            ];

            if ($membership->companyRole) {
                $archetype = $membership->companyRole->archetype;
                $data['company_role'] = [
                    'id' => $membership->companyRole->id,
                    'key' => $membership->companyRole->key,
                    'name' => $membership->companyRole->name,
                    'is_administrative' => (bool) $membership->companyRole->is_administrative,
                    'archetype' => $archetype,
                    'permissions' => $membership->effectivePermissionKeys(), // ADR-808 : pending excluded ; MF-5 : ± individual exceptions
                    // ADR-840 (M3.1) — stored rights still waiting for an administrator's confirmation : used ONLY to
                    // explain a refusal (« awaiting validation »), never to grant anything.
                    'pending_permissions' => array_values(array_intersect(
                        \App\Core\Modules\Setup\PendingModuleAccess::suspendedFor($membership->companyRole),
                        $membership->companyRole->permissions->pluck('key')->all(),
                    )),
                ];
                $data['workspace'] = WorkspaceResolver::resolve($archetype);
            } else {
                $data['company_role'] = null;
                $data['workspace'] = 'dashboard';
            }

            return $data;
        })->all();
    }
}
