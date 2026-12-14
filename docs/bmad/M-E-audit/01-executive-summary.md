# M-E audit: executive summary for the owner

**Date:** 2026-12-14.

**What this is:** a read-only audit of the whole product, covering the Platform, Company and Employee scopes.
- It read the code and ran real journeys in a browser.
- It used a test copy of the database that holds fictitious companies only.
- Nothing was redesigned. No data was migrated, and no price or access right was changed.
- The only exceptions are the three critical defects below. Each was fixed on its own, with ChatGPT's GO.

**Where the detail is:**
- `11-findings-register.md`: every finding, numbered R-001 to R-171, and every owner decision, numbered OD-01 to
  OD-30.
- `12-mf-roadmap.md`: the proposed next phase, M-F.

## 1. Diagnosis: why parts of Leezr feel like a « gas factory »

The engines underneath are mostly sound. The complexity comes from how features were **added**, not from what they
compute. There are five root causes.

1. **Every module adds its own screens, settings and counters, and nothing merges them.** There is no « one fact,
   one place » rule.
   - The same question, « what must this person provide? », is configured in **up to five places**, through several
     engines (R-026).
   - The owner's home page shows **21 cards**, and some of them repeat the same number twice (R-117).
2. **Old and new mechanisms live side by side, and the switch between them is shown to customers.**
   - Requirements can be attached to access roles (old) or to positions (new). The owner is asked to choose
     « Mode de calcul des exigences : rôle / poste » (R-027).
   - Time counting has a « c4 / legacy » switch (R-106).
   - There are two confirmation-dialog systems (R-118). Dates are formatted by 117 separate calls instead of one
     helper (R-041).
3. **The product was built for one trade (road transport), and the generic code still carries it.**
   - Only « logistique » is fully defined.
   - A trade created from the Platform starts with **0 roles, 0 documents and no legal identity fields** (R-022,
     R-023).
   - Population and activity lists are transport-only (R-019, R-021).
4. **The sales and help channels were written before the product's honesty rules, and never realigned.**
   - The help centre promised GDPR deletion that does not exist (R-003, now fixed).
   - It still sells withdrawn Workflows (R-009) and a vehicle and map feature set that Shipments does not have
     (R-010).
   - Corrections to the help content never reached the live database (R-052).
5. **No shared vocabulary.** The word « Rôle » names three different things: a software access, a job position, and
   « Rôle dans Leezr » (R-024). The same person is called Personne, Collaborateur, Employé, Salarié or Membre
   depending on the screen (R-074).

A sixth, practical cause is that **the tests check the engines but not that pages display**. The Planning page was
blank for every user for a day, and no test saw it (R-002).

## 2. What is solid

- **The separation of access and work is right.** Access rights stay apart from the job and the contract, and a
  change of position never changes access. This is tested (`05` §0).
- **Navigation has a single source:** one menu engine fed by module declarations, with no hard-coded menus (`02` §1.1).
- **The money paths are safe.** The activation engine refuses modules that are not for sale, and no money was taken
  without being shown (`08a`).
- **Access holds:**
  - zero « access denied » pages on the links shown to 7 company profiles;
  - no data from another company seen;
  - the server refuses HR fields an employee must not edit (`08c`).
- **Most of the product works today:** 63 features are operational, 22 wait on a named prerequisite, and 26 are not
  sellable (`10` §1).
- **The in-app messages are honest** about what is not yet validated (`10` §3).
- **Display basics are right:** no horizontal scrolling on mobile, and money is always formatted correctly (`09`).

## 3. Critical defects found and fixed during the audit (P0)

| # | Defect | Fix | Status |
|---|---|---|---|
| R-001 | Driver qualifications (FIMO, FCO, driver card, ADR) hidden from logistics companies | `3ed337ae` | pushed to DEV |
| R-002 | Planning page blank for every user since commit `6d7e1c38` | `ce33f563`, plus a permanent test recipe `cf411447` | delivery to DEV in progress |
| R-003 | Public help promised GDPR deletion and deletion 90 days after termination, which Leezr does not do | `01da74f4` (15 passages, targeted content migration) | delivery to DEV in progress |

No security or privacy breach was found. The one candidate on overtime for part-time staff was checked and is not a
defect: the 35-hour threshold is correct in French law, so it was reclassified P2 (R-102).

## 4. Top 10 issues

| # | Issue | Why it matters | Ref. |
|---|---|---|---|
| 1 | Per-employee prices are shown but never billed. Some modules are shown « Inclus » but billed at renewal | The screen and the invoice disagree, in both directions | R-005, R-006 (your decision) |
| 2 | Signup offers « coming soon » modules with a price, adds them to the total, then silently drops them | A misleading first contact. No money is taken | R-004 |
| 3 | The landing page and help promise more than the product does: labour law « applied for you », services companies, electronic signature with no provider in production, Workflows, a live map | Commercial and legal credibility | R-008 to R-013 |
| 4 | An employee cannot save their own profile (not even a phone number) and cannot see their own hours | Self-service is blocked for every logistics employee | R-017, R-018 |
| 5 | « Rôle » means three things. Access roles and job positions are two lists with the same names and no link | The core company setup is confusing | R-024, R-025, R-026 |
| 6 | A trade other than logistics starts empty, has no legal identity fields, and gets transport-only choices | « Multi-trade » is not true yet | R-019 to R-023 |
| 7 | Some legal values can be changed freely or without the four-eyes check: law import, VAT with four sources, editable invoice numbering, weekly hours reference, paid-leave floor, minimum wage | Regulatory and financial risk | R-030 to R-037 |
| 8 | The collective agreement is three levels deep, and there is no guided setup | A new customer cannot set up alone | R-028, R-029 |
| 9 | Accessibility and French quality: contrast fails on 31 of 52 screens; fields have no names; seven duration formats; English labels such as « Driver » and « Made With ♥ By » | Credibility of a French B2B product | R-038 to R-042 |
| 10 | Overloaded screens: the pay run shows 35 identical « missing » rows before its own status; the convention screen repeats one legal paragraph 23 times | Users cannot see their next action | R-043, R-044 |

Not software, but blocking any sale:
- no terms or privacy acceptance at signup;
- no data deletion policy;
- no designated legal reviewer.

The legal reviewer keeps every « to validate » rule inert (R-014 to R-016).

## 5. Decisions only you can take

There are 30 decisions in total (`11` §2). These are the ones that unblock the most:

| Decision | Options | Unblocks |
|---|---|---|
| OD-01 « Historical right » of ADR-821: are modules that are active but billed acquired, temporary, or an anomaly? | 3 readings | The correct « Inclus » / « Souscrit » display and the renewal amounts |
| OD-02 Per-employee pricing | build seat billing; switch to a flat price; present as included | The pricing display and the help |
| OD-05 Commercial status of Referral, Incidents and Discipline | price; include; beta | Three built features become sellable |
| OD-06, OD-07, OD-08 | signature provider; data deletion policy; terms and privacy texts | Honest commercial texts |
| OD-09 | name a legal reviewer | Every « awaiting validation » feature |
| OD-11, OD-12 | the word shown to companies for the unified « Rôle »; one access profile per position or several | The roles unification and the menu vocabulary |
| OD-13 | apply only validated legal values, and route imports through four-eyes review | The regulatory settings guards |
| OD-17 | may operators with « view companies » see invoices and cards? | Platform access hygiene |

## 6. Proposed M-F sequence

| # | Lot | In one line | Effort | Waits for you? |
|---|---|---|---|---|
| 1 | MF-1 Test safety net | Detect blank pages and undefined variables, smoke-test critical pages, recipes for each profile | M | no |
| 2 | MF-2 Employee self-service | Profile save, « Mes heures », clear leave form, findable requests | M | no (one product choice) |
| 3 | MF-3 Commercial and documentary coherence | One sales authority; honest site, signup and prices. The help centre is rewritten last | M + M | yes, for final displays (OD-01, OD-02, OD-05…) |
| 4 | MF-4 Universality | Trades declared as data; a Platform-created trade gets a real start | L | no |
| 5 | MF-5 Roles unification | One « Rôle » (work + access + qualifications). Dry run first; no data change without your GO | L | yes (OD-11, OD-12, and a GO per writing phase) |
| 6 | MF-6 Navigation | One word per object; settings reachable where they are used; dead entries removed | M | partly (OD-11) |
| 7 | MF-7 Settings and setup assistant | A visible « Cadre légal », guided setup by trade, legal values protected | L | yes, for regulatory policies (OD-13) |
| 8 | MF-8 Design-system pass | Accessibility, French formats and labels, lighter screens | L | no |

Nothing goes to PROD. Each lot is released to DEV with ChatGPT's GO, after a green suite and a real recipe.

## 7. Coverage and limits

**What was covered:**
- **243** screens and tabs inventoried; **53** menu entries given a decision.
- **222** of the 243 loaded in a browser by an automatic sweep with five profiles (`13`): no blank page, no JavaScript
  error, no unexpected refusal.
- **48** screens examined in depth for design and accessibility, with 84 captures.
- Real journeys run for an employee (desktop and mobile), the owner, 5 partial-rights profiles and 3 Platform
  operators.
- About 468 settings mapped and 111 features classified.

**Not covered, or only partly:**
- **Platform journeys are partial:** no write, no support ticket, and the plans editor was not opened.
- Two profiles were only checked through links.
- « Justify an absence » could not be reproduced: detection is off on the test copy.
- The Planning journey was only re-checked as a rendered page after its fix.
- Live Cockpit was not exercised (frozen).
- Mobile was checked in a desktop browser, not on your iPhone.
- Nothing in PROD was read.
- Restaurant, salon, retail and services companies were analysed from the code, because none exists.

**Directive closure criteria** (`11` §3.3):
- Five are met: the roles target, the duplicates and settings maps, the incomplete features, a usable plan, and the
  coverage count.
- Three are partly met: every route classified, several trades covered, and the main journeys reproduced.
