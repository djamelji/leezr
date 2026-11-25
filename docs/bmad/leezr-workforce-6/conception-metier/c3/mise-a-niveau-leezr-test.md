# C3 — Mise à niveau de `leezr.test` (préparée, **à appliquer sur GO distinct**)

## État attendu sur `leezr.test`
Le code C3 lit la nouvelle table `workforce_time_regularizations`. Tant que la migration n'est pas appliquée, le
panneau « Journée » (et ses 4 endpoints `…/workday…`) répond en erreur ; **les autres écrans ne sont pas concernés**
(aucune table existante n'est modifiée par C3).

## Preuve sur clone (`leezr_audit_upg3`, copie de `leezr` du 25/11 après la mise à niveau P0/P1/C1)
| Contrôle | Résultat |
|---|---|
| Migrations en attente | **1** : `2026_12_31_000004_c3_time_regularizations` |
| Effet | création de la table (vide) + 1 ligne `migrations` ; **toutes les autres tables identiques** (empreinte complète, colonnes d'origine) |
| `system:sync --dry-run` | rien à créer ni à faire évoluer (5 conflits déjà conservés, inchangés) → **pas de synchronisation nécessaire** |
| Retour arrière | `down()` testé (montée / descente / remontée sur MySQL) |

## Procédure (sur GO)
1. Sauvegarde fraîche (`mysqldump --single-transaction …` → `~/leezr-backups/`), `gzip -t`, SHA-256, restauration
   testée dans une base dédiée.
2. `php artisan migrate:status` : exactement la migration ci-dessus en attente.
3. `php artisan migrate --force`.
4. Contrôle navigateur réel sur `leezr.test` : panneau « Journée » depuis le planning, la Vue RH, Temps & pointages
   et « Ma journée » ; 0 erreur console, 0 réponse 5xx.
En cas d'incident : analyse d'abord ; restauration contrôlée depuis la sauvegarde ; pas de retour arrière automatique.

## Exécution sur GO — 2026-11-25 18:00 (rapport)
| Étape | Résultat |
|---|---|
| Cible | `.env` : `APP_ENV=local`, socket `/tmp/mysql.sock`, base `leezr`, MySQL local sur 127.0.0.1 uniquement, aucun cache de configuration |
| En attente | exactement `2026_12_31_000004_c3_time_regularizations` ; `--pretend` : aucun INSERT / UPDATE / DELETE |
| Sauvegarde | `~/leezr-backups/leezr-avant-c3-20261125T180038.sql.gz` : gzip OK, SHA-256 vérifié, restaurée dans `leezr_audit_restore3` = `leezr` (237 tables, hors horodatage de session) |
| Migration | DONE (70 ms) ; plus rien en attente ; empreinte : seules `workforce_time_regularizations` (créée, vide) et `migrations` (+1) changent |
| Navigateur `leezr.test` (session propriétaire, lecture seule) | « Ma journée » (Mon activité), « Voir la journée » (menu d'un créneau du planning), Temps & pointages : 3 appels `…/workday` en **200**, panneau affiché (prévu 08:45–17:30, « Non arrivé · à qualifier »), 0 erreur console |
| Journal Laravel | 0 erreur depuis la migration |
Aucune écriture métier sur `leezr`.
