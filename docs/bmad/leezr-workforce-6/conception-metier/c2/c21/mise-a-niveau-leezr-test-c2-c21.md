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

## Appliquée sur GO (2026-11-25, base MySQL locale `leezr` uniquement)
- **Avant** : `migrate:status` — exactement 2 migrations en attente (000006 C2, 000007 C2.1).
- **Sauvegarde** : `~/leezr-backups/leezr-avant-c2-c21-20261125T231458.sql.gz` (+ `.sha256`), `gzip -t` OK ; restaurée dans
  `leezr_clone_restorecheck_c22` : empreinte identique sur 237 tables / 238 (seule `sessions` diffère : une
  session web active entre l'empreinte et la sauvegarde).
- **Répétition sur clone neuf** `leezr_audit_upg22` : migrate (2 DONE) ; empreinte des colonnes existantes identique
  sauf `migrations` 371 → 373 et la nouvelle table vide ; aucune valeur déduite (223 contrats : 0 catégorie, 0
  établissement, 0 motif, `weekly_hours` jamais vidé) ; 4 règles conventionnelles = disposition générale ;
  `system:sync --dry-run` : **rien à créer**, 5 conflits connus (valeurs administrées conservées).
- **Différentiel de schéma exact** (identique clone / leezr après) : table `convention_categories` (+ index unique
  `conv_cat_unique`, FK convention) ; `convention_collective_rules` + `population_key` (défaut `''`), `annex`,
  `ccr_unique` → `ccr_unique_pop` ; `workforce_employment_contracts` + `establishment_id`, `time_basis`,
  `forfait_days`, `professional_category`, `classification_coefficient`, `category_ref_id`,
  `convention_exception_reason` (2 FK), `weekly_hours` NOT NULL 35.00 → NULL sans défaut ;
  `workforce_establishments` + `convention_collective_id` (FK), `activity_label`, `convention_justification`.
- **Application** : `migrate --force` (2 DONE) ; synchronisation : simulation seule (rien de nécessaire, aucune
  écriture). Empreinte après : contrats, avenants (1), rôles, permissions, utilisateurs, pointages, congés, paie
  inchangés sur leurs colonnes existantes (la somme `CHECKSUM TABLE` des contrats change seulement par l'ajout de
  colonnes vides).
- **Écrans réels** (navigateur, lecture seule, aucune requête d'écriture) : fiche contrat + « Cadre de travail »
  (`regulatory-context` 200, était 500), registre des contrats, Planning, Préparation de la paie — 0 erreur 5xx / JS.
  Journal : `../c22/check-real.json` (copie), captures `../c22/captures/upg-*`.
