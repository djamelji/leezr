# C2.3 — Modes de suivi du travail par salarié : conception (BMAD)

## Business

Chaque société définit comment ses salariés enregistrent ou déclarent leur temps, selon le contrat, le régime et les
obligations applicables :
- livreur au pointage horaire ;
- RH cadre à 35 h qui pointe normalement ;
- responsable d'exploitation au forfait jours qui déclare ses journées ;
- salarié qui déclare ses heures de la semaine sans badgeage.

Aucun écran ne doit inventer une absence parce qu'un salarié ne badge pas alors qu'il n'a pas à badger.

## Domain

**Mode effectif** (à une date, pour une personne). Le résolveur unique `TimePolicyResolver` le déduit de trois éléments :
- la **politique de suivi** retenue (ADR-870) ;
- le **régime du contrat à la date** (C2, `ContractSituation` / avenants datés) ;
- la donnée Market `workforce_time / time.days_counting` (régimes éligibles au décompte en jours, statut de revue C1).

| Politique | Contrat éligible aux jours (ex. forfait jours) | Autre contrat (horaire, temps partiel, forfait heures) |
|---|---|---|
| A — pointage | **pointage**, décompte en **jours** (présence ; avertissement) | **pointage** horaire |
| B — déclaration | **suivi en jours** (journée / demi-journée / repos / absence) | **déclaration des heures** (début, fin, pause → minutes) |
| C — sans pointage individuel (mécanisme Market) | inchangé (ADR-870) | inchangé |

Règles de domaine :
- **D1 — Le décompte suit le contrat, pas le mode.** Un contrat éligible est décompté en jours, quel que soit le mode. Aucune conversion de jours en heures et aucune heure supplémentaire horaire calculée sur un contrat décompté en jours.
- **D2 — Pas d'éligibilité sans donnée Market.** Sans donnée `time.days_counting`, aucun régime n'est décompté en jours : le repli codé `['forfait_jours']` est retiré et l'écart est signalé. FR conserve sa donnée historique, « à revoir ».
- **D3 — Ni un poste ni un rôle ne dispense de suivi horaire.** Une politique B sur un contrat horaire reste une **déclaration d'heures** (suivi horaire). Un rôle RBAC ne choisit jamais un mode. Un poste « Cadre » en B ne produit des jours que si **le contrat** est éligible.
- **D4 — Changer de mode ne modifie pas le contrat.** Un conflit (A sur un forfait jours, B demandé pour des « jours » sur un contrat horaire) est signalé (`warnings` / `conflicts`), jamais corrigé en silence.
- **D5 — Historique.** Chaque niveau est daté (`effective_from` / `effective_to`), et le régime du contrat l'est aussi (avenants). Le mode d'un jour passé est reproductible ; un changement à date future est visible avant d'entrer en vigueur.

**Paramétrage**, du plus spécifique au plus général :
1. **Fiche collaborateur** : exception individuelle, datée et motivée (droit `workforce.manage`).
2. **Régime du contrat** (nouveau) : politique datée par régime de contrat, par exemple « forfait jours → politique Suivi en jours » (portée `work_model`).
3. **Poste** : politique datée (existante).
4. **Société** : affectation datée, ou politique par défaut.
5. Mode A intégré.

**Droits** (permissions existantes, aucune nouvelle) :

| Action | Droit |
|---|---|
| Pointer / déclarer pour soi | libre-service, selon le mode du jour (`TimeClockGate`, `DayDeclarationService`) |
| Déclarer pour un collaborateur, corriger | `workforce.time_manage`, dans le périmètre |
| Consulter | `workforce.view` / `workforce.timesheet_view`, dans le périmètre |
| Approuver | `workforce.timesheet_approve` (société) ou `workforce.timesheet_approve_team` (équipe), jamais pour soi-même |
| Définir les politiques, les exceptions et les politiques par régime | `workforce.manage` |

**Déclaration des heures** (mode B, contrat horaire) :
- journée travaillée avec début, fin et pause, ou repos, ou absence ;
- jamais pour une date future ;
- dans le délai de correction de la politique ;
- validation selon la politique : automatique, manager ou RH ;
- saisie à la semaine possible ;
- une personne autorisée peut déclarer pour un collaborateur (`declared_by` tracé) ;
- une modification après décision repasse en « déclarée », l'audit gardant la décision précédente.

**Suivi en jours** (contrat éligible) :
- journées, demi-journées, repos et absences ;
- **compteur du forfait** : plafond `forfait_days` du contrat à la date (C2), jours travaillés (déclarés et approuvés), demi-journées, jours restants. La période de référence n'est pas publiée : l'affichage par **année civile** est une présentation, signalée comme non vérifiée, jamais une règle ;
- **suivi de la charge** : revues périodiques datées (charge adaptée, lourde ou excessive ; repos respectés ; équilibre ; actions ; auteur). Aucune fréquence imposée, car aucune valeur n'est publiée : la date de la dernière revue est seulement affichée.

**Absences** : un congé ou une absence approuvés sont repris tels quels dans chaque mode.
- **Pointage** : aucun incident.
- **Déclaration des heures** : aucune déclaration attendue ; une journée déclarée travaillée sur un congé crée une anomalie « conflit ».
- **Jours** : la journée n'est pas comptée travaillée, et le compteur n'est pas consommé.

## Architecture

- `TimePolicyResolver::at()` :
  - ajoute le niveau `work_model` ;
  - renvoie `tracking` (`clock` | `hours` | `days` | `substitute`) et `counting` (`hours` | `days`, d'après le contrat) ;
  - renvoie `eligible_days`, l'origine et l'historique.
- `TrackingModeHistory` : la frise d'une personne (affectations qui la concernent, plus changements de régime du contrat), passé et futur.
- `DayDeclarationService` : heures déclarées, saisie à la semaine, déclaration pour autrui.
- `ForfaitDaysCounter` et `WorkloadReviewService`.
- **Consommateurs** :
  - `GenerateTimesheetUseCase` : par jour, d'après le mode du jour (pointages, heures déclarées ou fraction de jour), avec les anomalies « déclaration manquante / en attente / conflit congé ». Pas d'heures supplémentaires si le décompte est en jours ; totaux en jours sur la période.
  - `WorkDayBuilder` (C3) : en mode déclaratif, le temps travaillé vient de la déclaration ; sans déclaration, la journée est « à déclarer », jamais « absente / manquante ».
  - `PresenceRules` : inchangé, seul le mode A produit des incidents ; couvert par un test.
  - `ComputePayrollUseCase` : décompte en jours, donc jours travaillés (fractions) et zéro heure supplémentaire, sans les 35 h implicites ; anomalies adaptées.
  - Planning : le mode est affiché sur la ligne de la personne.
  - Conformité C2.2 : le régime est déjà lu.
- **Migration** `2026_12_31_000008_c23_tracking_modes` (additive) :
  - `scope_key` sur les affectations ;
  - heures, `counting` et `declared_by` sur les déclarations ;
  - `tracking_mode` et `day_fraction` sur les lignes de feuille ;
  - `counting` et `total_worked_days` sur les feuilles ;
  - nouvelle table `workforce_workload_reviews`.
  - Le code passe par `SchemaGate` (`tracking_modes`) : tant que la migration n'est pas appliquée, on reste sur le comportement ADR-870, sans erreur 500.

## Decisions

ADR-907 C2.3 (dans `04-decisions.md`).

## UI disponible (stock Vuexy)

- Fiche collaborateur : carte, chips, timeline, tableau.
- Libre-service : grille de semaine en `AppTextField` (heure) et segmented control.
- Réglages : sélecteur de politique par régime dans la section « Temps de travail » existante.

Aucun nouveau composant.
