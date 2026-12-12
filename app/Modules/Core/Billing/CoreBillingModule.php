<?php

namespace App\Modules\Core\Billing;

use App\Core\Modules\Capabilities;
use App\Core\Modules\ModuleDefinition;
use App\Core\Modules\ModuleManifest;

class CoreBillingModule implements ModuleDefinition
{
    public static function manifest(): ModuleManifest
    {
        return new ModuleManifest(
            key: 'core.billing',
            name: 'Plan & Billing',
            description: 'View and change company plan',
            surface: 'structure',
            sortOrder: 25,
            capabilities: new Capabilities(
                navItems: [
                    ['key' => 'billing', 'title' => 'Billing', 'to' => ['name' => 'company-billing-tab', 'params' => ['tab' => 'plan']], 'icon' => 'tabler-receipt', 'permission' => 'billing.manage', 'surface' => 'structure', 'group' => 'settings', 'sort' => 60, 'settings' => ['section' => 'billing', 'level' => 'regular']],
                ],
                routeNames: ['company-billing-tab'],
                globalSearchSources: [\App\Modules\Core\Billing\Search\InvoicesGlobalSearchSource::class], // ADR-935
                searchEntries: [ // ADR-935
                    ['key' => 'search-billing-invoices', 'kind' => 'page', 'title' => 'Invoices', 'to' => ['name' => 'company-billing-tab', 'params' => ['tab' => 'invoices']], 'icon' => 'tabler-file-invoice', 'permission' => 'billing.manage', 'group' => 'settings'],
                ],
                middlewareKey: 'core.billing',
            ),
            permissions: [
                ['key' => 'billing.manage', 'label' => 'Manage Billing', 'is_admin' => true, 'hint' => 'Change company plan and manage billing.'],
            ],
            bundles: [
                [
                    'key' => 'billing.management',
                    'label' => 'Plan & Billing',
                    'hint' => 'Change company plan and manage billing.',
                    'permissions' => ['billing.manage'],
                    'is_admin' => true,
                ],
            ],
            scope: 'company',
            type: 'core',
            dataExtract: [\App\Modules\Core\Billing\Extract\BillingExtract::class], // P1a — Data Extract Engine
        );
    }
}
