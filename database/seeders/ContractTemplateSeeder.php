<?php

namespace Database\Seeders;

use App\Core\Documents\DocumentTemplate;
use Illuminate\Database\Seeder;

/**
 * ADR-647 (W-CONTRACT-1) — modèle de contrat de DÉMONSTRATION au catalogue Platform.
 *
 * Marqué `example_unvalidated` : Leezr ne garantit AUCUNE conformité juridique. Les données
 * (market/type) sont des exemples — la résolution métier ne code jamais FR/CDI en dur.
 * Idempotent (updateOrCreate par code+version).
 */
class ContractTemplateSeeder extends Seeder
{
    public function run(): void
    {
        $body = <<<'HTML'
<h1>Contrat de travail à durée indéterminée</h1>
<p>Entre les soussignés :</p>
<p><strong>{{ company.name }}</strong>, SIRET {{ company.siret }}, ci-après « l'Employeur »,</p>
<p>Et <strong>{{ employee.full_name }}</strong>, ci-après « le Collaborateur »,</p>
<h2>Article 1 — Engagement</h2>
<p>Le Collaborateur {{ employee.full_name }} (réf. {{ employee.employee_number }}) est engagé à compter du {{ contract.start_date_formatted }}.</p>
<h2>Article 2 — Durée du travail</h2>
<p>La durée hebdomadaire de travail est fixée à {{ contract.weekly_hours }} heures ({{ contract.work_model }}).</p>
<h2>Article 3 — Type de contrat</h2>
<p>Le présent contrat est conclu en {{ contract.contract_type_label }}.</p>
<p><em>Document d'exemple non validé juridiquement — à adapter par l'entreprise.</em></p>
HTML;

        // ADR-832 — Platform demo template : identity owned by the code, content administered (a code evolution
        // replaces it only while unchanged ; a real evolution is a new version).
        \App\Core\System\SystemSync::reconcile('document_templates', DocumentTemplate::class,
            ['company_id' => null, 'code' => 'contract_cdi_fr_demo', 'version' => 1],
            code: ['platform_template_id' => null, 'subject_type' => 'contract', 'is_system' => true],
            administered: [
                'name' => 'Contrat CDI (exemple)',
                'description' => 'Modèle de démonstration — non validé juridiquement.',
                'body_html' => $body,
                'variables_schema' => [],
                'is_active' => true,
                'paper_size' => 'a4',
                'paper_orientation' => 'portrait',
                'metadata' => [
                    'contract_type' => 'cdi',
                    'market_key' => 'FR',
                    'jobdomain_key' => null,
                    'legal_status' => 'example_unvalidated',
                    'status' => 'published',
                    'is_default' => false,
                ],
            ],
        );

        // ADR-885 — avenant de DÉMONSTRATION : reprend le contrat et ce que l'avenant change (avant → après), à sa date d'effet.
        $amendment = <<<'HTML'
<h1>Avenant n° {{ amendment.number }} au contrat de travail</h1>
<p>Entre <strong>{{ company.name }}</strong>, SIRET {{ company.siret }}, ci-après « l'Employeur »,</p>
<p>Et <strong>{{ employee.full_name }}</strong>, ci-après « le Collaborateur »,</p>
<p>lié par un contrat en {{ contract.contract_type_label }} ayant pris effet le {{ contract.start_date_formatted }}, il est convenu ce qui suit.</p>
<h2>Article 1 — Modifications</h2>
<p>{{ amendment.changes_text }}</p>
<h2>Article 2 — Date d'effet</h2>
<p>Le présent avenant prend effet le {{ amendment.effective_date_formatted }}. Les autres clauses du contrat demeurent inchangées.</p>
<p>Motif : {{ amendment.reason }}</p>
<p><em>Document d'exemple non validé juridiquement — à adapter par l'entreprise.</em></p>
HTML;
        \App\Core\System\SystemSync::reconcile('document_templates', DocumentTemplate::class,
            ['company_id' => null, 'code' => 'contract_amendment_fr_demo', 'version' => 1],
            code: ['platform_template_id' => null, 'subject_type' => 'contract_amendment', 'is_system' => true],
            administered: [
                'name' => 'Avenant au contrat (exemple)',
                'description' => 'Modèle de démonstration — non validé juridiquement.',
                'body_html' => $amendment,
                'variables_schema' => [],
                'is_active' => true,
                'paper_size' => 'a4',
                'paper_orientation' => 'portrait',
                'metadata' => ['market_key' => 'FR', 'jobdomain_key' => null, 'legal_status' => 'example_unvalidated', 'status' => 'published', 'is_default' => true],
            ],
        );
    }
}
