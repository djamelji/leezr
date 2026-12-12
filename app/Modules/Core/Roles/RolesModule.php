<?php

namespace App\Modules\Core\Roles;

use App\Core\Modules\Capabilities;
use App\Core\Modules\ModuleDefinition;
use App\Core\Modules\ModuleManifest;

class RolesModule implements ModuleDefinition
{
    public static function manifest(): ModuleManifest
    {
        return new ModuleManifest(
            key: 'core.roles',
            name: 'Roles',
            description: 'Manage company roles and permission assignments',
            surface: 'structure',
            sortOrder: 15,
            capabilities: new Capabilities(
                // ADR-962.28 (C-026/C-029) — « Rôles & autorisations » : ONE destination, `/company/roles`, reached from
                // Réglages › Accès (no menu entry, no tab of the people space any more ; `/company/people/roles` redirects).
                // ADR-781 (UX5) — contributed to the Settings hub only (the Settings space never lists it in the menu).
                navItems: [
                    ['key' => 'settings-roles', 'title' => 'Roles & permissions', 'to' => ['name' => 'company-roles'], 'icon' => 'tabler-shield-lock', 'permission' => 'roles.view', 'surface' => 'structure', 'group' => 'settings', 'sort' => 40, 'settings' => ['section' => 'access', 'level' => 'regular']],
                ],
                routeNames: ['company-roles'],
                decisionProviders: [\App\Modules\Core\Roles\Home\PendingAccessDecisions::class], // ADR-809 → ADR-912 (U1) : a decision, no longer a home priority
                middlewareKey: 'core.roles',
            ),
            permissions: [
                ['key' => 'roles.view', 'label' => 'View Roles', 'is_admin' => true, 'hint' => 'See role list and permission assignments.'],
                ['key' => 'roles.manage', 'label' => 'Manage Roles', 'is_admin' => true, 'hint' => 'Create, edit, delete roles and assign permissions.'],
            ],
            bundles: [
                [
                    'key' => 'roles.governance',
                    'label' => 'Role Governance',
                    'hint' => 'View, create, edit, and delete roles with permission assignments.',
                    'permissions' => ['roles.view', 'roles.manage'],
                    'is_admin' => true,
                ],
            ],
            scope: 'company',
            type: 'core',
            dataExtract: [\App\Modules\Core\Roles\Extract\RolesExtract::class], // P1b-3 — Data Extract Engine (ADR-966)
        );
    }
}
