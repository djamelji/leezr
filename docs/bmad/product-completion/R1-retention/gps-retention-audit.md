# R1 — Rétention des positions GPS : comportement déployé et audit PROD en lecture seule

Statut : **préparé, non exécuté**. Exécution sur PROD = autorisation explicite du propriétaire requise.
Mesure conservatoire (ChatGPT, 16/12/2026) : comportement existant maintenu, aucune modification de durée,
aucune suspension, aucune purge manuelle. Ce maintien n'est **pas** une validation réglementaire.

## 1. Comportement déployé (code de PROD, main `d44a591e`)

| Élément | Fait (preuve) |
|---|---|
| Donnée | `workforce_time_entry_positions` : position arrondie (~11 m, `decimal(8,4)`) au badgeage d'entrée/sortie, statut de zone, précision. Table livrée en PROD (migration `2026_12_24_000001`, commit 22cbe292, ancêtre de main). |
| Date de purge | Fixée **à l'écriture** : `purge_after = now() + max(1, geo_retention_days)` (`TimeClockGate.php:55`). Un changement ultérieur de durée ne s'applique qu'aux nouvelles positions. |
| Durée | Règle de marché `time.geo_retention` : FR = **60 jours**, `source: custom`, référence « Doctrine CNIL… — à valider » (`MarketRuleSetSeeder`). Repli code : **30 jours** (`TimePolicyResolver.php:210`). |
| Exécution | `workforce:purge-time-positions` chaque jour 00:20 (`routes/console.php`), **sans** interrupteur SI, **sans** journal dédié, **sans** trace dans `scheduled_task_runs`. |
| Effet | `DELETE` définitif des positions dont `purge_after < aujourd'hui`. Le badgeage (`workforce_time_entries`) est conservé. |
| Lecture | Coordonnées lisibles seulement avec `workforce.time_geo_view`, accès journalisé. |

Conséquence : on ne peut pas savoir après coup combien de lignes ont été supprimées. Il n'y a ni journal ni trace d'exécution.
L'audit ne peut constater que l'**état présent** : ce qui reste, avec sa date de purge prévue.

## 2. Requêtes d'audit (agrégats uniquement, aucune coordonnée, aucune identité)

À exécuter en lecture seule (utilisateur SQL `SELECT` seul, ou transaction `READ ONLY`) :

```sql
SET SESSION TRANSACTION READ ONLY;

-- A. Volume et ancienneté
SELECT COUNT(*) AS positions, MIN(received_at) AS plus_ancienne, MAX(received_at) AS plus_recente,
       MIN(purge_after) AS prochaine_purge, MAX(purge_after) AS derniere_purge_prevue
FROM workforce_time_entry_positions;

-- B. Durée effectivement appliquée (jours entre réception et purge prévue)
SELECT DATEDIFF(purge_after, DATE(received_at)) AS duree_jours, COUNT(*) AS positions
FROM workforce_time_entry_positions GROUP BY duree_jours ORDER BY duree_jours;

-- C. Positions déjà échues mais encore présentes (purge non passée ?)
SELECT COUNT(*) AS echues_presentes FROM workforce_time_entry_positions WHERE purge_after < CURDATE();

-- D. Sociétés concernées (compte seulement)
SELECT COUNT(DISTINCT company_id) AS societes FROM workforce_time_entry_positions;

-- E. Badgeages qui ont eu une position puis l'ont perdue : indice de purges passées.
--    Approximation : badgeages d'une société géolocalisée, plus anciens que la durée, sans position.
SELECT COUNT(*) AS badgeages_sans_position_anciens
FROM workforce_time_entries e
WHERE e.company_id IN (SELECT DISTINCT company_id FROM workforce_time_entry_positions)
  AND e.created_at < CURDATE() - INTERVAL 60 DAY
  AND NOT EXISTS (SELECT 1 FROM workforce_time_entry_positions p WHERE p.time_entry_id = e.id);

-- F. Règle de marché en vigueur et surcharges éventuelles
SELECT market_key, rule_key, value, source, effective_from FROM market_rule_sets WHERE rule_key = 'time.geo_retention';
```

Le nom exact des tables de règles est à confirmer au moment de l'exécution, par `SHOW TABLES LIKE '%rule%'`.
La requête E est une approximation : elle ne prouve pas une suppression.

Il faut aussi vérifier la configuration de PROD :
- présence du cron `schedule:run`, avec un horodatage de `scheduler_heartbeats` ;
- valeur de `ONBOARDING_RETENTION_AUTO_APPLY` : on regarde seulement si la clé existe et vaut true ou false, sans lire le reste du fichier.

## 3. Autres traitements automatiques (pour le registre de conservation R1)

| Tâche | Nature | Garde |
|---|---|---|
| `referrals:purge` (03:40) | **Anonymise** les parrainages après `purge_after`, soit `retention_days` de la société, 180 j par défaut, et les liens expirés depuis 30 j (`ReferralService.php:402`, 30 j codés en dur). L'historique est conservé. | interrupteur SI |
| `company-exports:prune` | Supprime les archives d'export expirées. Les lignes de trace sont conservées et aucune donnée de la société n'est touchée. | SI |
| `onboarding:retention` | Simulation, sauf si `ONBOARDING_RETENTION_AUTO_APPLY=true` (false par défaut). | SI + config |
| `*-expire` | Changements de statut, pas de suppression. | SI |

## 4. Décisions ouvertes (propriétaire, R1)
1. Autoriser l'exécution de l'audit §2 sur PROD : lecture seule, agrégats.
2. Durée qualifiée pour `time.geo_retention`, avec sa source juridique.
3. Instrumentation de la purge : interrupteur SI, compteur journalisé et trace dans `scheduled_task_runs`. Elle rend chaque suppression traçable sans en changer l'effet. À faire en R1, pas avant.
