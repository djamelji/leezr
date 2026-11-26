# Finalisation Workforce — Lot 5 : C4, décompte du temps et variables de pré-paie (ADR-908)

## Constat
- **Seuil quotidien hérité.** Les heures supplémentaires venaient de lui (règle de la société, ou durée hebdomadaire ÷ 5).
- **Ventilation codée en dur.** Elle suivait le seuil de 8 h pour les tranches à 25 % et 50 %.
- **Heures complémentaires.** Aucune n'était calculée.
- **Barèmes.** Aucun n'existait dans le référentiel.

## Décision
1. **Définitions, sans valeur.** Le registre de règles reçoit `overtime_scale` (tranches `from_hours` / `to_hours` / `rate_bps` par semaine de référence), `complementary_hours_scale` (tranches en % des heures contractuelles), `night_work_premium`, `sunday_work_premium` et `holiday_work_premium`. La Platform propose les valeurs, le relecteur juridique les valide. Ces définitions apparaissent dans Marchés › FR › Règles (vérifié en recette).
2. **Lecteur unique des règles (`CountingRules`).** Il lit d'abord le texte conventionnel applicable (validé, sélectionné pour la **population** du contrat, C2.1), puis la version datée du Market. **Seule une valeur validée est utilisée** ; une valeur « à revoir » ou absente est signalée, jamais appliquée.
3. **Moteur (`TimeCountingEngine`).** Il est universel, déterministe et reproductible à une date.
   - Semaine de référence du Market ; stratégie par **régime du contrat à la semaine** :
     - temps plein horaire : seuil de période et tranches ;
     - temps partiel : heures complémentaires par tranche, et heures supplémentaires au-delà du seuil ;
     - forfait heures : dépassement à qualifier (compteur du Lot 4) ;
     - forfait jours : **jamais en heures**.
   - Les minutes de nuit, de dimanche et de jour férié sont mesurées, et valorisées seulement par une règle validée.
   - Une semaine coupée par la période ou par un changement de régime est « non vérifiable », jamais proratisée au jugé (D06).
   - Chaque valeur porte son statut et son **origine** (règle, couche, statut de revue, référence).
4. **Simulation comparative.** Elle met l'ancien calcul (seuil hérité) face au nouveau (heures supplémentaires et complémentaires, statut et motifs par personne). Elle est en lecture seule et journalisée.
5. **Bascule contrôlée par Company.** C'est une politique datée (`workforce / counting_engine`) :
   - date à venir uniquement ;
   - **simulation de moins de 30 jours exigée** ;
   - jamais globale ;
   - une période passée ou verrouillée n'est jamais recalculée.
6. **Pré-paie, une fois basculée.** Chaque tranche **validée** est valorisée à son taux ; une minute sans taux n'est jamais valorisée (anomalie « décompte non vérifiable »). La ventilation codée 25 / 50 % n'est plus utilisée ; elle reste inchangée pour une Company non basculée (aucun changement silencieux).
   - **DSN** : la correspondance des tranches avec les types DSN est une extension du Market non configurée ; l'export est refusé tant qu'elle manque.

## UI
Préparation de paie › lot › carte « Décompte du temps » :
- calcul en vigueur et historique des bascules ;
- « Simuler sur la période » : tableau ancien / nouveau / complémentaires / statut et motifs lisibles ;
- « Basculer » : date et motif.

## Recette (clone, données fictives) — `scenarios/l5-recipe.mjs`
| Phase | Résultat |
|---|---|
| Platform (`gov-mgr@`, jamais le compte n° 1) | Marchés › FR › Règles affiche les 4 définitions C4 ; JobDomains Restauration et Coiffure créés au catalogue |
| Sociétés (moteur de création Platform, fixture CU) | Salon : suggestions Coupe / Coloration / Brushing, Coupe à 5 € ; Restaurant : Prestation traiteur à 40 € ; **Services GB : Workforce refusé** (référentiel non validé) |
| Paie de la société 1 | simulation : 8 personnes, toutes « non vérifiables » avec leurs motifs (semaine et durée de référence FR « à revoir », semaine coupée) ; bascule datée au lendemain acceptée ; le lot de novembre (période commencée) reste au calcul hérité |

## Tests
`WfLot5CountingTest` (3 tests) :
- valeurs FR « à revoir » jamais appliquées ;
- mécanique sur un Market de **test « ZZ »** (valeurs **fictives signalées comme fixture**) : seuil, 8 h à 2500 et le reste à 5000, complémentaires 144 min à 1000 et 216 min à 2500, forfait jours sans heures, semaine coupée ;
- simulation, bascule refusée sans simulation ou dans le passé, pré-paie par tranche et ventilation codée inutilisée.

## Blocages juridiques réels
Les barèmes, la durée de référence, la semaine de référence et les majorations ne sont pas validés pour la France (« à revoir »). **Tant qu'ils ne le sont pas, le nouveau décompte reste « non vérifiable » en France.** C'est voulu : aucune valeur n'est inventée pour faire passer la recette.
