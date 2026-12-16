# R2.1 — LEEZR ONE graphic foundation : reception

Branch `leezr-one/r2.1` (from `7bfd2d2e`). Commits : `9c6c496f` foundation, `35b3a021` dark contrast + captures,
`f0d6d89a` + `b62fbf47` + `cf953080` Design Guardian follow-up, `c917b315` `40848d29` `4954015f` `45ca48cd` last round
(planning text, on-contrast parity, refusal fixture). Scope : fonts, type scale, ink/muted colour, canvas and
hairlines, default theme settings, hero clean-up, accessible states. No R2.2+ work (no home redesign, no module identity).

## Correction to the first reception

The first audit (`35b3a021`) under-reported : it measured text over its **flat** background only, so text on gradients
(dark workspace hero : white on #9B93F0 ≈ 2.7 : 1) was skipped, and placeholders, hover/focus states and buttons were not
audited. The audit was extended (below) and **every figure in this document is re-measured** with it, before and after.

## Changes (file:line)

| Area | Where |
|---|---|
| Inter v4.1 official (rsms release, OFL), hashes in README | `resources/fonts/inter/` (InterVariable.woff2, InterVariable-Italic.woff2, LICENSE.txt, README.md) |
| Bundled family registry (Inter default, upright preload, italic lazy) | `app/Core/Typography/BundledFontFamilies.php:18` (DEFAULT_SLUG), `:50` faces(), `:64` url() via Vite manifest |
| Inter = default only when no family is chosen ; saved families untouched | `app/Core/Typography/TypographyResolverService.php:53,68,80` |
| Upright woff2 preload (local source only) | `resources/views/application.blade.php:45` |
| Fonts put in the Vite manifest | `resources/js/main.js:14` |
| Google « Public Sans » loader plugin removed (was loaded on every page) | `resources/js/plugins/webfontloader.js` (deleted) |
| Seeders : new platforms get the default typography ; Inter family row `firstOrCreate` ; never overwrite | `database/seeders/PlatformSeeder.php:74,107-116`, `database/seeders/DevSeeder.php:71` |
| PDF keeps bundled Poppins when the family has no TTF (Inter is woff2) | `app/Core/Billing/Documents/InvoicePdfRenderer.php:45` |
| Type scale tokens (rem, desktop + phone ≤ 599.98px), solid ink, muted, tabular, wordmark Poppins | `resources/styles/leezr/_foundation.scss:11` (wordmark @font-face), `:23-47` scale, `:50` phone steps, `:74` body, `:96` muted, `:111` tabular, `:115` logo |
| Vuetify $typography map (h1…caption, 600 titles, 500 buttons, no uppercase buttons) | `resources/styles/variables/_vuetify.scss:7-9` |
| Derived tokens inset / line / muted / brand-tint / primary-on-tint + checks | `resources/js/core/theme/palette.js:16-20` (canvas #F3F2F7), `:194-196`, `:225` |
| Vuetify themes : derived tokens, high-emphasis 1 | `resources/js/plugins/vuetify/theme.js:55,65,97,141,172` |
| PHP parity canvas | `app/Core/Theme/ThemePalettePolicy.php:25` |
| Defaults blur OFF / fluid (only where nothing saved) | `app/Core/Theme/ThemePayload.php:76-77`, `themeConfig.js:13,47`, `resources/js/pages/platform/settings/_SettingsTheme.vue:20-21` |
| Hairline instead of shadow ; opaque brand tint ; active nav + chips in primary-on-tint | `resources/styles/leezr/_identity.scss:17-31,48,54,407` |
| Hero : Georgia accent, halo, glow removed ; title inherits band ink | `resources/js/components/app/AppPageHero.vue:113-125` |
| Dark white-on-brand button : contrast token, no hardcoded hex | `resources/styles/styles.scss:212` |
| Platform nav section titles : muted, 12px (was 11px at opacity .6 → 1.6:1) | `resources/js/layouts/components/PlatformLayoutWithVerticalNav.vue:97-101` |
| `rgba(on-surface, medium-emphasis)` → `rgb(muted)` in 36 Leezr-owned components ; lz27 tertiary text | e.g. `AppStatStrip.vue:105`, `LzrApexChart.vue:152`, `_lz27.scss:18`, `modules/index.vue` |
| Weights 650/550 and 31.68px removed (5 occurrences → 0) | `_identity.scss`, `AppKpiTile.vue`, `AppPageHeader.vue`, `_PeopleSpace.vue`, `modules/index.vue` |

| **Follow-up** — PHP parity of the derived tokens + 5 checks (same formulas, same rounding) | `app/Core/Theme/ThemePalettePolicy.php:26` (DERIVED_CHECKS), `:72` derivedTokens, `:101` derivedChecks, `:125` derivedViolations |
| Enforced on save, only for the modes whose overrides can break them (422 `palettes.<mode>.<check>`) | `app/Modules/Platform/Settings/Http/ThemeController.php:51`, `lang/{fr,en}/platformTheme.php` (derivedContrast) |
| Shared fixture PHP == JS (default brand, 2 override sets, a light brand ; light + dark) | `tests/Fixtures/theme-derived-tokens.json` |
| Text opacities → tokens : 54 `rgba(on-*, α)` text colours → `muted` (α < .85) or solid ink, 25 files ; LzrApexChart labels + N-1 series = `muted` ; `.module-soon` opacity → muted | e.g. `LzrApexChart.vue`, `_planning.scss`, `_lz27.scss`, `register/index.vue`, `modules/index.vue` |
| Vuexy `secondary` (#808390, 3.3–3.8 : 1) as TEXT → `muted` ; secondary fills untouched | `resources/styles/leezr/_foundation.scss:121` |
| Placeholders : opaque `muted` (Vuetify dimmed them to 2.3 : 1) | `_foundation.scss:126` |
| Dark workspace hero : gradient from palette tokens (brand × contrast ink), white ≥ 4.5 : 1 on every stop — minimal fix, no redesign | `resources/js/components/app/AppPageHero.vue:126,130` |
| Hover / selected keep 4.5 : 1 : on-brand buttons (deep band), outlined on-brand, text links, people/module names, stat strip, muted buttons/tabs | `styles.scss:218,224`, `_foundation.scss:145`, `_PeopleDirectory.vue:773`, `AppStatStrip.vue:170`, `modules/index.vue` |
| Filled status hover (`<status>-darken-1`) derived away from its label colour (was static, lighter : 2.7 : 1) | `resources/js/core/theme/palette.js:188-193` (+ test) |
| Visible keyboard focus everywhere (brand ring 2 px, white on the brand band) | `_foundation.scss:134` |
| Platform live panel scoped to the dark palette (status words were 1.8–2.0 : 1 on navy in light mode) | `resources/js/components/app/AppLivePanel.vue:22` |
| Scale alignment : section titles 20/600 (`lz27-section-title`, dialog titles, calendar toolbar), KPI tiles, timeline ticks + day axis + mobile weekday 12 px, button labels 14/500 at every density | `_lz27.scss`, `AppDialog.vue`, `AppKpiTile.vue`, `_DayTimeline.vue:225`, `cockpit/_DayBoard.vue`, `_MobileDay.vue`, `_foundation.scss:152` |
| Wordmark kept LTR in RTL (the dot moved left) | `_foundation.scss` (`.brand-logo`) |
| ar.json : the palette check labels | `resources/js/plugins/i18n/locales/ar.json` (`platformSettings.theme.palettes.checks`) |
| **Last round** — planning text : every sub-12 px size → the 12 px caption step, text opacities → solid ink (inside the tinted shift blocks) or `muted` ; cancelled shift = struck through, no opacity ; month « outside » days = muted number, no opacity | `_planning.scss` (12 sizes), `_WeekGrid.vue` (4), `_MonthView.vue` (4 + today number in primary-on-tint), `_ActivityDay.vue` (3), `_DayTimeline.vue` (shift meta), `_PlanningCalendar.vue:188` (time axis) |
| Section count at the disabled opacity (2.3 : 1) → `muted` ; title solid ink | `resources/js/components/app/LzSection.vue:40` |
| Hero band content, ring value/label (was white .8), stack « + n », on-brand hovers : the `on-contrast` token instead of `#fff` | `AppPageHero.vue:124-139`, `styles.scss:213-224` ; first-frame dark `on-contrast` = buildPalette (`theme.js`) |
| `on-contrast` (white or ink on the overridable `contrast` panel) checked in PHP too : `DERIVED_CHECKS` + `derivedTokens` (contrast, on-contrast) mirror JS `paletteChecks` | `ThemePalettePolicy.php:26,72,101` |
| Shared fixture : refusal cases — pale text (light.text-inset 2.96), mid-grey panel `#777777` (dark.on-contrast **4.48**), text `#6B6B6B` 4.53 passes / `#6C6C6C` 4.47 refused ; PHP + JS assert identical `refused` lists, `Mf6ThemePalettesTest` asserts the 422 (or 200) of every case through the API | `tests/Fixtures/theme-derived-tokens.json` (14 cases) |
| `webfontloader` removed from `package.json` and `pnpm-lock.yaml` (3 entries, manual edit, no install) | `package.json`, `pnpm-lock.yaml` |

## Tests

- `node --test tests/js/` : **147/147** (fixture test now also asserts the refusals) — new : PHP == JS fixture, status hover contrast, and
  `tests/js/typography-google-saved.test.mjs` (a platform that **saved a Google family** still gets its Google `<link>` and
  `--lzr-font-family` ; the bundled Inter makes no Google request ; the loader plugin and its dependency are gone).
- PHP gate `--filter 'Invariant|Architecture|Boundary|R0Recipe|Theme|Typography|R21Foundation|Mf6'` : **0 failure**
  (warnings = the worktree has no `.env`). New : `R21FoundationDefaultsTest::test_a_saved_google_family_reaches_the_first_paint_of_the_page`,
  `::test_php_derived_tokens_and_checks_equal_the_js_fixture`, `::test_derived_checks_are_only_enforced_where_overrides_can_break_them`,
  `Mf6ThemePalettesTest::test_r21_overrides_that_break_the_derived_checks_are_refused_on_save`. No assertion weakened.
- Pint clean. ESLint on the changed JS/Vue : no file with more errors than before except the spec's 2 `import/extensions`
  (repo convention for e2e specs).
- Reference browser specs : see below.

## Measured reception (base clone `leezr_recipe_one0` at 7bfd2d2e vs fresh `leezr_recipe_one1` on the branch, same seed, same spec)

Spec : `tests/e2e/r21-foundation-captures-recipe.spec.js` — 11 screens over the three spaces (Platform : dashboard,
companies table ; Company : home, modules, people table, settings form, planning week / day / month, cockpit ; Employee :
my-space/today), 6 widths (2560/1920/1440/1280/1024/390) × DPR 1/2 × light/dark, EN and **Arabic RTL** passes, 5 navigation
modes. Audits at 1440 and 390 : contrast of every visible text against the composited background **including every stop of
every gradient layer** (worst stop kept) and placeholders ; hover of up to 30 controls and 14 Tab focus stops per screen
(1440) ; computed size/weight per type role.

| measure (all audited screens, FR light+dark, EN, AR) | before | after |
|---|---|---|
| screens | 80 | 86 |
| text<min | 549 | 4 |
|   of which on gradients | 68 | 0 |
| text on gradients measured | 140 | 140 |
| unmeasurable | 0 | 0 |
| overflow items | 43 | 34 |
| page scroll-x screens | 0 | 0 |
| hovered texts | 508 | 540 |
| hover fails | 55 | 0 |
| focus stops | 278 | 306 |
| focus without visible indicator / ring < 3:1 | 144 | 0 |
| scale roles measured | 362 | 384 |
| scale roles off-step | 280 | 8 |
|   of which placeholders | 70 | 0 |

Fonts : Poppins 1866 + Georgia 8 → Inter 1844 + wordmark 40 (AR : Inter 924, Arabic glyphs from the system fallback).
Distinct size/weight couples (all screens) : 41 → 32 ; no 650/550 weight, no 31.68 px. External requests :
fonts.googleapis.com + fonts.gstatic.com (Poppins + Public Sans) + Stripe → **Stripe only**. CLS /login 0.0004–0.0006 →
0.0001 ; /home 0.1915 → 0.1883 (data widgets after first paint, not fonts → R2.3).

**Remaining 4 text hits = 1 artefact** : the modules search's rotating suggestion (« Incidents professionnels »,
« Discipline », Arabic) captured mid-fade at opacity 0–0.35 ; at rest it is the muted placeholder (passes).
Hover : 0 failure. Focus : every stop has a visible indicator (ring ≥ 3 : 1, field outline or selection control).

### Type scale — measured vs expected (after ; size px / weight × elements, 1440 + 390, light + dark)

| role | viewport | expected | measured (size/weight × elements) |
|---|---|---|---|
| banner title | desktop | 28/600 | 28/600 ×76 |
| banner title | phone | 24/600 | 24/600 ×38 |
| body | desktop | 14/400 | 14/400 ×20 |
| body | phone | 15/400 | 15/400 ×20 |
| buttons | desktop | 14/500 | 14/500 ×132 |
| buttons | phone | 14/500 | 14/500 ×80 |
| captions | desktop | 12/400 | 12/400 ×54, 12/700 ×16 ⚠ |
| captions | phone | 12/400 | 12/400 ×6, 12/700 ×2 ⚠ |
| logo | desktop | 34/700 | 34/700 ×40 |
| main KPI | desktop | 36/600 | 36/600 ×8 |
| page title | desktop | 32/600 | 32/600 ×20 |
| page title | phone | 26/600 | 26/600 ×20 |
| section title | desktop | 20/600 | 20/600 ×2 |
| section title | phone | 20/600 | 20/600 ×2 |

Documented deviations : `.text-caption` with an explicit `font-weight-bold` utility (people table counters, 12/700) — an
authored emphasis, kept. Remaining 11 px text on the audited screens is **avatar initials** (`VAvatar` `text-xs`, 11/700 on
planning, 11/400–500 on platform / employee 390) — a graphic monogram, not reading text.

**Planning (last round).** No sub-12 px reading text and no text opacity left in the planning files ; no spot needed the
11 px fallback. Verified on week / day / month at 1440 + 1280 + 390, light + dark + Arabic : 0 contrast failure, 0 truncation,
no page scroll (`after-only-planning-day-*`, `after-only-planning-month-*`, `planning-*`). Limits, stated : the seeded clone
has **no shift in the current week / month**, so the shift-block texts (time, post, location, badge, cancelled) are
verified in code and by `planning-smoke-recipe` (3/3), not in these captures ; the day / month « before » do not exist
(the spec's mode switch never worked — `data-testid` not rendered — so the earlier « planning-day » captures showed the
week, at base too ; fixed in `40848d29`). Seen in `after-only-planning-day-390-light@2x` : the « Aujourd'hui » button
sits on the right edge (no page scroll ; base day view not captured, so not attributed).

### Per-screen audit (couples / sizes / contrast fails / tabular digits / overflow)

Raw data : `audit/` (before-/after- audit incl. `-ar`, states, scale ; CLS and network JSON).

### light
| screen | couples before→after | sizes before→after | fails (text<min) before→after | tabular digits (yes/no) before→after | overflow items before→after (new) | page scroll-x after |
|---|---|---|---|---|---|---|
| cockpit-1440 | 11 → 12 | 7 → 8 | 3 → 0 | 7/13 → 8/12 | 1 → 1 (0) | 0 |
| cockpit-390 | 8 → 9 | 5 → 7 | 1 → 0 | 7/4 → 8/3 | 1 → 1 (0) | 0 |
| employee-1440 | 10 → 13 | 6 → 8 | 2 → 0 | 6/2 → 6/2 | 0 → 0 (0) | 0 |
| employee-390 | 9 → 11 | 5 → 8 | 0 → 0 | 2/1 → 2/1 | 3 → 2 (0) | 0 |
| form-1440 | 9 → 9 | 6 → 6 | 3 → 0 | 0/0 → 0/0 | 0 → 0 (0) | 0 |
| form-390 | 7 → 7 | 5 → 6 | 1 → 0 | 0/0 → 0/0 | 2 → 1 (0) | 0 |
| home-1440 | 10 → 12 | 6 → 8 | 8 → 0 | 5/5 → 10/5 | 0 → 0 (0) | 0 |
| home-390 | 9 → 8 | 5 → 6 | 6 → 0 | 5/3 → 5/3 | 0 → 0 (0) | 0 |
| modules-1440 | 13 → 11 | 9 → 7 | 8 → 0 | 3/0 → 3/0 | 0 → 0 (0) | 0 |
| modules-390 | 12 → 12 | 8 → 7 | 5 → 1 | 3/0 → 3/0 | 0 → 0 (0) | 0 |
| planning-1440 | 15 → 15 | 10 → 10 | 27 → 0 | 33/3 → 35/1 | 0 → 0 (0) | 0 |
| planning-390 | 8 → 8 | 6 → 6 | 0 → 0 | 0/11 → 0/11 | 0 → 0 (0) | 0 |
| planning-day-1440 | 15 → 8 | 10 → 5 | 26 → 0 | 33/3 → 0/4 | 0 → 0 (0) | 0 |
| planning-day-390 | 8 → 9 | 6 → 5 | 0 → 0 | 0/11 → 0/4 | 0 → 0 (0) | 0 |
| planning-month-1440 | – → 10 | – → 7 | – → 0 | –/– → 5/30 | – → 0 (0) | 0 |
| planning-month-390 | – → 7 | – → 7 | – → 0 | –/– → 5/30 | – → 0 (0) | 0 |
| platform-1440 | 23 → 18 | 12 → 10 | 12 → 0 | 4/22 → 4/22 | 4 → 3 (0) | 0 |
| platform-390 | 10 → 8 | 6 → 6 | 1 → 0 | 0/7 → 0/7 | 2 → 2 (0) | 0 |
| platform-table-1440 | 10 → 11 | 7 → 7 | 11 → 0 | 34/1 → 34/1 | 0 → 0 (0) | 0 |
| platform-table-390 | 6 → 6 | 4 → 6 | 1 → 0 | 5/1 → 5/1 | 0 → 0 (0) | 0 |
| table-1440 | 11 → 11 | 7 → 7 | 11 → 0 | 18/6 → 19/5 | 0 → 0 (0) | 0 |
| table-390 | 9 → 9 | 6 → 7 | 9 → 0 | 3/5 → 4/4 | 0 → 0 (0) | 0 |

### dark
| screen | couples before→after | sizes before→after | fails (text<min) before→after | tabular digits (yes/no) before→after | overflow items before→after (new) | page scroll-x after |
|---|---|---|---|---|---|---|
| cockpit-1440 | 11 → 12 | 7 → 8 | 4 → 0 | 7/13 → 8/12 | 1 → 1 (0) | 0 |
| cockpit-390 | 8 → 9 | 5 → 7 | 1 → 0 | 7/4 → 8/3 | 1 → 1 (0) | 0 |
| employee-1440 | 10 → 13 | 6 → 8 | 3 → 0 | 6/2 → 6/2 | 0 → 0 (0) | 0 |
| employee-390 | 9 → 11 | 5 → 8 | 0 → 0 | 2/1 → 2/1 | 3 → 2 (0) | 0 |
| form-1440 | 9 → 9 | 6 → 6 | 4 → 0 | 0/0 → 0/0 | 0 → 0 (0) | 0 |
| form-390 | 7 → 7 | 5 → 6 | 1 → 0 | 0/0 → 0/0 | 2 → 1 (0) | 0 |
| home-1440 | 10 → 12 | 6 → 8 | 10 → 0 | 5/5 → 10/5 | 0 → 0 (0) | 0 |
| home-390 | 9 → 8 | 5 → 6 | 7 → 0 | 5/3 → 5/3 | 0 → 0 (0) | 0 |
| modules-1440 | 13 → 11 | 9 → 7 | 9 → 0 | 3/0 → 3/0 | 0 → 0 (0) | 0 |
| modules-390 | 12 → 12 | 8 → 7 | 4 → 1 | 3/0 → 3/0 | 0 → 0 (0) | 0 |
| planning-1440 | 15 → 15 | 10 → 10 | 28 → 0 | 33/3 → 35/1 | 0 → 0 (0) | 0 |
| planning-390 | 8 → 8 | 6 → 6 | 1 → 0 | 0/11 → 0/11 | 0 → 0 (0) | 0 |
| planning-day-1440 | 15 → 8 | 10 → 5 | 27 → 0 | 33/3 → 0/4 | 0 → 0 (0) | 0 |
| planning-day-390 | 8 → 9 | 6 → 5 | 1 → 0 | 0/11 → 0/4 | 0 → 0 (0) | 0 |
| planning-month-1440 | – → 10 | – → 7 | – → 0 | –/– → 5/30 | – → 0 (0) | 0 |
| planning-month-390 | – → 7 | – → 7 | – → 0 | –/– → 5/30 | – → 0 (0) | 0 |
| platform-1440 | 23 → 18 | 12 → 10 | 9 → 0 | 4/22 → 4/22 | 4 → 3 (0) | 0 |
| platform-390 | 10 → 8 | 6 → 6 | 1 → 0 | 0/7 → 0/7 | 2 → 2 (0) | 0 |
| platform-table-1440 | 10 → 11 | 7 → 7 | 12 → 0 | 34/1 → 34/1 | 0 → 0 (0) | 0 |
| platform-table-390 | 6 → 6 | 4 → 6 | 1 → 0 | 5/1 → 5/1 | 0 → 0 (0) | 0 |
| table-1440 | 11 → 11 | 7 → 7 | 12 → 0 | 18/6 → 19/5 | 0 → 0 (0) | 0 |
| table-390 | 9 → 9 | 6 → 7 | 9 → 0 | 3/5 → 4/4 | 0 → 0 (0) | 0 |

### en
| screen | couples before→after | sizes before→after | fails (text<min) before→after | tabular digits (yes/no) before→after | overflow items before→after (new) | page scroll-x after |
|---|---|---|---|---|---|---|
| en-cockpit-1440 | 11 → 12 | 7 → 8 | 3 → 0 | 7/13 → 8/12 | 1 → 1 (0) | 0 |
| en-cockpit-390 | 8 → 9 | 5 → 7 | 1 → 0 | 7/4 → 8/3 | 1 → 1 (0) | 0 |
| en-employee-1440 | 11 → 13 | 7 → 8 | 2 → 0 | 6/2 → 6/2 | 0 → 0 (0) | 0 |
| en-employee-390 | 9 → 11 | 5 → 8 | 0 → 0 | 2/1 → 2/1 | 2 → 1 (0) | 0 |
| en-form-1440 | 9 → 9 | 6 → 6 | 3 → 0 | 0/0 → 0/0 | 0 → 0 (0) | 0 |
| en-form-390 | 7 → 7 | 5 → 6 | 1 → 0 | 0/0 → 0/0 | 2 → 2 (0) | 0 |
| en-home-1440 | 10 → 12 | 6 → 8 | 8 → 0 | 5/5 → 10/5 | 0 → 0 (0) | 0 |
| en-home-390 | 9 → 8 | 5 → 6 | 6 → 0 | 5/3 → 5/4 | 0 → 0 (0) | 0 |
| en-modules-1440 | 13 → 11 | 9 → 7 | 7 → 0 | 3/0 → 3/0 | 0 → 0 (0) | 0 |
| en-modules-390 | 10 → 10 | 7 → 6 | 4 → 1 | 3/0 → 3/0 | 0 → 0 (0) | 0 |
| en-planning-1440 | 15 → 16 | 10 → 11 | 27 → 0 | 33/3 → 35/1 | 0 → 0 (0) | 0 |
| en-planning-390 | 8 → 9 | 6 → 7 | 0 → 0 | 0/11 → 0/11 | 0 → 0 (0) | 0 |
| en-planning-day-1440 | 15 → 16 | 10 → 11 | 27 → 0 | 33/3 → 35/1 | 0 → 0 (0) | 0 |
| en-planning-day-390 | 8 → 9 | 6 → 7 | 0 → 0 | 0/11 → 0/11 | 0 → 0 (0) | 0 |
| en-platform-1440 | 23 → 18 | 12 → 10 | 12 → 0 | 4/21 → 4/21 | 2 → 2 (0) | 0 |
| en-platform-390 | 11 → 9 | 7 → 7 | 1 → 0 | 2/8 → 2/8 | 0 → 0 (0) | 0 |
| en-platform-table-1440 | 10 → 11 | 7 → 7 | 11 → 0 | 34/1 → 34/1 | 0 → 0 (0) | 0 |
| en-platform-table-390 | 6 → 6 | 4 → 6 | 2 → 0 | 5/1 → 5/1 | 0 → 0 (0) | 0 |
| en-table-1440 | 11 → 11 | 7 → 7 | 11 → 0 | 18/6 → 19/5 | 1 → 0 (0) | 0 |
| en-table-390 | 9 → 9 | 6 → 7 | 9 → 0 | 3/5 → 4/4 | 0 → 0 (0) | 0 |

## Arabic RTL (addendum D) — corrected

The AR pass is **mostly English strings laid out right-to-left**, not an Arabic product : Arabic is `selectable:false`,
~4 % translated, the rest falls back to English, and some strings appear as **raw i18n keys** (pre-existing missing
translations, not R2.1). Raw keys found by the audit (`rawKeys` in `audit/after-audit-ar.json`), all on `/home`
(1440 and 390) : `shipments_late`, `onboarding_incomplete`, `shipments_unassigned`, `payroll_to_control` (the « À traiter »
list). None on the other 9 screens. What the pass does validate : `dir=rtl` on every screen, mirrored layout, no new
truncation (8 before → 7 after, English fallback strings), wordmark kept LTR (before : the dot jumped left). What it does
**not** validate : real Arabic typography — the few Arabic strings render through the system fallback behind Inter, with
no Arabic face chosen or reviewed. The app is not translated here.

## Employee toast (addendum E)

« Cette fonctionnalité n'est pas activée… » on my-space/today comes from `GET /api/workforce/me/work-incidents` → 403
`modules.inactive_for_company` (EnsureModuleActive), called unconditionally by
`resources/js/pages/company/workforce/_MyWorkIncidents.vue:33` when the work-incidents module is off.
`git diff 7bfd2d2e -- that file` is empty and the **before** capture shows the same toast : **pre-existing, not caused by
R2.1** → Employee redesign (permission-aware messages).

## Captures

`captures/<screen>-<width>-<scheme>@<dpr>.jpg` : side-by-side, **left = before (black bar), right = after (violet bar)**,
identical viewport and DPR. 202 images (180 side-by-side + 22 after-only planning day / month, FR light + dark and AR) : every screen × width × scheme at DPR 1, phone 390 at DPR 2, the EN pass
(`en-*`), the Arabic RTL pass (`ar-*`), the planning / planning-day / cockpit screens, and the home in the 5 navigation
modes (`nav-<mode>-home-*`). Most telling : `home-1440-dark@1x` (hero), `table-1440-light@1x`, `platform-1440-light@1x`
(live panel), `planning-1440-dark@1x`, `employee-390-light@2x`, `ar-modules-1440-light@1x`.

## Reference specs

The 17 reference specs on a **fresh** `leezr_recipe_one1` built by `scripts/recipe/reference-env.sh` from this branch
(schema 13578f5a…, data a11b66d3…) : **61 passed / 61** on the build of `f0d6d89a`, and again **61 / 61** on the build of
`cf953080` (final gate, fresh clone ; 0 failed, 0 flaky, 14.8 min, 1 worker). The last-round commits (`c917b315` →
`45ca48cd` : planning CSS, hero / section tokens, palette parity, spec) were then rebuilt and checked with
`planning-smoke-recipe` 3/3 and the capture spec on affected screens (1440 / 1280 / 390, light + dark, DPR 1 + 2, Arabic) on a
fresh clone — the 61 were not rerun on that last build. No assertion touched ; `docs/bmad/device-manager-live-cockpit/`
and `docs/bmad/leezr-4-2-audit/data/isolation.json` restored after the runs.

## Assigned elsewhere / accepted

- **R2.2** — maximum reading width : fluid at 2560 leaves wide table gaps (`table-2560-*`).
- **R2.3** — /home CLS ≈ 0.19 (widgets after first paint), hero widgets / home band (the hero only got its minimal
  contrast fix here).
- **Employee** — mobile navigation and truncated tab labels (« Aujourd'hui », « Documents » at 390, before too),
  permission-aware messages (toast above).
- **Accepted, non-blocking** : Inter not subset (344 KiB upright, italic lazy) ; invoice PDF keeps Poppins (dompdf needs TTF).
- Module identity tokens : R2.4.
- Saved settings stay sovereign : a platform that saved Google Poppins, blur ON or boxed keeps them (tested above).
- Vuetify-internal `--v-medium-emphasis-opacity` 0.7 left (field labels measured and pass) ; Leezr code uses `muted`.
- Stripe.js still loaded app-wide by `@stripe/stripe-js` imports : billing lot.
- axe not installed → not run ; the design gates impeccable / ui-ux-pro-max / taste / unslop were **not** run.
