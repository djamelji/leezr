<?php

namespace App\Modules\Workforce;

use App\Core\Modules\Capabilities;
use App\Core\Modules\ModuleDefinition;
use App\Core\Modules\ModuleManifest;

class WorkforcePlanningModule implements ModuleDefinition
{
    public static function manifest(): ModuleManifest
    {
        return new ModuleManifest(
            key: 'workforce_planning',
            domain: 'time', // R2.4 — functional domain (catalogue facets, presentation only)
            name: 'Workforce Planning',
            description: 'Shift scheduling, work locations, and planning calendar',
            surface: 'hr',
            sortOrder: 210,
            capabilities: new Capabilities(
                // ADR-729 (M6.A) — « Planning » est une ENTRÉE DE PREMIER NIVEAU : elle ouvre directement
                // la page calendrier autonome (`company-workforce-planning`), plus l'onglet d'un autre espace.
                // Fin de la redondance « Planning → Planning » (ADR-712) : le planning PRÉVISIONNEL est distinct
                // de « Temps & présences » (pointage/réel). i18n auto via nav.company.workforce-planning.
                navItems: [
                    [
                        'key' => 'workforce-planning',
                        'title' => 'Planning',
                        'to' => ['name' => 'company-workforce-planning'],
                        'icon' => 'tabler-calendar-week',
                        'permission' => 'workforce.planning_view',
                        'surface' => 'hr',
                        'group' => 'time', 'sort' => 10,
                    ],
                    // ADR-962.28 (C-057) — the planning's library is configured from Réglages › Organisation & RH (same view
                    // and rights as the former « Modèles » mode ; the planning keeps a link to it and applies templates)
                    ['key' => 'planning-library', 'title' => 'Planning library', 'to' => ['name' => 'company-workforce-planning-library'], 'icon' => 'tabler-template',
                        'permission' => 'workforce.planning_manage', 'surface' => 'hr', 'group' => 'settings', 'sort' => 22, 'settings' => ['section' => 'organization', 'level' => 'regular']],
                ],
                routeNames: [],
                actions: [ // ADR-775
                    ['key' => 'time.plan', 'space' => 'time', 'icon' => 'tabler-calendar-plus', 'to' => ['name' => 'company-workforce-planning'], 'permission' => 'workforce.planning_manage', 'home' => true, 'primary' => true, 'sort' => 10],
                ],
                middlewareKey: 'workforce_planning',
                priorityProviders: [\App\Modules\Workforce\Planning\Home\PlanningHomePriorities::class], // R2.3 (G6)
            ),
            permissions: [
                ['key' => 'workforce.planning_view', 'label' => 'View Planning', 'hint' => 'View schedules and assigned shifts.'],
                ['key' => 'workforce.planning_manage', 'label' => 'Manage Planning', 'is_admin' => true, 'hint' => 'Create, edit, and cancel shifts and templates.'],
                ['key' => 'workforce.planning_publish', 'label' => 'Publish Planning (Company)', 'is_admin' => true, 'hint' => 'Publish schedules of everyone in the company to make shifts visible to employees.'],
                // ADR-910 R2 (GA-05) — the TEAM variant : publish, replace and decide swaps for one's direct reports only
                ['key' => 'workforce.planning_publish_team', 'label' => 'Publish Planning (Team)', 'is_admin' => true, 'hint' => 'Publish, replace and decide swaps for your direct reports only.'],
                ['key' => 'workforce.coverage_manage', 'label' => 'Manage Coverage', 'is_admin' => true, 'hint' => 'Create and edit staffing coverage requirements.'],
            ],
            bundles: [
                [
                    'key' => 'workforce.planning_employee',
                    'label' => 'Planning (Employee)',
                    'hint' => 'View own schedule and assigned shifts.',
                    'scope' => 'team', // ADR-804 : soi + rapports directs (WorkforceAccess::visibleEmployeeIds)
                    'permissions' => ['workforce.planning_view'],
                ],
                [
                    // ADR-910 R2 — the team planner : builds, publishes, replaces for his direct reports only
                    'key' => 'workforce.planning_team',
                    'label' => 'Team Planning',
                    'hint' => 'Build and publish the planning of your direct reports only.',
                    'scope' => 'team',
                    'permissions' => ['workforce.planning_view', 'workforce.planning_manage', 'workforce.planning_publish_team'],
                    'is_admin' => true,
                ],
                [
                    'key' => 'workforce.planning_management',
                    'label' => 'Planning Management',
                    'hint' => 'Create, manage, and publish shifts.',
                    'permissions' => ['workforce.planning_view', 'workforce.planning_manage', 'workforce.planning_publish', 'workforce.coverage_manage'],
                    'is_admin' => true, // ADR-804 : aligné sur les permissions d'administration qu'il contient
                ],
            ],
            scope: 'company',
            type: 'addon',
            commercialStatus: 'available', // COM-FIX-01 (CF2) — qualifié à la vente : déclaration explicite (défaut = non vendable)
            requires: ['workforce'],
            // ADR-804 — pilote : aucune étape de réglage obligatoire → Accès → Confirmation.
            setup: [
                'steps' => ['access'],
                'readiness' => \App\Modules\Workforce\Planning\PlanningSetupReadiness::class,
            ],
            dataExtract: [\App\Modules\Workforce\Planning\Extract\PlanningExtract::class], // P1b-5a — Data Extract Engine (ADR-966)
        );
    }
}
