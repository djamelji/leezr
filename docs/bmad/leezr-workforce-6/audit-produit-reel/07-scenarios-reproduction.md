# 07 — Scénarios de reproduction (clone uniquement)

Prérequis : clone marqué créé par `scripts/recipe/make-clone.sh` (jamais `leezr`), servi par
`E2E_DB_DATABASE=<clone> bash scripts/audit842-serve.sh` (127.0.0.1:8842), mot de passe d'audit posé par
`scripts/audit842-profiles.php <fichier>` ; les scripts lisent ce mot de passe dans le fichier désigné par `PWFILE`
(aucun secret dans le dépôt).

1. `APP_ENV=local DB_DATABASE=<clone> php artisan e2e:php docs/bmad/leezr-workforce-6/audit-produit-reel/scenarios/presence-scenarios-fixture.php`
   crée S1 → S14 relativement à l'heure courante (voir doc 04).
2. `PWFILE=<fichier> OUT=<dossier> node scenarios/observe-manager-surfaces.mjs` — Vue RH, Temps, planning, anomalies.
3. `node scenarios/presence-cycle-followup.mjs` — génération / soumission / validation de feuille, congé maladie, correction.
4. `node scenarios/late-to-replacement.mjs` — de la ligne « En retard » au remplacement (impasse G11 / G12).
5. `node scenarios/novice-manager-journey.mjs` — ajout, fiche, pointage, créneau, export (comptage de clics).

Les heures sont relatives : rejouer 1 puis 2 dans la même demi-heure. Les écritures (personne « Zoé…», feuille de Julie)
sont faites **sur le clone** seulement.
