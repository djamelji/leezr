# M-E — 09 · UX/UI and design-system audit (Axis 8)

> Read-only audit, browser recipe on the clone `leezr_recipe_md1` (`http://127.0.0.1:8983`, server clock frozen at
> 2027-01-20T06:00:00Z, browser clock aligned with `page.clock.install`). Code read at `03f1ffc9` (2026-12-14).
> No application code, style, configuration or data was changed. The only writes in the clone are listed in §1.4.
> Surface ids are those of `02-surface-inventory.md`. Journeys are **not** redone: findings already recorded in
> `08c-journeys.md` (J-xx) are referenced, not repeated.
> Labels: **Fact** = measured in the browser or read in code (path given). **Hyp** = inference to confirm.
> Category: **Design** = can be fixed in the presentation layer (component, wording, layout).
> **Architecture** = the cause is in the information architecture, the data model or the permission model; a visual
> fix alone would not hold.

---

## TOP 10

| # | Id | Priority | One line |
|---|---|---|---|
| 1 | UX-01 | P1 | Closed drawers stay in the keyboard Tab order: on Absences, Tab walks to two « Fermer » buttons and form fields off-screen (x = 1465–1802 px on a 1440 px viewport). |
| 2 | UX-02 | P1 | Filters and checkboxes have no accessible name: all 6 People filters are announced « Ouvrir »; axe `label` fails on 6 surfaces (44 checkboxes on a jobdomain tab). |
| 3 | UX-03 | P1 | Colour contrast fails on 31 of 52 surfaces (tonal buttons, table headers, captions, nav section titles); 80 nodes on People; worse in dark mode. |
| 4 | UX-05 | P1 | English and raw identifiers leak into the French UI: role names Driver / Dispatcher, « Company Settings », « Refund », « past_due », « Select Sexe », « active », and the footer « Made With ♥ By ». |
| 5 | UX-04 | P1 | Durations are shown in 7 formats (« 35.00 h », « 154h00 », « 0 h 00 », « 07:01 »…) and dates in 5 (« 01/01/2026 », « 01 avr. 2026 », « 2026-10-31 »…); 117 raw `toLocaleDateString` calls bypass the shared helper. |
| 6 | UX-06 | P1 | Pay-run detail: 1,219 words and 84 buttons; 35 identical « Manquant » rows come before the KPIs, the stepper and the payroll lines; « incomplete » is said 3 times. |
| 7 | UX-07 | P1 | The owner's Convention tab (1,154 words) repeats a 3-line legal-state paragraph 23 times, shows LEGIARTI ids, and claims « Confirmé le 18/11/2026 » next to an empty convention select. |
| 8 | UX-09 | P2 | One concept, several names: Personne / Collaborateur / Employé / Salarié / Membre; Métier / Domaine d'activité / Profil sectoriel; Fonctionnalités / Modules. |
| 9 | UX-10 | P2 | Two confirm-dialog systems: the legacy one (15 files) uses generic « Confirmer », then opens a second modal (« Action confirmée ») before the server has answered. |
| 10 | UX-15 | P2 | Dark mode is a company permission (`theme.manage`): managers and employees have no theme switch, and forcing the theme triggers `PUT /api/theme-preference 403` plus a red toast. |

Counts: **48 distinct surfaces** audited (52 surface × profile pairs), **84 captures** (52 desktop 1440, 20 mobile
390, 12 dark mode). **24 findings: P0 0 · P1 7 · P2 12 · P3 5.**

> **Status change versus 08c.** J-01 (blank Planning, P0) is **not reproduced** on this build: `CO-WF-PLANNING`
> renders for the owner with no page error (capture `me3-CO-WF-PLANNING-desktop.jpg`). Its UX is covered in UX-21.

---

## 1. Method

### 1.1 Tooling (Fact)

| Spec | What it does |
|---|---|
| `tests/e2e/me3-ux-surfaces.spec.js` | For each surface it takes a full-page JPEG and runs `@axe-core/playwright` 4.14 (tags `wcag2a` and `wcag2aa`). It counts top-level and nested `.v-card`, buttons, tabs, `.v-input` fields, chips, alerts, table rows, pagination and words. It runs basic checks (buttons without a name, inputs without a label, images without alt) and measures overflow (`scrollWidth − innerWidth`, plus any element whose right edge passes the viewport). It scans the visible text for raw keys, snake_case or ENUM values, English words, and date, money and duration formats. Parts: `ME3_PART=owner, ownerdark, salarie, manager, platform`. |
| `tests/e2e/me3-ux-interactions.spec.js` | Keyboard Tab order (40 presses) on `/login`, `CO-PEOPLE` and `CO-WF-LEAVE-requests`, with a check for a visible focus indicator. Empty search state. Add-person validation. A success toast. Destructive confirmations: opened, read, then **cancelled** (never confirmed). |

- Profiles: owner, manager, consultation, salarie (employee), and platform `admin@leezr.com`.
- Locale `fr-FR`, timezone Europe/Paris.
- Dark mode is set through the same store the navbar switch writes (`configStore.theme`), then set back to light.
- Raw results (JSON per profile and every screenshot) are in
  `/private/tmp/claude-501/s/330569825461/scratchpad/me3/ux/`.
- 38 curated captures are in `docs/bmad/M-E-audit/captures/me3-*.jpg`.

### 1.2 References

- Modern Web Guidance (web.dev, Baseline): WCAG 2.2 AA contrast (4.5:1 for text), visible focus (2.4.7), name, role
  and value (4.1.2), labels (1.3.1, 3.3.2), focus order (2.4.3), responsive layout without horizontal scroll (1.4.10),
  forms (explicit labels, inline errors, no submit button disabled without an explanation), semantic headings
  (one `h1` per view).
- Repo conventions:
  - `resources/js/components/app/AppPageHeader.vue` (eyebrow, back link, `h1`, description, actions);
  - `AppEmptyState.vue`, `AppDialog.vue`, `components/AppConfirmDialog.vue`;
  - `composables/useAppToast.js`;
  - `utils/datetime.js` (`formatDateTime` and `displayLocale`, ADR-823), `utils/money.js` and `composables/useMarketFormatting.js`;
  - the Vuexy `@core` layer.
- French conventions checked: « 20 janv. 2027 », « 34,80 € » (comma decimal, narrow no-break space), « 7 h 30 ».

### 1.3 Limits

- axe-core gives a lower bound. Contrast on gradients and images is not computed.
- Mobile checks were done at 390×844 in desktop Chrome, not on the owner's iPhone. The memory rule « validate on the
  owner's real device » still applies before any release.
- Dark mode was checked on 12 captures only.
- The keyboard walk is a heuristic: « ring » means a computed outline or box-shadow on the focused element. Vuetify's
  overlay opacity is reported separately.
- Clone data (E2E names, `[RECETTE]` companies, a « Dimanche » week start) are not counted as product defects
  unless the presentation is at fault.

### 1.4 Writes in the clone (disposable, through the UI)

- `PUT` of the HR « Général » settings with an **unchanged** value, to observe the success toast.
- `PUT /api/theme-preference` for the owner: dark, then back to light.
- For salarie: 3 × `403` (no write).
- Nothing was confirmed in any destructive dialog.

---

## 2. Per-surface table

Counts are for desktop 1440, light mode, inside the page content (navbar and sidebar excluded):

- **Cards** = top-level `.v-card`;
- **Btn** = visible buttons and links styled as buttons;
- **Tabs** = visible tabs, sub-tab bars included;
- **Fields** = `.v-input`;
- **Words** = visible words.

The axe column lists violations **other than** `aria-tooltip-name`, which fails on every page (see UX-16), with
their node counts.

Captures without a path are in the scratchpad folder under the name `<id>-<viewport>[-dark].jpg`.

| Surface id | Viewports | Capture (docs/bmad/M-E-audit/captures/) | Cards | Btn | Tabs | Fields | Chips | Words | axe (nodes) | Main issues (finding) |
|---|---|---|---|---|---|---|---|---|---|---|
| EM-HOME (owner) | D, D-dark, M | me3-EM-HOME-owner-desktop.jpg | **21** | 17 | 0 | 0 | 8 | 424 | contrast 1 | Overload; repeated counts; holes in the grid; « Driving License » (UX-08, UX-05) |
| CO-PEOPLE | D, D-dark, M | me3-CO-PEOPLE-desktop.jpg, -mobile, -desktop-dark | 1 | **81** | 0 | 9 | 28 | 559 | progressbar-name 20, contrast 80 | No `h1`; 5 KPI cards plus 4 chips plus 7 filters before row 1; every row red; dates « 01/01/2026 »; filters named « Ouvrir » (UX-12, UX-02, UX-04, UX-11) |
| CO-PEOPLE (manager) | D | me3-CO-PEOPLE-manager-desktop.jpg | 1 | 6 | 0 | 2 | 4 | 45 | – | « 0 personnes · Aucun collaborateur. » with no word about the team scope (UX-13) |
| CO-PEOPLE (consultation) | D | – | 1 | 6 | 0 | 2 | 4 | 45 | – | Same as manager (UX-13) |
| CO-PERSON-overview | D, D-dark, M | me3-CO-PERSON-overview-desktop.jpg | 2 (7 nested) | 22 | 5 | 3 | 10 | 268 | contrast 3 | « 35.00 h », « 06:00 – 06:00 », « Invitation envoyée » next to « Actif » (UX-04) |
| CO-PERSON-profile | D | – | 2 | 17 | 5 | 33 | 2 | 348 | contrast 2 | 33 fields on one tab (UX-19) |
| CO-PERSON-documents | D | me3-CO-PERSON-documents-desktop.jpg | 2 (7) | 25 | 5 | 5 | 23 | 497 | contrast 16 | « 35.00h » versus « 35 h »; 5 file inputs without a label (UX-04, UX-02) |
| CO-PERSON-time | D | – | 2 | 20 | 5 | 4 | 8 | 200 | – | « 07:00 » versus « 0 min » |
| CO-WF-PLANNING | D | me3-CO-WF-PLANNING-desktop.jpg | 1 | **368** | 0 | 37 | 44 | 973 | conditional-attr 3, contrast 22 | Metrics contradict; « 17 Janv. »; week starts on Sunday (UX-21) |
| CO-WF-LEAVE-requests | D, M | me3-CO-WF-LEAVE-requests-desktop.jpg | 2 | 15 | 4 | 3 | 0 | 87 | – | Empty list beside « 6 Approuvées »; off-screen drawer in the Tab order (UX-13, UX-01) |
| CO-WF-LEAVE-calendar | D, D-dark | me3-CO-WF-LEAVE-calendar-desktop-dark.jpg | 1 | 17 | 4 | 4 | 3 | 121 | contrast 2, role-img-alt 2 | FullCalendar arrows with no alt |
| CO-WF-LEAVE-balances | D | – | 2 | 7 | 4 | 3 | 0 | 169 | contrast 1 | – |
| CO-WF-PAYROLL-periods | D, M | me3-CO-WF-PAYROLL-periods-desktop-loading.jpg | 2 | 13 | 3 | 6 | 6 | 103 | – | Full-screen loader (UX-23); statuses: see J-14 |
| CO-WF-PAYRUN | D | me3-CO-WF-PAYRUN-desktop.jpg | 7 | 84 | 0 | 1 | 47 | **1,219** | contrast 13 | Order and overload; « 154h00 » (UX-06, UX-04) |
| CO-WF-TIME-cockpit | D | me3-CO-WF-TIME-cockpit-desktop.jpg | 3 | 20 | 3 | 12 | 8 | 187 | – | – |
| CO-WF-REQUESTS | D | – | 1 | 14 | 0 | 0 | 17 | 286 | – | « 40 h 00 » (a 4th duration format) |
| CO-WF-CONTRACTS | D | – | 1 | 10 | 0 | 2 | 26 | 412 | – | Search without a label |
| CO-WF-ORG-roles | D | – | 1 | 32 | 4 | 12 | 21 | 123 | tooltip 16 | – |
| CO-DOCS-todo | D, M | – | 3 | 19 | 4 | 5 | 3 | 116 | **label 2** | Checkboxes without a label |
| CO-DOCS-people | D | me3-CO-DOCS-people-desktop.jpg | 2 | 56 | 4 | 9 | 16 | 237 | **label 2** | Driver / Dispatcher (UX-05) |
| CO-SETTINGS | D, D-dark, M | me3-CO-SETTINGS-desktop.jpg | 7 | 1 | 0 | 1 | 7 | 272 | **required-children 6**, contrast 4 | Good hub; `v-list` without `listitem` children; the eyebrow repeats the title (UX-11) |
| CO-WF-SETTINGS-general | D | me3-CO-WF-SETTINGS-general-desktop.jpg | 1 (4) | 7 | 5 | 1 | 0 | 101 | – | Cards repeat the tabs; doubled toast (UX-18, UX-14) |
| CO-WF-SETTINGS-convention | D | me3-CO-WF-SETTINGS-convention-desktop.jpg | 1 | 21 | 5 | 2 | 51 | **1,154** | contrast 23 | Repetition; LEGIARTI ids; contradiction (UX-07) |
| CO-MODULES | D, M | me3-CO-MODULES-desktop.jpg | 9 | 21 | 0 | 1 | 18 | 243 | contrast 4, **label 1** | 3 actions per card; « Fonctionnalités » versus « module » (UX-25, UX-09) |
| CO-BILLING-plan | D, D-dark, M | me3-CO-BILLING-plan-desktop.jpg | 3 | 7 | 4 | 0 | 2 | 134 | progressbar-name 1 | « Profil sectoriel » (UX-09); broken sentence: see J-17 |
| CO-BILLING-invoices | D | – | 2 | 15 | 4 | 1 | 9 | 253 | contrast 1 | Money formatted correctly (« 464,82 € ») |
| CO-ROLES | D | me3-CO-ROLES-desktop.jpg | 1 (5) | 2 | 2 | 2 | 46 | 190 | contrast 5 | Driver, Operations Manager, « Salarie », « Manager equipe » (UX-05) |
| EM-HOME (employee) | D, M, M-dark | me3-EM-HOME-mobile.jpg | 7 | 2 | 0 | 0 | 3 | 105 | – | « Bonjour, Leezr Logistics » (J-08) |
| EM-HOME (manager) | D | – | 3 | 10 | 0 | 0 | 2 | 125 | – | – |
| EM-HOME (consultation) | D | – | 1 | 6 | 0 | 0 | 2 | 67 | – | – |
| EM-MYSPACE-today | D, M, M-dark | me3-EM-MYSPACE-today-mobile-dark.jpg | 4 | 13 | 4 | 1 | 0 | 169 | – (dark: contrast 7) | Red 403 toast after a theme change (UX-15) |
| EM-MYSPACE-absences | D, M, M-dark | – | 1 | 5 | 4 | 0 | 0 | 73 | – (dark: contrast 7) | – |
| EM-MYSPACE-documents | D, M | me3-EM-MYSPACE-documents-mobile.jpg | 1 | 17 | **8** (2 bars) | 0 | 11 | 141 | – | Two nested tab bars on mobile; sub-tabs need a horizontal scroll (UX-17) |
| EM-MYSPACE-payslips | D, M | – | 1 | 8 | 8 | 0 | 0 | 36 | – | – |
| EM-MYSPACE-overview | D, M | – | 2 | 4 | 4 | 0 | 0 | 59 | – | – |
| EM-ACCOUNT-account | D, M | me3-EM-ACCOUNT-account-desktop.jpg | 1 | 6 | 3 | **31** | 0 | 377 | contrast 1 | No `h1`; « John » and « Doe » as placeholders; « Select Sexe »; « active »; ISO date (UX-05, UX-19, UX-11) |
| PL-DASH-overview | D, D-dark, M | me3-PL-DASH-overview-desktop.jpg | **18** | 36 | 3 | 0 | 5 | 505 | allowed-attr 1, contrast 5 | MRR shown twice; English module and event names (UX-08, UX-05) |
| PL-COMPANIES | D, M | me3-PL-COMPANIES-desktop.jpg | 1 | 37 | 2 | 5 | 35 | 196 | **label 11**, contrast 6, tooltip 26 | Filters without a label (UX-02) |
| PL-COMPANY-overview | D, D-dark, M | me3-PL-COMPANY-overview-desktop.jpg | 5 | 12 | **8** | 0 | 18 | 168 | contrast 10 | Status repeated 3×; ISO date « 2026-10-31 »; last tab clipped (UX-22) |
| PL-COMPANY-billing | D | me3-PL-COMPANY-billing-desktop.jpg | **14** | 33 | 8 | 3 | 29 | 571 | **contrast 42**, label 1 | Density (UX-22) |
| PL-COMPANY-modules | D | – | 2 | 9 | 8 | 5 | 37 | 371 | contrast 6 | « sans souscription »: see J-18 |
| PL-COMPANY-members | D | – | 5 | 11 | 8 | 2 | 34 | 296 | contrast 6 | Raw key `roles.user` visible (UX-05) |
| PL-CATALOG-modules | D, M | me3-PL-CATALOG-modules-desktop.jpg | 1 | 8 | **7** (3 levels) | 16 | 51 | 195 | **label 14**, contrast 5 | Nested tabs; wrong card title (UX-17) |
| PL-CATALOG-plans | D | – | 3 | 9 | 5 | 0 | 4 | 104 | contrast 5 | – |
| PL-PLAN | D | – | 4 (8) | 34 | 0 | 9 | 16 | 366 | contrast 21 | – |
| PL-MODULE-general | D | me3-PL-MODULE-general-desktop.jpg | 1 | 12 | 7 | 10 | 2 | 124 | contrast 5 | « Manifeste : Workforce Leave »; keys `workforce_leave`, `default_modules` (UX-05) |
| PL-CATALOG-jobdomains | D | – | 1 | 11 | 6 | 0 | 2 | 45 | contrast 5 | Tab « Domaines d'activité » under the group « Métiers » (UX-09) |
| PL-JOBDOMAIN-modules | D | – | 4 | 11 | 5 | 52 | 21 | 408 | **label 44**, contrast 8 | 44 checkboxes without a name; ISO dates (UX-02) |
| PL-JOBDOMAIN-rules | D | me3-PL-JOBDOMAIN-rules-desktop.jpg | 8 | 40 | 5 | 9 | **75** | 967 | required-children 2, contrast 25 | English field names; `kali_archive · succeeded`; duplicated fields; text clipped (UX-07, UX-05) |
| PL-BILLING-overview | D, D-dark | – | 3 (11) | 16 | 5 | 0 | 1 | 166 | contrast 9 | `h1` « Tableau de bord », the same as the platform dashboard (UX-11) |
| PL-ACCESS-roles | D | me3-PL-ACCESS-roles-desktop.jpg | **21** | 25 | 4 | 0 | 22 | 268 | contrast 16, image-alt 1, tooltip 25 | Role slugs `gov_mgr` and `support_only` shown; « Super Admin » (UX-05) |
| PL-SETTINGS-general | D | me3-PL-SETTINGS-general-desktop.jpg | 1 | 6 | 6 | 0 | 0 | 39 | contrast 5 | « Général » is both a group and a sub-tab (UX-17) |

Responsive: **0 of the 20 mobile captures overflows horizontally** (`scrollWidth − innerWidth = 0` everywhere). The
only elements past the edge are closed right drawers, which are positioned off-canvas on purpose.

---

## 3. Findings

### P1

**UX-01: Closed drawers and dialogs stay reachable with the keyboard (focus goes off-screen).** *Design (implementation).*
- **Fact.** On `/company/workforce/leave` (CO-WF-LEAVE-requests), after the page content, Tab presses 35 to 40 land
  on elements outside the 1440 px viewport:
  - `button "Fermer"` at x = 1802, twice;
  - `input[combobox]` at x = 1465;
  - `input "Date de début"` at x = 1465.

  These belong to the closed « Absence » drawer. Evidence: `IX-keyboard.json`; capture
  `me3-IX-kb-leave-after-tabs.jpg`.
- **Impact.** A keyboard or screen-reader user tabs into invisible controls and loses the visual focus (WCAG 2.4.3,
  2.4.7). The pattern comes from drawers kept mounted (`VNavigationDrawer temporary`, 43 files).
- **Hyp.** Other pages with kept-mounted drawers behave the same; the walk covered 3 pages.

**UX-02: Form controls without an accessible name.** *Design.*
- **Fact, filters.** On CO-PEOPLE the 6 filter selects all expose the name « Ouvrir », taken from the append-icon
  button, so a screen reader cannot tell Statut from Équipe or Poste. The label is only a placeholder.
- **Fact, axe `label` (critical):**
  - CO-DOCS-todo and CO-DOCS-people: 2 each (row checkboxes);
  - CO-MODULES: 1;
  - PL-COMPANIES: 11 (filters);
  - PL-CATALOG-modules: 14;
  - PL-JOBDOMAIN-modules: 44 checkboxes;
  - PL-COMPANY-billing: 1 switch.
- **Fact, other controls.**
  - The custom search fields (« Rechercher une personne… », « Rechercher un employé… », « Rechercher un réglage »…)
    have no label on 15 surfaces.
  - The login « show password » icon is announced « Action en fin ».
- **Reference.** web.dev forms guidance: every control needs a programmatic label; a placeholder is not a label.

**UX-03: Systemic colour-contrast failures.** *Design (theme tokens).*
- **Fact.** axe `color-contrast` (serious) fails on **31 of 52** desktop surfaces. Recurring targets:
  - `variant="tonal"` primary buttons (`data-test="home-clock-in"`, `onboarding-do-*`, `functions-add`,
    `amendment-new`, the module card « Configurer »);
  - `v-data-table` header labels (80 nodes on CO-PEOPLE);
  - `text-caption` and `text-disabled` captions (the pay-run history, the convention table: 23);
  - disabled chips in CO-ROLES;
  - platform sidebar section titles (`.nav-section-title`: COCKPIT, CLIENTS…) on every platform page.
- **Fact, dark mode.** Contrast is worse in dark mode:
  - EM-HOME owner: 1 → 5;
  - CO-PERSON-overview: 3 → 8;
  - CO-SETTINGS: 4 → 7;
  - EM-MYSPACE-today mobile: 0 → 7;
  - PL-BILLING-overview: 9 → 12.
- **Cause (Hyp).** The Vuexy tonal and caption opacities (`--v-medium-emphasis-opacity`, tonal 8–12 % backgrounds)
  are used as is with the Leezr primary colour. A token-level fix covers most nodes.

**UX-04: Date, duration and number formats are inconsistent and partly non-French.** *Design plus Architecture
(formatting is not centralised).*
- **Fact, durations** (7 forms seen):
  - « 35.00 h » (CO-PERSON-overview, Situation card);
  - « 35.00h » (CO-PERSON-documents);
  - « 35 h »;
  - « 154h00 » and « 0h00 » (CO-WF-PAYRUN, payroll lines);
  - « 40 h 00 » and « 0 h 00 » (CO-WF-REQUESTS);
  - « 07:01 » (time cockpit and pay-run history);
  - « 0 min ».

  The French convention is « 7 h 30 » / « 35 h ». The decimal point in « 35.00 » is wrong in French.
- **Fact, dates** (5 forms seen):
  - « 01/01/2026 » (People table, profile);
  - « 1 janv. 2026 » (person file, contracts);
  - « 01 avr. 2026 » with a leading zero (payroll);
  - « 1 janvier 2026 » (documents);
  - ISO « 2026-10-31 » (PL-COMPANY-overview, « fin de période 2026-10-31 »), « 2026-12-09 18:08 » (jobdomain) and
    « 2026-01-01 » in the employee's « Date d'embauche » field;
  - « 17 Janv. – 23 Janv. 2027 » with a capitalised month (Planning).
- **Positive fact.** Money is consistent and correct everywhere it was seen (« 34,80 € », « 1 722,16 € », with a
  narrow no-break space).
- **Fact, code.**
  - `utils/datetime.js` exists (ADR-823), but `resources/js` holds **117** `toLocaleDateString` and 57
    `toLocaleString` calls, plus 8 `toFixed(2)`.
  - `@core/utils/formatters.js:29,44` hard-codes `'en-US'`.

**UX-05: English labels, raw keys and enum values in the French interface.** *Design for strings; Architecture for
data-driven labels: seeded system roles, manifest names, audit event names.* Extends J-13; that journey's items are
not recounted here.
- **Fact, company.**
  - System role names « Driver », « Dispatcher », « Operations Manager » appear in CO-PEOPLE, CO-DOCS-people and
    CO-ROLES.
  - Role names lack their accents: « Salarie », « Manager equipe », « Gestionnaire paie ».
  - « Driving License » appears on EM-HOME owner (« Types les plus exposés »).
  - Employee account (EM-ACCOUNT-account): select placeholders « Select Sexe », « Select Catégorie de permis »,
    « Select Type de véhicule »; the raw value « active » in Statut; the placeholders « John » and « Doe ».
- **Fact, platform.**
  - PL-DASH-overview: module names « Company Settings », « Theme », « Members », « Documentation », « Shipments »;
    activity events « Refund », « Refund contradiction », « Credit note manual ».
  - PL-JOBDOMAIN-rules: « Identity Card », « Legal Name », « Hire Date », « Postal Address »…; run log
    « kali_archive · succeeded »; « Aperçu Company »; role « Legal reviewer ».
  - PL-MODULE-general: « Manifeste : Workforce Leave ».
  - PL-ACCESS-roles: the slugs `gov_mgr`, `support_only`, `ai_only`.
  - PL-COMPANY-members: `roles.user`.
  - The suspend dialog: « Abonnement actif (past_due) ».
- **Fact, everywhere.**
  - The footer « © 2027 Made With ♥ By leezr.com » is on every page.
  - The theme menu items render the raw names « light », « dark », « system »
    (`@core/components/ThemeSwitcher.vue:29,50`, `text-capitalize` of the key).
- **Impact.** This is a commercial-credibility issue for a French B2B product, and the role names are visible to
  every customer.

**UX-06: The pay-run detail inverts its own hierarchy.** *Architecture (page structure) plus Design.*
- **Fact** (CO-WF-PAYRUN, `/company/workforce/payroll/14`, capture `me3-CO-WF-PAYRUN-desktop.jpg`): 1,219 words,
  84 buttons, 47 chips, 7 cards. Reading order from the top:
  1. a header with « Calculé » and a disabled « Valider »;
  2. an info alert;
  3. « Effectifs de la période » with **35 identical rows** (« Manquant · Temps non verrouillé : 1 avr. → 30 avr.
     Faites approuver puis verrouiller les feuilles de ces jours. » plus « Corriger le temps » plus ⋮), not
     paginated;
  4. « Décisions et historique »;
  5. only then the status stepper (Brouillon → Calculé → Validé → Exporté), the « Prochaine action » alert, the 4
     KPIs (brut, net, coût, anomalies), the time count and the payroll lines.
- **Fact.** « Période incomplète » is stated three times:
  - the orange alert in Effectifs;
  - the red « Prochaine action : Période incomplète »;
  - the orange « Anomalies détectées : Feuille de temps manquante (37) ».
- **Proposal** (§5): put the stepper, the next action and the KPIs first, then group the missing people (« 35
  personnes : temps non verrouillé, même cause ») with one bulk action. Status contradictions: see J-14.

**UX-07: Legal-rules screens expose expert data to a small-business owner.** *Architecture (one screen serves 2
audiences) plus Design.*
- **Fact** (CO-WF-SETTINGS-convention, owner, 1,154 words, 51 chips).
  - Each of the 23 rows of « Temps de travail, repos et pauses » repeats a 3-line state text (« La société reçoit :
    cette valeur, utilisée par les contrôles, mais non vérifiée juridiquement — conformité non garantie. Contrôlé
    par : Planning, Pointage »).
  - Sources are shown as LEGIARTI ids.
  - The « Convention collective applicable » select is **empty**, yet the same block says « Confirmé le
    18/11/2026 » (also a slash date) beside « Aucune convention ne s'applique ».
- **Fact** (PL-JOBDOMAIN-rules, platform, 967 words, 75 chips, 40 buttons, 8 cards).
  - The left column (NAF activities) clips its text horizontally (« …hors du périmètre du métier — à exc »).
  - « Ce que la société reçoit » lists Street, City, Postal Code and Address line 2 twice.
  - ISO timestamps appear in the run log.
- **Impact.** The owner cannot tell what they must decide. The legal caveat is drowned out by repetition.

### P2

**UX-08: Dashboards aggregate without de-duplicating (too many cards).** *Architecture (each provider adds its block).*
- **Fact, EM-HOME owner** (`me3-EM-HOME-owner-desktop.jpg`): 21 top-level cards, 17 buttons, 424 words, in 6
  stacked layers (hero, « À traiter » with 9 subjects, 3 quick actions, « L'équipe aujourd'hui » with 5 KPIs,
  « Moi » with 7 cards, « Vue d'ensemble » with 10 widgets).
- The same numbers appear twice:
  - « 11 décisions vous attendent » (hero) and « Décisions en attente 11 »;
  - « Pointages à corriger 3 » (À traiter) and « Pointages à corriger 3 » (team strip).
- The widget grid leaves holes (2 right-hand columns empty beside « Heures travaillées », « Conformité par rôle »
  and « Abonnement actuel »).
- **Fact, PL-DASH-overview:** 18 cards. MRR « 442 € » is shown twice (« Revenus récurrents » and « Revenu
  récurrent mensuel »). « Facturé ce mois 174 € » and « Facturé par jour… Total 174 € » repeat each other. The tab
  bar sits above the greeting.

**UX-09: The same concept has several names.** *Architecture (no shared glossary).*

| Concept | Names seen (surface) |
|---|---|
| A person employed by the company | « Personnes » (CO-PEOPLE title), « Collaborateur » (person file breadcrumb « Fiche collaborateur », « Anciens collaborateurs », empty state « Aucun collaborateur. »), « Employé » (CO-WF-LEAVE-requests search, payroll « EMPLOYÉ »), « Salarié » (payroll « salarié attendu », role « Salarie »), « Membre » (company billing « Membres 23 », platform 360 « Membres », the documents queue « MEMBRE »: J-08) |
| Business vertical | « Métier » (catalog group, breadcrumb « CATALOGUE › MÉTIER »), « Domaine d'activité » (catalog tab, platform 360), « Profil sectoriel » (CO-BILLING-plan) |
| Module | « Fonctionnalités » (page title, settings hub), « module » (search placeholder « Rechercher un module » on the same page), « Actifs (6) » next to « 6 activé(s) » |
| Settings | « Réglages » (company hub), « Paramètres RH » (tab page), « Préférences » (leave header link and account tab), « Configuration » (platform billing tab) |

**UX-10: Two confirmation-dialog systems with different quality.** *Design.*
- **Fact, the modern pattern.** Person « Suspendre l'accès » and platform « Suspendre l'entreprise » dialogs:
  - a clear title;
  - a list of consequences (« Tous les membres perdront l'accès immédiatement »);
  - verb buttons « Annuler » / « Suspendre ».

  Captures `me3-IX-person-suspend-confirm.jpg` and `me3-IX-pl-company-suspend-confirm.jpg`. This is the target.
- **Fact, the legacy pattern.** `components/dialogs/ConfirmDialog.vue`, used through `composables/useConfirm.js` in
  15 files (for example `platform/access/_RolesTab.vue:113`, `catalogs/[tab].vue:137`):
  - generic « Confirmer » / « Annuler » buttons;
  - an 88 px « ! » icon;
  - after confirming, it immediately opens a **second** modal (« Action confirmée / Supprimé »), driven by
    `unsubscribed = true` at l.44, **before** the API call has resolved;
  - after cancelling, it opens a third modal « Action annulée » (l.50).
- `AppConfirmDialog.vue` is used in 1 file only.

**UX-11: Page headers and headings are inconsistent.** *Design.*
- **Fact.**
  - `AppPageHeader` is used by 52 of 129 pages.
  - CO-PEOPLE and EM-ACCOUNT-account have no `h1`: « Personnes » is a styled `div`, and the account page has no
    title at all.
  - On the homes, the `h1` is the greeting « Bonjour, … ».
  - The eyebrow repeats the title (« RÉGLAGES » over « Réglages »).
  - PL-BILLING-overview's `h1` is « Tableau de bord », the same as the platform dashboard.
- **Reference.** One descriptive `h1` per view (web.dev semantic HTML).

**UX-12: List pages stack 4 layers of summary before the first row.** *Design.*
- **Fact, CO-PEOPLE.** About 520 px of chrome sit before row 1:
  - a subtitle with 4 counts;
  - 5 KPI cards that repeat them (« 60 Toute l'équipe », « 60 À traiter », « 59 Dossiers incomplets »,
    « 12 Invitations », « 1 Intégrations »);
  - 4 status chips;
  - 7 filters.
- « 60 À traiter » uses the same number as the team size.
- **58 of 58** rows show the red action « Compléter le dossier », which causes alarm fatigue.
- The « Statut RH » column wraps over 4 lines.
- On mobile the 6 filters stack (about 280 px) before the list.

**UX-13: Empty states that mislead.** *Design plus Architecture (default filters and scope are not stated).*
- **Fact, CO-WF-LEAVE-requests.** The table says « Aucune demande de congé » directly under the KPI « 6 Approuvées ·
  2027 ». A default status filter hides them, but the « Filtrer par statut » field shows no value.
- **Fact, CO-PEOPLE for manager and consultation.** « 0 personnes · 0 actives … Aucun collaborateur. » The list is
  scoped to the user's team, and nothing says so.
- **Fact.** Empty tables still show « Éléments par page 10 · 0-0 sur 0 » and the pager arrows.

**UX-15: Theme (dark mode) is gated by a company permission.** *Architecture.*
- **Fact, code.** `routes/company.php:70-72` puts `PUT /theme-preference` behind
  `company.access:use-module,core.theme` and `use-permission,theme.manage`. The theme switch is a module widget, so
  manager, consultation and employee have no switch in the navbar (compare `me3-CO-PEOPLE-manager-desktop.jpg` with
  the owner's navbar).
- **Fact, browser.** Setting the theme for salarie gives `PUT /api/theme-preference 403` and a red toast « Votre
  rôle ne permet pas cette action… » at the top of « Mon espace » (`me3-EM-MYSPACE-today-mobile-dark.jpg`).
- **Impact.** A personal accessibility preference (dark mode) depends on an administrator's role.

**UX-17: Nested tab bars.** *Architecture (navigation depth).*
- **Fact, PL-CATALOG-modules.** 3 levels:
  - group pills: Offre / Métiers / Données demandées;
  - tabs: Modules / Plans;
  - inside the card: Modules entreprise / Modules plateforme;
  - then filter chips.

  The card title reads « Modules plateforme » while « Modules entreprise » is selected.
- **Fact, PL-SETTINGS-general.** A group and a sub-tab are both called « Général ».
- **Fact, EM-MYSPACE-documents (mobile).** A second tab bar (À fournir / Reçus / Bulletins / Signatures) under the
  first one needs horizontal scroll arrows.
- **Fact, PL-COMPANY-*.** The 8 tabs overflow at 1440 px, with scroll arrows and the last tab clipped to « E: ».

**UX-19: Forms: validation and editability are not made visible.** *Design.* Complements J-06 and J-12.
- **Fact, the add-person drawer** (`me3-IX-people-add-validation.jpg`).
  - After focusing and leaving every field, no « required » message appears.
  - The submit button stays disabled with no explanation.
  - Helper text is tiny and hyphenated (« Ac-cès de base proposé »).
- **Fact, EM-ACCOUNT-account.** It has 31 fields. 25 of them carry the same helper « Figure à votre contrat — à
  demander à votre entreprise », yet still look editable (no read-only style).
- **Fact, CO-PERSON-profile.** 33 fields on one tab.

**UX-20: Weak or missing focus indicator.** *Design.*
- **Fact** (`IX-keyboard.json`):
  - 10 of 12 sidebar links show no outline, shadow or overlay when focused;
  - the 7 navbar icon buttons get only a 6–8 % overlay;
  - search inputs show no ring.
- **Positive fact.** The skip link « Aller au contenu » exists in the app layout (not on the login page) and is the
  first Tab stop.

**UX-21: Planning (now rendering) has contradictory metrics.** *Design.*
- **Fact** (`me3-CO-WF-PLANNING-desktop.jpg`):
  - « Alertes 0 · 68 à couvrir »;
  - the banner « Aucune infraction détectée… »;
  - the row « Couverture 68 À COUVRIR ».
- The page holds 368 buttons in the DOM.
- The month is capitalised (« 17 Janv. »).
- **Hyp.** The week starts on Sunday because the clone's « Premier jour de semaine » is « Dimanche ». The French
  default should be Monday.

**UX-22: The platform company 360 repeats the same status.** *Design.*
- **Fact** (`me3-PL-COMPANY-overview-desktop.jpg`). « Active » / « Abonnement actif » / « Pro » / « 23 Membres »
  each appear 3 times: header chips, profile card, KPI strip and « Abonnement » card.
- PL-COMPANY-billing has 14 cards and 42 contrast failures.
- Invoice-count drift: see J-16.

### P3

- **UX-14: toasts.** *Design.* Saving the HR « Général » tab shows **two** identical success toasts (« Préférence
  enregistrée || Préférence enregistrée », `IX-owner.json`). The wording « Préférence » is wrong for a company
  setting. Toasts sit top-right over the notifications bell and the avatar (`me3-IX-settings-save-toast.jpg`).
- **UX-16: navbar.** *Design.*
  - The owner's navbar has 7 icon buttons plus search.
  - axe `aria-tooltip-name` fails on every page: Vuetify tooltips have no accessible name.
  - On mobile, the « more » menu labels **every** module widget « Thème »
    (`layouts/components/NavbarGlobalWidgets.vue`, `VListItemTitle` `navbar.theme` inside the `activeWidgets` loop).
- **UX-18: settings tabs duplicated as cards.** *Design.* CO-WF-SETTINGS-general shows 3 cards that link to the
  sibling tabs (Temps de travail, Suivi du temps, Contrats), plus a single field with its own « Enregistrer ».
- **UX-23: loading.** *Design.*
  - A route change shows a full-screen branded spinner over the faded previous page
    (`me3-CO-WF-PAYROLL-periods-desktop-loading.jpg`), not a local skeleton.
  - `VSkeletonLoader` is used in 108 files with no common pattern.
- **UX-25: module cards.** *Design.*
  - Each module card carries 3 actions (Détails, Configurer, ⋮). « Configurer » dead-ends for payroll (J-15).
  - The filter chips sit in a card of their own.
  - « Parrainage » shows « Contacter les ventes » twice (status chip and button).

### Positive facts (no finding)

- No horizontal overflow on any of the 20 mobile captures (390 px). Tables become card lists on mobile (CO-PEOPLE).
- The settings hub (CO-SETTINGS) is clear: grouped sections, a local search, « Essentiel » and « Complet » markers,
  and an anchored side menu.
- Dark mode renders coherently, apart from contrast (UX-03). No hard-coded white surfaces were seen.
- The modern destructive dialogs are good (UX-10).
- The person file overview is well structured: today, to do, onboarding checklist, situation, daily life.
- Money formatting is correct and consistent.

---

## 4. Cross-cutting patterns

1. **Summary inflation.** Each page adds KPI cards, alerts and chips that restate the subtitle or each other
   (UX-06, UX-08, UX-12, UX-22). **Architecture.** Providers and widgets are added per module with no « one fact,
   one place » rule.
2. **Expert vocabulary and internal identifiers in customer views.** Legal ids, enum values, slugs, manifest names
   and English seed data (UX-05, UX-07). **Architecture.** Labels come from seed data and manifests with no French
   label layer.
3. **Formatting bypasses the shared helpers** (UX-04): 117 local `toLocaleDateString` calls against
   `utils/datetime.js`.
4. **Two generations of components coexist:**
   - confirm dialogs (UX-10);
   - page headers (52 of 129 pages, UX-11);
   - dialogs: `VDialog` in 133 files against `AppDialog` in 26;
   - tables: `VDataTable` in 78 files against raw `VTable` in 83;
   - 74 hard-coded hex colours in `.vue` files.
5. **Accessibility debt is systemic but cheap to fix at the source:**
   - contrast tokens (UX-03);
   - field labels instead of placeholders (UX-02);
   - unmounting closed drawers (UX-01);
   - a focus ring token (UX-20);
   - tooltip names (UX-16).
6. **Scope and filters are not stated** in lists and empty states (UX-13). **Architecture.** The server scopes
   results, but the scope is not returned to the UI.
7. **Personal preferences mixed with company permissions** (UX-15).

---

## 5. Simplification proposals per screen family (no implementation)

| Family | Proposal |
|---|---|
| **Homes and dashboards** (EM-HOME owner, PL-DASH) | One « À traiter » list as the single source of counts. The hero gives a sentence and 1–2 actions, never numbers repeated elsewhere. Keep at most 6 widgets by default; the rest go under « Personnaliser ». Remove duplicates: decisions, pointages, MRR twice, billed twice. Use a fixed 12-column grid with no holes. |
| **Lists** (People, Leave, Documents, Platform companies) | Keep the subtitle counts **or** the KPI cards, not both; prefer clickable chips that act as filters. Show 2 visible filters plus « Plus de filtres » (drawer on mobile). Show the active scope and default filter in the empty state (« 0 demande en attente · 6 approuvées masquées · Tout afficher »). Show one row action, neutral by default; red only for overdue items. Hide pagination when there are 0 rows. |
| **Person file** | Keep the 5 tabs. Show identity status once (« Invitation envoyée » or « Actif », not both). Show read-only fields as text, not as inputs. Use one duration format. |
| **Payroll** (periods, pay run) | Use the order: stepper with the next action → KPIs → grouped blockers (« 35 personnes : temps non verrouillé — Générer / Verrouiller ») → lines → history. State the incompleteness once. Collapse identical rows behind a count. |
| **Settings** (hub, HR settings, convention) | Keep the hub. HR « Général »: drop the cards that repeat the tabs. Convention: show the decision first (convention chosen / none, with its date). Show rules as a compact table with one state chip and the legal text on demand. Move LEGIARTI ids and « Contrôlé par » into a detail drawer. Use a glossary-driven label for each state. |
| **Modules and billing** | One status vocabulary (Actif / Inclus / Option / Hors offre) shared by the company and platform sides. One primary action per card. Drop the filter card wrapper. In billing, fix the sentence template (J-17) and the « Profil sectoriel » versus « Domaine d'activité » naming. |
| **Roles** (company and platform) | French labels for seeded roles, with the accents fixed. Never display slugs. Toggle chips need an accessible checkbox role and a saved state. |
| **Platform company 360** | Header with name, status and plan once, then tabs. Remove the profile card's repeats. Group the 8 tabs into 4 (Synthèse · Abonnement & facturation · Modules & accès · Support & activité) so they fit at 1440 without scrolling. Use French dates. |
| **Platform catalog and jobdomain** | At most 2 levels of navigation (group → tab), with the card title following the selected segment. Jobdomain rules: split « Activités NAF », « Conventions » and « Valeurs initiales » into separate tabs. Translate field and document names through the field catalog labels. Show the run log in French, with dates in French format. |
| **Employee** (My space, account) | Keep the 4 tabs; turn the second tab bar in Documents into a segmented filter. Account: show contract-held fields as read-only text in a « Tenu par votre entreprise » section, and keep editable fields (phone, address, emergency contact) apart, so the helper text is said once. Allow the theme choice for everyone (UX-15). |
| **Design-system hygiene** | Fix contrast tokens for tonal, caption and table headers (light and dark). Set a global focus ring. Require a `label` (not a placeholder) on `AppSelect` and `AppTextField`. Unmount closed drawers (`v-if` or `eager=false`). Retire `useConfirm` and `ConfirmDialog` for `AppConfirmDialog` with verb buttons. Make `formatDate`, `formatDuration` and `formatMoney` the only formatters (lint rule against `toLocaleDateString` in pages). Replace the Vuexy footer text. Translate the theme menu. |

---

## 6. Artefacts

- Specs:
  - `tests/e2e/me3-ux-surfaces.spec.js`;
  - `tests/e2e/me3-ux-interactions.spec.js`.
- Raw results in `/private/tmp/claude-501/s/330569825461/scratchpad/me3/ux/`:
  - `owner.json`, `owner-dark.json`, `salarie.json`, `manager.json`, `platform.json`;
  - `IX-keyboard.json`, `IX-owner.json`, `IX-platform.json`, `IX-destructive-company.json`,
    `IX-destructive-platform.json`;
  - 100 JPEG screenshots.
- Curated captures: `docs/bmad/M-E-audit/captures/me3-*.jpg` (38 files).
