# v2 / 13 — Intelligent Company onboarding : implementation plan (ADR-917, plan only)

Builds on ADR-915 (configuration resolver, discovery) and ADR-916 (official feeds, extraction, validation pipeline,
company changes). No new legal engine, no new rule store. Clones only until a distinct GO.

## 1. Target journey

| Step | What the client does | What Leezr does (existing piece) |
|---|---|---|
| 1 Votre activité | picks an activity in plain words | lists `signup_available` JobDomains (today's step 1) |
| 2 Votre entreprise | types its SIRET (or fills manually) | official directory lookup : name, address, activity code, legal form, declared conventions (`CompanyRegistry::declared`, server-side, throttled, cached) |
| 3 Votre convention | confirms in one click, or picks among the candidates | `ConventionDiscovery::forCompany` on the prospective company : declared → activity share → JobDomain ; plain explanation ; none → « règles du pays » ; several declared → company default now, establishments in « Démarrage » |
| 3b (only if needed) Votre activité principale | answers one question | asked only when the confirmed convention has VALIDATED wage tables for several sub-sectors (annex labels of ADR-916) |
| 4 Ce que Leezr a préparé | reviews, ticks optional paid modules | `CompanyConfigurationResolver::resolve` preview : modules (included vs paid, paid unticked), fields, documents, contracts, functions, planning / time, leave ; « en vérification » items listed, never computed |
| 5 Votre compte | creates the account | existing |
| → Accueil | lands on a usable Home | « Démarrage » card with the remaining actions only + existing decisions widget |

Plan and add-ons steps merge into step 4 ; signup goes from 6 steps to 5 screens, 4 when the sub-sector is not asked.

## 2. Work items

| # | Item | Reuses | New |
|---|---|---|---|
| O1 | Company lookup at signup | `CompanyRegistry`, `CdtnAgreementDirectory`, `ConventionCatalogue::ensure` | public endpoint `POST /register/lookup` (SIRET only, throttle, 24 h cache, no write) ; manual fallback |
| O2 | Convention step | `ConventionDiscovery` (prospective, unsaved company), explanations (lang) | step component (Vuexy stock : radio cards) ; « je ne sais pas » = country rules + Home decision |
| O3 | Sub-sector | ADR-916 annex labels of validated `salary_minimum.*` rules | `companies.convention_scope` (+ per establishment) — **migration, clone first** ; resolver filters wage / classification provisions by scope ; unknown scope ⇒ minima shown « à préciser », never applied |
| O4 | Preview + offer | `CompanyConfigurationResolver`, `VersionedCompanyInitializer::classifyModules`, existing plan / add-on pricing | step component ; paid modules unticked, activated only if ticked and billed (existing checkout) |
| O5 | Applying the confirmed convention at creation | creation engine (ADR-834) → `VersionedCompanyInitializer`, `confirmConvention` (audited), `PresetApplication` | `ConventionPresetApplier` (one transaction, idempotent, recorded) : functions from the validated classification of the scope (job roles + coefficient), leave types from validated leave provisions, Platform contract templates conditioned by convention, conditional preset families (ADR-915) ; working-time / rest / overtime need NO write (dated engine reads them) ; unvalidated items are not applied |
| O6 | Home « Démarrage » | Home onboarding card, `DecisionProvider`, ADR-916 Convention tab | items : conventions of other establishments, sub-sector if unknown, first people / contracts, invitations, provisions « en vérification » (information, no action) ; disappears when empty |
| O7 | Platform supervision | `RuleLegalReviewService::conventions` (already returns excerpts), `conventions:feed` steps, sync runs, changes / impacts | page « Conventions » in Platform referentials : catalogue + evidence, coverage of validated provisions per family, review queue with excerpt / confidence, runs, impacts per company ; « run » buttons dispatch an isolated job (never the global scheduler) ; permissions : existing `review_market_rules_legal` / `manage_markets` |
| O8 | Existing companies | ADR-916 Convention tab and impacts | « Aligner sur ma convention » = O5 in suggestion mode : each item proposed, applied only on acceptance ; nothing automatic |

## 3. Rules that make it honest

- **Unvalidated provision** : listed « en vérification », never applied, never used in a calculation ; the national rule applies, flagged ; a pending new version keeps the validated one (ADR-916).
- **Uncertain sub-sector** : one question, or « à préciser » on the Home ; until answered, sub-sector minima and classifications are shown as options, not applied.
- **Minimum wages** : displayed as reference amounts with date and source, never turned into a pay rate or a payroll line in this chantier (payroll consumption = later, own GO).
- **Paid modules** : never activated without an explicit tick and the existing billing flow.
- **Existing data** : creation-only writes ; existing companies only through accepted suggestions ; every write audited.
- **Vocabulary** : no Market / JobDomain / Preset / IDCC-as-jargon on Company screens (invariant test extended to the new steps).

## 4. Acceptance

- Logistics company with a real SIRET (clone) : 5 screens or fewer, 1 click to confirm a single declared convention, Home shows only remaining actions.
- Same input → same preview at signup and in Platform creation (parity test).
- Several declared conventions → no pre-selection ; establishments handled on the Home.
- Convention without validated provisions → nothing applied, items « en vérification », no computed amount.
- Paid module not ticked → not active, no invoice line.
- Existing company : running the applier in suggestion mode writes nothing until acceptance.
- PHPUnit full, JS, build, E2E signup journey (desktop + phone) on a fresh clone ; captures before / after.

## 5. Order and dependencies

O1 → O2 → O4 → O5 → O6 (journey usable end to end) ; O3 in parallel (migration on clone) ; O7 independent ; O8 last.
Production prerequisites (separate GO) : migrations 000013/000014 (+ O3), outbound calls to the official APIs from DEV/PROD, KALI archive location, the 7 logistics activity codes, legal reviewer designation.
