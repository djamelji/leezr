<?php

namespace App\Modules\Infrastructure\Navigation\Http;

use App\Core\Navigation\FooterLinkBuilder;
use App\Core\Navigation\HeaderWidgetBuilder;
use App\Core\Navigation\NavBuilder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class NavController
{
    /**
     * GET /api/platform/nav
     *
     * Backend filters: activation + permissions.
     * Super-admin: null permissions = bypass (sees all).
     */
    public function platform(Request $request): JsonResponse
    {
        $user = $request->user('platform');
        $user->load('roles.permissions');

        $isSuperAdmin = $user->roles->contains(fn ($r) => $r->key === 'super_admin');

        $permissions = $isSuperAdmin
            ? null
            : $user->roles->flatMap->permissions->pluck('key')->unique()->values()->all();

        return response()->json([
            'groups' => NavBuilder::forAdmin($permissions),
            'header_widgets' => HeaderWidgetBuilder::forAdmin($permissions),
            'footer_links' => FooterLinkBuilder::forAdmin($permissions),
        ]);
    }

    /**
     * GET /api/nav (company-scoped)
     *
     * Backend filters: activation + plan + jobdomain + permissions + roleLevel.
     * Company context set by SetCompanyContext middleware.
     *
     * Permission semantics:
     *   - Owner: null (bypass — sees everything)
     *   - Administrative: actual permissions from CompanyRole (surface=management, filtered by permissions)
     *   - Operational: actual permissions from CompanyRole (surface=operational, filtered by permissions)
     */
    public function company(Request $request): JsonResponse
    {
        $company = $request->attributes->get('company');
        $user = $request->user();
        $membership = $user->membershipFor($company);

        $isOwner = $user->isOwnerOf($company);
        $roleLevel = ($isOwner || $membership->isAdmin()) ? 'management' : 'operational';

        // Owner = null (bypass). Everyone else = actual permissions from CompanyRole.
        if ($isOwner) {
            $permissions = null;
        } else {
            $membership->loadMissing('companyRole.permissions');
            $permissions = $membership->companyRole
                ? $membership->effectivePermissionKeys() // ADR-808.1 ; MF-5 : individual exceptions open/close menus too
                : [];
        }

        return response()->json([
            // ADR-775 : personal facts (same source as « Mon espace ») — entries needing an employee
            // record are not offered to someone who has none.
            'groups' => NavBuilder::forCompany($company, $permissions, $roleLevel, \App\Modules\Core\Members\ReadModels\PersonalSpaceReadModel::get($company, $user)['capabilities']),
            'header_widgets' => HeaderWidgetBuilder::forCompany($company, $permissions),
            'footer_links' => FooterLinkBuilder::forCompany($company, $permissions),
            'actions' => \App\Core\Navigation\ActionBuilder::forCompany($company, $permissions), // ADR-775
        ]);
    }
}
