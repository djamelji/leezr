# Leezr: one consolidated authorisation request for PROD

Prepared by Claude Code 1 on 2026-12-14. One request in two parts, each item independent of the others.
- **Part A**: putting the candidate into PROD.
- **Part B**: the business decisions only you can take (they do not block Part A).

Nothing below has been done. Answer item by item ("A1 oui, A2bis je le fais, B3 option 1, …").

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

# Part B — Business decisions reserved to you (M-D.0, 2026-12-14)

They do **not** block Part A. For each item: what is at stake, my recommendation, and the consequence of each answer.
Until you decide, Leezr says honestly what it does not do.

**B1 — TRM (road-crew working-time regime): start the chantier?** (ADR-957.4)
- **At stake:** for a driver, Leezr applies the common-law limits (10 h/day, 48 h/week, 11 h rest) and does not know service time, equivalences or driving times.
  - Since M-D.1, these limits are shown to road crew as "applicability not established", not as infringements.
- **Recommendation:** yes, in 3 steps:
  1. populations by activity, including messagerie;
  2. equivalence and service time, from validated sources only;
  3. driver documents (FIMO/FCO, card, licence medical).
- **Prerequisites:** an independent legal review (décret 83-40, EU 561/2006) and the IDCC 16 texts. Where the rules live (FR Market or IDCC 16) is decided by the reviewer.
- **If no:** Leezr cannot be sold as a planning control for carriers. The public help centre must then stop promising "FIMO tracking" and "built for transport" (see B9).

**B2 — DPAE (pre-hiring declaration)**
- **At stake:** nothing exists. The screens say that activating a contract is not a DPAE.
- **Recommendation:** a **manual formality** in the hiring file (to do / done / not applicable, date, Urssaf reference, proof). It is ready to build in M-D.2, needs no API, and never claims to be a declaration to the Urssaf.
- **Your decisions:**
  - (a) Should payroll be **blocked** while the DPAE is not marked done? I recommend **no**, just a visible reminder.
  - (b) Is an Urssaf API integration wanted later? That would mean a habilitation and a test account.

**B3 — RTT at signup**
- **At stake:** since M-D.1, Leezr no longer proposes any figure (the former "12 days" was never the company's). A new company gets an RTT type with no figure, "to state", enabled.
- **Options:**
  1. **disabled** at signup (RTT exists only if the company has an agreement) — **recommended**;
  2. kept enabled, "to state".
- **Also to know:** the 7 historical types on the clones stay as they are (balances untouched) and show "to state".

**B4 — DSN: who files, and real sending**
- **At stake:** Leezr holds one Net-Entreprises account for every company, so it would act as a single third-party filer. Real sending is switched off.
  - Since M-D.1: no invented reference, no status guessed, no repeated deposit, simulation recorded per declaration.
- **Your decisions:**
  - (a) single filer vs credentials per company. **Recommended: per company** (each company's own mandate);
  - (b) any real sending only after a sandbox exchange that confirms the real formats, plus the missing S10/S20/S90 envelope blocks.

**B5 — Validating the regulatory references**
- **At stake:** payslip and DSN stay refused until they are validated (ADR-957.1):
  - the 22 contribution references (0/22);
  - the CTP mapping (several codes look doubtful);
  - the benefits-in-kind scales;
  - the planning limits (0/11) and overtime (0/11);
  - the 7 exit-settlement rules.
- **Recommendation:** appoint an independent legal reviewer (there are 0 on DEV). Leezr never validates a value by itself.

**B6 — Per-employee billing**
- **At stake:** per-employee prices are shown but never billed, so `workforce` is in practice free.
- **Options:** (a) bill per seat; (b) a fixed price; (c) included. No retroactive billing.

**B7 — Terms and privacy acceptance at signup**
- **At stake:** there is no acceptance mechanism; it waits for your texts.
- **Recommendation:** provide the texts, then build a versioned acceptance (date and version kept). This is a prerequisite for LIVE billing.

**B8 — ADR-821: modules shown "Included" but billed as an option**
- **At stake:** some companies are affected (detected read-only on Platform).
- **Decision:** reading 1, 2 or 3 (decision-commerciale-962-h52), and what happens to the open invoices.

**B9 — Public help-centre claims**
- **At stake:** "FIMO tracking" and "built for road transport" are not delivered.
- **Recommendation:** soften the wording now, or confirm B1.

Not in this request (backlog, no decision asked today): leave closing under the 1 June period (needs a validated carry-over rule), export to payroll software (partner access), Discipline offer, contract templates per function, Fleet/Tracking/Analytics.

## Stays reserved to you, unchanged
- Regulatory decisions: validating rules and values, TRM, DPAE, RTT, `REGULATORY_AUTO_APPLY`.
- D-P4-5 (legal retention) and D-P4-6 (locked datasets).
- The commercial opening.
