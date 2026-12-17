<?php

namespace App\Modules\Workforce\Contract;

use App\Core\Modules\Capabilities;
use App\Core\Modules\ModuleDefinition;
use App\Core\Modules\ModuleManifest;

/**
 * ADR-647 (W-CONTRACT-1) — module commercial INDÉPENDANT « Contrats de travail ».
 *
 * Réutilise les services HORIZONTAUX (DocumentTemplate, GeneratedDocument, DocumentVariableResolver,
 * GenerateDocumentUseCase, DocumentPdfGenerator, Core/Documents). Aucun 2ᵉ moteur PDF/modèles/stockage.
 * Non activé automatiquement pour les Companies existantes ; aucune facturation/souscription nouvelle.
 */
class WorkforceContractModule implements ModuleDefinition
{
    public static function manifest(): ModuleManifest
    {
        return new ModuleManifest(
            key: 'workforce_contract',
            domain: 'hr', // R2.4 — functional domain (catalogue facets, presentation only)
            name: 'Contrats de travail',
            description: 'Contract templates library, employee contract document generation and archiving',
            surface: 'hr',
            sortOrder: 250,
            capabilities: new Capabilities(
                // PRODUCT-UX-2 (LOT A) — l'entrée de nav dédiée est retirée : les modèles de contrat
                // vivent dans l'espace « Documents » unifié (onglet Modèles). La route reste active
                // (deep-link + onglet). Permission workforce_contract.view inchangée.
                navItems: [ // ADR-781 — Settings hub entry (same permission as Documents › Templates)
                    ['key' => 'settings-templates', 'title' => 'Document templates', 'to' => ['name' => 'company-documents-tab', 'params' => ['tab' => 'templates']], 'icon' => 'tabler-template', 'permission' => 'workforce_contract.view', 'surface' => 'structure', 'group' => 'settings', 'sort' => 61, 'settings' => ['section' => 'documents', 'level' => 'regular']], // ADR-948 : « Dossiers & documents » section of Réglages
                ],
                routeNames: [],
                actions: [ // ADR-775 — action de CONTEXTE (une personne) : l'hôte (fiche) l'ouvre en place
                    ['key' => 'team.generate-contract', 'space' => 'team', 'context' => 'person', 'icon' => 'tabler-file-certificate', 'to' => null, 'permission' => 'workforce.contracts', 'sort' => 30],
                ],
                middlewareKey: 'workforce_contract',
            ),
            permissions: [
                ['key' => 'workforce_contract.view', 'label' => 'View Contracts', 'hint' => 'View contract templates and generated contract documents.'],
                ['key' => 'workforce_contract.manage_templates', 'label' => 'Manage Contract Templates', 'is_admin' => true, 'hint' => 'Duplicate, edit, publish and archive the Company contract templates.'],
                ['key' => 'workforce_contract.generate', 'label' => 'Generate Contract Document', 'is_admin' => true, 'hint' => 'Generate a contract PDF for an employee.'],
            ],
            bundles: [
                [
                    'key' => 'workforce_contract.management',
                    'label' => 'Contracts Management',
                    'hint' => 'Manage contract templates and generate contract documents.',
                    'permissions' => ['workforce_contract.view', 'workforce_contract.manage_templates', 'workforce_contract.generate'],
                    'is_admin' => true,
                ],
            ],
            scope: 'company',
            type: 'addon',
            commercialStatus: 'available', // COM-FIX-01 (CF2) — qualifié à la vente : déclaration explicite (défaut = non vendable)
            requires: ['workforce', 'workforce_documents'],
            iconRef: 'tabler-file-text',
            // ADR-805 — un contrat se génère depuis un modèle PUBLIÉ (géré dans Documents → Modèles).
            setup: ['steps' => ['access', 'contract_templates'], 'readiness' => \App\Modules\Workforce\Contract\Setup\ContractSetupReadiness::class,
                'related' => ['workforce.team', 'workforce.hr_management']],
            dataExtract: [\App\Modules\Workforce\Contract\Extract\ContractAmendmentsExtract::class], // P1b-5b — Data Extract Engine (ADR-966)
        );
    }
}
