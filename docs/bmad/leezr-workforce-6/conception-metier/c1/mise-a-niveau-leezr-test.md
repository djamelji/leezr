# Mise à niveau locale de `leezr.test` (base `leezr`) — diagnostic, preuve sur clone, procédure

État au 2026-11-25. **Aucune écriture n'a été faite sur `leezr`** ; tout ce qui suit a été mesuré en lecture sur
`leezr.test` et éprouvé sur des clones. Exécution de la procédure : **sur GO uniquement**.

## 1. Diagnostic sur le vrai `leezr.test`
`php artisan migrate:status` (base `leezr`) : **3 migrations en attente**, 366 appliquées.
| Migration | Lot | En attente depuis | Effet sans elle |
|---|---|---|---|
| `2026_12_31_000001_create_workforce_presence_incidents` | P0 (ADR-903, `9b5f0c2b`) | 24/11 | incidents de présence **silencieusement inactifs** (gardes `hasTable`) ; endpoint `planning/presence-incidents` en **500** |
| `2026_12_31_000002_create_market_public_holidays` | P1 (ADR-906, `fdc0e06b`) | 25/11 | heures de jours fériés **non mesurées** (« calendrier non configuré ») — silencieux |
| `2026_12_31_000003_c1_rule_engine_governance` | C1 (`63b64261`) | 25/11 | **toute lecture d'une règle de Market en 500** (`Unknown column 'scope'`), établissements en 500 |

Navigateur (votre session propriétaire, Chrome, 7 écrans : accueil, Vue RH, Mon activité, planning, temps &
pointages, réglages RH, organisation) : bandeau « Une erreur technique est survenue » ; **10 endpoints en 500** :
`workforce/cockpit`, `workforce/requests`, `workforce/me`, `workforce/planning/presence-incidents`,
`workforce/time-entries/cockpit/summary`, `…/cockpit/board`, `workforce/time-entries/company`,
`workforce/time-policies`, `workforce/working-time-setup`, `workforce/establishments`.
Journal Laravel depuis 15:59 : `Unknown column 'market_rule_sets.scope' / 'scope'` (≈ 52), table
`workforce_presence_incidents` absente (4), table `workforce_establishments` absente (2) — via
`TimePolicyResolver` (présence), `WorkforceRuleResolver`, `MarketRuleSet::applicable()`.

Données de référence également absentes de `leezr` (apportées par `system:sync`, jamais exécuté sur `leezr` depuis
CU) : règle `weekly_reference_period` (CU — sans elle, le contrôle hebdomadaire français devient « non vérifiable »),
profils d'organisation du JobDomain logistique (CU), permission de revue juridique (C1), 4 sujets de notification,
calendrier des fériés FR (P1, 33 jours).

## 2. Preuve sur clone (`leezr_audit_upg`, copie de `leezr` du 25/11)
| Contrôle | Résultat |
|---|---|
| Migrations | 3 DONE, schéma uniquement (4 tables créées, colonnes ajoutées nullables / par défaut, index d'unicité élargi) |
| `system:sync --dry-run` puis réel | 6 créations (4 sujets de notification, permission `review_market_rules_legal`, règle `weekly_reference_period` « à revoir ») · 1 évolution (presets Workforce du JobDomain logistique : + 3 profils) · **5 conflits : valeurs administrées conservées** (aucun `--adopt`) |
| Empreinte de **chaque table**, colonnes d'origine (232 tables, 13 425 lignes) | ne changent que : `jobdomains` (presets logistique seulement, rôles identiques), `market_rule_sets` (+1 ligne ; **les 36 lignes existantes identiques à l'octet**), `notification_topics` (+4), `platform_permissions` (+1), `market_public_holidays` (+33), `migrations` (+3), `system_sync_baselines` (+24), tables créées vides. **Aucune autre donnée touchée** |
| Règles résolues (code avant C1 sur le clone non migré → code C1 après) | 6 642 règles, **2 différences voulues** : société 5, règle de la convention de test 9999 non validée écartée (20 min légal au lieu de 25) |
| Écrans (mêmes 7 écrans, propriétaire) | **123 requêtes API, 0 échec** ; les 10 endpoints en 200 ; 0 erreur console |

## 3. Sauvegarde restaurable (faite, lecture seule de `leezr`)
- Fichier : `~/leezr-backups/leezr-avant-mise-a-niveau-c1-20261125.sql.gz` (458 Ko, `mysqldump --single-transaction
  --routines --triggers --events --hex-blob`) + empreinte `….sha256`.
- **Restauration testée** dans `leezr_audit_restore` : 231 tables, empreinte identique à `leezr` (seule la session
  de navigateur ouverte diffère par son horodatage d'activité, 31 s).
- Les fichiers (`storage/app`) ne sont pas concernés par la mise à niveau (aucune migration ne les touche).

## 4. Procédure (à exécuter sur GO)
Pré-requis vérifiés : aucun worker de file actif, aucun cache de configuration / routes compilé.
```bash
cd ~/Sites.noindex/leezr
# 1. sauvegarde fraîche juste avant (même commande que §3, nouveau nom horodaté) + shasum
# 2. migrations (base de .env = leezr)
php artisan migrate:status          # attendu : exactement les 3 migrations ci-dessus en attente
php artisan migrate --force         # 3 DONE
# 3. données de référence, sans rien imposer aux valeurs administrées
php artisan system:sync --dry-run --json=storage/logs/system-sync-leezr-dry.json   # relire : 6 créations, 1 évolution, 5 conflits
php artisan system:sync --json=storage/logs/system-sync-leezr.json                  # jamais --adopt
# 4. contrôles
php artisan migrate:status          # plus rien en attente
```
Puis contrôle **dans votre navigateur sur `leezr.test`** (mêmes 7 écrans) : 0 requête en échec, 0 erreur console,
bandeau d'erreur absent ; Réglages RH › Temps de travail affiche « 9 règle(s)… à revoir ».

**Retour arrière** : `php artisan migrate:rollback --step=3` (les trois `down()` existent) ; en dernier recours,
restauration complète du fichier de sauvegarde dans `leezr`. Avec le code actuel, une base non migrée reproduit les
500 : le retour arrière n'a de sens qu'avec le code d'avant C1.

## 5. Ce qui change désormais (votre consigne)
Chaque lot se termine par la vérification sur **votre `leezr.test`** : migrations en attente listées, procédure
préparée et éprouvée sur clone, puis application sur GO et contrôle navigateur réel (console + requêtes) — plus
seulement sur clones.

## 6. Exécution sur GO — 2026-11-25 16:58 (rapport)
| Étape | Résultat |
|---|---|
| 1 Cible | `.env` : `APP_ENV=local`, `DB_HOST=localhost`, socket `/tmp/mysql.sock`, base `leezr` ; MySQL 9.6 local n'écoutant que sur 127.0.0.1 ; Valet sert ce même dossier (même `.env`, même inode) ; aucun cache de configuration — **aucune cible DEV / PROD possible** |
| 2 Migrations en attente | exactement les 3 prévues ; `migrate --pretend` : aucun `INSERT` / `UPDATE` / `DELETE` |
| 3 Sauvegarde | `~/leezr-backups/leezr-avant-mise-a-niveau-20261125T165824.sql.gz` : `gzip -t` OK, SHA-256 vérifié, **restaurée dans `leezr_audit_restore2` = `leezr`** (231 tables ; hors horodatage de session) |
| 4 Migrations | 3 DONE (88 ms, 6 ms, 123 ms) ; plus rien en attente |
| 5 Synchronisation | `--dry-run` = clone (mêmes 12 entrées) ; réelle **sans `--adopt`** : 6 créations, 1 évolution, 5 conflits conservés |
| 6 Comptes, rôles, droits | `users`, `platform_users` (mots de passe inclus), `memberships`, rôles et permissions Company et Platform, `platform_role_permission`, `platform_role_user` : **identiques** ; seule nouveauté : la permission `review_market_rules_legal`, attribuée à **aucun** rôle |
| 7 Données | pointages (74, dont #27, #1243, #1258), créneaux (1 059), contrats (223), congés (37), sociétés, politiques : **identiques** ; **36 règles historiques identiques à l'octet** ; +1 règle `weekly_reference_period` « à revoir » ; 0 règle « validée » ; JobDomain logistique : rôles et modules identiques, presets Workforce + 3 profils ; +33 fériés FR, +4 sujets de notification |
| 8 Navigateur `leezr.test` (votre session propriétaire) | accueil, Vue RH, Mon activité, planning, temps & pointages, réglages RH (« 9 règle(s)… à revoir »), organisation › établissements, demandes, Mon espace, Personnes, fiche de Bob (vue d'ensemble, temps & absences, documents & contrats — contrat historique intact) : **les 10 endpoints anciennement en 500 répondent 200**, aucune requête en échec, aucune erreur console |
| 9 Journal Laravel | dernier `ERROR` à 16:57:17 (avant la migration) ; depuis : **0 erreur**, 10 avertissements = conflits `system:sync` conservés |

Aucune écriture métier de recette sur `leezr`. Aucun retour arrière n'a été nécessaire.
