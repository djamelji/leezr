# Workforce 6.0 · 26 — Mise à niveau de `leezr.test` (procédure validée sur clone, NON exécutée sur `leezr`)

> Validée le 2026-11-23 sur `leezr_recipe_ws6`, clone fidèle de `leezr` (dump `storage/app/recipe-clones/leezr-20261123T130521Z.sql`, SHA-256 `29b8216b…44cd1a`, vérifié). **`leezr` n'a pas été modifiée** : exécuter seulement avec un GO distinct.

## Constat (base `leezr`, lecture seule)

- Branche `dev` ; le code attend 8 migrations non appliquées (2026_12_21 → 2026_12_27) ; `system:sync` jamais exécuté depuis.
- Toutes les erreurs remontées (« Une erreur est survenue », `SQLSTATE[42S02] … workforce_expenses`, `Unknown column 'lock_version'`) sont des **écarts code / schéma** (journal `storage/logs/laravel.log`, 2026-11-23 12:44 → 13:01).

## Procédure

1. **Sauvegarde** : `mysqldump --single-transaction --routines --triggers --hex-blob leezr > leezr-<date>.sql` puis `shasum -a 256` (ou `scripts/recipe/make-clone.sh`, qui fait le dump vérifié et un clone de contrôle).
2. **Migrations** : `php artisan migrate` — 8 migrations purement additives (29 nouvelles tables, colonnes `lock_version` / `current_employee_key` ajoutées) ; sur le clone : 0,7 s au total, aucune donnée métier modifiée.
3. **Synchronisation système** : `php artisan system:sync` — crée les nouveaux droits, sujets de notification, règles de marché et le module Platform ; les **5 conflits administrés existants sont conservés** (pas d'`--adopt`).
4. **Contrôle** : comparer le nombre de lignes par table avant / après (script utilisé : liste `information_schema.tables` + `count(*)`). Résultat attendu (constaté sur le clone) : seules changent `company_permissions` 75→83, `market_rule_sets` 33→36, `migrations` 355→363, `notification_topics` 39→46, `platform_modules` 51→52, `platform_permissions` 45→49, `system_sync_baselines` 0→673 ; 29 tables nouvelles, vides sauf les tables système.
5. **Front** : `pnpm build` (déjà à jour dans le dépôt).
6. **Temps réel (optionnel, après validation de l'infra)** : `BROADCAST_CONNECTION=reverb` + variables `REVERB_*`, puis `php artisan reverb:start`. Sans cela, les écrans fonctionnent en mode dégradé honnête (indicateur « Dégradé »).

## Retour arrière

Restaurer le dump de l'étape 1 (les migrations n'effacent rien, mais la restauration complète est le seul retour arrière garanti).
