# Finalisation Workforce — Étape 0 : inventaire des travaux restants (ADR-907)

Inventaire établi le 2026-11-26 à partir de l'ADR-907, de la roadmap (doc 10), des décisions (doc 11, C0), des
rapports C1 à C3.1 / C2.1 à C2.3.1 **et du code réel** (`6315569a`). Une fonction n'est comptée « faite » que si
elle est vérifiée dans le code et accessible dans l'interface.

## 1. Déjà en place (vérifié dans le code)
| Domaine | État réel |
|---|---|
| Moteur de règles C1 | `MarketRuleSet` daté, modes d'articulation, revue, propositions Platform ; conventions validées seulement |
| Contrat C2 / C2.1 | régime (`horaire`, `forfait_jours`, `forfait_heures`, temps partiel), classification, établissement, avenants datés (`ContractSituation`, `DatedContract`) |
| Journée C3 / C3.1 | `WorkDayBuilder` ; absences partielles (qualification d'incident, « Déclarer une absence » du panneau Journée) ; remplacement ; régularisations datées ; fuseaux |
| Planning C2.2 / C2.2.1 | conformité prospective, publication sélective, référentiel essentiel |
| Suivi C2.3 / C2.3.1 | modes pointage / heures / jours ; politique par régime ; forfait non vérifiable ; heures au-delà du seuil « à qualifier » ; DSN refusée |
| Présence ADR-905 | incidents (retard, absence présumée, oubli), justification, décision, notification ; commande isolée `workforce:presence-local-check` |
| Activités dans un créneau | `ScheduledActivity` (SP1b), prévisionnel seulement |

## 2. Incomplet ou absent
| # | Fonction | Constat dans le code | Lot |
|---|---|---|---|
| 1 | **Statut du collaborateur** (salarié / indépendant / prestataire) | inexistant ; `contract_type = freelance` confond statut et contrat | 1 |
| 2 | **Rémunération à l'acte / mixte** | `CompensationPlan::COMPENSATION_TYPES = monthly, hourly, daily` | 1 |
| 3 | **Catalogue d'actes, tarifs datés, saisie, validation, contestation, doublons, export** | inexistant | 1 |
| 4 | **Suivi par actes / mixte** | les modes C2.3 ne couvrent que le temps | 1 |
| 5 | Valeurs par défaut par **profil** | niveaux employé > régime > poste > société existants ; pas de défaut d'actes | 1 |
| 6 | Indépendant hors pré-paie salariale | un indépendant avec un contrat `freelance` entre dans la paie comme un salarié | 1 |
| 7 | **Fonctions complémentaires** datées (poste principal conservé) | inexistant ; seul `job_role_id` du contrat (une fonction) | 2 |
| 8 | Fonction exercée **pendant un créneau** | non portée par le créneau (seulement le modèle / l'activité prévisionnelle) | 2 |
| 9 | Exigences (habilitations) de plusieurs fonctions | calculées pour le seul poste | 2 |
| 10 | Absence depuis la **fiche** et depuis **Absences** pour un tiers ; **plusieurs jours à heures** ; **justificatif** joint par le manager ; signalement de retard par le salarié | le panneau Journée couvre un jour ; la page Absences ne gère que les demandes | 3 |
| 11 | Chaîne de détection sur les modes C2.3 / absences déjà déclarées | à re-prouver de bout en bout sur clone | 3 |
| 12 | **Période de référence du forfait jours**, jours restants fiables, entretiens | aucune donnée de période (C2.3.1 : non calculé) | 4 |
| 13 | **Forfait heures** : volume et période, décompte, dépassements | régime existant, aucun décompte propre | 4 |
| 14 | Lignes de paie **refusées** visibles avec motif | anomalies de lot affichées ; à vérifier côté préparation par salarié | 4 |
| 15 | **C4 — moteur de décompte** : heures normales / HS / HC / nuit / dimanche / férié par règles validées, origine, simulation comparée, bascule par Company | HS = seuil quotidien hérité ; ventilation 25 / 50 % **codée en dur** (8 h) ; aucune HC | 5 |
| 16 | C5 congés (acquisition par règle, reports) | `leave:accrue` existe ; reports inertes (D21 juridique) | 6 (limité) |
| 17 | C6 variables de paie catalogue, clôture | régularisations C3.1 dans la pré-paie ; catalogue de variables absent | 5 / 6 |
| 18 | C7 conventions transport (IDCC 0016) | revue juridique requise (D04 / D05) | hors mission (bloqué juridiquement) |

## 3. Dépendances et ordre retenu
1. **Lot 1** (statut, rémunération, actes) : fondation des variables de rémunération utilisées par C4 et la pré-paie.
2. **Lot 2** (fonctions complémentaires) : indépendant des calculs ; requis par le planning (activité du créneau).
3. **Lot 4** (forfaits) **avant Lot 3** : le compteur et la période de référence servent la détection et les absences des forfaits.
4. **Lot 3** (absences, incidents) : s'appuie sur les modes (C2.3) et les fonctions.
5. **Lot 5** (C4) : consomme contrats, régimes, forfaits, actes, absences ; bascule par Company après simulation comparée.
6. **Lot 6** : finitions transverses et campagne complète.

Le Lot 4 passe avant le Lot 3 : sa migration (période de référence) et son compteur sont lus par la journée et la
pré-paie ; aucun parcours d'absence n'en dépend en sens inverse.

## 4. Migrations nécessaires (additives, préparées sur clone, en attente de GO pour leezr)
- `2026_12_31_000009_wf_lot1_acts` : statut du collaborateur, types d'actes, tarifs datés, actes réalisés, politique d'actes.
- `2026_12_31_000010_wf_lot2_functions` : fonctions complémentaires datées ; fonction exercée sur le créneau.
- `2026_12_31_000011_wf_lot4_forfaits` : période de référence et volume des forfaits sur le contrat.
- `2026_12_31_000012_wf_lot3_absences` : justificatif d'absence (lien document), regroupement multi-jours.
- `2026_12_31_000013_wf_lot5_c4` : bascule de décompte par Company, résultats de simulation.

## 5. Blocages juridiques connus (aucune valeur inventée)
- Barème HS, seuils, HC du temps partiel, contingent, nuit / dimanche / férié : règles FR **« à revoir »** (D24, D26, D31–D33) → le nouveau moteur produira « non vérifiable » tant qu'elles ne sont pas validées.
- Période de référence et entretiens du forfait jours : données **contractuelles** saisies par la RH ; fréquence légale non publiée → affichée « non vérifiable ».
- Conventions transport (C7) : revue juridique requise.
