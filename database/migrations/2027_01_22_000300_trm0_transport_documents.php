<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * M-D.3 (TRM-0, 2026-12-14) — additive, for the databases that already exist :
 *  - the driver qualification types (FIMO, FCO, driver card, ADR) are created when missing (never required) ;
 *  - the medical notice type is marked « content never extracted » (no OCR text, no AI analysis from now on ; nothing
 *    already stored is purged) ;
 *  - the help centre's inexact promises are corrected ONLY where an article still holds the seeded sentence unchanged
 *    (an article edited on the platform is never overwritten).
 */
return new class extends Migration
{
    private const SENTENCES = [
        ["Vos documents réglementaires (permis, FIMO, contrôles techniques) sont éparpillés", "Vos documents réglementaires (permis, FIMO, FCO, cartes conducteur) sont éparpillés"],
        ["Suivi des permis, FIMO, contrôles techniques, attestations d'assurance, licences de transport. Chaque type de document a ses alertes d'expiration dédiées.", "Suivi des permis, FIMO, FCO, cartes conducteur, certificats ADR, attestations d'assurance, licences de transport. Les échéances lues sur chaque document déclenchent des relances avant expiration."],
        ["Vous gérez des licences de transport, permis, FIMO, contrôles techniques, assurances. Leezr automatise le suivi de toutes ces échéances pour chaque chauffeur et véhicule.", "Vous gérez des licences de transport, permis, FIMO, FCO, cartes conducteur, assurances. Leezr suit les échéances de ces documents pour chaque chauffeur. Les documents des véhicules ne sont pas encore pris en charge."],
        ["Les alertes progressives (60, 30, 7 jours avant expiration) garantissent qu'aucun permis, FIMO ou contrôle technique n'expire sans action. Vous évitez les sanctions et immobilisations.", "Des relances avant expiration (par défaut 30 et 7 jours avant, réglables) vous signalent chaque permis, FCO ou carte conducteur à renouveler."],
        ["Vous gérez des dizaines de documents réglementaires (permis, FIMO, contrôles techniques, assurances) pour vos chauffeurs et véhicules.", "Vous gérez des dizaines de documents réglementaires (permis, FIMO, FCO, cartes conducteur, assurances) pour vos chauffeurs."],
        ["Elle est optimisée pour les documents de transport courants (permis, FIMO, cartes conducteur, contrôles techniques) et s'améliore continuellement.", "Elle reconnaît les documents courants (pièce d'identité, permis, Kbis, RIB…). Pour les autres, la date d'échéance est celle que vous lisez sur le document. Les documents médicaux ne sont jamais analysés."],
        ["<em>Entreprise</em> (licence de transport, Kbis, RC pro), <em>Véhicules</em> (carte grise, contrôle technique, assurance) et <em>Personnel</em> (permis, FIMO/FCO, carte conducteur, certificat ADR).", "<em>Entreprise</em> (licence de transport, Kbis, RC pro) et <em>Personnel</em> (permis, FIMO, FCO, carte conducteur, certificat ADR, visite médicale). Les documents des véhicules ne sont pas encore pris en charge."],
        ["Sélectionnez dans la liste : permis de conduire, contrôle technique, attestation d'assurance, licence de transport, FIMO/FCO, etc.", "Sélectionnez dans la liste : permis de conduire, attestation d'assurance, licence de transport, FIMO, FCO, carte conducteur, etc."],
        ["Prenez rendez-vous (contrôle technique, visite médicale) dès la première alerte à 30 jours.", "Prenez rendez-vous (visite médicale, formation FCO) dès la première relance, 30 jours avant l'échéance par défaut."],
        ["licences de transport, contrôles techniques, permis de conduire, cartes conducteur, certificats ADR.", "licences de transport, permis de conduire, FIMO, FCO, cartes conducteur, certificats ADR."],
        ["Vous recevez un nouveau contrôle technique, un permis de conduire renouvelé ou une attestation d'assurance.", "Vous recevez un permis de conduire renouvelé, une attestation FCO ou une attestation d'assurance."],
        ["Si 30 jours ne suffisent pas (ex. : contrôle technique avec 6 semaines d'attente), contactez votre administrateur pour ajuster les seuils d'alerte.", "Si 30 jours ne suffisent pas (ex. : une formation FCO à planifier), augmentez le délai de renouvellement dans <em>Documents</em> → <em>Paramètres</em>."],
        ["Définissez les seuils d'alerte (60, 30, 15 jours) et les destinataires pour chaque type de document.", "Réglez le délai des demandes de renouvellement et comprenez les relances avant expiration."],
        ["\"Quand un contrôle technique expire dans 45 jours, envoyer un rappel au gestionnaire de flotte.\"", "\"Quand un permis expire dans 45 jours, envoyer un rappel au responsable d'exploitation.\""],
        ["<p>Dans ce guide, vous allez paramétrer les seuils et destinataires des alertes d'expiration pour ne jamais manquer une échéance.</p>\n<h2>Situation</h2>\n<p>Les seuils d'alerte par défaut (30, 15, 7 jours) ne conviennent pas à tous les types de documents. Un contrôle technique nécessite un rendez-vous 6 semaines à l'avance, une assurance se renouvelle en quelques jours.</p>\n<h2>Étapes</h2>\n<ol>\n  <li><strong>Ouvrir les paramètres de notification</strong> — Page <em>Documents</em> → icône engrenage → section <em>Notifications</em>.</li>\n  <li><strong>Définir les seuils par type</strong> — Configurez les paliers d'alerte pour chaque catégorie : ex. 60 jours pour les contrôles techniques, 30 jours pour les assurances, 45 jours pour les permis.</li>\n  <li><strong>Choisir les destinataires</strong> — Pour chaque catégorie : le membre concerné seul, le gestionnaire, l'administrateur ou une combinaison.</li>\n  <li><strong>Activer les notifications plateforme</strong> — En plus des emails, activez les alertes dans la cloche de notification. Elles restent visibles jusqu'au traitement.</li>\n</ol>\n<h2>Résultat</h2>\n<p>Chaque type de document a des seuils d'alerte adaptés à son délai de renouvellement réel. Les bonnes personnes sont alertées au bon moment.</p>\n<h2>Problèmes fréquents</h2>\n<ul>\n  <li><strong>Seuil trop court pour un contrôle technique</strong> — Les centres de contrôle ont souvent 3-4 semaines de délai. Configurez l'alerte à 60 jours minimum.</li>\n  <li><strong>Trop de destinataires = personne ne réagit</strong> — Désignez un responsable clair pour chaque catégorie. Si tout le monde reçoit l'alerte, personne ne se sent responsable.</li>\n  <li><strong>Notifications désactivées par erreur</strong> — Vérifiez que les canaux email et plateforme sont bien cochés. Les deux doivent être actifs pour une couverture complète.</li>\n</ul>", "<p>Dans ce guide, vous allez régler le délai des demandes de renouvellement et comprendre les relances envoyées avant l'expiration d'un document.</p>\n<h2>Situation</h2>\n<p>Un document suivi porte une date d'expiration, celle que vous lisez sur le document lors de son dépôt. Leezr s'en sert pour vous prévenir à temps.</p>\n<h2>Étapes</h2>\n<ol>\n  <li><strong>Ouvrir les paramètres</strong> — Page <em>Documents</em> → onglet <em>Paramètres</em> → section <em>Automatisation</em>.</li>\n  <li><strong>Régler le renouvellement automatique</strong> — Indiquez combien de jours avant l'expiration la demande de nouveau document est créée (30 jours par défaut).</li>\n  <li><strong>Déposer chaque document avec sa date</strong> — Sans date d'expiration, aucun rappel n'est possible.</li>\n</ol>\n<h2>Résultat</h2>\n<p>Les relances sont envoyées 30 et 7 jours avant l'expiration, le jour même, puis 7 jours après si rien n'a été fait. Ces paliers sont les mêmes pour tous les types de documents.</p>\n<h2>Limites actuelles</h2>\n<ul>\n  <li><strong>Pas de paliers par type de document</strong> — Le délai de renouvellement s'applique à tous les types.</li>\n  <li><strong>Documents des véhicules</strong> — Carte grise et contrôle technique ne sont pas encore pris en charge.</li>\n</ul>"],
    ];

    public function up(): void
    {
        if (Schema::hasTable('document_types')) {
            foreach (\App\Core\Documents\DocumentTypeCatalog::all() as $entry) {
                if (! in_array($entry['code'], ['fimo', 'fco', 'driver_card', 'adr_certificate'], true) || DB::table('document_types')->where('code', $entry['code'])->exists()) {
                    continue;
                }
                DB::table('document_types')->insert(['code' => $entry['code'], 'label' => $entry['label'], 'scope' => $entry['scope'],
                    'validation_rules' => json_encode($entry['validation_rules']), 'requires_expiration' => (bool) ($entry['requires_expiration'] ?? false),
                    'is_system' => true, 'created_at' => now(), 'updated_at' => now()]);
            }
            foreach (DB::table('document_types')->where('code', 'medical_certificate')->get(['id', 'validation_rules']) as $t) {
                $rules = json_decode((string) $t->validation_rules, true) ?: [];
                if (($rules['content_extraction'] ?? null) !== 'none') {
                    DB::table('document_types')->where('id', $t->id)->update(['validation_rules' => json_encode($rules + ['content_extraction' => 'none'])]);
                }
            }
        }
        if (Schema::hasTable('documentation_articles')) {
            foreach (DB::table('documentation_articles')->get(['id', 'content', 'excerpt']) as $a) {
                $changes = [];
                foreach (['content', 'excerpt'] as $col) {
                    $text = (string) $a->{$col};
                    $new = str_replace(array_column(self::SENTENCES, 0), array_column(self::SENTENCES, 1), $text);
                    if ($new !== $text) {
                        $changes[$col] = $new;
                    }
                }
                if ($changes) {
                    DB::table('documentation_articles')->where('id', $a->id)->update($changes + ['updated_at' => now()]);
                }
            }
        }
    }

    public function down(): void
    {
        // additive : the new types may already hold documents, the corrected sentences were inexact — nothing is undone
    }
};
