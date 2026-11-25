# 03 — Recette chronologique dans le navigateur (clone `leezr_audit_p0b`)

> Clone neuf de `leezr` (marqué), migration P0 et synchronisation système appliquées **sur le clone seulement**.
> Serveur de recette `127.0.0.1:8842` avec horloge contrôlée (`RECIPE_CLOCK_FILE`) ; horloge du navigateur réglée au même
> instant (Playwright). Fixture : `scenarios/central-scenario-fixture.php`. Scripts : `central-recipe.mjs`,
> `central-recipe-part2.mjs`, `outdated-sheet-replay.php`. Journal complet : `recipe-log.json`.
> Bob (bob@leezr.test) : créneau publié 09:00–17:00 Paris le 25/11, son responsable direct = Djamel (owner@, qui peut
> décider). Thomas (employé 1225) : même créneau, ne vient pas. Règles : défauts produit (tolérance 15, alerte 30,
> escalade 120).

| # | Heure (Paris) | Ce qui est observé | Preuve |
|---|---|---|---|
| 1 | 08:30 | Vue RH et Temps : « À venir 09:00–17:00 ». Aucun incident. | `recipe-1-avant-*` |
| 2 | 09:05 | « **Attendu** · attendu à 09:00 · dans la tolérance » (Vue RH), « Attendu » (Temps). Aucun incident pour Bob. | `recipe-2-debut-*` |
| 3 | 09:20 | Incident `not_arrived` créé par le détecteur, **sans ouvrir aucun écran**. Vue RH « En retard · 20 min · prévu à 09:00 » + bouton **Traiter** ; Temps « En retard » + **Traiter**. Bob reçoit « Vous étiez attendu(e) à 09:00 » ; son téléphone affiche « À régulariser · Votre créneau a commencé à 09:00 et aucun pointage n'est enregistré · **Justifier** ». | `recipe-3-*` |
| 4 | 09:35 | Le responsable est alerté (30 min). Depuis la ligne de Bob, **Traiter** ouvre le panneau : prévu 09:00–17:00, « aucun pointage », « 35 min depuis le début », règle appliquée (tolérance 15). Il **demande une justification** avec un message → statut « Justification demandée ». | `recipe-4-alerte-panneau.jpg` |
| 5 | 11:05 | Thomas : personne n'a agi → **escalade** aux personnes habilitées (`time_manage`). Depuis son incident, **Trouver un remplaçant** ouvre le planning sur le jour avec le remplacement guidé : 4 candidats « Disponible » (aucune absence approuvée nécessaire). Non publié automatiquement. | `recipe-5-remplacement.jpg` |
| 6 | 17:05 | Fin du créneau sans pointage : **Absence présumée** (même incident, nature changée), « aucun pointage · prévu 09:00–17:00 · à qualifier » dans la Vue RH et Temps. Plus jamais « Terminé ». | `recipe-6-fin-*` |
| 7 | 17:30 | Bob, téléphone, **thème sombre** : « Justifier » → « J'ai oublié de pointer », heures réelles 09:02–17:00, explication. Statut « Justifié · décision attendue ». Le responsable reçoit « Justification reçue ». Aucun pointage n'est écrit par le salarié. | `recipe-7-*-dark.jpg` |
| 8 | 17:45 | Demandes & validations : Bob listé en « Présence » (« justifié par le salarié »). Décision « Oubli de pointage régularisé » **refusée** avec un message clair : un pointage de Bob est **resté ouvert depuis le 20 octobre** (règle existante de non-chevauchement). La décision n'a pas été enregistrée à moitié. | `recipe-8-decision-done.jpg` |
| 8b | — | Le responsable clôt l'ancien pointage du 20 octobre par la **correction existante** (motif). | journal |
| 8c | — | Nouvelle décision : « Décidé · Oubli de pointage régularisé », pointage **09:02–17:00** enregistré (`manual`, motif « Panne de badgeuse confirmée par le chef de quai. »). Historique : détecté → rappel → alerte → justification demandée → absence présumée → justifié → décidé → fait disparu (décision conservée). | `recipe-8c-decision-done.jpg` |
| 9 | 26/11 09:00 | Feuilles du 25–26 générées et soumises. Thomas : approbation **refusée (422)** « 1 journée à qualifier (25 nov., absence présumée) » ; la page de la feuille affiche le bandeau et ouvre l'incident ; qualification « Absence injustifiée » (motif) → approbation **200** ; ligne du 25 : 480 prévues, **0 pointée** (aucune heure inventée). | `recipe-9-feuille-bloquee.jpg`, `recipe-9-qualification.jpg` |
| 9b | — | **Défaut trouvé** : la feuille de Bob, générée *avant* la régularisation, a été approuvée avec 0 h le 25 (la garde comparait des horodatages, égaux sous l'horloge figée). Corrigé : comparaison avec l'empreinte des pointages de la feuille. **Rejoué** le 27/11 (`outdated-sheet-replay.php`) : refus « feuille périmée (27 nov.) », puis refus → réouverture → régénération → soumission → **approuvée, 480 / 480 min**. | `recipe-9b-*`, journal |
| 10 | — | Reporting novembre : absences injustifiées décidées **1**, journées à qualifier 1 (Djamel, données du clone). Paie : synthèse Bob `forgotten_punch`, Thomas `unjustified_absence` ; la préparation signale l'absence injustifiée sans code d'absence configuré (rien d'inventé). Planning (vue jour, 25/11) : « 4 affectés sur 56 requis · **1 présents constatés** ». | `recipe-10-*` |
| 11 | — | Téléphone de Bob : « Oubli de pointage régularisé · Décision du responsable : Panne de badgeuse… » ; notifications : 2 rappels, décision motivée. | `recipe-11-bob-decision.jpg` |

## Fuseaux (avant / après)
Même créneau sous Casablanca, Paris, UTC, New York : avant, Temps & pointages affichait 09:00 / 10:00 / 09:00 / 04:00
(prévu) et 09:20 / 10:20 / 09:20 / 04:20 (réel). Après : **09:00–17:00 et 10:20–17:05 dans les quatre**
(`tz-*` avant, `after-tz-*` après).

## Défauts trouvés par la recette et corrigés dans ce lot
1. Alerte envoyée à une responsable directe **sans aucun droit Workforce** (rôle dispatcher) → l'alerte va au responsable direct seulement s'il peut décider, sinon aux détenteurs de `time_manage`.
2. Un créneau **remplacé** retirait l'incident du titulaire → le titulaire reste attendu, son absence reste à qualifier.
3. Feuille générée **avant** une régularisation approuvable → refus « feuille périmée », détecté par empreinte.
