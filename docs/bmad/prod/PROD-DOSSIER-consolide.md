# Leezr — Consolidated PROD deployment file (DRAFT, preparation only)

Prepared by CC1 (sole active agent since 2026-12-14, infrastructure owner). **No action has been taken.** Merging into `main` IS the PROD deployment: `deploy.yml` deploys `main` automatically to the "production" environment. That merge stays with the owner, after their explicit authorisation.

> **Update 2026-12-16 (B3, release candidate = dev HEAD after the B3 commit; SHA in `docs/bmad/M-F/RELEASE-B3-RECEPTION.md`).**
> 684+ commits, **74 migrations** (59 listed in §2 + 15 since: MF-3/MF-5/MF-6, trm0, md3, adr9748…). The prod rehearsal
> (`prod-rehearsal.sh --seed`) was re-run on the candidate: 74 migrations in 1 s, old code boots, smoke 233 models,
> **0 incompatibility**. A static review (ES-1 Release Guardian) found two old-code/new-schema cases the smoke cannot
> see — corrected in §5 and §6 below. Sections 1–4 keep their 2026-12-14 figures.

## 1. Gap with PROD

| | |
|---|---|
| PROD (main) | `d44a591e`, deployed 2026-12-08 (Build & Deploy success) |
| Candidate | dev `45c5afa1` (= `728aea90` + docs-only Mission 2 closure). Tests 49197773395 on `728aea90`: MariaDB + SQLite + JS green; Tests run on `45c5afa1` in progress |
| Distance | 566 commits |
| Scope | Workforce (discipline, absences, DSN, payroll), Billing (lot 6, spend intents, disputes, refunds), Data Extract (P1/P2: archives, volumes, download), P3 module lifecycle, P4 end of contract, Device Manager, Live Cockpit (M2), regulatory |

## 2. Migrations: real inventory `d44a591e..45c5afa1` = 59 added, 0 modified, 0 deleted, 0 renamed
- **No `dropTable` or `dropColumn` on a business table.**
- **Old code / new schema (scan of all `Schema::table` blocks):** no NOT NULL column without a default added to an existing table, so `d44a591e` can still write to the migrated schema. To confirm at runtime during the rehearsal.
- **Ordering:** 5 migrations dated `2026_12_11_*` are earlier than PROD's newest (`2026_12_31_000040`). Laravel runs them anyway (pending = absent from the `migrations` table). They will be in the same batch as the rest: one `migrate:rollback` would undo the whole batch, so a targeted rollback uses `--step`.
- **Points to watch:**
  - `2026_12_11_120000` — `subscriptions.plan_price_source` widened (`->change()`, string(40)). Widening only.
  - `2026_12_11_120100` — `invoices.renewal_key`, nullable and unique. Every existing row is NULL, so there is no collision.
  - `2027_01_16_000100` (DSN) — drops and recreates triggers, adds a VIRTUAL generated column with unique indexes, and drops a unique index. It is the most delicate on MariaDB. It is covered by the MariaDB 11.8 CI.
  - **`2026_12_31_000050` (ADR-956) — REWRITES existing data**: `shipments.scheduled_at` converted from the company's wall clock to UTC (minute values only). Not idempotent outside `migrate`; rollback converts back. Runbook `docs/bmad/RUNBOOK-956-SCHEDULED-AT.md` requires a **read-only PROD audit** (`with_seconds = 0`, timezone per Market, DST hours) and **the owner's GO** before it runs. *(Missing from this file until 2026-12-14, found by the M-D.0 inventory.)*
  - Data inserts:
    - `market_rule_proposals`: rule proposals, never applied automatically;
    - `platform_billing_policies`: one update;
    - `company_data_export_stream_gate`: one seed row.
- **Rehearsal: tool ready, synthetic run OK (2026-12-14).** `scripts/recipe/prod-rehearsal.sh` replays the exact PROD deploy sequence (`migrate --force` → `system:sync --force` → `notifications:check-topics`) on an isolated local clone, then boots the PREVIOUS release's code on the migrated schema and runs `scripts/recipe/old-code-smoke.php` (every model reads a row and re-inserts a copy inside a transaction always rolled back).
  - **Synthetic run** (`--seed`: schema + demo dataset built by the PROD code `d44a591e`, then candidate `834abcae`):
    - 59/59 migrations applied in 2 s, 0 pending, business counts unchanged;
    - old code boots (`route:list`);
    - smoke: 233 models, 58 with rows, **0 incompatibility**. The only SKIP is a generated column re-sent by the copy (test artifact, not schema).
  - **Still blocking:** the same run with `--dump=<copy of the latest PROD backup>` to cover real volumes and real data. It requires the owner's authorisation to use a PROD backup. The copy stays local and the clone is dropped at the end.

## 3. New environment variables (config)

**Optional, with default values in code:**
- `COMPANY_EXPORT_*` (19)
- `DATA_EXTRACT_TEMP_ROOT`
- `DB_QUEUE_EXPORTS_RETRY_AFTER`, `DB_QUEUE_LONG_RETRY_AFTER`
- `DEVICES_*` (10)
- `HSTS_MAX_AGE`, `HSTS_INCLUDE_SUBDOMAINS`
- `LIVE_COCKPIT_POLL_MS`, `LIVE_COCKPIT_RECONCILE_MS`, `LIVE_COCKPIT_EVENTS_RETENTION_DAYS`
- `REGULATORY_SOCIAL_MODEL_FR_URL`
- `STORAGE_CANONICAL`

Defaults that protect PROD (checked in config):
- `REGULATORY_AUTO_APPLY`: OFF by default when `APP_ENV=production`. Turning it on is an owner decision.
- `STORAGE_CANONICAL`: OFF by default in production. The code comment says: « PROD only after 5bis-2 + simulation report + owner's authorization ».
- `LIVE_COCKPIT_REALTIME`: false by default, so polling. `REVERB_*` and `LIVE_COCKPIT_WS_*` stay unset (see §7).

To check before merging (names only, never the values): that the PROD environment does not force any of these three flags.

## 4. Services and workers (deploy_release.sh, ADR-973)
- New systemd units, prepared and then installed **after** the symlink switch:
  - `leezr-queue-exports-<env>` (exports, timeout 1800 s, one at a time);
  - `leezr-queue-ai-<env>` changed to the `database-long` profile (ai,long; 300 s).
- `deploy/queue-units-compat.sh` and the rollback know the queue topology.
- Least privilege on `bootstrap/cache` (u=rwX,go=rX) and durable ownership of shared storage.
- **14 new scheduled tasks** (registry plus `routes/console.php`; the scheduler is already in place):
  - `billing:reconcile-spend-intents`, `billing:refunds-resume`, `billing:send-reminders`
  - `cockpit:refresh`
  - `company-closures:run`, `company-exports:reconcile`
  - `devices:evaluate-presence`, `devices:prune`
  - `markets:social-model-sync`
  - `modules:execute-due`, `modules:record-states`
  - `storage:reconcile`, `storage:reservations-recover`
  - `workforce:discipline-automation`

## 5. Procedure (proposed, to be validated)
1. **Prerequisites.**
   - Green CI on the exact SHA.
   - Recent DEV recipe.
   - Migration rehearsal on a copy of the PROD backup (§2).
   - Check that the PROD disk is free for the exports (`COMPANY_EXPORT_DISK_MARGIN_BYTES`, 2 GB margin).
2. **Owner authorisation** (written), then a **real** maintenance window (B3): the deploy script has no `artisan down`,
   and without it main's code, the ISPConfig scheduler cron and the old workers keep writing while the 74 migrations run.
   Before the merge: `php artisan down` on `current`, ISPConfig cron for the site paused, `systemctl stop leezr-queue-*`;
   after the switch and the checks: `php artisan up`, cron resumed (the workers are restarted by the deploy).
   This closes the window where main writes `shipments.scheduled_at` in wall-clock time after migration 000050 converted
   the table to UTC (§2), which nothing would re-convert.
3. **Merge** `dev` → `main` (fast-forward) on the exact SHA. Never a SHA without CI.
4. **The deployment runs:** verified DB backup before migrations, then `migrate --force`, switch, worker units, health check `/up`.
5. **Verifications:**
   - `/up` 200, and `/api/public/version` = SHA;
   - workers active (`queue-default`, `ai/long`, `exports`) — `leezr-queue-billing` is a template only
     (`deploy/templates/*.example`, not wired): the `billing` queues have no consumer and async billing dispatch is refused while `BILLING_ASYNC_QUEUES_ENABLED` is off;
   - scheduler heartbeat;
   - logins Company and Platform;
   - an invoice and a payment read;
   - automations cockpit.

## 6. Rollback
- **Application rollback, preferred:** `deploy/rollback.sh` switches `current` back to the previous release. It does NOT roll back migrations.
  - The migrations are additive and the previous code **boots and reads/writes** on the migrated schema (rehearsal §2,
    smoke 0 incompatibility). It is **not fully compatible** (B3 static review), so a code-only rollback is a short-term
    measure, not a full way back:
    - **shipments**: main writes `scheduled_at` in company wall-clock time, the migrated table is UTC → every shipment
      created or edited by main after the rollback is shifted (≈1 h Europe/Paris) and needs a re-conversion
      (`docs/bmad/RUNBOOK-956-SCHEDULED-AT.md`);
    - **DSN**: the `adr981_*` triggers refuse main's `resetForRetry` and the deletion of a rejected declaration
      (SQLSTATE 45000): after a code-only rollback, retrying or regenerating a rejected DSN fails loudly (no corruption).
  - Beyond the switch window, the real way back is the backup restore below (owner decision).
- **No `migrate:rollback` in production** (ChatGPT, 2026-12-14). In particular, the 5 migrations dated `2026_12_11_*` would land in the same batch.
  B3 confirms it: several `down()` refuse once real data exist (`adr981`, `md2_dsn_gateway_returns` with DSN history;
  `2026_12_11_120000` narrows `plan_price_source` under a 23-character value), and the data-rewriting migrations
  (trm0 documents, md3 sectoral rules, 000092) have a no-op `down()`. `rollback.sh` no longer suggests it (B3).
- **Last resort: restore the pre-deploy backup.** The deployment writes it and checks it before any migration: `shared/backups/pre-deploy_<date>_<sha>.sql.gz`, gzip OK + `CREATE TABLE` present + `Dump completed` marker, 10 kept, chmod 600, outside the webroot.
  - It covers the **database only**. Files (`shared/storage`) are not touched by a deployment.
  - Writes made since the backup are lost.
- **Restore procedure (tested locally 2026-12-14** on a 281-table dump: complete restore in 2 s, counts identical to the source):
  1. maintenance window, workers and scheduler stopped (`systemctl stop leezr-queue-*`), `php artisan down`;
  2. `gzip -t <backup>`, check `Dump completed` and the `CREATE TABLE` count;
  3. restore into a NEW database first: `CREATE DATABASE …_restore`, then `gzip -dc <backup> | mysql …_restore`, then compare the key counts (companies, users, invoices, contracts) and `migrations`;
  4. switch: point `DB_DATABASE` at it (or rename), `config:cache`, `deploy/rollback.sh` to the release matching the backup's SHA (in the file name);
  5. `php artisan up`, restart the workers, check `/up`, `/api/public/version`, logins, scheduler heartbeat.
  - Note: the servers run MariaDB 11.8, whose `mysqldump` writes no `GTID_PURGED`. Restoring a **MySQL** dump onto a GTID server needs the `SET @@GLOBAL.GTID_PURGED` line filtered out (seen locally).

## 6bis. RC-1: pre-production recipe (checklist, on the exact SHA)
1. CI Tests (SQLite + MariaDB + JS) green on the SHA, and Build & Deploy DEV green (DEV serves the SHA).
2. Local proof on the SHA: SQLite, MySQL, JS, build; E2E P3 (modules), P4 (end of contract), Data Extract, adr9675 / adr9679 (Device Manager / Live Cockpit) on a fresh marked clone.
3. PROD rehearsal `--dump` OK (owner authorisation).
4. PROD environment checked by name only: `REGULATORY_AUTO_APPLY`, `STORAGE_CANONICAL`, `LIVE_COCKPIT_REALTIME` not forced to true; `APP_ENV=production`.
5. Disk space for the exports (`COMPANY_EXPORT_DISK_MARGIN_BYTES`) and backups.
6. Real-device recipe for the pairing QR on the owner's iPhone and an Android (before commercial qualification, not before the technical deployment).
7. Written owner authorisation, then the window.

## 7. Reverb (Live Cockpit in real time): NOT a prerequisite
- Without it, the screens stay in polling (15 s), the nominal mode tested by CC2.
- Activating it is a separate infrastructure project (CC1). It covers:
  - the Reverb process;
  - the proxy for `/app` WebSocket upgrades, with a timeout of at least 120 s;
  - the variables;
  - `reverb:restart` in the deployment.
- It requires the owner's authorisation for any server change. Rollback: `LIVE_COCKPIT_REALTIME=false`.

## 8. Classification (ChatGPT, 2026-12-14)

| Item | Class | State |
|---|---|---|
| Green CI (SQLite + MariaDB + JS) on the exact SHA | **BLOCKING PROD** | acquired for each pushed head; re-checked on the final SHA |
| Rehearsal on a PROD copy (`prod-rehearsal.sh --dump`) | **BLOCKING PROD** | tool ready, synthetic run OK; **owner authorisation needed** to use a PROD backup |
| PROD environment checked by name (3 flags not forced, `APP_ENV=production`) | **BLOCKING PROD** | to do at the window (owner or with their authorisation: server reading) |
| Written owner authorisation + window | **BLOCKING PROD** | pending |
| Pairing codes out of the logs | was blocking, **DONE** | fix B (fragment), DEV `fa1f6593`; older logs are not protected retroactively |
| Restore procedure | was blocking, **DONE** | tested locally (§6) |
| Real-device QR recipe (owner's iPhone + an Android) | **BLOCKING COMMERCIAL** | before commercial qualification |
| Regulatory decisions (rule validation, values, TRM, DPAE, RTT, `REGULATORY_AUTO_APPLY`) | **BLOCKING COMMERCIAL** | reserved to the owner |
| D-P4-5 legal retention, D-P4-6 locked datasets | **BLOCKING COMMERCIAL** | reserved to the owner (nothing deleted meanwhile) |
| Reverb real time (M-B) | **NON-BLOCKING** | Apache procedure ready; polling is the nominal mode |
| Opening exceptional exports | **NON-BLOCKING** | closed by default |
| Mission 3 (LC-6 + RC-1 Live Cockpit), P500, Platform administration redesign (M-C) | **NON-BLOCKING** | frozen / on hold |
