# R2.2 — LEEZR ONE application shell : reception

Branch `leezr-one/r2.2` (from `d1cfc805`, accepted R2.1). Scope : side navigation, top bar, phone navigation, page frame,
Platform theme settings preserved, the 4 contrast hits of the modules search animation. Out of scope (untouched) : R2.3
cockpit / home body, R2.4 catalogue and the place of « Modules », R2.5 signup, Growth Engine, P500.

## Visual reference and scale factor

The sovereign reference is the owner's vector sketches `R2-leezr-one/reference-sketches/svg-originals/` (commit
`52121e15`) : `accueil-cockpit.svg` (680 × 410, shell + home), `nav-config-1/2/3.svg` (150 × 210 : light / semi-dark ink /
dark). The later PNG mock-ups (`accueil-*.png`) are secondary.

**Comparison factor k = 1440 / 680 = 2.118** — the SVG composition (680 × 410) drawn as a 1440 px desktop. It is the
factor the three-way captures use (the SVG is rendered at the capture's width). **It is not a sizing rule** (ChatGPT
directive, 17/12) : the design system's tokens set the dimensions. The shell keeps the sketch's PROPORTIONS at the
design-system scale **s = 0.86 × k = 1.82** (≈ 1440 / 790), chosen so the working surface stays R2.1's : the rail is
R2.1's 260 px, the page keeps 1100 px at 1440 (1058 px with k). A first pass at k (rail 302, bar 83, labels 21 px) is
kept in the captures as the rejected alternative (`captures/rail/`).

| SVG (units) | × k (comparison) | Token (× s, CSS px) | Where |
|---|---|---|---|
| rail 143 wide | 303 | **260 px** (= R2.1, 940 / 1100 / 1580 px of page at 1280 / 1440 / 1920) | `_template.scss:5`, `--lz-rail-w` `_shell.scss` §0 |
| top bar 39 high | 83 | **72 px** (64 under 1280, 60 phone) | `--lz-topbar-h` `_shell.scss` §0 |
| wordmark `leezr.` 25 / 700 / -1 | 53 | **46 px 700, -0.04em** at x 30 | `.lz-nav-head__wordmark` |
| context card 123 × 37, rx 7, at y 51 | 260 × 78 | **224 × 68 px, radius 13** at y 93 | `.lz-ctx`, `.lz-ctx__card` |
| avatar r 10 ; name 9 / 600 ; detail 7.5 | 42 ; 19 ; 16 | **36 px ; 16 px 600 ; 14 px** | `.lz-ctx__mono/__name/__detail` |
| pill 123 × 25, rx 5 ; pitch 28 | 260 × 53 ; 59 | **224 × 46 px, radius 10 ; pitch 51** | `.nav-items`, `.nav-link > a` |
| icon 9 ; label 10 / 400 at x 40 | 19 ; 21 ; 85 | **icon 20 px ; label 18 px 400 at x 68** | `.nav-item-icon`, `.nav-item-title` |
| breadcrumb 9 (current 600) | 19 | **16 px, current 600 ink ; 40 px gutter** | `.lz-trail`, `--lz-page-pad-inline` |
| avatar r 11 | 47 | **40 px in a 44 px target** | `UserProfile.vue:49`, `.lz-account` |
| Paramètres y 386 (foot) | — | hub entry pinned to the foot | `.nav-link:has(.lz-nav-hub)` |

Why 260 and 72 (proposed range : rail 240–264, bar 64–72) : 260 is R2.1's rail, so the working surface does not shrink
(only the page gutter grew, 24 → 40 px, per the sketch) ; it is also the narrowest rail that keeps « Planning & temps »
on one line beside its chevron at the 18 px label (240 would need labels under 17 px, losing the sketch's presence).
72 is the sketch's 39 units at s and gives the 40 px avatar its 44 px target. Before / after at 1280 / 1440 / 1920 : `captures/rail/`.

Colours, from `nav-config-1/2/3.svg` (expressed with palette tokens, so a saved brand colour still drives them) :

| Config (Platform setting) | Rail | Card + active pill | Labels | Current page / avatar |
|---|---|---|---|---|
| light (default) | surface #FFFFFF | brand tint #EAE7FC | ink | primary-on-tint / primary |
| semi-dark (`semi_dark`) | **`contrast` ink** (#1E1B33 sketch ; #191734 for the default brand) | ink + 13 % white (#39354F) | white | lilac = primary 45 % + white (#B5AEF4) |
| dark (theme dark) | surface #2F3349 | surface + 10 % white (#414459) | white | lilac |

`_shell.scss` §0 (`.v-theme--light`, `.v-theme--dark`, the semi-dark ink scope `.v-theme--light .v-theme--dark`).

## Changes (file:line)

| Area | Where |
|---|---|
| Shell stylesheet (tokens, rail, overlay breakpoint, top bar, horizontal, phone bar + sheet, page frame, motion / forced colours) | `resources/styles/leezr/_shell.scss` §0 :10, §1 :99, §3 :416, §4 :583, §5 :647, §6 :821, §7 :858 ; imported `styles.scss` |
| Template proportions (rail 260, collapsed 80, bar 72) — the documented override point, @core / @layouts untouched | `resources/styles/variables/_template.scss:4-12` |
| Pure navigation helpers (bar selection, hub, group landing, trail, monogram) + 9 unit tests | `resources/js/core/navigation/shellNav.js:6-76`, `tests/js/shell-nav.test.mjs` |
| Rail head : the `leezr.` wordmark (46 px, -0.04em ; `l.` monogram when collapsed) + collapse toggle (aria-pressed) | `ShellNavHeader.vue`, `BrandLogo.vue` (`compact`) |
| Context card (company + role, or Platform space ; a switch menu when the user has several companies — the company switch existed in the store, it had no visible entry) | `ShellContextCard.vue` |
| Breadcrumb derived from the server's navigation (`<nav aria-label><ol>`, `aria-current="page"`) | `ShellTrail.vue` |
| Phone bar (≤ 5 tabs, server order, a group tab opens its main page) + « Plus » sheet (context, the groups' other pages, the rest) ; Escape closes it, focus back on « Plus » ; semi-dark honoured | `ShellBottomBar.vue:45,54-75` |
| Layout wiring (slots, top bar row : menu button < 1280, brand < 1280, trail, R2.1 search, tools, bell, account) | `DefaultLayoutWithVerticalNav.vue:87-142`, `PlatformLayoutWithVerticalNav.vue:38-41`, both `*WithHorizontalNav.vue` |
| Hub entry (Réglages) pinned to the rail's foot, keyboard order unchanged | `useCompanyNav.js:70` (icon mark), `_shell.scss` `.nav-link:has(.lz-nav-hub)` |
| Transverse tools (language, theme, shortcuts, help) behind ONE round action at every width ; a row opens its tool | `NavbarGlobalWidgets.vue` (`openTool`, `data-test="navbar-more"`) |
| Bell : unread count on the badge (9+), accessible name with the count | `NavBarNotifications.vue:126-131` |
| Account : 48 px initials avatar, one labelled button (« Menu du compte ») | `UserProfile.vue:44-49`, `PlatformUserProfile.vue:27` |
| Search : **R2.1 trigger restored byte for byte** (owner) ; only its place moves (after the trail) | `CompanySearchBar.vue`, `NavSearchBar.vue` = `d1cfc805` |
| Page frame : gutters 40 / 28 / 24 / 16 ; reading pages ≤ 1600 px, start-aligned ; operational pages full width (`meta.pageWidth: 'full'` : planning, HR cockpit, time, live devices) ; boxed = a 1240 page box | `default.vue:88-89`, `platform.vue:83`, the 4 `definePage` |
| Overlay breakpoint unchanged (template `lg`) : rail from 1280, drawer below, bottom bar under 600 | `themeConfig.js` = `d1cfc805` |
| Modules search : the rotating suggestion slides without fading (+ reduced motion) | `pages/company/modules/index.vue:2253-2262` |
| White focus ring on the brand band restored (R2.1 rule was out-specified) | `_foundation.scss` `.lz-hero--workspace :focus-visible` |
| i18n `appShell.*` (fr / en) | `locales/fr.json`, `locales/en.json` |
| Recipe : shared audit toolkit (from the R2.1 spec, unchanged), R2.2 capture spec (matrix / configs / roles / probe) | `tests/e2e/support/leezr-one-audit.js`, `tests/e2e/r22-shell-captures-recipe.spec.js` |

## Gates

| Gate | Result |
|---|---|
| `node --test tests/js` | **160 / 160** (incl. 10 new `shell-nav` tests and 4 `relative-time` tests) |
| PHP `--filter 'Invariant\|Architecture\|Boundary\|R0Recipe\|Theme\|Typography\|R21Foundation\|Mf6'`, final build, ephemeral `APP_KEY` | **179 tests, 0 failure** (173 carry PHPUnit's doc-comment deprecation warning) |
| Pint | no PHP file changed (repo-wide `pint --test` failures are pre-existing migrations) |
| ESLint, the touched / new JS-Vue files (per file vs `7c86fc57` : equal or fewer everywhere) | files existing on R2.1 : **757 → 748** ; new files : 4 (spec-style rules, same as the R2.1 recipe) |
| The 17 reference specs (61 tests), fresh clone `leezr_recipe_two1`, build identity head `f24a5681` (0 uncommitted front files) | **61 / 61** (15.1 min) on the final build ; 61 / 61 (14.3 min) on `2e52f305` ; earlier 61 / 61 (15.8 min) on the reception commit. A first run gave 60/61 : `mf5-roles` timed out on « Thème d'affichage » (the switcher is now in the tools menu) ; its helper opens the menu first, behaviour identical, then 61/61 |
| Targeted after the last fixes (`d356a215`) | `smoke-critical-recipe` **10 / 10** ; `audit842-cockpit855-recipe` (Platform cockpit, on a `leezr_audit_*` clone of the fixture) **4 / 5** : the governance test cannot log in `roles-only@leezr.com`, an account the fixture does not hold (the recipe expects a clone of DEV) — a data precondition, failing before any screen ; R2.2 matrix **7 / 7**, semi-dark **2 / 2** ; PHP filter + `Adr842` **0 failure** ; node **161 / 161** |
| R2.2 recipe (`r22-shell-captures-recipe`), re-run on the final build (`native/`, `audit/`, composites regenerated) : matrix 7/7, roles 1/1 (search, ⌘K, bell, account, Plus sheet : Escape closes, focus back), 7 configs 2/2 each, states 1/1 | **all green**, no page error |
| Non-reference specs adapted to the shell (same behaviour, new access path) | `e3r-r2` 4/4 · `platform-nav-modular` mobile test green (tests 1, 3, 4 already fail on the R2.1 build) · `ui962-h3-journeys` and `me2-journeys-employee` : navigation helper only, see open points |

## Measures (R2.1 → R2.2)

Full tables : `audit/measures.md` ; raw : `audit/*.json` (before = R2.1 build `d1cfc805`, after = this branch ; 118 audited
screens : FR light + dark, EN, AR ; 2560 / 1920 / 1440 / 1024 / 390).

| Measure | R2.1 | R2.2 |
|---|---|---|
| Text contrast failures (incl. text on gradients, 140 measured) | 0 | **0** |
| Hover failures (444 hovered texts) | 0 | **0** |
| Page horizontal scroll (all screens, also 320 px probe) | 0 | **0** |
| Focus stops without a visible ring ≥ 3 : 1 | 0 / 250 | **0 / 250** (the dark Modules board CTA, 2.83 : 1 once reachable, fixed : lilac ring on dark grounds) |
| Text under the minimum size | 2 | **0** |
| Modules rotating suggestion, 40 frames × 2 schemes | min 1 : 1, **6 + 6 frames failing** | min **4.98** (light) / **6.63** (dark), **0 failing** |
| Rail width / entry height (1440) | 260 / 38 | **260 / 46** (sketch × 1.82) |
| Top bar height (1440 / 1024 / 390, incl. 1 px hairline) | 54 / 54 / 54 | **73 / 65 / 61** |
| Page at 1440 / reading page at 2560 : x / width | 284 / 1132 · 284 / 2252 (stretched) | **300 / 1100 · 300 / 1600** (capped, start-aligned) |
| Phone bar (390) | none (drawer) | company 4 tabs + Plus · Platform 4 + Plus · employee 3 tabs ; ≥ 44 px targets, safe-area insets |
| Type roles off-step | 8 | the 46 px wordmark (the sketch's proportion ; the R2.1 table expects 34) + 12/700 table captions (pre-existing) |
| Overflow items (all audited screens) | 34 | **0** (16 before the MF-DS control fixes ; the last 6 were the Platform health labels, now wrapped) |
| New overflow items | — | **0** (Platform « 2 Factures en retard de plus de 7 jours », truncated at 1440 by the 40 px gutter, now wraps) |

### Overflow : 0

The last items were the Platform health panel's service labels (« Intelligence artificielle », « Détection de
présence », « Presence detection », cut 19 – 39 px at 1440 behind a `title`) and an EN KPI label : a hover tooltip is
not reachable on touch or by keyboard, so they now wrap on two lines (`CockpitHealth.vue`, `AppKpiTile.vue`) ; the
panel's own title « Santé de la plateforme », cut at 1280, wraps too (`AppLivePanel.vue`). No page scrolls horizontally,
and the guard's `scrolls` rule keeps desktop tables inside their card.

## Captures

- `captures/svg/` — **real | SVG rendered at the same width | gap (50/50 overlay)** : accueil default light / dark /
  semi-dark 1440, accueil 1024, Platform and employee semi-dark 1440, and the rail against `nav-config-1/2/3` (498 px).
- `captures/*.jpg` — R2.1 | R2.2 | PNG mock-up : matrix screens, the 7 Platform configurations (default, semi-dark,
  collapsed, horizontal, bordered, boxed, teal), roles, open actions, EN, AR (RTL).
- `captures/rail/` — rail 302 / bar 83 (× k, rejected) vs 260 / 72 (design system) at 1280, 1440, 1920.
- `captures/documents/` — the owner's Documents page, before (R2.1 build = DEV source) / after, 1440 and 390 (PNG + composite).
- `captures/guard/` — every screen and variant of the permanent geometry guard.
- `captures/native/` — **uncompressed PNG, one per screen or state** : 36 screens × light / dark at deviceScaleFactor 2
  (1440 and 390), the same at 1x, and 28 open states at 2x (tools menu, bell, account menu, 1024 drawer, phone « Plus »
  sheet ; company, employee, Platform ; light and dark).

## Remaining gaps against the SVG, with their justification

| Gap | Justification |
|---|---|
| Body type is Inter (R2.1 foundation), the SVG uses the system UI font | R2.1 accepted Inter ; the sizes keep the sketch's ratios (× 1.82). |
| Shell 14 % smaller than the SVG drawn at 1440 (× 1.82 instead of × 2.118) ; label column 5 px tighter (x 68 vs 73) | Design-system scale (ChatGPT, 17/12) : R2.1's working surface kept ; « Planning & temps » on one line beside its chevron. |
| Group chevrons, Platform section captions, badges | Real navigation semantics (groups, Platform sections, counts) the sketch does not draw ; kept, muted. |
| Top bar keeps the language/theme/shortcuts/help menu (one round action), the bell and the employee clock | No capability may be removed ; the sketch's single round action + avatar is matched by grouping, not by deletion. |
| Search = R2.1 format (icon + text + ⌘K, no grey field) | Owner directive : the current search bar is kept exactly ; only its position changed. Measured at 1440 (home, owner) : R2.1 build trigger 359 × 38 at x 297, final build **359 × 38** at x 851 ; text 277 × 22, 14 px / 400, rgb(105,103,114) on both ; transparent, no border, icon + ⌘K key 32 × 27 on both. The SVG mockup draws a grey field (#EAE9EF) 189 × 23 in its 680 viewBox = **400 × 49 at x 932** once scaled ×2.118 : the gap (no grey field, 41 px narrower, 11 px lower) is the owner's choice, not a defect. |
| No « Modules » entry with its dot, no separator | « Modules » placement is R2.4 (not moved here) ; menus stay the server's. |
| Page body : home hero, « Votre journée » band, priorities, side panel, page titles (SVG 49 px) | R2.3 cockpit / home and page headers are out of R2.2 scope ; real data only. |
| Rail scrolls on Platform at 900 px height (11 entries + 5 captions at a 51 px pitch) | The sketch's pitch is kept ; the rail scrolls (focusable thumb with a visible ring) rather than shrinking the type. |
| Under 1280 the rail is a drawer (the secondary PNG mock-up `accueil-light-1024` shows a rail) | A rail at 1024 keeps 708 px of content (truncations measured in tables, settings, planning with the first pass) ; the template breakpoint is kept. |
| `catalogue-mobile.svg` | R2.4 (catalogue) — not applied. |
| `nav-config-1/2/3` drawn at a larger scale than `accueil-cockpit` (their labels read ≈ 26 px at the rail's width) | Proportions come from `accueil-cockpit` (one k for the whole shell) ; the nav configs give the colours. Their « Entreprise » detail is the real role (« Propriétaire ») and their menu the server's. |
| Top bar measures 73 px (72 + the 1 px hairline) | The hairline is the bar's lower edge, as in the sketch's separation line. |

## UI quality alert (architect, 17/12) — defects fixed at the source

Owner's page `/company/documents/people?view=generated&employee=2`. Both defects **predate LEEZR ONE** : before this fix the page, its
components and `@core` were byte-identical between `7bfd2d2e` (the DEV candidate) and the R2.2 base `d1cfc805`, and the
R2.1 build shows them (`captures/documents/before-*`). Classification (ChatGPT, 17/12) : overlap, misalignment, insufficient
contrast, inaccessible control = forbidden ; truncation only if intentional AND the full text is offered.

| Defect | Cause (canonical component) | Fix (source) | Before 7bfd2d2e ? |
|---|---|---|---|
| « Demandes en cours / Documents générés » labels overlap and leave their buttons | `@core` `_button.scss:226` sizes every `VBtnToggle` button as a fixed square (52 / 44 / 36 px `!important`, made for icon toggles) ; billing had patched it locally | `styles/leezr/_controls.scss` (new MF-DS controls layer) : worded toggle buttons take their label's width, a long / translated label wraps inside a taller button ; icon toggles keep the square ; billing's local patch removed ; `ProfileEditor` icon toggle marked `icon` | yes (also the Planning coverage toggle « Récurrent / Ponctuel ») |
| « Du / Au » labels above the date filters push them 23 px below the other filters | `AppTextField type="date"` with an outside label in a filter line | `AppDateField` gains `inline-label` (label inside : placeholder + accessible name + calendar icon ; readable localised date instead of « jj/mm/aaaa ») ; used by the HR documents filters ; the Documents search menu moves to `AppDateField` too | yes |
| Page-header search hint cut (« Rechercher un docum… », 111 px of room for 258) | inline width 200–320 px on the field | canonical `.lz-search-field` sizing + a short hint (« Document, personne… ») | yes |
| Requests filters on a phone : « Filtrer par statut / type » cut (63 px) | two selects side by side at 390 | stacked on a phone | yes |
| Settings hub on a phone : entry titles cut, hints clamped | Vuetify clamps two-line list items | two / three-line list items wrap their title ; a `text-wrap` subtitle is not clamped (`_controls.scss`) | yes |
| Leave / employee section tabs on a phone : « Justificatifs & dossiers » cut, then (first fix) « Aujourd'h / ui » broken mid-word | `AppSectionNavigation` mobile label on one line | two-line label in whole words (hyphenated in the page language when a word is longer than its tab), full label in `title` beyond that | yes (the mid-word break was introduced by the first R2.2 fix and removed) |
| Dark Modules board CTA focus ring 2.83 : 1 | R2.1's primary ring on a dark board | lilac ring on dark grounds (`_controls.scss`) | yes (reached by the keyboard walk since R2.2) |
| Platform « 2 Factures en retard de plus de 7 jours » truncated at 1440 | `text-truncate` on an attention line | wraps (`_DashboardOverview.vue:205`) | no — R2.2 (wider page gutter) |
| Long / translated toggle labels cut top and bottom (found by the independent counter-check) | `@core` also fixes the toggle GROUP's height (66 / 58 / 50 px) | the group grows with its tallest button (`_controls.scss`) | yes |
| Home dashboard : KPI descriptions cut mid-line, the compliance gauge cut (176 px of a 332 px widget shown) | fixed-height dashboard rows (`grid-auto-rows`) | read-only dashboards : rows grow to their tallest widget (`DashboardGrid.vue`, `dashboard-grid--fit`) ; edit mode keeps fixed rows for the drag maths ; a narrow compliance tile lists its breakdown on one column | yes |
| Card headers on a phone : « D… », « Fil… » | Vuetify's one-line card title and subtitle squeezed by the header action | card titles / subtitles wrap ; under 600 px the action goes under the text (`_controls.scss`) | yes |
| Planning filter line : search 30 px, toggle 50 px, « Filtres » 38 px ; 13 / 14 / 15 px type | compact fields, Vuexy's framed toggle and a default button side by side | a filter line speaks 38 px and 14 px (`_controls.scss`, rule on lines mixing compact fields with buttons / toggles) | yes |
| Home « À traiter » titles, compliance captions cut at 1280 / 390 | one-line list titles, `text-truncate` | list titles wrap ; captions wrap | yes |
| People and Platform companies search hints cut | fixed field widths | `.lz-search-field` / a 17.5 rem minimum | yes |
| Platform widget titles / subtitles and health cells « Intelligence ar… » | `text-truncate` in fixed tiles | intentional ellipsis kept, full text in `title` (allowed : truncation + full text offered) | yes |
| Platform companies « Dernière activité : dans 2 947 365 s » (a date 34 days ahead) | a local relative-date helper (also copied in the Platform activity feed) took every future date for « under a minute » and printed seconds | both use the canonical `cockpitFormat.relativeTime` (past and future, seconds → years, interface language) ; `tests/js/relative-time.test.mjs` (large future / past values, units, locale) | yes |
| *Second independent counter-check (17/12) :* | | | |
| Wrapped titles / toggle labels could break mid-letter | the first R2.2 wrap rules used `overflow-wrap: anywhere` | whole words everywhere (`break-word` + `hyphens: auto`) in `_controls.scss` | no — introduced and fixed within R2.2 |
| Documents tables 7 – 40 px wider than their card at 1280 (Actions column half shown, a desktop scrollbar) | Vuetify's 16 px cell inset in a 938 px page column | 12 px cell inset between 600 and 1439 px (`_controls.scss`, data tables) | partly — 8 px over on the R2.1 build, 40 px with R2.2's page column (40 px gutters of the maquettes) |
| Planning week grid 22 px wider than its card at 1280 (« Total » cut) | the grid's own 960 px minimum | 936 px (`_WeekGrid.vue:556`) | no — R2.2's page column (fitted on R2.1) |
| Read-only home : a KPI beside the gauge stretched with its value floating midway ; KPI context cut to one word on a phone | row-fit (above) stretches tiles ; compact KPIs clamp their context to one line | on read-only dashboards a compact KPI keeps two context lines and its content at the top (`_controls.scss`) | partly — the stretch came with R2.2's row-fit |
| Employee « Ma journée » : a red error toast over the header on every visit | `MyWork.vue` loaded the incidents panel without its module (403 `/me/work-incidents`) | the panel loads only when `workforce_incidents` is active — the guard ADR-804 already used for leave | yes (functional ; `aad8f1a9`) |
| Platform health : « Détection de présence » with a bare dot icon | no icon mapped for `presence_detection` | `tabler-user-scan` (`CockpitHealth.vue:15`) | yes |
| Platform billing : « 3 120,00 / € » broken over two lines | a title-size amount wider than a quarter-width card | the amount stays on one line, sized to its card (`min(1em, 12cqi)`, `_BillingDashboard.vue`) | yes |
| Platform companies : filters on two misaligned rows at 1440 | a `VSpacer` squeezing the filter group | the group takes the rest of the line ; a select wrapping alone keeps a filter's width (`.lz-filter-field`) | yes |
| People : the tools button wraps alone to the left of a second line | `VSpacer` before it ; select basis 190 px | tools stay right (`ms-auto`), selects 11 rem : one line at 1440 | yes |

## Permanent guard (MF-DS / Design Guardian)

`tests/e2e/ui-geometry-guard.spec.js` + `tests/e2e/support/ui-geometry.js` — versioned, part of every release
reception from now on, like the reference specs. It runs on the main Company screens (home ; Documents : to do,
company, people, generated ; people ; leave ; planning ; settings) at **1280, 1440 and 390**, **FR and EN**, then with
every toggle / tab / segmented / chip label stretched to a long, translated-length label (long + dynamic content) ; the
Platform (overview, companies, billing, settings) and the employee's own space at 1440 and 390. It asserts, with the
element and its text in the failure : no sibling overlap, no label outside its control, no text cut by a box hiding its
overflow, no truncation without the full text in a title, no clipped placeholder, the fields / buttons / toggles of one
visual line at the same top, height and type size, icons on their control's centre line (± 2.5 px), one type size per
group. Full-page screenshots of every screen and variant
are written for human inspection (`E2E_OUT/ui-geometry`, default `test-results/ui-geometry`).
A stand-alone component matrix page is not shippable here (lab pages are `devOnly`, absent from the built product the
E2E runs against) : the guard stresses the real components in place instead.

| Run | Result |
|---|---|
| R2.1 build (= DEV source), home + Documents | **fails** : spills (toggle labels), filter line (Du / Au @572 vs @549), placeholder, clipped home tiles |
| Rule added after the second counter-check : from 1280 a data table has no horizontal scrollbar (`scrolls`) | verified : flags the Documents table 8 px over on the R2.1 build at 1280 ; 0 on this branch |
| This branch (`90e07c66`), 22 runs : Company and Platform × 1440 / 1280 / 390 × FR / EN / AR, Company long labels at 1440 and 390, employee at 1440 and 390 (178 screen states) | **22 / 22 green**, 0 finding (companies page re-checked on `d356a215` : 22 / 22) ; screenshots `captures/guard/` (findings JSON alongside) |

## Tooling actually used

- Playwright (Chromium) : the R2.2 recipe, the geometry guard, the reference specs ; measures in `audit/`.
- `ui-ux-pro-max` : its real script `scripts/search.py --domain ux` was run (sidebar width, segmented control, filter
  bar dates, truncation) ; retained : « Essential Text Truncation — wrap, stack or give a full-detail path » and « Chip
  Collection Reflow — wrap, never clip », applied as wrap-first rules.
- Not run, because their tooling does not exist in the repository : the `impeccable` CLI (`scripts/impeccable` absent),
  `unslop` and `taste-skill` (instructions only, no script). No check of theirs is claimed.
- Independent counter-check : two passes by a separate agent that had only the rules and the real rendered screenshots
  (no access to my conclusions), each run against the current build.
  - First pass : 10 findings (long toggles cut by `@core`'s group height, card titles « D… », clipped home tiles, the
    planning filter line, Platform truncations…). All fixed at the source, and the guard was strengthened to catch them
    (clipped text, untitled truncation, mixed filter lines, Platform and employee runs).
  - Second pass, on the 10 / 10 green guard : 14 findings. The guard was green, so it was blind to these. Fixed : mid-word breaks,
    desktop table scrollbars at 1280 (new guard rule `scrolls`), the error toast (a functional bug), the KPI tile stretch
    and one-word context, the missing health icon, the billing amount break, the companies and people filter rows.
    Kept, with the reason :
    - tables on a phone scroll horizontally, a controlled overflow by design;
    - scrolling tab / chip rows are slide groups with arrows;
    - « Intelligence ar… » and the KPI descriptions at 1280 are intentional ellipses, with the full text in `title`;
    - the health grid scrolls inside its resizable widget;
    - the gauge's « Rôle le plus exposé » wraps over 3 lines in a half-width phone tile (a wrap, not a cut);
    - the billing sparkline's diagonal is the data (flush, 16 % opacity, by design);
    - « Dernière activité : dans 2 947 365 s » is the clone's fixture dated in the future, shown without a unit. That is a
      functional formatting issue outside R2.2's perimeter and is reported in the open points.
  - What the guard still cannot see, and only a human or agent review of the captures can : a word broken mid-letter, a
    transient toast, a value that is wrong rather than misplaced.

## Not verified / open points

- **Reference spec changed (selector path only)** : `mf5-roles-recipe` `theme()` opens `navbar-more` when the theme
  switcher is not visible, then closes the menu ; same change in `mf4-recipe` and `mf3b-captures` (not run).
- **Spec changes outside the 17 reference specs** (selectors / access path only ; assertions unchanged) :
  `e3r-r2` (desktop tools are in `navbar-more` ; the phone drawer test now drives the bar + « Plus » sheet, Escape, focus
  back) · `platform-nav-modular` (phone : bar + sheet) · `ui962-h3-journeys` (`navTo` on phone : bar or sheet) ·
  `me2-journeys-employee` (`openNav` opens « Plus » when present ; the time link uses `:visible`). `ui962` and `me2` were
  not run end to end on this branch.
- The rail scrollbar thumb (Platform, 900 px height) is focusable (perfect-scrollbar) : ring fixed to the nav ink ; making
  it non-focusable would touch @layouts.
- Not verified : a real iPhone (safe-area insets checked only in emulation), VoiceOver / TalkBack, Safari and Firefox
  (Chromium only), the multi-company context switch (no clone user has two companies : the menu renders, unexercised).
