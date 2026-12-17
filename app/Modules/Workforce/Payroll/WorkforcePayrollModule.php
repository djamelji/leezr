<?php

namespace App\Modules\Workforce\Payroll;

use App\Core\Modules\Capabilities;
use App\Core\Modules\ModuleDefinition;
use App\Core\Modules\ModuleManifest;

class WorkforcePayrollModule implements ModuleDefinition
{
    public static function manifest(): ModuleManifest
    {
        return new ModuleManifest(
            key: 'workforce_payroll',
            domain: 'finance', // R2.4 — functional domain (catalogue facets, presentation only)
            name: 'Workforce Payroll',
            description: 'Payroll preparation, calculation, payslips, declarations, and export',
            surface: 'hr',
            sortOrder: 230,
            capabilities: new Capabilities(
                navItems: [
                    // PRODUCT-UX-2 (LOT C3) — single "Paie & déclarations" entry : la DSN
                    // vit dans l'onglet « Déclarations » de l'espace paie (période-centré).
                    // La route workforce-dsn reste active (deep-link + onglet embarqué).
                    // E2 : l'espace « Paie & déclarations » se charge via l'index /workforce/payroll, gardé par
                    // workforce.payroll_prepare. Les capacités validate/export opèrent sur un run listé par
                    // l'index → toujours empaquetées avec payroll_prepare (pas de menu mort).
                    ['key' => 'workforce-payroll', 'title' => 'Payroll', 'to' => ['name' => 'company-workforce-payroll'], 'icon' => 'tabler-receipt', 'permission' => 'workforce.payroll_prepare', 'surface' => 'hr', 'group' => 'payroll', 'sort' => 10],
                ],
                routeNames: [],
                searchEntries: [ // ADR-935
                    ['key' => 'search-dsn', 'kind' => 'page', 'title' => 'DSN', 'to' => ['name' => 'company-workforce-payroll', 'params' => ['tab' => 'declarations']], 'icon' => 'tabler-file-export', 'permission' => 'workforce.payroll_export', 'group' => 'payroll'], // ADR-962.35 : the DSN's one place, offered to who can read it (every DSN endpoint : payroll_export)
                ],
                middlewareKey: 'workforce_payroll',
                decisionProviders: [\App\Modules\Workforce\Payroll\PayrollDecisions::class], // ADR-926 : hours no validated rule values = priority
            ),
            permissions: [
                ['key' => 'workforce.payroll_prepare', 'label' => 'Prepare Payroll', 'is_admin' => true, 'hint' => 'Prepare monthly payroll data.'],
                ['key' => 'workforce.payroll_validate', 'label' => 'Validate Payroll', 'is_admin' => true, 'hint' => 'Validate and lock payroll period.'],
                ['key' => 'workforce.payroll_export', 'label' => 'Export Payroll', 'is_admin' => true, 'hint' => 'Export payroll data to external systems.'],
            ],
            bundles: [
                [
                    'key' => 'workforce.payroll',
                    'label' => 'Payroll Management',
                    'hint' => 'Prepare, validate, and export payroll.',
                    'permissions' => ['workforce.payroll_prepare', 'workforce.payroll_validate', 'workforce.payroll_export', 'workforce.compensation_read'],
                    'is_admin' => true,
                ],
            ],
            scope: 'company',
            type: 'addon',
            commercialStatus: 'available', // COM-FIX-01 (CF2) — qualifié à la vente : déclaration explicite (défaut = non vendable)
            requires: ['workforce', 'workforce_leave'],
            // ADR-794 (L4) — contributions PROPOSÉES : mêmes définitions canoniques que Workforce (iban, rib),
            // provenance distincte ; jamais d'obligation sans adoption explicite de l'entreprise.
            contributions: [
                'version' => 1,
                'fields' => [['ref' => 'iban'], ['ref' => 'social_security_number']],
                'documents' => [['ref' => 'rib'], ['ref' => 'social_security']],
                'requirements' => [
                    ['target' => 'field:iban', 'level' => 'configurable_required', 'stage' => 'onboarding',
                        'reason' => ['fr' => 'Nécessaire au virement du salaire.', 'en' => 'Needed to pay the salary.']],
                    ['target' => 'field:social_security_number', 'level' => 'configurable_required', 'stage' => 'onboarding',
                        'reason' => ['fr' => 'Nécessaire aux déclarations sociales.', 'en' => 'Needed for social declarations.']],
                    ['target' => 'document:rib', 'level' => 'configurable_required', 'stage' => 'onboarding',
                        'reason' => ['fr' => 'Justifie les coordonnées bancaires du salaire.', 'en' => 'Proves the salary bank details.']],
                ],
            ],
            dataExtract: [\App\Modules\Workforce\Payroll\Extract\PayrollExtract::class], // P1b-7a — confidential, closed by default (ADR-966.9)
        );
    }
}
