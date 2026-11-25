# 07 — Analyse des écarts : moteurs existants face à la conception

Classification : **Complet** · **Partiel** · **Règle manquante** · **Séparation des responsabilités** (mauvaise) ·
**Calcul contradictoire** · **UI incomplète** · **Intégration manquante** · **Dette architecturale**.
Principe : on **garde** ce qui fonctionne, on **ne garde pas** une mauvaise conception parce qu'elle a des tests.

| Domaine / moteur | Fichiers [C] | Verdict | Détail (preuve) | Décision de conception |
|---|---|---|---|---|
| Résolution des règles | `WorkforceRuleResolver` | **Partiel** (principe complet) | natures min / max / fixed / config, chaîne, `to_complete` ; pas de mode d'articulation (supplétif, verrou de branche, primauté d'accord), pas de scope (catégorie, régime, établissement, effectif), pas de barèmes | **conserver et étendre** (doc 03) |
| Référentiel Market FR | `MarketRuleSetSeeder`, Platform › Market [O] | **Règle manquante** | 8 règles ; congés « 25 jours ouvrés » alors que la loi parle de 2,5 j **ouvrables** / mois [J] ; gouvernance à deux opérateurs ✔ [O] | compléter le catalogue (doc 05) avec revue juridique |
| Conventions | `ConventionCollectiveSeeder` | **Règle manquante** | une convention (Métallurgie), 3 règles de paie ; aucune règle de temps ; aucune pour transport / logistique | catalogue + IDCC 0016 en priorité (D04) |
| Accords d'entreprise | — | **Règle manquante** | inexistant ; une Company ne peut « déroger » que par `CompanyPolicy` (configuration) | `CollectiveAgreement` (doc 03) |
| Contrat / régime | `EmploymentContract`, avenants | **Partiel** | pas de catégorie, coefficient, régime, établissement [C][O] | WorkRegime + classification (A01–A06) |
| Planning — contrôles | `ShiftRuleValidator`, `OverstaffingGuard` | **Partiel** | 10 h, 48 h, repos 11 h / 35 h, absences, sureffectif ✔ ; pas : moyenne 12 sem., 6 jours, temps partiel, nuit (8 h), dimanche, délai de prévenance | étendre via le résolveur |
| Planning — couverture | `CoverageReadModel` | **Partiel** | prévue + constatée (P0/P1) ✔ ; créneaux remplacés non traités dans ce modèle [C] | règle I2 dans la couverture |
| Présence / incidents | `PresenceEvaluator`, `PresenceIncident*` | **Complet** pour les faits (P0/P1) ; **Séparation** à revoir pour les qualifications | qualifications « journée » seulement ; départ anticipé non convertible en absence partielle [C] | les qualifications produisent des **segments** (doc 04) |
| Pointage | `TimeEntry`, pauses, positions | **Complet** pour le pointage ; **Règle manquante** : interruption | — | ajouter l'interruption (C03) |
| Absences / congés | `LeaveRequest` (heures), `LeaveLedger`, `AccrueLeaveUseCase` | **Partiel** | ledger idempotent ✔ ; absences partielles possibles ✔ [O] ; acquisition civile mensuelle, ouvrables / ouvrés non distingués, reports non appliqués, maladie, événements familiaux, AT absents [C] | moteur d'acquisition par règle (D20–D21) |
| Journée canonique | — (dispersé : `TimesheetLine` + métadonnées) | **Dette architecturale** | aucune partition des minutes ; « écart » sans nature | `WorkDay` (doc 04) |
| Heures supplémentaires | `GenerateTimesheetUseCase`, `TimesheetPeriod::recomputeTotals`, `ComputePayrollUseCase` | **Calcul contradictoire** | total = somme des HS **journalières** (horaire / 5) ; HS hebdomadaires en métadonnées jamais payées ; seuil de tranche **codé** `8.0` ; deux tranches au **même** taux `overtime_rate_bps` ; seuil = horaire contractuel (temps partiel → « HS ») ; semaine coupée par les feuilles | **remplacer** par des compteurs de période + barème validé (doc 03/04) — ne pas conserver malgré les tests |
| Heures complémentaires | — | **Règle manquante** | — | HC par régime temps partiel |
| Contingent / COR / RCR / récupération | — | **Règle manquante** | — | compteurs (G05, G06, I01) |
| Nuit / dimanche / fériés | P1 (`PublicHolidays`, métadonnées) | **Partiel** | mesurés ✔ ; valorisation, statut travailleur de nuit, dérogations dimanche, 1er mai absents | règles + compteurs |
| Forfaits | modèles `forfait_jours / heures` | **Partiel** | refus des HS en paie ✔ ; plafond, repos, suivi de charge absents | régimes |
| Conformité | `WorkTimeComplianceChecker` | **Partiel** | max jour / semaine, repos ; « non vérifiable » honnête ✔ | brancher sur le catalogue étendu |
| Validation / verrou | feuilles, empreinte P0 | **Complet** (principe) ; **Intégration manquante** : régularisation | correction après clôture = refus → réouverture → régénération [C] | régularisation datée (J01) |
| Préparation de paie | `ComputePayrollUseCase`, export universel | **Partiel** + **Calcul contradictoire** (HS) | variables présence ✔ (P0) ; taux locaux ✘ | variables issues des compteurs ; aucun taux local |
| Reporting | `HrReportService`, exports | **Complet** pour les sources actuelles (P1) | dépend des compteurs futurs | brancher sur les compteurs |
| Demandes | boîte unique | **Complet** | — | ajouter types (interruption, prévenir d'une absence) |
| UI planning — actions | `_ShiftMenu.vue` | **UI incomplète** | menu sans absence / départ / remplacement direct [O] `o2-menu-creneau` | menu de créneau (doc 08 W1) |
| UI réglages | `_WorkingTimeSetup.vue`, `_TimeTrackingSection.vue` | **UI incomplète** | plage de nuit non bornée [O] ; « Réglages détaillés » sans vue « Mes règles » | W5 |
| Gouvernance JobDomain | presets, `convention_refs` | **Partiel** | suggestion de conventions prévue, liste vide [C] | D04 |
| Platform conventions | aucune UI d'édition (code-owned, ADR-832) | **Intégration manquante** | ajout d'une convention = déploiement | éditeur de versions à double validation (comme Market) |

## Synthèse
- **À conserver tel quel** : pointage, incidents de présence, boîte de demandes, verrou / empreinte, ledger, isolation,
  RBAC, gouvernance Market, avenants datés, P1 (compteurs unifiés, remplacement, fériés).
- **À étendre** : résolveur (modes, scopes, barèmes), contrat (régime, classification), absences (partielles reliées),
  contrôles de planning, couverture.
- **À remplacer** : le calcul des heures supplémentaires (journalier, taux unique, seuil codé) et l'agrégation des
  totaux de feuille — contradictoires avec le droit commun [J] et avec l'invariant I8.
- **À créer** : journée canonique, compteurs de période, accords collectifs, interruptions, régularisations, catalogue
  de variables de paie, catalogue conventions (transport / logistique en premier).
