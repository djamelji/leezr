# R2.1 — LEEZR ONE graphic foundation : reception

Branch `leezr-one/r2.1` (from `7bfd2d2e`), local commits only, not pushed. Scope : fonts, type scale, ink/muted colour,
canvas and hairlines, default theme settings, hero clean-up. No R2.2+ work (no home redesign, no module identity).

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
| Dark white-on-brand button readable | `resources/styles/styles.scss:210` |
| Platform nav section titles : muted, 12px (was 11px at opacity .6 → 1.6:1) | `resources/js/layouts/components/PlatformLayoutWithVerticalNav.vue:97-101` |
| `rgba(on-surface, medium-emphasis)` → `rgb(muted)` in 36 Leezr-owned components ; lz27 tertiary text | e.g. `AppStatStrip.vue:105`, `LzrApexChart.vue:152`, `_lz27.scss:18`, `modules/index.vue` |
| Weights 650/550 and 31.68px removed (5 occurrences → 0) | `_identity.scss`, `AppKpiTile.vue`, `AppPageHeader.vue`, `_PeopleSpace.vue`, `modules/index.vue` |

## Tests

- `node --test tests/js/` : **142/142** (6 new R2.1 palette tests : canvas, derived values, muted ≥ 4.5:1 for every brand and mode, status colours unchanged, overrides follow, PHP mirror).
- `php artisan test --filter 'Invariant|Architecture|Boundary|R0Recipe|Theme|Typography|R21Foundation|Mf6'` : **175 tests, 0 failure** (169 « warnings » = the worktree has no `.env` file).
  `tests/Feature/R21FoundationDefaultsTest.php` (11 tests) : defaults with nothing saved, saved/partial values kept, canvas, Inter default, Google/uploaded/explicit families kept, no-build fallback, seeder no-overwrite, page preload.
- Wider `--filter 'Seeder|SystemSync|PublicTheme|Pdf|Invoice|Settings'` : all green except 3 `Adr853PdfsigOpenBasedirTest` — environmental (the test runs `php -d open_basedir=<worktree>` and `vendor` is a symlink outside the worktree).
- Pint : clean on changed PHP. ESLint on the 44 changed JS/Vue files : 184 errors at base → **176** after ; the only file with more is the new spec (2 × `import/extensions`, repo convention).
- Reference browser specs : see « Reference specs » below.

## Measured reception (base clone `leezr_recipe_one0` at 7bfd2d2e vs `leezr_recipe_one1` on the branch, same seed)

Spec : `tests/e2e/r21-foundation-captures-recipe.spec.js` — 7 screens over the three spaces
(Platform : dashboard, companies table ; Company : home, modules, people table, settings form ; Employee : my-space/today),
6 widths (2560/1920/1440/1280/1024/390) × DPR 1/2 × light/dark, FR + EN pass, 5 navigation modes, audits at 1440 and 390.

| | before | after |
|---|---|---|
| Font families rendered | Poppins 1222, Georgia 8 | Inter 1214, wordmark 28 |
| Distinct size/weight couples (all audited screens) | 36 (incl. 24/650, 30/650, 32/650, 31.68/700, 34.56/700, 48/700) | 30 (no 650/550, no 31.68) |
| Visible text under 4.5:1 (42 audited screens) | 140 | 23 |
| Truncated / clipped elements | 29 | 21 — **0 new** on any screen ; no page horizontal scroll |
| External requests | fonts.googleapis.com, fonts.gstatic.com (Poppins + Public Sans), Stripe | Stripe only — **0 font request off-site** ; fonts = `/build/assets/InterVariable.woff2` + wordmark TTF |
| CLS /login (3 cold runs) | 0.0004–0.0005 | 0.0001 |
| CLS /home (3 cold runs) | 0.1915 | 0.187–0.188 |

The /home CLS is not font-driven (it barely moves when the font changes : data widgets arriving after first paint) ;
a metric fallback (size-adjust) was therefore not added — evidence-free complexity. Italic is never preloaded.

Remaining 23 contrast hits : `secondary` theme colour #808390 on buttons/date chips (3.3–3.8:1, Vuexy theme colour,
unchanged by brief), and the modules search placeholder's animated suggestion caught mid-fade (false positive).

### Per-screen audit (couples / sizes / contrast fails / tabular digits / overflow)

### light
| screen | couples before→after | sizes before→after | fails (text<min) before→after | tabular digits (yes/no) before→after | overflow items before→after (new) | page scroll-x after |
|---|---|---|---|---|---|---|
| employee-1440 | 10 → 13 | 6 → 8 | 2 → 0 | 6/2 → 6/2 | 0 → 0 (0) | 0 |
| employee-390 | 9 → 11 | 5 → 8 | 0 → 0 | 2/1 → 2/1 | 3 → 2 (0) | 0 |
| form-1440 | 9 → 9 | 6 → 6 | 2 → 0 | 0/0 → 0/0 | 0 → 0 (0) | 0 |
| form-390 | 7 → 7 | 5 → 6 | 0 → 0 | 0/0 → 0/0 | 2 → 1 (0) | 0 |
| home-1440 | 10 → 13 | 6 → 9 | 2 → 0 | 5/5 → 10/5 | 0 → 0 (0) | 0 |
| home-390 | 9 → 8 | 5 → 6 | 0 → 0 | 5/3 → 5/3 | 0 → 0 (0) | 0 |
| modules-1440 | 13 → 11 | 9 → 7 | 7 → 1 | 3/0 → 3/0 | 0 → 0 (0) | 0 |
| modules-390 | 12 → 12 | 8 → 7 | 3 → 1 | 3/0 → 3/0 | 0 → 0 (0) | 0 |
| platform-1440 | 23 → 19 | 12 → 10 | 8 → 1 | 4/22 → 4/22 | 4 → 3 (0) | 0 |
| platform-390 | 10 → 9 | 6 → 6 | 1 → 1 | 0/7 → 0/8 | 2 → 2 (0) | 0 |
| platform-table-1440 | 10 → 11 | 7 → 7 | 7 → 0 | 34/1 → 34/1 | 0 → 0 (0) | 0 |
| platform-table-390 | 6 → 6 | 4 → 6 | 0 → 0 | 5/1 → 5/1 | 0 → 0 (0) | 0 |
| table-1440 | 11 → 12 | 7 → 7 | 7 → 2 | 18/6 → 19/5 | 0 → 0 (0) | 0 |
| table-390 | 9 → 10 | 6 → 7 | 5 → 2 | 3/5 → 4/4 | 0 → 0 (0) | 0 |

### dark
| screen | couples before→after | sizes before→after | fails (text<min) before→after | tabular digits (yes/no) before→after | overflow items before→after (new) | page scroll-x after |
|---|---|---|---|---|---|---|
| employee-1440 | 10 → 13 | 6 → 8 | 3 → 0 | 6/2 → 6/2 | 0 → 0 (0) | 0 |
| employee-390 | 9 → 11 | 5 → 8 | 0 → 0 | 2/1 → 2/1 | 3 → 2 (0) | 0 |
| form-1440 | 9 → 9 | 6 → 6 | 3 → 0 | 0/0 → 0/0 | 0 → 0 (0) | 0 |
| form-390 | 7 → 7 | 5 → 6 | 0 → 0 | 0/0 → 0/0 | 2 → 1 (0) | 0 |
| home-1440 | 10 → 13 | 6 → 9 | 4 → 0 | 5/5 → 10/5 | 0 → 0 (0) | 0 |
| home-390 | 9 → 8 | 5 → 6 | 1 → 0 | 5/3 → 5/3 | 0 → 0 (0) | 0 |
| modules-1440 | 13 → 11 | 9 → 7 | 8 → 1 | 3/0 → 3/0 | 0 → 0 (0) | 0 |
| modules-390 | 12 → 12 | 8 → 7 | 3 → 1 | 3/0 → 3/0 | 0 → 0 (0) | 0 |
| platform-1440 | 23 → 19 | 12 → 10 | 9 → 1 | 4/22 → 4/22 | 4 → 3 (0) | 0 |
| platform-390 | 10 → 9 | 6 → 6 | 1 → 1 | 0/7 → 0/8 | 2 → 2 (0) | 0 |
| platform-table-1440 | 10 → 11 | 7 → 7 | 8 → 0 | 34/1 → 34/1 | 0 → 0 (0) | 0 |
| platform-table-390 | 6 → 6 | 4 → 6 | 0 → 0 | 5/1 → 5/1 | 0 → 0 (0) | 0 |
| table-1440 | 11 → 12 | 7 → 7 | 8 → 2 | 18/6 → 19/5 | 0 → 0 (0) | 0 |
| table-390 | 9 → 10 | 6 → 7 | 5 → 2 | 3/5 → 4/4 | 0 → 0 (0) | 0 |

### en
| screen | couples before→after | sizes before→after | fails (text<min) before→after | tabular digits (yes/no) before→after | overflow items before→after (new) | page scroll-x after |
|---|---|---|---|---|---|---|
| en-employee-1440 | 11 → 13 | 7 → 8 | 2 → 0 | 6/2 → 6/2 | 0 → 0 (0) | 0 |
| en-employee-390 | 9 → 11 | 5 → 8 | 0 → 0 | 2/1 → 2/1 | 2 → 1 (0) | 0 |
| en-form-1440 | 9 → 9 | 6 → 6 | 2 → 0 | 0/0 → 0/0 | 0 → 0 (0) | 0 |
| en-form-390 | 7 → 7 | 5 → 6 | 0 → 0 | 0/0 → 0/0 | 2 → 2 (0) | 0 |
| en-home-1440 | 10 → 13 | 6 → 9 | 2 → 0 | 5/5 → 10/5 | 0 → 0 (0) | 0 |
| en-home-390 | 9 → 8 | 5 → 6 | 0 → 0 | 5/3 → 5/4 | 0 → 0 (0) | 0 |
| en-modules-1440 | 13 → 11 | 9 → 7 | 6 → 0 | 3/0 → 3/0 | 0 → 0 (0) | 0 |
| en-modules-390 | 10 → 11 | 7 → 7 | 3 → 1 | 3/0 → 3/0 | 0 → 0 (0) | 0 |
| en-platform-1440 | 23 → 19 | 12 → 10 | 8 → 1 | 4/21 → 4/21 | 2 → 2 (0) | 0 |
| en-platform-390 | 11 → 10 | 7 → 7 | 1 → 1 | 2/8 → 2/8 | 0 → 0 (0) | 0 |
| en-platform-table-1440 | 10 → 11 | 7 → 7 | 7 → 0 | 34/1 → 34/1 | 0 → 0 (0) | 0 |
| en-platform-table-390 | 6 → 6 | 4 → 6 | 0 → 0 | 5/1 → 5/1 | 0 → 0 (0) | 0 |
| en-table-1440 | 11 → 12 | 7 → 7 | 7 → 2 | 18/6 → 19/5 | 1 → 0 (0) | 0 |
| en-table-390 | 9 → 10 | 6 → 7 | 5 → 2 | 3/5 → 4/4 | 0 → 0 (0) | 0 |


Raw data : `audit/` (before-/after- audit, CLS and network JSON).

## Captures

`captures/<screen>-<width>-<scheme>@<dpr>.jpg` : side-by-side, **left = before (black bar), right = after (violet bar)**,
identical viewport and DPR. 142 composites : every screen × width × scheme at DPR 1, phone 390 at DPR 2, the FR/EN pass
(`en-*`), and the home in the 5 navigation modes (`nav-<mode>-home-*` : default, semi-dark, collapsed, horizontal, bordered).
Most telling : `home-1440-light@1x`, `table-1440-light@1x`, `platform-1440-dark@1x`, `employee-390-light@2x`,
`modules-1440-light@1x`, `nav-horizontal-home-1920-light@1x`.

## Reference specs

The 17 reference specs on a **fresh** `leezr_recipe_one1` built by `scripts/recipe/reference-env.sh` from this branch
(schema 13578f5a…, data a11b66d3…), final build : **61 passed / 61**, 0 failed, 0 flaky (14.8 min, 1 worker). No assertion touched ;
`docs/bmad/device-manager-live-cockpit/` restored after the run.

## NOT done (by design or open)

- Module identity tokens / module colours : manifest work, R2.4. Home redesign : R2.3 (only Georgia, halo, glow removed).
- Saved settings are sovereign : a platform that already saved Google Poppins, blur ON or boxed keeps them until an
  administrator changes them in Platform › Theme / Typography (PROD therefore changes only after that choice).
- Vuetify-internal `--v-medium-emphasis-opacity` stays 0.7 (Vuexy @core/@layouts untouched) ; Leezr components use `muted`.
- `secondary` theme colour #808390 (3.3–3.8:1 on buttons « Configurer les champs », « Plus de filtres », date chips) unchanged.
- Inter is not subset (full Latin + extended, 344 KiB upright) ; italic file shipped but only loaded if italic is used.
- Invoice PDF keeps Poppins (dompdf needs TTF ; Inter ships woff2 only).
- ar.json labels for the 5 new palette checks not added (fr/en only).
- `webfontloader` dependency left in package.json (no install allowed here) — now unused.
- Stripe.js is loaded app-wide by `@stripe/stripe-js` imports (`ImmediateSettlementDialog.vue` and others) : the only
  remaining third-party request ; switching to `@stripe/stripe-js/pure` (lazy) is a billing lot, not R2.1.
- Pre-existing, unchanged : /home CLS ≈ 0.19 (data widgets), employee mobile tab labels truncated (« Aujour… », before too),
  « fonctionnalité non activée » toast on the employee page of the seeded data set.
- axe not installed → not run ; contrast measured by the spec's computed-style scan (text over its effective background).
