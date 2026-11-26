# F — Plan de refonte (proposé ; aucune exécution sans GO)

Les corrections sont regroupées par **cause racine** et par **parcours**, pas une à une. Chaque lot se recette sur clone neuf, avec ses scénarios B rejoués, puis PHPUnit, E2E et build.

## Décisions préalables (à soumettre)

| ID | Décision | Bloque |
|---|---|---|
| D-1 | Désigner un relecteur juridique et faire valider le référentiel essentiel FR (repos, durées, semaine de référence) et les règles de congés. Sinon, assumer par écrit que le planning et la paie FR sont « non vérifiables » | R4, R5, mise en service |
| D-2 | Décompte des congés payés : jours ouvrés ou ouvrables, par société ou par Market ; d'ici là, débit limité aux jours planifiés | R5 |
| D-3 | Heures au-delà du seuil non qualifiées : hors montant tant qu'elles ne sont pas qualifiées (recommandé), ou blocage de la validation | R1 |
| D-4 | Modèle de période de paie : agrégation des feuilles hebdomadaires verrouillées, ou feuille unique alignée sur la période et générée par lot | R1 |
| D-5 | Politique par défaut des types système existants (maladie, maternité, paternité, sans solde, CP, RTT), confirmée une fois par chaque société | R3 |
| D-6 | Périmètres : « équipe », « établissement », « société » par domaine (absences, temps, planning), et rôle de référence « manager d'équipe » | R2 |
| D-7 | Statut d'un contrat « freelance » : imposer le statut indépendant, ou interdire ce type de contrat pour un salarié | R6 |
| D-8 | Planifier `absence-justifications` en production (et l'antivirus ClamAV comme prérequis) | R3 |

## Lots

| Lot | Cause racine | Anomalies | Dépendances | Priorité | Risque | Critères d'acceptation |
|---|---|---|---|---|---|---|
| **R1 — Pré-paie fiable** | la paie lit une feuille unique et accepte toute anomalie levée par une note ; le temps partiellement manquant n'est jamais bloquant ; les heures non qualifiées sont valorisées | GA-01, 02, 03, 04, 14, 22, 28, part de 29 | D-3, D-4 | **1** | élevé | (1) une période ne se valide qu'avec 100 % des salariés actifs en ligne ou exclus nominativement avec motif ; (2) feuilles hebdomadaires agrégées, ou génération par lot alignée ; (3) approbation impossible avant la fin de période et avec du temps prévu non couvert, partiel compris ; (4) aucune minute non qualifiée valorisée ; (5) le prévu ne compte que le publié ; (6) messages traduits ; (7) scénarios T-1 à T-7 rejoués |
| **R2 — Périmètres et rôles** | droit d'action = périmètre société ; libre-service dérivé du rôle ; permissions mal nommées | GA-05, 20, 21, 22, 31, 32 | D-6 | **1** | élevé (tous les écrans filtrent) | matrice de droits rejouée en navigateur (propriétaire, RH, manager d'équipe, paie, exploitation, salarié, indépendant) : un manager d'équipe ne lit, n'approuve, ne déclare et ne publie que pour son équipe, et qualifie ses incidents ; le libre-service suit le dossier salarié ; « qui valide » appliqué |
| **R3 — Absences opérables de bout en bout** | catalogue sans politique, notifications non enregistrées, pas de file RH, automatisation non planifiée, vocabulaire « congés » | GA-06, 09, 10, 11, 12, 16, 23, 24, 25, 26, 27, 33, 34, 36 | D-5, D-8 | **1** | moyen | (1) sujets de notification synchronisés, avec un test d'invariant ; (2) file « Justificatifs » (à examiner, en retard, complément) et dossier ouvrable depuis toute absence ; (3) reprise des politiques des types existants ; (4) tâche planifiée avec signal de santé ; (5) absences sans solde hors des soldes ; (6) un seul vocabulaire « absence » ; (7) dialogue corrigé ; (8) scénarios A-1 à A-18 et J-1 à J-11 rejoués, sur mobile aussi |
| **R4 — Temps, fuseaux, nuit** | rattachement par date civile ; formats horaires hétérogènes ; saisie manuelle sans trace | GA-07, 08, 13, 15 (affichage) | D-1 (pour l'opposabilité) | **2** | moyen | absence de nuit à travers minuit et au changement d'heure ; disponibilité identique quel que soit le format, et pour un Market à plusieurs fuseaux ; saisie manuelle motivée, auditée, jamais pour soi, refusée sur une période verrouillée ; jours fériés signalés au planning |
| **R5 — Congés (C5)** | garde de période absente, décompte calendaire | GA-17, 18 | D-1, D-2 | **2** | moyen | acquisition refusée pour un mois futur ou non consécutif ; `balance_after` recalculé ; débit selon D-2 ; soldes identiques entre fiche, demandes, registre et grand livre |
| **R6 — Statuts salarié / indépendant** | statut nul vaut salarié, sans contrôle de cohérence avec le contrat | GA-19 | D-7 | **2** | faible | statut demandé à l'embauche et visible dans l'identité ; un indépendant n'acquiert pas de congés, n'entre pas en pré-paie et ne pointe pas sauf choix explicite |
| **R7 — Qualité transversale** | messages codés en dur, accessibilité, libellés | GA-29, 30, 35 | — | **3** | faible | 0 `DomainException` en anglais dans les écrans français ; axe sans violation critique sur les 8 pages auditées ; lien d'évitement ; menu non tronqué |

## Ordre proposé
1. Décisions D-1 à D-8.
2. **R2 et R3** en parallèle : leurs fichiers ne se recouvrent pas.
3. **R1**, qui dépend du périmètre (R2) et des absences (R3) pour ses anomalies bloquantes.
4. R4, puis R5 et R6, puis R7.

**Recette globale finale** : rejouer cet audit (`scenarios/ga-*.mjs`) sur un clone neuf. La mise en service ne s'envisage qu'avec **0 anomalie P0 ou P1 ouverte**.
