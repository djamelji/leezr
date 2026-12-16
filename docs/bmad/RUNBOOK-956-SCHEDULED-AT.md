# Runbook ADR-956 — conversion des `shipments.scheduled_at` (heure murale → instant UTC)

Statut : **préparé, non exécuté en PROD**. Exécution de l'audit et de la migration = **décision du propriétaire**.

## 1. Ce qui a pu écrire `scheduled_at` avant ADR-956 (preuve par le code, commit 56e8099b)
- `CreateShipment` et `PUT /shipments/{id}` (règle `date`) — appelés uniquement par le formulaire SPA, qui envoie `YYYY-MM-DDTHH:mm` **sans fuseau, à la minute** → stocké tel quel = **heure murale de la société**.
- Seul autre écrivain : `DevSeeder` (`now()->addDays(n)` = instant UTC avec secondes) — **jamais exécuté en PROD**.
- Pas d'import, pas d'API publique à jeton pour les expéditions (auth Sanctum SPA uniquement).
→ La migration ne convertit que les valeurs à la minute (secondes = 0) ; les autres sont déjà des instants et restent intactes (aller comme retour). Vu sur DEV/clone : 4 lignes DevSeeder avec secondes.
→ Hypothèse : en PROD, **toutes** les valeurs sont des heures murales. Une valeur avec secondes ≠ 0 contredirait l'hypothèse.

## 2. Audit PROD — LECTURE SEULE (à lancer sur GO propriétaire)
```sql
-- volume, période, sociétés, fuseau de leur Market
SELECT c.market_key, m.timezone, COUNT(*) n, MIN(s.scheduled_at) min_at, MAX(s.scheduled_at) max_at
FROM shipments s JOIN companies c ON c.id = s.company_id LEFT JOIN markets m ON m.`key` = c.market_key
WHERE s.scheduled_at IS NOT NULL GROUP BY c.market_key, m.timezone;

-- preuve d'origine : une valeur saisie au formulaire n'a pas de secondes
SELECT COUNT(*) AS with_seconds FROM shipments WHERE scheduled_at IS NOT NULL AND SECOND(scheduled_at) <> 0;

-- heures ambiguës / inexistantes (changements d'heure Europe/Paris : dernier dimanche de mars 02:00-03:00, d'octobre 02:00-03:00)
SELECT id, scheduled_at FROM shipments WHERE scheduled_at IS NOT NULL AND HOUR(scheduled_at) = 2
  AND ((MONTH(scheduled_at) = 3 OR MONTH(scheduled_at) = 10) AND DAYOFWEEK(scheduled_at) = 1 AND DAY(scheduled_at) > 24);
```
Critère GO : `with_seconds = 0` (sinon lister ces lignes et décider au cas par cas), fuseau connu pour chaque Market, liste des heures de bascule examinée (02:30 inexistante en mars → Carbon la décale à 03:30 ; ambiguë en octobre → 1re occurrence).

## 3. Dry-run sur clone PROD
1. Clone de la base PROD (procédure habituelle), `php artisan migrate --pretend` puis `migrate` sur le clone.
2. Comparer, pour un échantillon, l'heure affichée avant (valeur brute) et après (UTC rendu dans le fuseau société) : doivent être **identiques**.
3. `migrate:rollback --step=1` puis `migrate` : valeurs identiques au premier passage (aller-retour exact, couvert par `Adr956ShipmentPersonAndLocalTimeTest::test_the_migration_converts_wall_clock_to_utc_and_back`).

## 4. Idempotence
La conversion n'est **pas** idempotente si on la rejoue à la main : elle s'exécute une seule fois via la table `migrations`. Ne jamais la relancer hors `migrate`. Un rollback applicatif (code ancien) sans `migrate:rollback` afficherait les heures décalées : rollback = code **et** migration ensemble.

## 5. Fenêtre d'écriture pendant la bascule (B3, 2026-12-16)
La migration `2026_12_31_000050` convertit chaque ligne ayant des secondes à `00` (valeur saisie par l'ancien code)
de l'heure murale de l'entreprise (fuseau du Market) vers l'UTC, une seule fois. Une expédition écrite par l'**ancien**
code après ce passage (pendant le `migrate`, entre migration et bascule, ou après un `rollback.sh`) reste en heure murale
et sera lue comme UTC par le nouveau code : décalage de +1 h (hiver) / +2 h (été) à Paris, silencieux.
- Prévention : fenêtre de maintenance obligatoire (`artisan down`, cron ISPConfig suspendu, workers arrêtés) avant le
  merge, sortie seulement après la bascule et les contrôles (`docs/bmad/prod/RUNBOOK-PROD-RELEASE.md`).
- Contrôle après déploiement (lecture seule) : `SELECT COUNT(*) FROM shipments WHERE updated_at >= '<heure du merge>'
  AND scheduled_at IS NOT NULL;` doit être 0 pendant la fenêtre.
- Après un `rollback.sh` : toute expédition créée ou modifiée par l'ancien code doit être reconvertie avant de revenir
  au nouveau code (décision propriétaire, script de correction à écrire au cas par cas, jamais automatique).
