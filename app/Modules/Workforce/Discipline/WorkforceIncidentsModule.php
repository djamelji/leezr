<?php

namespace App\Modules\Workforce\Discipline;

use App\Core\Modules\Capabilities;
use App\Core\Modules\ModuleDefinition;
use App\Core\Modules\ModuleManifest;

/**
 * ADR-962.80 (owner) — « Professional incidents » (D4), activable alone : a manager or HR declares an incident, the
 * employee is told at once and answers (observations, scanned pieces), a reviewer examines it (established / no further
 * action, motivated) or cancels a wrong declaration. Works without Planning nor time clocking. Nothing automatic, no
 * sanction (that is `workforce_discipline`), nothing on pay or contract. Commercial listing stays a Platform decision.
 */
class WorkforceIncidentsModule implements ModuleDefinition
{
    public static function manifest(): ModuleManifest
    {
        return new ModuleManifest(
            key: 'workforce_incidents',
            domain: 'compliance', // R2.4 — functional domain (catalogue facets, presentation only)
            name: 'Professional incidents',
            description: 'Declare professional incidents, hear the employee, examine them with a motivated decision.',
            surface: 'hr',
            sortOrder: 266,
            capabilities: new Capabilities(
                navItems: [],
                routeNames: [],
                middlewareKey: 'workforce_incidents',
            ),
            permissions: [
                // separate capabilities (ADR-962.78 rev. 3 C8), never about oneself
                ['key' => 'workforce_incidents.declare', 'label' => 'Declare professional incidents', 'hint' => 'Declare a professional incident about a direct report (HR reviewers : anyone). You only see what you declared.'],
                ['key' => 'workforce_incidents.review', 'label' => 'Examine professional incidents', 'is_admin' => true, 'hint' => 'Read every incident and the observations, decide (established / no further action) or cancel a wrong declaration.'],
                ['key' => 'workforce_incidents.view', 'label' => 'View professional incidents', 'is_admin' => true, 'hint' => 'Read every professional incident of the company (no action).'],
            ],
            bundles: [
                ['key' => 'workforce_incidents.declarer', 'label' => 'Professional incidents (declare)', 'hint' => 'Declare professional incidents about your direct reports.', 'permissions' => ['workforce_incidents.declare']],
                ['key' => 'workforce_incidents.reviewer', 'label' => 'Professional incidents (HR)', 'hint' => 'Declare and examine professional incidents.', 'permissions' => ['workforce_incidents.declare', 'workforce_incidents.review', 'workforce_incidents.view'], 'is_admin' => true],
            ],
            scope: 'company',
            type: 'addon',
            // COM-FIX-01 (architect rule) — no price, no quote path (« Contacter les ventes » is a mailto, nothing recorded), no
            // entitlement outside a Platform grant : not purchasable → « En préparation ». Holders (Discipline included) keep it.
            commercialStatus: 'preview',
            requires: ['workforce'],
            dataExtract: [\App\Modules\Workforce\Discipline\Extract\IncidentsExtract::class], // P1b-7c — Data Extract Engine (ADR-966.13)
        );
    }
}
