<?php

namespace App\Modules\Core\Settings;

use App\Core\Modules\Capabilities;
use App\Core\Modules\ModuleDefinition;
use App\Core\Modules\ModuleManifest;

class SettingsModule implements ModuleDefinition
{
    public static function manifest(): ModuleManifest
    {
        return new ModuleManifest(
            key: 'core.settings',
            name: 'Company Settings',
            description: 'Company name and configuration',
            surface: 'structure',
            sortOrder: 20,
            capabilities: new Capabilities(
                navItems: [
                    ['key' => 'company-profile', 'title' => 'Company Profile', 'to' => ['name' => 'company-profile-tab', 'params' => ['tab' => 'overview']], 'icon' => 'tabler-building-community', 'permission' => 'settings.view', 'surface' => 'structure', 'group' => 'settings', 'sort' => 10, 'settings' => ['section' => 'company', 'level' => 'essential', 'status' => 'company_profile']],
                    // P2 — Données de l'entreprise : extractions (demande, suivi, remise). Le propriétaire détient tout ; un membre avec
                    // data_extract.request demande pour lui-même, data_extract.supervise voit et retire. Jamais un droit de facturation.
                    // ADR-982 (D4) : request | supervise | an available archive delivered to them — a convenience, the endpoints decide
                    ['key' => 'company-data', 'title' => 'Company Data', 'to' => ['name' => 'company-data'], 'icon' => 'tabler-database-export', 'anyPermission' => ['data_extract.request', 'data_extract.supervise'], 'orRequires' => 'company_data_delivery', 'group' => 'settings', 'sort' => 95, 'settings' => ['section' => 'company', 'level' => 'regular']],
                    // ADR-819 (Company 2.0) — catalogues de la société : champs et types de documents, avec leur origine.
                    ['key' => 'company-catalogs', 'title' => 'Catalogues', 'to' => ['name' => 'company-catalogs-tab', 'params' => ['tab' => 'fields']], 'icon' => 'tabler-books', 'anyPermission' => ['settings.manage', 'documents.configure', 'workforce.manage'], 'surface' => 'structure', 'group' => 'settings', 'sort' => 15, 'settings' => ['section' => 'documents', 'level' => 'essential']], // ADR-948 : « Dossiers & documents » section of Réglages
                    // ADR-769 (M7 LOT 3) — « Mon espace » : self-service Core (documents, bulletins, signatures,
                    // profil), présent pour TOUT membre, avec ou sans Workforce, quel que soit son rôle.
                    ['key' => 'my-space', 'title' => 'My Space', 'to' => ['name' => 'company-my-space-tab', 'params' => ['tab' => 'today']], 'icon' => 'tabler-user-circle', 'group' => 'personal', 'sort' => 10, 'requires' => 'personal_space'],
                    ['key' => 'account-settings', 'title' => 'Account Settings', 'to' => ['name' => 'account-settings-tab', 'params' => ['tab' => 'account']], 'icon' => 'tabler-settings', 'group' => 'personal', 'sort' => 900, 'tags' => ['avatar']],
                ],
                routeNames: ['company-profile-tab'], // ADR-819 : la page Catalogues se garde par ses propres permissions (definePage)
                middlewareKey: 'core.settings',
            ),
            permissions: [
                ['key' => 'settings.view', 'label' => 'View Settings', 'hint' => 'See company name and configuration.'],
                ['key' => 'settings.manage', 'label' => 'Manage Settings', 'is_admin' => true, 'hint' => 'Change company name, address, and configuration.'],
                // P2 — neither grants any business data : a member's extraction holds only what their own permissions open
                ['key' => 'data_extract.request', 'label' => 'Request Data Extractions', 'hint' => 'Request an extraction of the data one is allowed to see, for oneself.'],
                ['key' => 'data_extract.supervise', 'label' => 'Supervise Data Extractions', 'is_admin' => true, 'hint' => 'See every extraction of the company and withdraw an available archive. Never downloads another person\'s archive.'],
            ],
            bundles: [
                [
                    'key' => 'settings.company_info',
                    'label' => 'Company Information',
                    'hint' => 'View company name and configuration.',
                    'permissions' => ['settings.view'],
                ],
                [
                    'key' => 'settings.data_extraction',
                    'label' => 'Data Extraction',
                    'hint' => 'Request an extraction of the data one is allowed to see.',
                    'permissions' => ['data_extract.request'],
                ],
                [
                    'key' => 'settings.data_supervision',
                    'label' => 'Data Extraction Supervision',
                    'hint' => 'See and withdraw the company\'s extractions.',
                    'permissions' => ['data_extract.supervise'],
                    'is_admin' => true,
                ],
                [
                    'key' => 'settings.company_management',
                    'label' => 'Company Management',
                    'hint' => 'Change company name, address, and settings.',
                    'permissions' => ['settings.manage'],
                    'is_admin' => true,
                ],
            ],
            scope: 'company',
            type: 'core',
            dataExtract: [\App\Modules\Core\Settings\Extract\CompanyProfileExtract::class, \App\Modules\Core\Settings\Extract\UsedReferencesExtract::class], // P1a — Data Extract Engine
        );
    }
}
