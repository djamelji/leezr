# Mise à niveau C3.1 de `leezr.test` (préparée — à appliquer sur GO distinct)

## Constat (lecture seule, 2026-11-25)
- `php artisan migrate:status` : 1 migration en attente — `2026_12_31_000005_c31_regularization_processing`.
- Seul effet visible : pré-paie › onglet « Régularisations » → HTTP 500 (`Unknown column 'status'`). Vue RH, santé de
  la détection, « Ma journée », panneau « Journée » : 200.

## Preuve sur clone (`leezr_audit_upg31`, copie de `leezr`)
- Empreinte de toutes les tables avant / après migration : **seule `migrations` change** (370 → 371) ; la table des
  régularisations est vide sur `leezr`, aucune donnée transformée.
- `system:sync --dry-run` : **1 création** (permission `workforce.presence_qualify`, attribuée à aucun rôle) ;
  5 conflits = valeurs administrées conservées (identiques à C3).
- Migration réversible (`down()` éprouvé up/down/up sur `leezr_audit_c31`).

## Procédure (sur GO)
1. Vérifier la cible : `DB_HOST` local, base `leezr` (jamais DEV/PROD).
2. Sauvegarde `mysqldump` → `~/leezr-backups/leezr-avant-c31-<horodatage>.sql.gz`, contrôle `gzip -t` + restauration
   d'essai sur un clone.
3. `php artisan migrate --force` (une seule migration attendue).
4. `php artisan system:sync --dry-run` puis `system:sync` (sans `--adopt`).
5. Contrôles : rôles et droits inchangés (aucune attribution de `presence_qualify`), pointages / feuilles intacts,
   onglet Régularisations en 200, aucune erreur console / SQL.
6. En cas d'échec : **pas de rollback automatique** — analyse, puis restauration contrôlée depuis la sauvegarde.
