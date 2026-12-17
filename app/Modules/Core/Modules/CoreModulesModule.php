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
                    ['key' => 'modules', 'title' => 'Modules', 'to' => ['name' => 'company-modules'], 'icon' => 'tabler-puzzle', 'anyPermission' => ['modules.manage', 'billing.manage'], 'surface' => 'structure', 'group' => 'modules', 'sort' => 5], // R2.4 (ADR-986, D-5) — Modules is a main entry again (its own space), consulting = modules.manage OR billing.manage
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
