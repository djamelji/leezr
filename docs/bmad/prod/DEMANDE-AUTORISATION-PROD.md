# Leezr: one consolidated authorisation request for PROD

Prepared by Claude Code 1 on 2026-12-14. One request, five decisions, each one independent of the others.
Nothing below has been done. Answer item by item ("A1 oui, A2 je le fais moi-même, …").

| | |
|---|---|
| PROD today | `main` = `d44a591e` (deployed on 2026-12-08) |
| PROD candidate | `ad06bc09` (dev), **frozen** in branch `prod-candidate`; full CI green (Tests 49227761400, Build & Deploy 49227761423). It replaces `13153048`, which carried a confidentiality defect: Platform could read the details of companies' HR audit entries, fixed by M-C.1. The difference from `13153048` is that fix alone, with no migration, so the rehearsal stays valid. Later work (M-C) never changes it. |
| What it brings | 576 commits: Workforce, Billing, Data Extract, P3 modules, P4 end of contract, Device Manager, Live Cockpit (polling) |
| Already proven | full CI green on every head. 59 additive migrations replayed with the PROD sequence on a synthetic copy. The old code boots on the new schema (233 models, 0 incompatibility). Restore tested. Pairing codes kept out of the logs. Full file: `docs/bmad/prod/PROD-DOSSIER-consolide.md` |

## A1 — A copy of the latest PROD backup (needed for the real rehearsal)
- **Why:** the synthetic rehearsal does not replace real data, as ChatGPT pointed out. It does not show real volumes or the real edge cases of old rows.
- **What I would do:** replay the 59 migrations with `scripts/recipe/prod-rehearsal.sh --dump=<copy>` on a **local isolated** database. That gives the duration, 0 pending, unchanged business counts, and the old code on the migrated schema.
- **Safeguards:**
  - the copy stays on this Mac (`storage/app/archives`, chmod 600, ignored by git);
  - the local database is dropped at the end, and the copy is deleted if you ask;
  - no copied data is shown, sent or committed. The report holds only counts and durations.
- **Option 1, recommended (no access for me to PROD):** you download the latest `pre-deploy_*.sql.gz` from `shared/backups/` on the PROD server and put it in `~/Sites/leezr/storage/app/archives/`.
- **Option 2:** you authorise me to fetch it myself, read only, through the existing access (I would tell you exactly which command first).

## A2 — Read-only check of the PROD environment
- **What I check:** variable **names** and harmless flags, never a secret.
  - `APP_ENV=production`;
  - `REGULATORY_AUTO_APPLY`, `STORAGE_CANONICAL` and `LIVE_COCKPIT_REALTIME` absent or `false` (all three are off by default in production);
  - free disk space, for the exports and the backups.
- **Option 1:** you run this on the server and paste the result to me. It shows only these four lines and the disk space:
  `grep -E '^(APP_ENV|REGULATORY_AUTO_APPLY|STORAGE_CANONICAL|LIVE_COCKPIT_REALTIME)=' <prod path>/shared/.env ; df -h <prod path>`
- **Option 2:** you authorise me to run it myself, read only.

## A2bis — Shipment times conversion (added 2026-12-14, was missing from this request)
- **Finding:** one of the 59 migrations, `2026_12_31_000050` (ADR-956), **rewrites existing data**: each shipment's planned time, stored as the company's wall-clock time, becomes a UTC instant. It is the only migration that changes existing values.
- **What its runbook requires before PROD** (`docs/bmad/RUNBOOK-956-SCHEDULED-AT.md`): three **read-only** SQL counts on PROD (volume per Market, values with seconds — must be 0, hours around the clock changes), then the conversion checked on the A1 copy (displayed time identical before and after, exact round trip).
- **Question:** do you authorise these three read-only counts (or will you run them and paste the result), and the conversion as part of A4 once they are clean?

## A3 — File backups (in addition to the database)
- **Finding:** each deployment backs up and checks the **database**. Files (`shared/storage`: documents, archives, exports) are not touched by a deployment, but I have not seen them covered by any backup.
- **Question:**
  - Does an ISPConfig or hosting backup cover `shared/storage` on the PROD server? How often, and how long is it kept?
  - If not, do you want me to propose a backup, with no server change until you agree?

## A4 — The deployment itself, after A1 to A3
- **Sequence:** fast-forward merge `prod-candidate` → `main`. `deploy.yml` then deploys PROD by itself:
  - checked backup;
  - `migrate --force`, `system:sync`, `notifications:check-topics`;
  - switch, workers, `/up`.
- **Safeguards:**
  - a window you choose;
  - checks afterwards (version, logins, an invoice, workers, scheduler);
  - immediate rollback by `deploy/rollback.sh`, never `migrate:rollback`.
- **Who:** you merge `main` yourself, or you authorise me to do it at the agreed time.
- **Not included:**
  - no commercial opening;
  - no regulatory flag activated;
  - no Reverb. Screens stay on 15 s polling.

## A5 — Reverb real time (optional, independent of PROD)
- Procedure ready: `docs/bmad/device-manager-live-cockpit/M-B-reverb-activation-apache.md`. It covers a systemd unit, Apache directives in ISPConfig, and `REALTIME=true` set last.
- It requires root and an Apache reload. That reload also affects PROD, so it needs a calm window.
- **Not needed for PROD.** Say "plus tard" if you prefer.

## Stays reserved to you, unchanged
- Regulatory decisions: validating rules and values, TRM, DPAE, RTT, `REGULATORY_AUTO_APPLY`.
- D-P4-5 (legal retention) and D-P4-6 (locked datasets).
- The commercial opening.
