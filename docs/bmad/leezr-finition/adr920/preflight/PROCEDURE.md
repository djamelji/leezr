# ADR-920 — Preflight : migrations 2026_12_31_000013 / 14 / 15 on `leezr` (local leezr.test)

Status : **prepared, NOT applied** (awaiting the owner's specific GO). Nothing changed on leezr, DEV or PROD.

## 1. What is applied

| Migration | Effect | Existing data |
|---|---|---|
| 000013 ADR-915 | columns convention_collectives.activity_criteria / source_ref, jobdomains.activity_codes ; tables convention_sync_runs, convention_versions, convention_changes, convention_change_impacts ; jobdomain_preset_links : convention_collective_id (FK), subdivision_key, categories, condition_key (default ''), effective_from/until ; unique index replaced by (…, condition_key) | untouched ; the 6 existing links keep condition_key = '' (unconditional) |
| 000014 ADR-916 | tables convention_articles, convention_extractions, company_convention_evidence, convention_preset_snapshots | none |
| 000015 ADR-918 | companies.convention_scope, workforce_establishments.convention_scope, company_convention_evidence.head_office_idcc | untouched (null) |

Dependencies checked on leezr : every "after" column and FK target exists ; none of the new tables / columns exists ;
0 duplicate (jobdomain, market, kind, family) for the new unique index ; MySQL 9.6, InnoDB, utf8mb4_unicode_ci ;
no other pending migration.

## 2. Evidence (clone `leezr_clone_preflight920`, made by scripts/recipe/make-clone.sh from leezr)

- Faithful copy : 246 tables ; fingerprint (rows + md5 of every row) identical to leezr except `sessions` (live).
- Migration : 3 DONE in < 1 s ; existing data of all 246 tables unchanged ; 8 new empty tables.
- JobDomain page after migration (current build) : both trades (logistique, beta-services) × 7 sections open, no blank
  page, no API error ; trade reader 7 sections, no refused call ; legal reviewer → Conventions only.
- Rollback (`migrate:rollback --step=3`) : schema identical to the original ; data identical except the recipe operators.
- Captures : `preflight-jd-*.jpg`.

Note : leezr holds 2 conventions only (3248 Métallurgie, 9999 « CC Beta ») — the Conventions / Fonctions sections of
Logistique will be empty until the official referential is fed (KALI / registry : separate GO, outbound calls).

## 3. Backup taken (before preflight)

`/Users/djamel/Sites.noindex/leezr-backups/leezr-pre-adr920-20261128T083222Z.sql.gz` (gzip, sha256 `e5a6a480b04b10453fef01ae2a0bdc0d5f9dbe2b18093010629ea425f1fa78f0`, mode 600, outside the repository).
**On GO day take a fresh one** (sessions and any new data since then).

## 4. Application procedure (on GO)

```zsh
cd /Users/djamel/Sites.noindex/leezr
# 0. option file (never printed, removed at the end)
CNF=$(mktemp); chmod 600 $CNF
( set -a; eval "$(grep -E '^DB_(USERNAME|PASSWORD|HOST|PORT)=' .env)"; set +a
  printf '[client]\nuser=%s\npassword=%s\nhost=%s\nport=%s\n' "$DB_USERNAME" "$DB_PASSWORD" "${DB_HOST:-127.0.0.1}" "${DB_PORT:-3306}" > $CNF )
# 1. fresh backup
B=/Users/djamel/Sites.noindex/leezr-backups/leezr-pre-migrate-adr920-$(date -u +%Y%m%dT%H%M%SZ).sql.gz
mysqldump --defaults-extra-file=$CNF --single-transaction --routines --triggers --events --hex-blob --set-gtid-purged=OFF leezr | gzip -9 > $B
gunzip -t $B && shasum -a 256 $B > $B.sha256 && zcat < $B | tail -1        # must end with « Dump completed »
# 2. pre-checks
php artisan migrate:status | grep Pending                                     # exactly the 3 migrations
php artisan migrate --pretend | grep -c '⇂'                                   # SQL plan, read only
# 3. apply (only these three are pending)
php artisan migrate
# 4. post-checks
php artisan migrate:status | grep -c Pending                                  # 0
php artisan tinker --execute="echo DB::table('jobdomain_preset_links')->where('condition_key','<>','')->count();"   # 0
# then open https://leezr.test/platform/jobdomains/1/general … /setup (7 sections), and /platform/jobdomains/2
rm -f $CNF
```

## 5. Rollback

- **A — schema rollback** (only if nothing was written in the new structures since) :
  `php artisan tinker --execute="echo DB::table('jobdomain_preset_links')->where('condition_key','<>','')->count();"` must be 0
  (otherwise the former unique index cannot be recreated), then `php artisan migrate:rollback --step=3`.
  The 8 new tables are dropped with their content ; existing data is untouched (proved on the clone).
- **B — full restore** (any doubt, or data written in the new tables) :
  the dump does not contain the 8 new tables, so the database is recreated before the import (otherwise they would remain
  while `migrations` says « pending ») :
  `mysql --defaults-extra-file=$CNF -e "DROP DATABASE leezr; CREATE DATABASE leezr CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"`
  then `zcat < $B | mysql --defaults-extra-file=$CNF leezr` with the GO-day backup $B — exact state of the backup.
- In both cases the code stays compatible : the JobDomain page shows « Métier indisponible » instead of a blank page.

## 6. Applied on leezr (local) — 2026-11-28, owner's GO

- Target checked : database `leezr` on the local MySQL (APP_ENV=local), exactly the 3 migrations pending.
- Fresh backup : `/Users/djamel/Sites.noindex/leezr-backups/leezr-pre-migrate-adr920-20261128T084109Z.sql.gz` (gzip valid, « Dump completed », 246/246 tables, sha256 in `.sha256`).
- `php artisan migrate` : 000013 / 000014 / 000015 DONE ; 0 pending.
- Integrity : every pre-existing table identical (row-level fingerprint) except `sessions` (live use) ; 8 new empty tables ;
  6 preset links unconditional ; new unique index in place.
- leezr.test (browser, owner's session) : logistique and beta-services × 7 sections open, no API error, no console error.
- Permissions (GET, in-memory session, nothing written) : admin and gov_mgr 200 on trade list, profile, composition,
  conventions, start preview, legal referential, presets ; finance_reader and support_only 403 everywhere.
- No anomaly ; rollback not needed. Not done (out of scope) : KALI import, DEV / PROD.
