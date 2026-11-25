# Mise à niveau C2 + C2.1 de `leezr.test` (préparée — à appliquer sur GO distinct)

## Constat (lecture seule, 2026-11-25)
`migrate:status` : **2 migrations en attente** — `2026_12_31_000006_c2_contract_regime` (C2, déjà en attente) et
`2026_12_31_000007_c21_convention_populations` (C2.1). Tant qu'elles ne sont pas appliquées : panneau « Cadre de
travail » et création de contrat en erreur 500 (colonnes absentes) ; le reste de leezr.test répond.

## Différentiel C2.1 (additif)
- nouvelle table `convention_categories` (vide) ;
- `convention_collective_rules` : `population_key` (défaut `''` = disposition générale), `annex` ; clé unique
  `ccr_unique` remplacée par `ccr_unique_pop` (inclut la population) ;
- `workforce_employment_contracts` : `category_ref_id` (FK catégories), `convention_exception_reason` ;
  `weekly_hours` devient **facultatif** (valeur par défaut supprimée ; aucune valeur existante modifiée) ;
- `workforce_establishments` : `convention_collective_id`, `activity_label`, `convention_justification`.

## Preuve sur clone neuf (`leezr_audit_upg21`)
- empreinte avant / après : seules `migrations` (371 → 373) et la nouvelle table (vide) changent ;
- 223 contrats : `weekly_hours` inchangé partout (aucun forfait jours sur leezr) ; aucune catégorie déduite ;
- 4 règles conventionnelles existantes → disposition générale (`population_key` vide) : comportement identique ;
- `system:sync --dry-run` : aucune création, 5 conflits connus (valeurs administrées conservées) ;
- C2.1 up / down / up éprouvé sur `leezr_audit_c21` (`down` refuse de recréer l'ancienne clé si des variantes par
  population existent — à supprimer d'abord).

## Procédure (sur GO)
1. Cible : socket local, base `leezr`. 2. Sauvegarde `--set-gtid-purged=OFF` + sha256 + restauration d'essai.
3. `migrate --force` (2 migrations attendues) ; `system:sync --dry-run` (aucune création attendue).
4. Contrôles : empreinte, rôles / droits / mots de passe identiques, « Cadre de travail » en 200 dans le navigateur.
5. Échec : pas de rollback automatique ; restauration contrôlée.
