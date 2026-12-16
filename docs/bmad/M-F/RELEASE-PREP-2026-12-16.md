# Release preparation — dev → main (2026-12-16)

Prepared by CC1. Nothing has been published: PROD needs the owner's explicit final authorisation (after the
consolidated recipe).

## 1. Scope

- `origin/main` = d44a591e (2026-12-08). `dev` = 684 commits ahead, **74 migrations**. Composer dependencies are
  unchanged.
- CI at HEAD of dev (415fd9c1): PHPUnit SQLite ✅, PHPUnit MariaDB ✅, JS unit tests ✅. Build & Deploy DEV ✅.

## 2. Deliverables of this cycle (DEV)

| Deliverable | DEV URL | State |
|---|---|---|
| /register, the entry into Leezr (live company file, route, accessible) | https://dev.leezr.com/register | Delivered; owner validated the composition |
| Light / dark palettes governed by the theme (generation, advanced tokens, WCAG checks, live preview) | https://dev.leezr.com/platform/settings/theme | Delivered |
| Logo for light / dark backgrounds (upload, automatic choice per background, preview in context) | https://dev.leezr.com/platform/settings/theme | Delivered |
| Accessible status colours (proposal; switch off by default) | https://dev.leezr.com/platform/settings/theme | **Owner's visual validation** |
| Payment resume after a signup whose provider failed (plan + amount + « Payer maintenant ») | https://dev.leezr.com/company/billing/plan | Delivered (technical); Stripe qualification pending |
| No premium right while a payment is pending (402 on business actions, billing open) | covered by MF3ACommercialAuthorityTest | Delivered |
| MF-5 document editor: fidelity of the 13 templates, job roles | https://dev.leezr.com/platform/contract-templates · https://dev.leezr.com/company/roles | Delivered (Ollama qualification pending) |

## 3. Migration rehearsal (local, MariaDB/MySQL, recipe data)

Base: `leezr_recipe_activation950` cloned (24 companies, 37 users), brought to the exact `main` state (388
migrations) with the code of `origin/main`. Then:

| Step | Result |
|---|---|
| `migrate` with the code of dev (74 migrations) | ✅ exit 0, **3 s**, 462 migrations |
| `migrate:rollback` (the whole batch) | ✅ exit 0, back to 388, the 24 companies intact |
| `migrate` again | ✅ exit 0, 462 |

Limits: the volume and history of PROD data are not known locally. Some migrations rewrite data (accrual freeze
ADR-962.69, leave type origin ADR-962.70, absence catalogue proposal ADR-962.71/75, discipline ADR-962.81–84, DSN
supersession ADR-981, MF-5 job roles and permission adjustments, sectoral document types, transport documents). Their
`down()` reverses the schema, **not the rewritten data**. The real way back for data is therefore the backup.

## 4. What the pipeline already guarantees (deploy/deploy_release.sh, unchanged)

1. Preflight: refused → the new release is removed; the live release and configuration are untouched.
2. **Verified backup before any migration** (mysqldump single-transaction, gzip tested, CREATE TABLE present,
   « Dump completed » marker). On failure, abort before migrate: database intact.
3. `migrate --force` (no destructive reset in production).
4. Optimise, then atomic switch of `current`, then health check `/up` (5 attempts). On failure, stop before the
   switch: the live release keeps running.
5. Rollback: `deploy/rollback.sh <app_path>` switches `current` back to the previous release (symlink only).

## 5. Rollback plan (if needed after the switch)

1. `bash deploy/rollback.sh <app_path>` → previous code live immediately.
2. If the old code cannot run on the migrated schema, or a data migration must be undone: restore the backup taken by
   step 4.2 (`shared/backups/…sql.gz`). This loses what was written after the release, so it is the owner's decision.
3. Never `migrate:rollback` in PROD on data migrations without that decision (their data is not restored).

## 6. Real blockers before PROD

| # | Blocker | Who |
|---|---|---|
| B1 | Paid Stripe qualification on a correctly configured test environment (valid Stripe **test** keys: secrets operation) | Owner (keys), then CC1 (recipe) |
| B2 | Read-only check on PROD of companies affected by the historical checkout_pending leak: `docs/bmad/M-F/checkout-pending-leak-audit.sql`; any regularisation case by case, no automatic one | Owner (PROD access) |
| B3 | Consolidated recipe on DEV of the 684 commits (the main journeys: signup, billing, people, leave, documents, Platform) | ChatGPT + owner, CC1 executes |
| B4 | Final explicit authorisation of the owner for main/PROD | Owner |

Not blocking (decide before or after): status colours (off by default), Ollama qualification of the review assistant
(feature under human validation), the three MF-6 pilot screens (validation remaining), ES-1 qualification.

## 7. Local check of the leak audit

`checkout-pending-leak-audit.sql` on the clone `leezr_recipe_md1`: the 6 fictitious recipe signups of 2026-12-15
(clone's undecryptable Stripe keys). On the local dev database: none.
