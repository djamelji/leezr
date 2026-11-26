# Mise à niveau de leezr.test — finalisation Workforce (ADR-908) — À APPLIQUER SUR GO DISTINCT

Rien n'est appliqué sur `leezr`. Les trois migrations ci-dessous sont **additives**. Chacune a été montée, descendue et remontée sur clone, puis appliquée sur 4 clones neufs pour la campagne E2E. Le code se dégrade sans erreur tant qu'elles manquent (`SchemaGate` : `acts`, `functions`, `forfaits`). C'est vérifié en lecture seule sur leezr.test : 14 API et 28 écrans en 200, 0 écriture, 0 erreur.

| Migration | Contenu |
|---|---|
| `2026_12_31_000009_wf_lot1_acts` | `workforce_employees.worker_status` ; `workforce_time_policies.acts_tracking` ; tables `workforce_act_types`, `workforce_act_rates`, `workforce_act_records` |
| `2026_12_31_000010_wf_lot2_functions` | table `workforce_employee_functions` ; `workforce_shifts.job_role_id` |
| `2026_12_31_000011_wf_lot4_forfaits` | `workforce_employment_contracts.forfait_reference_start`, `forfait_hours_volume`, `forfait_hours_period` |

Les Lots 3 et 5 n'ont aucune migration : ils utilisent les métadonnées des demandes d'absence, les politiques Company et le journal d'audit.

## Procédure (même méthode que C2.3.1)
1. Arrêter les recettes et les E2E. Vérifier que les clés `SchemaGate` sont bien séparées par base.
2. `php artisan migrate:status` : seules les 3 migrations ci-dessus doivent être en attente. Relever le SQL exact avec `php artisan migrate --pretend`.
3. **Sauvegarde fraîche** :
   - `mysqldump --single-transaction --routines --triggers --events --hex-blob leezr | gzip` ;
   - `gzip -t` et sha256 ;
   - restauration sur un clone `leezr_restore_*` et `CHECKSUM TABLE` table par table ;
   - migration répétée sur la restauration.
4. Relever l'empreinte des tables existantes : contrats, avenants, rôles, politiques, règles Market, créneaux, salariés.
5. `php artisan migrate --force` (ces 3 migrations seulement).
6. Recomparer : seules les colonnes ajoutées changent ; les colonnes d'origine sont identiques (même script que C2.3.1).
7. `php artisan system:sync --dry-run` : rien n'est attendu pour la finalisation, qui n'ajoute aucune donnée système. N'appliquer qu'en cas de besoin réel.
8. Contrôle en lecture seule : `scenarios/../final/scenarios/leezr-test-readonly.mjs`.

## Retour arrière
`php artisan migrate:rollback --step=3`. Chaque `down()` ne supprime que ce que la migration a ajouté.
