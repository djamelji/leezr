# Leezr — Consolidated PROD deployment file (DRAFT, preparation only)

Prepared by CC1 (sole active agent since 2026-12-14, infrastructure owner). **No action has been taken.** Merging into `main` IS the PROD deployment: `deploy.yml` deploys `main` automatically to the "production" environment. That merge stays with the owner, after their explicit authorisation.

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
  - Data inserts:
    - `market_rule_proposals`: rule proposals, never applied automatically;
    - `platform_billing_policies`: one update;
    - `company_data_export_stream_gate`: one seed row.
- **Rehearsal recommended (blocking in my view):** replay the 59 migrations on a COPY of the latest PROD backup, on a local isolated database, then `migrate:status` = 0 pending. This requires the owner's agreement to use a PROD backup.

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
2. **Owner authorisation** (written), then a maintenance window.
3. **Merge** `dev` → `main` (fast-forward) on the exact SHA. Never a SHA without CI.
4. **The deployment runs:** verified DB backup before migrations, then `migrate --force`, switch, worker units, health check `/up`.
5. **Verifications:**
   - `/up` 200, and `/api/public/version` = SHA;
   - workers active (`queue-default`, `billing`, `ai/long`, `exports`);
   - scheduler heartbeat;
   - logins Company and Platform;
   - an invoice and a payment read;
   - automations cockpit.

## 6. Rollback
- `deploy/rollback.sh`: switches the symlink back to the previous release. It does NOT roll back migrations.
- The 58 migrations are additive, so the previous code works on the migrated schema. To validate during the rehearsal: run the d44a591e code against the migrated schema.
- In the last resort: restore the pre-deploy backup, which is verified by the deployment, at the cost of losing writes made since.

## 7. Reverb (Live Cockpit in real time): NOT a prerequisite
- Without it, the screens stay in polling (15 s), the nominal mode tested by CC2.
- Activating it is a separate infrastructure project (CC1). It covers:
  - the Reverb process;
  - the proxy for `/app` WebSocket upgrades, with a timeout of at least 120 s;
  - the variables;
  - `reverb:restart` in the deployment.
- It requires the owner's authorisation for any server change. Rollback: `LIVE_COCKPIT_REALTIME=false`.

## 8. Blocking vs deferrable
- **Blocking:**
  - green CI on the SHA;
  - migration rehearsal on a copy of PROD;
  - owner authorisation;
  - PROD environment checked: `REGULATORY_AUTO_APPLY`, `STORAGE_CANONICAL` and `LIVE_COCKPIT_REALTIME` not forced on.
- **Deferrable:**
  - Reverb;
  - D-P4-5 (legal retention) and D-P4-6;
  - opening exceptional exports;
  - commercial opening (distinct from the technical deployment).
