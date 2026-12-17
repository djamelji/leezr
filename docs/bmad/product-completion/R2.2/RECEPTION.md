# R2.2 — LEEZR ONE application shell : reception

Branch `leezr-one/r2.2` (from `d1cfc805`, accepted R2.1). Scope : side navigation, top bar, phone navigation, page frame,
Platform theme settings preserved, the 4 contrast hits of the modules search animation. Out of scope (untouched) : R2.3
cockpit / home body, R2.4 catalogue and the place of « Modules », R2.5 signup, Growth Engine, P500.

## Visual reference and scale factor

The sovereign reference is the owner's vector sketches `R2-leezr-one/reference-sketches/svg-originals/` (commit
`52121e15`) : `accueil-cockpit.svg` (680 × 410, shell + home), `nav-config-1/2/3.svg` (150 × 210 : light / semi-dark ink /
dark). The later PNG mock-ups (`accueil-*.png`) are secondary.

**Scale factor k = 1440 / 680 = 2.118** (the 680-unit composition is a 1440 px desktop ; its 410 height = an 868 px
viewport). Every shell dimension below is the SVG coordinate × k, in CSS px :

| SVG (units) | × k | Real (CSS) | Where |
|---|---|---|---|
| rail 143 wide | 302.9 | **302 px** | `_template.scss:5`, `--lz-rail-w` `_shell.scss` §0 |
| top bar 39 high | 82.6 | **83 px** | `--lz-topbar-h` `_shell.scss` §0 (72 px under 1280, 60 px phone) |
| wordmark `leezr.` 25 / 700 / -1 | 53 / -2.1 | **53 px 700, -0.04em** at x 34, box top 28 | `_shell.scss` `.lz-nav-head__wordmark` |
| context card 123 × 37, rx 7, at y 51 | 260 × 78, 15 | **260 × 78 px, radius 15** at y 108 | `.lz-ctx`, `.lz-ctx__card` |
| avatar r 10 ; name 9 / 600 ; detail 7.5 | 42 ; 19 ; 16 | **42 px ; 19 px 600 ; 16 px** | `.lz-ctx__mono/__name/__detail` |
| pill 123 × 25, rx 5 ; pitch 28 | 260 × 53, 10.6 ; 59 | **260 × 53 px, radius 10 ; gap 6 → pitch 59** | `.nav-items`, `.nav-link > a` |
| icon 9 at x 19 ; label 10 / 400 at x 40 | 19 ; 21 ; 85 | **icon 22 px at x 38 ; label 21 px 400 at x 82** | `.nav-item-icon`, `.nav-item-title` |
| breadcrumb 9 (current 600) at x 162 | 19 ; gutter 40 | **19 px, current 600 ink ; 40 px gutter** | `.lz-trail`, `--lz-page-pad-inline` |
| avatar r 11, #EAE7FC / #5D50E6 | 47 | **48 px**, brand tint / primary-on-tint | `UserProfile.vue:49`, `.lz-account__avatar` |
| Paramètres y 386 (foot) | — | hub entry pinned to the foot | `.nav-link:has(.lz-nav-hub)` |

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
| Template proportions (rail 302, collapsed 80, bar 83) — the documented override point, @core / @layouts untouched | `resources/styles/variables/_template.scss:4-12` |
| Pure navigation helpers (bar selection, hub, group landing, trail, monogram) + 9 unit tests | `resources/js/core/navigation/shellNav.js:6-76`, `tests/js/shell-nav.test.mjs` |
| Rail head : the `leezr.` wordmark (53 px, -0.04em ; `l.` monogram when collapsed) + collapse toggle (aria-pressed) | `ShellNavHeader.vue`, `BrandLogo.vue` (`compact`) |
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
| `node --test tests/js` | **156 / 156** (incl. 10 new `shell-nav` tests) |
| PHP `--filter 'Invariant\|Architecture\|Boundary\|R0Recipe\|Theme\|Typography\|R21Foundation\|Mf6'` | **179 tests, 0 failure**, 2 skipped (as on R2.1) |
| Pint | no PHP file changed (repo-wide `pint --test` failures are pre-existing migrations) |
| ESLint, the 30 touched / new JS-Vue files | files existing on R2.1 : **757 → 748** ; new files : 4 (spec-style rules, same as the R2.1 recipe) |
| The 17 reference specs (61 tests), fresh clone `leezr_recipe_two1` | **61 / 61** (15.8 min). A first run gave 60/61 : `mf5-roles` timed out on « Thème d'affichage » (the switcher is now in the tools menu) ; its helper opens the menu first, behaviour identical, then 61/61 |
| R2.2 recipe (`r22-shell-captures-recipe`) : matrix 7/7, roles 1/1 (search, ⌘K, bell, account, Plus sheet : Escape closes, focus back), 7 configs 2/2 each, states 1/1 | **all green**, no page error |
| Non-reference specs adapted to the shell (same behaviour, new access path) | `e3r-r2` 4/4 · `platform-nav-modular` mobile test green (tests 1, 3, 4 already fail on the R2.1 build) · `ui962-h3-journeys` and `me2-journeys-employee` : navigation helper only, see open points |

## Measures (R2.1 → R2.2)

Full tables : `audit/measures.md` ; raw : `audit/*.json` (before = R2.1 build `d1cfc805`, after = this branch ; 118 audited
screens : FR light + dark, EN, AR ; 2560 / 1920 / 1440 / 1024 / 390).

| Measure | R2.1 | R2.2 |
|---|---|---|
| Text contrast failures (incl. text on gradients, 140 measured) | 0 | **0** |
| Hover failures (444 hovered texts) | 0 | **0** |
| Page horizontal scroll (all screens, also 320 px probe) | 0 | **0** |
| Focus stops without a visible ring ≥ 3 : 1 | 0 / 250 | **1 / 250** — see open points |
| Text under the minimum size | 2 | **0** |
| Modules rotating suggestion, 40 frames × 2 schemes | min 1 : 1, **6 + 6 frames failing** | min **4.98** (light) / **6.63** (dark), **0 failing** |
| Rail width / entry height (1440) | 260 / 38 | **302 / 53** (SVG × k) |
| Top bar height (1440 / 1024 / 390, incl. 1 px hairline) | 54 / 54 / 54 | **84 / 73 / 61** |
| Reading page at 2560 : x / width | 284 / 2252 (stretched) | **342 / 1600** (capped, start-aligned) |
| Phone bar (390) | none (drawer) | company 4 tabs + Plus · Platform 4 + Plus · employee 3 tabs ; ≥ 44 px targets, safe-area insets |
| Type roles off-step | 8 | 44 = the 53 px wordmark (36 elements, the SVG's size, the R2.1 table expects 34) + 12/700 table captions (pre-existing) |
| New overflow items | — | 2 : Platform « 2 Factures en retard de plus de 7 jours » truncated at 1440 (content 1058 px instead of 1132 : the wider rail) |

## Captures

- `captures/svg/` — **real | SVG rendered at the same width | gap (50/50 overlay)** : accueil default light / dark /
  semi-dark 1440, accueil 1024, Platform and employee semi-dark 1440, and the rail against `nav-config-1/2/3` (498 px).
- `captures/*.jpg` — R2.1 | R2.2 | PNG mock-up : matrix screens, the 7 Platform configurations (default, semi-dark,
  collapsed, horizontal, bordered, boxed, teal), roles, open actions, EN, AR (RTL).
- `captures/native/` — **uncompressed PNG, one per screen or state** : 36 screens × light / dark at deviceScaleFactor 2
  (1440 and 390), the same at 1x, and 28 open states at 2x (tools menu, bell, account menu, 1024 drawer, phone « Plus »
  sheet ; company, employee, Platform ; light and dark).

## Remaining gaps against the SVG, with their justification

| Gap | Justification |
|---|---|
| Body type is Inter (R2.1 foundation), the SVG uses the system UI font | R2.1 accepted Inter ; sizes are transposed (× k) and measured widths match (« Documents » 109 px real vs 110 px SVG × k). |
| Icon column 3 px tighter (padding 17 px vs 19 ; label at x 82 vs 85) | « Planning & temps » holds on one line beside its group chevron (the SVG has no group chevrons). |
| Group chevrons, Platform section captions, badges | Real navigation semantics (groups, Platform sections, counts) the sketch does not draw ; kept, muted. |
| Top bar keeps the language/theme/shortcuts/help menu (one round action), the bell and the employee clock | No capability may be removed ; the sketch's single round action + avatar is matched by grouping, not by deletion. |
| Search = R2.1 format (icon + text + ⌘K, no grey field) | Owner directive : the current search bar is kept exactly ; only its position changed. |
| No « Modules » entry with its dot, no separator | « Modules » placement is R2.4 (not moved here) ; menus stay the server's. |
| Page body : home hero, « Votre journée » band, priorities, side panel, page titles (SVG 49 px) | R2.3 cockpit / home and page headers are out of R2.2 scope ; real data only. |
| Rail scrolls on Platform at 900 px height (11 entries + 5 captions at a 59 px pitch) | The SVG's pitch is kept ; the rail scrolls (focusable thumb with a visible ring) rather than shrinking the type. |
| Under 1280 the rail is a drawer (the secondary PNG mock-up `accueil-light-1024` shows a rail) | With the SVG's 302 px rail a 1024 screen would keep 666 px of content (new truncations measured in tables, settings, planning) ; the template breakpoint is kept. |
| `catalogue-mobile.svg` | R2.4 (catalogue) — not applied. |
| `nav-config-1/2/3` drawn at a larger scale than `accueil-cockpit` (their labels read ≈ 26 px at the rail's width) | Proportions come from `accueil-cockpit` (one k for the whole shell) ; the nav configs give the colours. Their « Entreprise » detail is the real role (« Propriétaire ») and their menu the server's. |
| Top bar measures 84 px (83 + the 1 px hairline) | The hairline is the bar's lower edge, as in the sketch's separation line. |

## Not verified / open points

- **Reference spec changed (selector path only)** : `mf5-roles-recipe` `theme()` opens `navbar-more` when the theme
  switcher is not visible, then closes the menu ; same change in `mf4-recipe` and `mf3b-captures` (not run).
- **Spec changes outside the 17 reference specs** (selectors / access path only ; assertions unchanged) :
  `e3r-r2` (desktop tools are in `navbar-more` ; the phone drawer test now drives the bar + « Plus » sheet, Escape, focus
  back) · `platform-nav-modular` (phone : bar + sheet) · `ui962-h3-journeys` (`navTo` on phone : bar or sheet) ·
  `me2-journeys-employee` (`openNav` opens « Plus » when present ; the time link uses `:visible`). `ui962` and `me2` were
  not run end to end on this branch.
- 1 focus ring under 3 : 1 : the dark Modules board CTA (« Reprendre … », `pages/company/modules`, primary ring 2.83 : 1 on
  the board). R2.1's generic ring ; reached now because the top bar has fewer tab stops. R2.4 page, not changed here.
- The rail scrollbar thumb (Platform, 900 px height) is focusable (perfect-scrollbar) : ring fixed to the nav ink ; making
  it non-focusable would touch @layouts.
- Not verified : a real iPhone (safe-area insets checked only in emulation), VoiceOver / TalkBack, Safari and Firefox
  (Chromium only), the multi-company context switch (no clone user has two companies : the menu renders, unexercised).
