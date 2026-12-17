# MF-8 — Design-system pass (accessibility, French formats and labels, lighter screens): framing

Status: **prepared, not authorised**. Docs only, no product code. GO DEV per lot through ChatGPT.
Base checked: `origin/design/product-completion` @ `52121e15` (2026-12-16), compared with `origin/leezr-one/r2.2`.
Sources: `M-E-audit/01` §6 row 8, `11` (R-038…R-043, R-068…R-070, R-116…R-125, R-161…R-164), `12` §2 MF-8, `09`,
`MF-surface-registry.md` (114 surfaces « À REFONDRE — MF-8 »), `ROADMAP-LEEZR-PRODUCT-COMPLETION.md` (R2, R4),
`product-completion/R2.1|R2.2/RECEPTION.md`, `R2-leezr-one/R2.6/FRAMING.md`. Measures re-run on 2026-12-17.

## 1. Already covered elsewhere (stays closed)

| Item | Covered by | Evidence | State on the base |
|---|---|---|---|
| Visual identity, type scale, solid ink instead of 70 % opacity, muted token, contrast checks on theme save | R2.1 (accepted) | `R2.1/RECEPTION.md` (`_foundation.scss`, `palette.js`, `ThemeController.php:51`) | On `leezr-one/r2.1+`, **not merged** |
| Visible keyboard focus everywhere (R-123) | R2.1 | `_foundation.scss:134` | idem — re-measure after merge |
| 54 text opacities → tokens (part of R-040) | R2.1 | `R2.1/RECEPTION.md` row « Text opacities » | idem |
| Shell, side nav, topbar, phone nav | R2.2 | `R2.2/RECEPTION.md` | idem |
| Accueil Company, Catalogue, Mes modules, Inscription | R2.3–R2.6 (signature screens) | `R2-DECOUPAGE.md` | Excluded from MF-8 |
| Fiche collaborateur, Planning (R-124), Accueil Employee | R2 second wave (roadmap arbitrage 2) | `ROADMAP…` §1 | Excluded from MF-8 |
| Vuexy footer « Made With ♥ », English strings in French screens | R2 roadmap row | `ROADMAP…` R2 | `layouts/components/Footer.vue:31` still on base |
| Icon-only buttons named (65 → 0), guarded | ADR-861 | `860bcba1` | Done |
| axe AA on the 3 MF-6 pilot screens | MF-6 pilots | `e60f9fc9`, `captures/mf6-pilots/pilot-a11y.json` | Done |

MF-8 **does not** define a visual identity (scope-out of `12`); it applies R2's tokens to the remaining surfaces.

## 2. Open scope (verified on the base; identical on `leezr-one/r2.2`)

| Finding | Verified measure / reference |
|---|---|
| R-038 closed drawers in the Tab order | 45 files with `VNavigationDrawer` + `temporary` (audit: 43) |
| R-039 controls without accessible name | e.g. `resources/js/core/components/DynamicFormRenderer.vue:243, 363` placeholder `` `Select ${field.label}` `` (the « Select Sexe ») |
| R-040 contrast (31 / 52 surfaces) | Re-measure after the R2 merge before scoping |
| R-041 dates and durations | `resources/js/@core/utils/formatters.js:29, 44` hard-code `'en-US'`; 121 `toLocaleDateString` in `resources/js` (94 in pages) |
| R-042 English, raw keys, enums | `Footer.vue:31` (R2); `DynamicFormRenderer.vue:243, 363`; seeded / manifest labels (H: re-scan with `me3`) |
| R-118 two confirm systems | `resources/js/components/dialogs/ConfirmDialog.vue:41-45` (confirm closes and shows success before the server answers); `useConfirm` in 15 files, `<ConfirmDialog` in 16; target `components/AppConfirmDialog.vue` |
| R-119 page headers | `AppPageHeader` in 52 of 132 page files |
| R-116 dark mode behind `theme.manage` | `routes/company.php:71-72` — ⛔ OD-25 |
| R-161…R-163 | `09` UX-14, UX-16 (`NavbarGlobalWidgets.vue`, partly R2.2), UX-23 |
| Phase B: R-043, R-068 pay run; R-069 counts; R-070 billing sentence; R-117 homes (Platform home; Company home = R2.3); R-120, R-121 lists (CO-PEOPLE partly MF-6 pilot `387d463f`); R-122, R-125 tabs and company 360; R-164 module cards (catalogue = R2.4) | `09` §3, §5; `08c` J-14, J-16, J-17 |

## 3. Dependencies

- **R2 merged** into the working base first (R2.1 / R2.2 change the same `App*` components, tokens and contrast).
- Phase B after MF-6 and MF-7 on their screens (no screen simplified twice) and outside R2 signature screens.
- MF-1 smoke and `me3-ux-surfaces.spec.js`, `me3-ux-interactions.spec.js` become gates; `@axe-core/playwright` 4.14 is
  already in `package.json:72` (no new install).
- ChatGPT: OD-25 (theme as a personal preference). No owner decision needed for MF-8 itself.

## 4. Lots (in order)

| Lot | Content | Acceptance criteria (on the 48 `me3` surfaces unless stated) |
|---|---|---|
| **A0** Baseline | Run `me3-*` + axe light / dark on the R2-merged base; captures before | Numbers recorded per surface; 0 product change |
| **A1** Accessibility mechanics | R-038 (closed drawers unmounted), R-039 (`label` required on `AppSelect` / `AppTextField`, `DynamicFormRenderer`), tooltip names, R-162 | axe `label` = 0 and `aria-tooltip-name` = 0; keyboard walk never leaves the viewport; drawer forms keep their state (test) |
| **A2** French formats | R-041: `formatDate`, `formatDuration`, `formatMoney` only; `en-US` removed; lint rule against `toLocaleDateString` in pages / components | 0 `toLocaleDateString` outside `utils`; one date and one duration format in the `me3` text scan (fr; en / ar follow their locale) |
| **A3** French label layer | R-042 remainder (seeded roles, manifest names, audit events, enums), R-074 glossary part, R-161 | `me3` text scan: 0 English word or raw key in fr |
| **A4** Dialog and header patterns | R-118, R-119, R-163 | `useConfirm` / `ConfirmDialog` importers = 0; every page has `AppPageHeader` and exactly one `h1` (axe `page-has-heading-one` = 0) |
| **A5** Contrast residual | R-040 after R2.1, R-123 check | contrast failures 0 in light and in dark |
| **A6** Theme preference | R-116 (after OD-25) | An employee switches light / dark without `theme.manage`; no 403 toast |
| **B1…Bn** Per screen | Pay run (R-043, R-068), counts (R-069), billing sentence (R-070), Platform home (R-117), lists (R-120, R-121), tabs / company 360 (R-122, R-125), module cards outside the catalogue (R-164) | Pay run: next action above the fold at 1440 and 390; one « member » definition (same count on every screen, test); ≤ 2 navigation levels; status shown once |

## 5. Gates (every lot)

- Full suite (PHPUnit SQLite + MariaDB, JS) and invariants filter before any PHP push.
- MySQL clone recipe (`make-clone.sh` → `migrate` → `system:sync`) with the 5 company and 3 Platform profiles.
- **axe** (WCAG 2.1 A / AA via `@axe-core/playwright`) light **and** dark on every touched surface: no serious or
  critical finding; counts never above A0.
- Captures before / after 1440 / 1024 / 390, light / dark; owner's iPhone for employee screens; Design Guardian review.

## 6. Risks

- Conflicts with R2 branches on shared components → start from the merged base.
- Unmounting drawers resets in-progress forms → explicit state tests.
- Wide shallow change breaks E2E selectors → run the full E2E recipe, not only unit tests.
- Formatter change in RTL (ar) and en → per-locale snapshot tests.
- Phase B overlapping MF-6 / MF-7 / R2 screens → the exclusion list in §1 is binding.

## 7. Questions

**For ChatGPT (product):**
1. Start A1–A4 only after the R2 merge (recommended), or A2 / A3 now (they touch no R2 file)?
2. Confirm the exclusions: R2 signature screens (both waves) are out of MF-8.
3. OD-25: dark mode as a personal preference for every user?
4. Glossary choices for A3 (Personne / Collaborateur / Salarié / Membre; Métier; Réglages / Paramètres).
5. Home rule from `12`: one « À traiter » list and at most 6 default widgets on the Platform home — confirm.

**For the owner only:** none for MF-8 (validation on the owner's iPhone for employee screens only).
