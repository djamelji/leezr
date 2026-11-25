# C3 — Diagnostics ciblés (sans correction) — 2026-11-25

## 1. Remplacer un absent déclenche « Dépassement du besoin »
**Constat (interface)** : journée de Bruno (absence maladie approuvée) › Remplacer › Nadia › « Créer le remplacement »
→ fenêtre « Dépassement du besoin · Présence (toutes catégories) 09:00–17:00 · 2 affectés pour 1 requis »
(`captures/3-depassement-besoin.jpg`).
**Mesure (clone, jeudi 26, `scenarios/diag-sureffectif.php`)** :
- sans Nadia, chaque besoin compte **1** personne (Djamel 08:45–17:30) : **Bruno n'est pas compté** (son absence
  approuvée est retirée par `CoverageReadModel::$isAbsentDuring`) — la couverture réelle du titulaire est bien nulle ;
- avec Nadia, **un seul** besoin passe en sureffectif : un besoin générique « Présence » sans catégorie, de **1**
  personne, déjà rempli par Djamel ; les autres besoins du même jour (6, 7, 20) restent en sous-effectif.
**Cause (service)** : `OverstaffingEvaluator` signale tout intervalle d'un besoin où l'ajout porte l'effectif au-delà
du besoin, sauf sureffectif préexistant. Il ne sait pas qu'un **remplacement restitue la contribution prévue du
titulaire** : il compare « sans / avec le remplaçant », jamais « avec le titulaire prévu ». Dès qu'un besoin (souvent
générique) est déjà couvert par une autre personne, remplacer un absent apparaît comme un ajout.
**Données** : `leezr` compte 100 besoins pour la société 1, dont 18 génériques (sans catégorie ni plage) et plusieurs
à 1 personne, créés pour la plupart par des recettes — le cas se produira sur `leezr.test`.
**Piste (non appliquée)** : pour un remplacement, référence = la couverture **avec le titulaire prévu** (créneau
d'origine compté comme s'il était présent) ; ne signaler que ce qui dépasse ce que le titulaire aurait fourni.

## 2. Traiter une absence comme manager : quelles permissions
| Action dans le panneau « Journée » | Droit exigé (route / service) | `manager@leezr.test` (rôle « Manager equipe ») |
|---|---|---|
| Voir la journée d'un collaborateur | `workforce.view` + périmètre « temps » (`timesheet_approve` ou `time_manage` = tous ; `timesheet_approve_team` = son équipe) | oui (`timesheet_approve`) |
| Déclarer une absence | `workforce.leave_approve` + périmètre « congés » + module Congés | **oui** (bouton présent en recette) |
| Qualifier un temps manquant / résoudre un conflit (panneau d'incident) | `workforce.time_manage` (toute la société) **ou** `workforce.timesheet_approve_team` (son équipe, filtré par le contrôleur) ; + `leave_approve` pour une absence typée | **non** : bouton « Qualifier » absent en recette ; il **voit** les incidents (`timesheet_approve` ouvre la lecture) |
| Remplacer | `workforce.planning_publish` | oui |
| Régulariser après validation | `workforce.time_manage` | non |
**Incohérence relevée** : un manager qui **valide les feuilles** (`timesheet_approve`) ne peut pas **qualifier** le temps
manquant qui bloque cette validation (I4). Deux options pour le rôle : ajouter `timesheet_approve_team` (son équipe)
ou `time_manage` (toute la société) — décision de paramétrage, rien n'a été modifié.

## 3. Régularisation après validation → pré-paie
**Aujourd'hui** : la régularisation est enregistrée (table dédiée, journalisée) et affichée dans la journée
(`captures/8-val-regularisation.jpg`). **Aucun service ne la lit** : `ComputePayrollUseCase` prend la feuille de temps
**verrouillée** couvrant la période (+ le résumé de présence), `TimeExportService` les pointages ; la page Préparation
de la paie n'en montre rien. Elle n'atteint donc pas la pré-paie.
**Chemin sans toucher l'historique (non appliqué, relève de C6)** : la régularisation est datée par `booked_on` ; le
calcul de la période **où elle est enregistrée** l'ajoute en **ligne / variable distincte** (« régularisation du
23/11 : +1 h, motif »), la feuille verrouillée de la période corrigée restant intacte ; une régularisation sur une
période déjà payée est signalée, jamais recalculée.

## 4. Fuseau du Market et détecteur automatique
**Les deux calculs** encore au fuseau du Market (`ShiftTime::companyZone`) :
- `PresenceEvaluator::evaluate()` (l. 47) : « aujourd'hui », bornes du jour évalué et rattachement des pointages ;
- `ShiftRuleValidator` (l. 56 et 99) : jours et fenêtres des contrôles de planning (repos quotidien, maxima).
Effet : nul pour une société d'un seul fuseau ; pour un lieu dans un autre fuseau (ex. Casablanca, 9 créneaux dans
`leezr`), un fait proche de minuit peut être évalué sur le jour de Paris alors que la journée C3 et le pointage
utilisent désormais le fuseau du salarié. (Autres consommateurs de lecture : tableau de bord des pointages, couverture
« aujourd'hui », feuilles, garde de chevauchement, commande de régularisation des dates.)
**Détecteur** : `workforce:detect-presence-incidents`, planifié **toutes les 5 minutes** (`routes/console.php` l. 272)
via `schedule:run`. Première exécution pour une société = activation au jour même (`since` = aujourd'hui, jamais
d'historique sauf `--since`) ; ensuite il reprend depuis la veille du dernier jour traité ; `reevaluate()` (après un
pointage, un congé, un créneau) est sans effet tant que la société n'est pas activée.
- **`leezr.test`** : aucune tâche planifiée locale (`crontab` sans `schedule:run`) → détecteur **jamais exécuté**,
  aucun incident ; le panneau « Journée » montre le temps manquant, sans incident à qualifier (le manager peut déclarer
  une absence sur la plage).
- **DEV / PROD** : un `schedule:run` par minute est prévu côté serveur (ADR-739, crons ISPConfig) ; **état actuel non
  vérifié** (aucune connexion serveur sans GO).
