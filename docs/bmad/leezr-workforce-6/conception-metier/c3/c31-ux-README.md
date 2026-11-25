# C3.1-UX — correctif ciblé et sécurisation de la recette locale (ADR-907)

GO du 2026-11-25. Local et clones ; leezr.test en lecture seule (aucune migration). C2 / C4 non commencés.

## 1. Filtres de l'onglet Régularisations
`VBtnToggle` divisé (libellés chevauchés et tronqués) remplacé par le contrôle segmenté de la bibliothèque
(`AppSegmented`, ADR-855). Mesuré dans le navigateur (clair / sombre, 1440 px / 390 px) : 0 libellé tronqué,
0 chevauchement, tous visibles, aucun débordement de page ; sur téléphone ils passent sur 2 lignes.

## 2. Champ de date commun `AppDateField`
Audit : **31 champs de date dans 15 écrans** (Company : planning, temps ×9, paie ×4, congés, contrats, fiche,
embauche ×3, documents ×2, rattachement RH ; Platform : factures, coupons, migration tarifaire) utilisaient
directement `AppDateTimePicker` (@core) avec sa configuration par défaut → champ en lecture seule, calendrier en
anglais commençant le dimanche, date brute `2026-12-01`, aucune borne.

`AppDateField` (`resources/js/components/app/`) compose ce preset sans modifier `@core`, avec une configuration
pure et testée (`resources/js/utils/dateFieldConfig.js`) :
- **donnée ISO inchangée** (`Y-m-d` ; `Y-m-d H:i` pour les pointages manuels, `mode="datetime"` ; `Y-m` pour le
  filtre des feuilles de temps, `mode="month"`) — API et tests E2E inchangés ;
- affichage `jj/mm/aaaa`, **saisie au clavier**, Entrée valide, **Échap ferme le calendrier** (et pas le tiroir) ;
- calendrier dans la langue de l'utilisateur (fr, ar ; anglais sinon), semaine commençant le lundi ;
- `min` / `max` : jours hors bornes grisés, et si une date tapée est refusée, le motif traduit (« La date ne peut pas
  être antérieure au 1 mars 2027 ») au lieu d'un champ vidé ; même explication sur le champ natif des téléphones ;
- toutes les fins de plage bornées par leur début (congés, plages de planning, filtres de pointages et de paie,
  feuilles de temps, pointage manuel, factures, coupons).
Défaut préexistant découvert : sur téléphone (champ natif), une date posée par programme dans une autre année faisait
planter flatpickr (`tabIndex` du menu des mois jamais construit) et laissait le champ vide → sélecteur de mois
statique.

## 3. Formulaire « Nouvelle période »
Période proposée : le mois qui suit la dernière période (sinon le mois en cours), modifiable et signalée ; fin
postérieure au début ; champs obligatoires ; validation **avant** envoi (aucune requête si invalide, vérifié) ;
messages serveur traduits (`lang/{fr,en}/payroll_period.php` : période existante, fin avant début).

## 4. Détection locale isolée : `workforce:presence-local-check`
Ne lance **que** le battement du planificateur et la détection de présence — jamais `schedule:run` (38 tâches :
facturation, relances, consommation de congés, IMAP, webhooks…).
- par défaut **simulation** : une transaction toujours annulée, aucune notification ; affiche par société les jours
  évalués et ce qui serait créé, puis l'état de santé ;
- `--apply` : seulement sur un **clone marqué** (`_recipe_clone_identity`) ; ailleurs uniquement avec
  `--confirm-database=<base réellement connectée>` (GO explicite distinct) ; toujours refusé en production ;
- `--notify` exige `--apply` ; une société jamais détectée démarre à `--since` / aujourd'hui (jamais d'historique).
Preuves sur clone `leezr_audit_lc31` : simulation → empreinte de la base identique ; application → seules
`scheduler_heartbeats`, états de détection, 1 incident (aujourd'hui) et son événement (+ verrou de cache), 0
notification ; santé « active » ; base sans marqueur → refus, confirmation d'une autre base → refus.
**Rien n'a été exécuté sur leezr.**

## 5. Recette navigateur (`scenarios/c31-ux-recipe.mjs`, journal `c31-ux-log.json`, captures `captures-c31-ux/`)
Clair / sombre × ordinateur / mobile (agent iPhone → champ natif) : filtres, filtre « Intégrée », période proposée,
calendrier français (lundi → dimanche), fin tapée avant le début refusée avec le motif, aucune requête envoyée,
Échap, fin valide tapée au clavier puis création réelle (clone), autre écran (filtres des pointages). 0 erreur 5xx,
JS ou console.

## 6. leezr.test (lecture seule)
0 migration en attente. Onglet Régularisations (filtres corrigés), tiroir « Nouvelle période » ouvert puis annulé :
proposition 01/12 → 31/12/2026, calendrier en français ; requêtes en lecture seule (GET 200), aucun envoi.
