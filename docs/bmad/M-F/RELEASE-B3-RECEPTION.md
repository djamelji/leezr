# B3 — Consolidated recipe and release reception (2026-12-16)

Prepared by CC1. Candidate = `dev` HEAD carrying this file (its SHA is the commit that adds it; it differs from
`286b1686` only by this document and one E2E spec). **Nothing published: main / PROD need the owner's final authorisation.**

## 1. Candidate and CI

| | |
|---|---|
| PROD (main) | `d44a591e` (2026-12-08) |
| Candidate | `dev` HEAD (this commit). Functional content = `286b1686` |
| Distance | ~690 commits, **74 migrations**, Composer unchanged |
| CI `286b1686` | PHPUnit SQLite ✅ · PHPUnit MariaDB ✅ · JS ✅ · Build & Deploy DEV ✅ |
| CI final SHA | re-run on push (docs + E2E spec only) — to be green before the merge |
| Local | invariants 112 ✅ · targeted classes ✅ |

## 2. Method

- ES-1 agents, read-only: **Architect** (coverage matrix of the 13 domains), **Tenant Guardian** (isolation / RBAC on the
  diff, 1,383 routes inspected, 191 isolation tests run), **Release Guardian** (74 migrations classified, old code on the
  new schema, deploy / rollback scripts).
- Real browser recipe (Playwright, Chromium) on two marked local clones on MySQL: `leezr_recipe_md1` (recipe data, 61
  companies) and a fresh clone of the local base `leezr_recipe_b3`, brought to the candidate by the exact PROD sequence
  (`migrate --force` → `system:sync --force` → `notifications:check-topics`).
- PROD rehearsal tool `prod-rehearsal.sh --seed` on the candidate: 74 migrations in 1 s, old code boots, smoke of 233
  models **0 incompatibility**. Plus the forward / rollback / re-apply rehearsal on 24 recipe companies (all exit 0).

## 3. Journeys qualified in the browser

| Domain | Spec(s) | Result |
|---|---|---|
| Personas: platform admin, owner, manager (partial), HR without pay, employee, public (home, help, signup) | smoke-critical-recipe (+ 4 guard self-checks) | ✅ 10/10 (1 skip by design) |
| Multi-tenant isolation, identity switch | audit842-isolation, auth-identity, auth-identity-switch | ✅ 4/4 |
| Signup /register (desktop, mobile, a11y, dark), theme light/dark, logos | mf6-register-captures | ✅ 7/7 |
| Billing pay page (references, internal provider, dark) | company-billing-pay | ✅ 3/3 |
| Company modules (activate / deactivate round trip) | company-module-toggle | ✅ |
| Members (create, change role, remove access) | company-member-lifecycle | ✅ (spec realigned, see §4) |
| MF-5 documents (editor, published template, Platform template, generate from the person file, roles) | mf5-document-editor, mf5-person-generate-document, mf5-roles | ✅ 5/5 |
| Data Extract (owner archive, member archive, suspended company, exceptional procedure) | adr982-p2-recipe | ✅ 3/3 |
| Planning (create + publish, read-only profile, archived module) | planning-smoke-recipe | ✅ 3/3 |
| Employee self-service (balance, requests, no contract, part-time, manager, mobile) | mf2-self-service-recipe | ✅ 5/5 |
| Device Manager (pairing with 2FA, presence, network cut, module off, revocation…) | adr9675-device-manager | ✅ 10/10 |
| Live Cockpit (finance / commercial / no-permission operators, cost) | adr9676-live-cockpit | ✅ 4/4 |

**Total: 65 browser tests passed, 0 failed on the final runs.**

Not run in the browser: `mf2` « salarie before take-over » + « HR takes over » (their profile is consumed by the spec
itself on the clone; behaviour covered by `MF2LeaveRightsTakeOverTest`, 6/6 ✅). Paid Stripe journey (B1).

## 4. Anomalies found and corrected

| # | Anomaly | Origin | Fix | Proof |
|---|---|---|---|---|
| A1 | A company with restricted access (payment pending, subscription over) could no longer **request its data extract** (402): the request moved from `/company/data-exports` to `/company/data-extracts` and left the ADR-845 allowlist | regression of the diff (Tenant Guardian) | `EnsureBusinessAccess` allowlist; `EnsureContractOpen` answers 409 on both request paths | `RestrictedCompanyCanRequestDataExtractTest` (failed before), `P4aContractClosureTest` |
| A2 | `GET planning/shifts/calendar` ignored the manager's perimeter (a team manager calling the API saw every shift of the company) | pre-existing (in main), route unused by the UI | same perimeter as the board | `WfR2PerimetersTest` (fails without the fix) |
| A3 | `rollback.sh` suggested `migrate:rollback --step=N` (refused by several `down()` with real data) and reloaded a hard-coded `php8.4-fpm` | pre-existing | message replaced by the restore procedure; FPM version detected | `bash -n` |
| A4 | PROD dossier: « previous code works on the migrated schema » and « billing worker active » were inexact | documentation | §5 and §6 corrected (see §6 below) | — |
| A5 | E2E `company-member-lifecycle` clicked « Confirm », renamed « Retirer l'accès » by ADR-962.22 (6c843661) | spec drift, product behaviour intended | button name only; all assertions unchanged | ✅ |

Infra-only failures met during the recipe, not product defects: stale front build (rebuilt), recipe secret file not
matching the clone accounts, data left by earlier campaigns on `md1` (re-run on a fresh clone: green), fresh clone
without `system:sync` (the PROD sequence runs it).

Coverage added (critical gaps from the matrix): reference catalog review over HTTP (permission + isolation), theme
logos authorisation, role-space access sheet isolation, calendar perimeter, restricted data extract.

Gaps documented, not opened as new work: E2E is not in CI (manual through `leezr-verify.sh`); `roles:link-jobs` and
`rules:auto-validate` commands without dedicated tests; `POST /api/device/token/forget` without a test.

## 5. Real blockers before PROD

| # | Blocker | Who |
|---|---|---|
| B1 | Paid Stripe qualification: valid Stripe **test** keys on DEV (procedure §7) | owner, then CC1 |
| B2 | Read-only detection of companies affected by the historical checkout_pending leak on PROD (procedure §8); any regularisation case by case | owner |
| B5 | Read-only audit of `shipments.scheduled_at` on PROD + GO for migration 000050 (`RUNBOOK-956-SCHEDULED-AT.md` §2) | owner |
| B6 | Rehearsal on a copy of the PROD backup (`prod-rehearsal.sh --dump`), requires the owner's authorisation to use a PROD backup | owner, then CC1 |
| B4 | Final written authorisation + maintenance window | owner |

Not blocking: status colours (off by default), Ollama qualification, MF-6 pilot screens, ES-1 qualification, Reverb
(polling is nominal; keep `LIVE_COCKPIT_REALTIME=false`).

## 6. Deployment and rollback (detail: `docs/bmad/prod/PROD-DOSSIER-consolide.md` §5–6)

Deployment:
1. CI green on the exact SHA.
2. **Maintenance window**: `php artisan down`, ISPConfig cron paused, `systemctl stop leezr-queue-*`. The script has no
   maintenance mode: without it main keeps writing during the migrations (shipments in wall-clock time after the UTC
   conversion).
3. Fast-forward merge `dev` → `main` on the exact SHA. The pipeline then runs: preflight, verified backup, `migrate --force`,
   `system:sync`, switch, workers, health `/up`.
4. Checks: `/up`, `/api/public/version` = SHA, workers (default, ai/long, exports), scheduler heartbeat, Company and
   Platform logins, an invoice and a payment. Then `php artisan up` and cron resumed.

Rollback:
- `deploy/rollback.sh` = previous code immediately. **Not a full way back**: main's code on the new schema shifts
  shipments it writes (≈1 h) and DSN retry or regeneration after a rejection are refused by the new triggers (loud, no
  corruption). Use it only for a short window.
- Full way back = restore the verified pre-deploy backup (procedure tested locally, dossier §6), owner decision, losing
  the writes made after the release. Never `migrate:rollback` in PROD.

## 7. Procedure B1 — Stripe TEST keys on DEV (owner, ~5 min, nothing sent in any conversation)

1. Stripe dashboard, **Test mode** on → Developers → API keys: copy `pk_test_…` and `sk_test_…`.
2. Developers → Webhooks → Add endpoint: `https://dev.leezr.com/api/webhooks/payments/stripe`, events
   `checkout.session.completed`, `payment_intent.succeeded`, `payment_intent.payment_failed`, `setup_intent.succeeded`,
   `setup_intent.setup_failed`, `payment_method.detached`, `charge.refunded`, `charge.refund.updated`, `charge.dispute.*`
   (the events the adapter handles) → copy the signing secret `whsec_…`.
3. https://dev.leezr.com/platform/billing/settings (Facturation › Configuration) → Stripe module → credentials: mode
   **Test**, paste the three values, save. They are stored encrypted; LIVE keys are refused outside production.
4. The module health turns « active ». Tell CC1 « clés Stripe test en place » (no value).

## 8. Procedure B2 — leak detection on PROD, read-only (owner)

On the server, in the PROD application directory (`current`), with Laravel's own client (credentials never displayed):

```
php artisan db
```

then, at the `mysql>` prompt:

```sql
SET SESSION TRANSACTION READ ONLY; START TRANSACTION;
SELECT c.id, c.name, c.plan_key, c.status, c.created_at, p.price_monthly, p.price_yearly, p.trial_days
FROM companies c JOIN plans p ON p.`key` = c.plan_key
WHERE (p.price_monthly > 0 OR p.price_yearly > 0)
  AND NOT EXISTS (SELECT 1 FROM subscriptions s WHERE s.company_id = c.id)
  AND EXISTS (SELECT 1 FROM registration_funnel_events f WHERE f.company_id = c.id AND f.step = 'completed')
ORDER BY c.created_at;
ROLLBACK;
```

The query only reads (it is also in `docs/bmad/M-F/checkout-pending-leak-audit.sql` and runs on main's schema). Share
the number of rows and the ids; any regularisation is decided case by case, nothing is automatic.

## 9. Verdict

**GO with conditions** for the technical publication: the code is qualified (CI, rehearsals, 65 browser journeys, 2
anomalies fixed with proof, isolation and RBAC clean). Conditions = B4 + B5 + B6 and the maintenance window. B1 and B2
qualify billing and the historical data; they can run before the window, and B2's findings never block the deployment
itself.
