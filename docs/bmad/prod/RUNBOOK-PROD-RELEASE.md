# Runbook — ordered PROD release dev → main (prepared 2026-12-16, B3)

Executed only after the owner's written final authorisation (B4) and B1, B5, B6 done. PROD = `web2`
(`/var/www/clients/client1/web2`, units `leezr-queue-*-web2`). Merging into `main` IS the deployment (`deploy.yml`).
Every step has a stop criterion; « STOP » means: do not go further, keep (or put back) the maintenance page, call the owner.

## 0. Before the window (D-1)
1. Candidate SHA frozen; CI « Tests (SQLite + MariaDB) » **green on that exact SHA**; Build & Deploy DEV green and DEV
   serves the SHA (`/api/public/version`).
2. B6 report OK (`prod-rehearsal.sh --dump`: restore verified, 74 migrations, old-code smoke 0 incompatibility).
3. B5 audit read and GO for migration 000050 (`docs/bmad/RUNBOOK-956-SCHEDULED-AT.md`).
4. PROD environment checked by name only: `APP_ENV=production`; `REGULATORY_AUTO_APPLY`, `STORAGE_CANONICAL`,
   `LIVE_COCKPIT_REALTIME` not forced to true. Disk: free space for backups and exports.
5. Users informed of the window (date, expected duration ~30 min).

## 1. Enter maintenance (server, in `web2/current`)
1. `php artisan down --retry=60` — every request answers 503, except the health probe `/up` (stays 200, proved by
   `ReleaseMaintenanceHealthTest`). `storage` is shared, so the flag survives the release switch.
2. Pause the scheduler: disable the site's ISPConfig cron job (`schedule:run`), note the time.
3. **Drain** the queues, then stop the workers: wait until `php artisan queue:monitor database:default,database-long:ai,database-long:long,database-exports:exports`
   shows 0 pending (the deploy refuses to switch if a job is left on a queue the new topology no longer routes —
   `queue:topology --pre-deploy`), then `systemctl stop 'leezr-queue-*-web2'`.
   STOP if a job stays stuck > 10 min: read it (`queue:failed` / jobs table), never purge without the owner.
4. Note the time T0 (used by the B5 control below).

## 2. Publish (owner or CC1 on the owner's explicit GO)
1. `git checkout main && git merge --ff-only <SHA> && git push origin main` — fast-forward only; refuse anything else.
2. The pipeline runs, in order: build → upload → preflight → **verified backup** (gzip, CREATE TABLE, « Dump completed »;
   abort before any migration if it fails) → `migrate --force` (74, ~2 s measured) → `system:sync` → optimise →
   storage ownership → pre-switch check (routes, migrate:status, queue topology) → atomic switch → worker units
   (re)installed and started → PHP-FPM reload → workflow health `/up`.
3. STOP (no switch happened, old release still live, still in maintenance) if any pre-switch step fails: read
   `shared/storage/logs/deploy.log`. If migrations ran partially (MariaDB DDL is not transactional): roll forward once the
   cause is fixed, or restore the backup (§5) — owner decision.

## 3. Checks, still in maintenance
1. `/up` 200; the deployed SHA read on the server (`current` → release directory named in `shared/storage/logs/deploy.log`),
   then `/api/public/version` = SHA once the bypass of §3.6 is open (the API answers 503 in maintenance).
2. `php artisan migrate:status | grep -c Pending` = 0.
3. Workers: `systemctl is-active leezr-queue-default-web2 leezr-queue-ai-web2 leezr-queue-exports-web2` = active
   (no billing worker unit: the `billing` / `billing-slow` queues are not consumed, and async billing dispatch is refused
   while `BILLING_ASYNC_QUEUES_ENABLED` is off — keep it off).
4. B5 control (read-only): `SELECT COUNT(*) FROM shipments WHERE updated_at >= '<T0>' AND scheduled_at IS NOT NULL;` = 0.
5. Logs: no new ERROR in `storage/logs/laravel.log` since T0.
6. Critical recipe through the maintenance bypass — `php artisan down --secret=<one-time value> --retry=60` re-issued, then
   open `https://<prod>/<one-time value>` once in a browser: Platform login, Company login, a company page, the billing
   page (one invoice, one payment read), the automations cockpit. No write besides the logins.

## 4. Leave maintenance
1. Re-enable the ISPConfig cron (scheduler); within 2 min the scheduler heartbeat is fresh.
2. `php artisan up`.
3. Post-deploy watch for 30 min: error log, failed jobs (`queue:failed`), `/up`, first real logins and payments.
4. Close: release note, SHA, backup file name and hash kept, window times.

## 5. If it goes wrong
- **Before the switch**: nothing to undo in code; database intact unless migrations ran (see §2.3).
- **After the switch, problem found while still in maintenance**:
  - code-only: `bash deploy/rollback.sh /var/www/clients/client1/web2` (previous release, workers restarted). **Do not
    leave maintenance on the old code** if the migrated data matter to it: shipments written by the old code would be
    shifted (UTC), DSN retries after a rejection are refused. A code-only rollback is a short-term measure.
  - full way back: restore the verified pre-deploy backup (`shared/backups/pre-deploy_<date>_<sha>.sql.gz`) into a NEW
    database, compare key counts, switch `DB_DATABASE`, `rollback.sh` to the matching release (dossier §6). Losing
    writes made since T0: none if still in maintenance; otherwise **owner authorisation required**.
- **Never `migrate:rollback` in PROD.**
- **After leaving maintenance**: any rollback implies new data written on the new schema → owner decision first.
