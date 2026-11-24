# 01 — Cahier des charges reconstitué

> Sources : ADR-561 → 567 (doctrine), ADR-865 rév. 1-3 (plan Workforce 6.0), documents 01 → 24 du dossier
> `leezr-workforce-6`, rapports des lots 0 → RC (28 → 44), audits UX (ADR-774, 815, 836), référence TramitApp (doc 16).

## Cadre produit
- Leezr = plateforme B2B multi-vertical ; **une Company = un seul JobDomain** ; Workforce = module horizontal RH ;
  modules optionnels activés par plan / option, dépendances résolues automatiquement (ADR-821) ; spécificités pays par
  **Market** (données datées), jamais en code.
- Trois espaces : **Platform** (gouvernance, référentiels, règles Market, intégrations, supervision, sans accès aux
  données RH), **Company** (gérant, RH, managers), **Employee** (salarié, mobile d'abord).
- Principes : automatiser plutôt que faire saisir ; ne jamais redemander une donnée connue ; une seule source par
  donnée ; utilisable sans formation par une société de 5 personnes, et par une société de centaines avec filtres.

## Besoins fonctionnels attendus (synthèse des demandes initiales)

| Domaine | Attendu |
|---|---|
| Collaborateurs | fiche unique (sources canoniques), embauche guidée, accès au portail, documents demandés, fin de collaboration |
| Contrats | contrat principal, avenants datés et signés, modèle de travail (horaire / forfait jours / forfait heures), historique |
| Planning | semaine / jour / postes / mois, modèles, publication, couverture par poste et site, conflits, sureffectif, échanges, remplacements, notifications de changement |
| Présence | pointage multicanal (web, mobile, QR), géolocalisation proportionnée, plusieurs périodes, pauses, rapprochement prévu / réel, **retards, absences, oublis : détection, alerte, traitement, décision** |
| Pauses et repos | règles par Market et société (durée minimale, pause obligatoire, repos quotidien / hebdo), alertes |
| Congés | types, acquisition, soldes, reports, demande, validation motivée, planning, notifications |
| Demandes | une boîte unique : congés, corrections, déclarations, feuilles, échanges, frais, documents, avenants |
| Anomalies | détection, qualification, régularisation tracée |
| Heures sup., nuit | identification, validation, export |
| Paie | préparation (variables) depuis des données validées, export prestataire, retour des bulletins ; pas de moteur réglementaire revendiqué |
| Communication | annonces ciblées, accusés techniques, relances, escalades |
| Notes de frais | déclaration, justificatif sécurisé, validation, export |
| Multisite | sites de travail, QR de site, filtres par site |
| Permissions | RBAC par domaine et périmètre (soi, équipe, tous), droits dormants |
| Automatisations | relances, escalades, ordres permanents |
| Markets | règles datées et validées, référentiels propres, aucune règle inventée |
| Employee mobile | planning, pointage, pauses, congés et soldes, demandes, documents, signatures, bulletins, frais, notifications |

## Écart principal entre le cahier des charges et le produit
Le besoin « **un responsable gère un retard ou une absence de bout en bout** » (détection → alerte → qualification →
décision → impact feuille / paie / reporting) n'a pas de moteur (doc 04). Les autres domaines sont largement couverts,
avec des écarts ciblés (doc 05).
