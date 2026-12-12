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
                // ADR-914 A (DP-16 = a) — automations and integrations are not offered to a Company until a real use is
                // proven end to end : no menu or Settings entry (routes, guards and data unchanged ; Platform keeps its own
                // technical controls). ADR-871 / ADR-882 entries withdrawn from the navigation.
                navItems: [],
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
            dataExtract: [\App\Modules\Core\Automations\Extract\WorkflowsExtract::class], // P1b-6 — Data Extract Engine (ADR-966)
        );
    }
}
