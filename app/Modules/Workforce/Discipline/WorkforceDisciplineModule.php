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
            domain: 'compliance', // R2.4 — functional domain (catalogue facets, presentation only)
            name: 'Discipline',
            description: 'Disciplinary facts registry, procedures and sanctions with human decisions only.',
            surface: 'hr',
            sortOrder: 267,
            capabilities: new Capabilities(
                navItems: [
                    ['key' => 'workforce-discipline', 'title' => 'Discipline', 'to' => ['name' => 'company-workforce-discipline'], 'icon' => 'tabler-gavel', 'permission' => 'workforce_discipline.open', 'surface' => 'hr', 'group' => 'team', 'sort' => 17],
                    ['key' => 'settings-discipline', 'title' => 'Discipline', 'to' => ['name' => 'company-workforce-discipline', 'params' => ['tab' => 'settings']], 'icon' => 'tabler-gavel', 'permission' => 'workforce_discipline.settings', 'surface' => 'hr', 'group' => 'settings', 'sort' => 59, 'settings' => ['section' => 'organization', 'level' => 'regular']],
                ],
                routeNames: ['company-workforce-discipline'],
                middlewareKey: 'workforce_discipline',
            ),
            permissions: [
                ['key' => 'workforce_discipline.facts_review', 'label' => 'Keep the facts registry', 'is_admin' => true, 'hint' => 'Dismiss a fact, correct the date of knowledge, decide on a contestation — always motivated.'],
                ['key' => 'workforce_discipline.view', 'label' => 'View disciplinary files', 'is_admin' => true, 'hint' => 'Read the disciplinary facts registry of every employee (no action).'],
                ['key' => 'workforce_discipline.open', 'label' => 'Conduct disciplinary cases', 'is_admin' => true, 'hint' => 'Open a case from established facts, record the convocation and the interview, abandon or close it — never about oneself.'],
                ['key' => 'workforce_discipline.decide', 'label' => 'Decide disciplinary sanctions', 'is_admin' => true, 'hint' => 'Prepare a motivated decision, approve another person\'s decision (four eyes), pronounce a sanction — never about oneself.'],
                ['key' => 'workforce_discipline.notify', 'label' => 'Record disciplinary notifications', 'is_admin' => true, 'hint' => 'Record the notification of a pronounced sanction (mode, date, letter, proofs) and its receipt.'],
                ['key' => 'workforce_discipline.settings', 'label' => 'Configure discipline', 'is_admin' => true, 'hint' => 'Confirm the company sanction scale from the validated catalogue ; advanced options.'],
            ],
            bundles: [
                ['key' => 'workforce_discipline.hr', 'label' => 'Discipline (HR)', 'hint' => 'Keep the disciplinary facts registry and conduct cases.', 'permissions' => ['workforce_discipline.facts_review', 'workforce_discipline.view', 'workforce_discipline.open', 'workforce_discipline.decide', 'workforce_discipline.notify'], 'is_admin' => true],
                ['key' => 'workforce_discipline.management', 'label' => 'Discipline settings', 'hint' => 'Configure the sanction scale and the advanced options.', 'permissions' => ['workforce_discipline.settings'], 'is_admin' => true],
            ],
            scope: 'company',
            type: 'addon',
            // COM-FIX-01 (CF2) — procédure disciplinaire non qualifiée à la vente (« jamais proposé ») : « En préparation », ni prix
            // ni achat ni activation commerciale. Les sociétés qui la détiennent la gardent (droit d'usage ≠ vente).
            commercialStatus: 'preview',
            requires: ['workforce', 'workforce_incidents'],
            dataExtract: [\App\Modules\Workforce\Discipline\Extract\DisciplineExtract::class], // P1b-7c — Data Extract Engine (ADR-966.13)
        );
    }
}
