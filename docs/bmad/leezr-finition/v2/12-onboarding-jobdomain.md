# v2 / 12 — Priority workstream: Company onboarding driven by the activity and the applicable referentials

> **Superseded by ADR-915 (2026-11-27)** : the central requirement is now the convention-driven configuration engine
> (discovery → synchronisation → validation / versions → company choice → preset resolution → change tracking). The
> signup items O-6…O-10 below remain the target of the later signup assistant ; O-2 / O-4 are delivered by ADR-915.

> Requested 2026-11-27 (ADR-914.4). Plan only, no development. Principle:
> **activity + country / territory + company facts → business configuration proposed automatically.**
> Product rule: **one JobDomain per Company**; its people may hold several functions (job roles), never several JobDomains.

## 1. What exists today (verified in the code, not re-audited)

| Building block | State |
|---|---|
| JobDomain | `default_modules`, `recommended_modules`, `default_fields`, `default_documents`, `default_roles`, `workforce_presets`, `convention_refs` (per market), `terminology`; versioned presets (ADR-793) and `VersionedCompanyInitializer`; Platform page with 4 tabs (Général, Modules, Champs, Démarrage) |
| Country variation | `JobdomainMarketOverlay` per **market** only (override / remove modules, fields, documents, roles) — no territory level |
| Territory | Market subdivisions exist for **holidays** (`PublicHolidays`, `scope` = subdivision) and **establishments** (`subdivision_key`) — not used by the configuration |
| Dependencies | single resolution (ADR-821), `with_dependency` activation reasons |
| Conventions | `ConventionCollective` (idcc, market); the company **confirms** its convention in the Workforce assistant (`WorkingTimeSetupService::confirmConvention`) — never deduced (ADR-799); rules count only once validated by the legal reviewer |
| Company facts | `naf_code` stored; no lookup of the company register at signup; no NAF ↔ convention mapping |
| Signup | 6 steps: Activité → Offre → Modules complémentaires → Entreprise (JobDomain fields, SIRET) → Compte → Récapitulatif; then the setup is spread over the Home onboarding, the Workforce assistant (convention, working time) and the per-module assistants (absences, documents, signature) |
| Parity | `CreationParity`: Platform creation and public signup share one engine (ADR-834/835) |

## 2. Target architecture

```
                 Platform (configuration, by JobDomain)                         Company (no technical term)
JobDomain ── modules + deps ── fields ── documents ── functions ── presets       « Votre activité »
   │  └─ convention candidates (per market, with discriminating criteria)              │
   ├─ Market overlay  (country)            ┐                                         facts: SIRET → name,
   └─ Territory overlay (subdivision) NEW  ┘  shared referentials, linked not copied:   address, NAF, size,
                                              conventions, holidays, document types,   territory
                                              field catalogue, legal rules
                                                     │
                     CompanyConfigurationProposal (pure read)  ◄─────────────────────────┘
                     = resolve(jobdomain, market, territory, facts)
                       → modules (+ deps, reasons) · fields · documents · functions · presets (pinned versions)
                       → conventions: {none | proposed | to ask | several} + rules status (validated / not validated)
                       → questions still needed (only those that change the result)
                                                     │
                     apply = existing initializer (versioned, idempotent, audited) — once, on explicit acceptance
```

Rules:
- **One resolver, read-only**, reused by the signup, the Platform creation, the Platform JobDomain preview and the « what would change » report for existing companies. It composes the existing resolvers (presets, overlays, dependencies); it does not replace them.
- **Territory = data**: an optional overlay level keyed `market + subdivision`, same shape as the market overlay. No `if ('FR')`, no territory code in Company texts.
- **Shared referentials stay single**: conventions, holidays, document types, field catalogue live once (Markets / referentials); the JobDomain *links* to them. Platform pages that only repeat a JobDomain setting are folded into the JobDomain page (inventory in O-1).
- **Platform JobDomain page**: Général · Modules · Champs & documents · Fonctions · Réglementation (conventions per country / territory, criteria, validation status) · Démarrage (preview of the proposal for a sample company). Country / territory chosen by the existing overlay selector.
- **Company vocabulary**: « activité », « votre convention collective », « règles du pays », « modèle » — never Market, JobDomain, Preset, overlay, idcc as a label (invariant test from phase A extended to signup and onboarding).

## 3. Conventions and regulation — resolution without arbitrary choice

| Situation (after facts) | What Leezr does | Company sees |
|---|---|---|
| No candidate for the activity in this country | national rules only | « Aucune convention proposée pour votre activité — règles du pays appliquées. Vous pourrez en indiquer une. » |
| One candidate, matching NAF / criteria | **pre-selected, not confirmed** | one confirmation: « Convention X — c'est bien la vôtre ? » Oui / Une autre / Aucune |
| Several candidates | ask **one** plain question built from the discriminating criteria (e.g. « transport de marchandises ou de voyageurs ? »); « je ne sais pas » allowed | if unanswered: country rules + a decision « convention à confirmer » in the Home widget (same family as FA-32) |
| Company-specific convention (outside candidates) | searchable list of the market's conventions | confirmed by the user, audited |
| Candidate rules not validated by the legal reviewer | applied **only** where the engine already allows it; flagged | « Règle non validée » badge where the rule is shown, never silent |

Never: confirm on the user's behalf, pick the first candidate, deduce from the JobDomain alone (ADR-799 stays).

## 4. Signup — before / after

| Before (6 steps + scattered setup) | After (4 short steps + one start checklist) |
|---|---|
| 1 Activité | **1 Votre activité** — plain names, examples; the country comes from the browser / choice |
| 2 Offre | **2 Votre entreprise** — SIRET → name, address, NAF, legal form, territory pre-filled when the register lookup is available; otherwise minimal fields; JobDomain-specific fields only when required at creation |
| 3 Modules complémentaires | **3 Votre compte** |
| 4 Entreprise | **4 Ce que Leezr a préparé** — modules (with why), documents, functions, convention (§ 3), offer **recommended and pre-selected** (plan + add-ons merged in one choice), the 0–3 questions still needed; « Commencer » |
| 5 Compte · 6 Récapitulatif | — |
| then: Home onboarding + Workforce assistant (convention, working time) + per-module assistants | **Démarrage** on the Home: only the remaining required items (convention to confirm if open, working time if a module needs it, first people); everything else stays in Réglages, by permission |

## 5. Automatic pre-selections

| Item | Source | Overridable by the Company |
|---|---|---|
| Modules + dependencies | JobDomain defaults + recommended, market / territory overlays, existing dependency rules | yes, later in Réglages › Fonctionnalités (permission `modules.manage`) |
| Fields, documents, forms | JobDomain + overlays (versioned presets, pinned) | yes, in Organisation |
| Functions (job roles) | JobDomain `default_roles`; several functions per person allowed | yes |
| Convention | § 3 | always confirmed by the user |
| Holidays, time zone | market + territory of the main establishment | yes, per establishment |
| Working-time defaults | convention (if confirmed and validated) else country rules | yes, in the assistant |
| Offer | modules proposed → recommended plan | yes, before paying |

## 6. Exceptions

- **Existing companies**: no automatic overwrite. The resolver produces a **difference report** (« ce que votre activité propose et que vous n'avez pas ») offered as suggestions; applying is explicit, per item, audited, reversible where the initializer allows. Dry run on clones before any real base.
- **Multi-territory companies**: the territory follows each establishment (holidays, rules); the company-level proposal uses the main establishment.
- **No register lookup / foreign company**: manual facts; nothing blocks signup.
- **Activity not offered at signup** (`signup_available` false): Platform creation only.
- **JobDomain change after creation**: not in this workstream (one JobDomain per company; changing it is a Platform operation with its own impact report).
- **Unvalidated legal content**: shown as such, never presented as compliant.

## 7. Work items and placement in the plan

| # | Work | Phase | Depends on |
|---|---|---|---|
| O-1 | Inventory of Platform pages that duplicate a JobDomain setting; fold them into the JobDomain page (no loss of function) | A (complement) | — |
| O-2 | `CompanyConfigurationProposal` read-only resolver composing presets, overlays, dependencies; parity test signup = Platform creation | A (complement) | — |
| O-3 | Territory overlay level (data model + Platform selector) — **migration, separate GO** | A (complement) | GO migration |
| O-4 | Convention candidates with discriminating criteria (NAF, question) and validation status, data with source | A (complement) data model / B content | legal reviewer data (phase G for validation) |
| O-5 | Company vocabulary invariant extended to signup, onboarding, e-mails | A (complement) | phase A invariant |
| O-6 | Signup in 4 steps + « Ce que Leezr a préparé » + merged offer | B | O-2, O-4 |
| O-7 | « Démarrage » checklist on the Home; « convention à confirmer » decision family | B | O-2, phase A widget |
| O-8 | Difference report for existing companies, explicit per-item application | B | O-2; clones only until GO |
| O-9 | Company register lookup (SIRET → facts) | E (external integration) — signup works without it | phase 0 secrets policy |
| O-10 | Platform JobDomain page restructured (Fonctions, Réglementation, Démarrage preview) | B | O-1, O-3, O-4 |

## 8. Acceptance criteria

- Signup ≤ 4 steps; ≤ 3 business questions beyond the account and the company identity; measured with the existing funnel (ADR-849) before / after.
- 0 Market / JobDomain / Preset / technical code visible on signup, onboarding, Company pages and e-mails (automated crawl).
- Convention: never confirmed without a user action (test); several candidates → one question or an open decision, never a silent pick; unvalidated rules flagged wherever displayed.
- Same input → same proposal from signup, Platform creation and Platform preview (parity test).
- Existing companies: running the resolver writes nothing (test on a clone: 0 row changed); each applied suggestion is audited and listed.
- Dependencies activated only by the existing rules, with their reason visible.
- One JobDomain per company enforced; several functions per person preserved.
- A new company reaches a usable Home with its modules, documents and functions in place, without visiting any settings page.

## 9. Decisions to take before O-3 / O-6

- **DP-ONB-1** — territory level: overlay per subdivision (recommended) or only via establishments?
- **DP-ONB-2** — offer step: merged with the proposal (recommended) or kept separate?
- **DP-ONB-3** — register lookup provider and data policy (phase E).
- **DP-ONB-4** — existing companies: suggestions shown to the owner (recommended) or applied by Platform on request only?
