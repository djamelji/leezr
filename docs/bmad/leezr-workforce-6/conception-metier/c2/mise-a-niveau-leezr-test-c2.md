# Mise à niveau C2 de `leezr.test` (préparée — à appliquer sur GO distinct)

## Constat (lecture seule, 2026-11-25)
- `php artisan migrate:status` : 1 migration en attente — `2026_12_31_000006_c2_contract_regime`.
- Effet tant qu'elle n'est pas appliquée : fiche › Documents & contrats › panneau « Cadre de travail » → HTTP 500
  (`Unknown column 'professional_category'`) ; la création de contrat échouerait de même. Le reste de la fiche
  (contrat en cours, avenants, documents) répond 200.

## Différentiel de schéma (table `workforce_employment_contracts`, colonnes toutes facultatives)
`time_basis` varchar(16) · `forfait_days` smallint non signé · `professional_category` varchar(64) ·
`classification_coefficient` varchar(32) · `establishment_id` FK `workforce_establishments` (suppression d'un
établissement rattaché refusée). Aucune valeur écrite : les contrats existants gardent leurs termes signés ; base et
établissement vides sont **proposés** à la RH dans la fiche, jamais imposés.

## Preuve sur clone (`leezr_audit_upg2`, copie de `leezr`)
- Empreinte de toutes les tables avant / après : **seule `migrations` change** (371 → 372).
- 223 contrats : base, établissement et classification restent vides (aucune donnée déduite).
- `system:sync --dry-run` : **aucune création**, 5 conflits (valeurs administrées conservées, inchangés).
- Migration réversible (`down()` éprouvé up / down / up sur `leezr_audit_c2`).

## Procédure (sur GO)
1. Cible : socket local `/tmp/mysql.sock`, base `leezr` (jamais DEV / PROD).
2. Sauvegarde `mysqldump --single-transaction --routines --triggers --set-gtid-purged=OFF` →
   `~/leezr-backups/leezr-avant-c2-<horodatage>.sql.gz` + sha256, restauration d'essai sur clone (empreinte identique).
3. `php artisan migrate --force` (une seule migration attendue), puis `system:sync --dry-run` (aucune création attendue).
4. Contrôles : empreinte (seule `migrations` change), rôles / droits / mots de passe identiques, panneau « Cadre de
   travail » en 200 dans le navigateur, aucune erreur console / SQL.
5. Échec : **pas de rollback automatique** — analyse, puis restauration contrôlée depuis la sauvegarde.
