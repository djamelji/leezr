<?php

namespace App\Modules\Core\Automations;

use App\Core\Modules\Capabilities;
use App\Core\Modules\ModuleDefinition;
use App\Core\Modules\ModuleManifest;

class WorkflowsModule implements ModuleDefinition
{
    public static function manifest(): ModuleManifest
    {
        return new ModuleManifest(
            key: 'core.workflows',
            name: 'Workflows',
            description: 'User-defined automation rules with trigger → conditions → actions.',
            surface: 'structure',
            sortOrder: 18,
            capabilities: new Capabilities(
                navItems: [
                    // ADR-871 — API & intégrations (comptes de service, webhooks signés, journal)
                    ['key' => 'integrations', 'title' => 'API & integrations', 'to' => ['name' => 'company-integrations'], 'icon' => 'tabler-plug-connected', 'permission' => 'integrations.manage', 'surface' => 'structure', 'group' => 'settings', 'sort' => 45, 'settings' => ['section' => 'automation', 'level' => 'regular']], // ADR-882 : visible in Réglages › Automatisations (was folded in « advanced »)
                    ['key' => 'workflows', 'title' => 'Workflows', 'to' => ['name' => 'company-workflows'], 'icon' => 'tabler-automation', 'permission' => 'automations.view', 'surface' => 'structure', 'group' => 'settings', 'sort' => 40, 'settings' => ['section' => 'automation', 'level' => 'regular']],
                ],
                routeNames: ['company-workflows', 'company-workflows-id', 'company-integrations'],
                middlewareKey: 'core.workflows',
            ),
            permissions: [
                ['key' => 'automations.view', 'label' => 'View workflow rules'],
                ['key' => 'automations.manage', 'label' => 'Create, edit, and delete workflow rules'],
                // ADR-871 — service accounts / webhooks: an administrator can never delegate more than he holds (re-checked per call).
                ['key' => 'integrations.manage', 'label' => 'Manage API access and integrations', 'is_admin' => true, 'hint' => 'Create service accounts, signed webhooks and connections; see the API journal.'],
            ],
            bundles: [
                [
                    'key' => 'automations.access',
                    'label' => 'Workflow Automation',
                    'permissions' => ['automations.view', 'automations.manage'],
                ],
                [
                    'key' => 'integrations.access',
                    'label' => 'API & integrations',
                    'hint' => 'Service accounts, webhooks and connections.',
                    'permissions' => ['integrations.manage'],
                    'is_admin' => true,
                ],
            ],
            scope: 'company',
            type: 'core',
        );
    }
}
