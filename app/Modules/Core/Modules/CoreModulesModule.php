<?php

namespace App\Modules\Core\Modules;

use App\Core\Modules\Capabilities;
use App\Core\Modules\ModuleDefinition;
use App\Core\Modules\ModuleManifest;

class CoreModulesModule implements ModuleDefinition
{
    public static function manifest(): ModuleManifest
    {
        return new ModuleManifest(
            key: 'core.modules',
            name: 'Module Catalog',
            description: 'Browse and toggle company modules',
            surface: 'structure',
            sortOrder: 30,
            capabilities: new Capabilities(
                navItems: [
                    ['key' => 'modules', 'title' => 'Modules', 'to' => ['name' => 'company-modules'], 'icon' => 'tabler-puzzle', 'permission' => 'modules.manage', 'surface' => 'structure', 'group' => 'settings', 'sort' => 5, 'settings' => ['section' => 'features', 'level' => 'essential']], // ADR-914 A (DP-2 = a) : « Fonctionnalités » is a section of Réglages, no longer a main entry
                ],
                routeNames: ['company-modules'],
                middlewareKey: 'core.modules',
            ),
            permissions: [
                ['key' => 'modules.manage', 'label' => 'Manage Modules', 'is_admin' => true, 'hint' => 'Enable or disable company modules.'],
            ],
            bundles: [
                [
                    'key' => 'modules.management',
                    'label' => 'Module Management',
                    'hint' => 'Enable or disable company modules.',
                    'permissions' => ['modules.manage'],
                    'is_admin' => true,
                ],
            ],
            scope: 'company',
            type: 'core',
            dataExtract: [\App\Modules\Core\Modules\Extract\ModulesExtract::class], // P1b-6 — Data Extract Engine (ADR-966)
        );
    }
}
