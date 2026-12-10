<?php

namespace App\Modules\Workforce\Discipline;

use App\Core\Modules\Capabilities;
use App\Core\Modules\ModuleDefinition;
use App\Core\Modules\ModuleManifest;

/**
 * ADR-962.80 (owner) — « Discipline » (D5 + D6) : the disciplinary facts registry (fed only while active, from facts
 * established after its activation : never retroactive), contestation, date of knowledge, and — next lots — procedures,
 * sanctions, letters, manual notification, and the configurable automation (a FEATURE of this module, set in its own
 * settings, never in HR settings). Never an automatic sanction. Deactivation keeps the history.
 */
class WorkforceDisciplineModule implements ModuleDefinition
{
    public static function manifest(): ModuleManifest
    {
        return new ModuleManifest(
            key: 'workforce_discipline',
            name: 'Discipline',
            description: 'Disciplinary facts registry, procedures and sanctions with human decisions only.',
            surface: 'hr',
            sortOrder: 267,
            capabilities: new Capabilities(
                navItems: [],
                routeNames: [],
                middlewareKey: 'workforce_discipline',
            ),
            permissions: [
                ['key' => 'workforce_discipline.facts_review', 'label' => 'Keep the facts registry', 'is_admin' => true, 'hint' => 'Dismiss a fact, correct the date of knowledge, decide on a contestation — always motivated.'],
                ['key' => 'workforce_discipline.view', 'label' => 'View disciplinary files', 'is_admin' => true, 'hint' => 'Read the disciplinary facts registry of every employee (no action).'],
            ],
            bundles: [
                ['key' => 'workforce_discipline.hr', 'label' => 'Discipline (HR)', 'hint' => 'Keep the disciplinary facts registry.', 'permissions' => ['workforce_discipline.facts_review', 'workforce_discipline.view'], 'is_admin' => true],
            ],
            scope: 'company',
            type: 'addon',
            requires: ['workforce', 'workforce_incidents'],
        );
    }
}
