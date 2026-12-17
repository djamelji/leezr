# R2.6 — Qualification des premiers écrans signature (LEEZR ONE) : framing

Branch `leezr-one/r2.6-prep` (from `origin/leezr-one/r2.5-prep`, `98b4554f`). Status: **preparation**. Implementation can start only after the answers of §8.
Sources: `R2-DECOUPAGE.md` §R2.6 + transverse constraint (design branch `origin/design/product-completion`); no `preparation/R2.6-PREPARATION.md` exists.
`README.md` rev. 2 (nav ↔ mockup table), `SHARPNESS-DIAGNOSIS.md` « Écarts de mesure », `preparation/ARABIC-QUALIFICATION.md`, and the framings R2.3, R2.4 and R2.5 of this folder.
Mockups `accueil-*`, `catalogue-*`, `votre-leezr-*` and `inscription-*` (HTML), and the sovereign sketches `reference-sketches/svg-originals/{accueil-cockpit,catalogue-mobile}.svg`.
Existing tooling: `tests/e2e/support/{ui-geometry,leezr-one-audit,guarded}.js`, `ui-geometry-guard.spec.js`, `r22-shell-captures-recipe.spec.js`, `mf6-pilot-a11y-recipe.spec.js`, and `@axe-core/playwright` 4.14, already in `devDependencies`.

Directing rule: **R2.6 builds no feature and calls no new endpoint.** It measures R2.3, R2.4 and R2.5 as built, against the mockups, and produces the reception.
The only writes are Platform theme settings on a **marked clone** through the existing `PUT /api/platform/theme`. Each write is snapshotted and then restored (ADR-831).
No generalisation to the 243 surfaces before this reception (DECOUPAGE).
**Prerequisite**: R2.4 and R2.5 exist as preparation only (`r24-*` and `r25-*` anchors absent). Only R2.3 is implemented (`r23-home-*`). R2.6 cannot be received before R2.4 and R2.5 are built (Q1).

## 1. Blocks, sources, gaps

### 1a. Screens under qualification (data = the APIs already mapped by each lot; R2.6 only reads them)

| # | Screen · route | Blocks (lot framing) | Existing APIs read | Reference (design branch) | Anchors |
|---|---|---|---|---|---|
| S1 | Accueil `/home` | B1–B5 (R2.3 §1) | `GET /workforce/cockpit?view=summary`, `POST /dashboard/widgets/data`, `GET /decisions`, `GET /dashboard/priorities`, `GET /workforce/planning/coverage/summary`, `GET /company` (`member_quota`) | `accueil-light`, `accueil-dark`, nav and brand variants (table 1c); sketch `accueil-cockpit.svg` | `r23-home-*` (present) |
| S2 | Catalogue `/company/modules?view=catalogue` | C1–C9 (R2.4 §1) | `GET /modules` (+ `list_price`, `upcoming[]` = R2.4 G3/G6), `GET /modules/quote` | `catalogue-light`, `catalogue-dark`; sketch `catalogue-mobile.svg` | `r24-*` (**absent**) |
| S3 | Mes modules `?view=mine` | V1–V4 (R2.4 §1) | `GET /modules`, `GET /company` (`member_quota`), storage quota | `votre-leezr-light`, `votre-leezr-dark` | `r24-*` (**absent**) |
| S4 | Inscription `/register`, steps `company · convention · prepared · account · summary` | A, B, E1–S2 (R2.5 §1) | `GET /public/plans`, `GET /public/theme`, `POST /register/lookup` (stubbed with a fictitious company), `POST /register/preview`, `POST /public/plans/estimate-registration` | `inscription-light/-dark`, `-convention-light`, `-configuration-light/-dark`, `-compte-light`, `-recapitulatif-light` | `r25-*` (**absent**) |

### 1b. Qualification blocks (tooling)

| # | Block | Source (existing) | Gap |
|---|---|---|---|
| Q-NAV | Navigation modes: semi-dark, light, collapsed, horizontal, bordered, boxed | `GET/PUT /api/platform/theme` (`layout`, `nav_collapsed`, `semi_dark`, `skin`, `content_width`, `navbar_blur`), clone only, snapshot → set → restore | Theme is read once per full page load (ADR-861), and `TopicRegistry` has no theme topic → each mode needs a reload. This is accepted, not a gap. |
| Q-SCHEME | Light / dark | `PUT /api/company/theme-preference {theme}` (real preference; MF-6 simulated dark with a class swap: forbidden here) | **G1** `/register` is public and `GET /public/theme` carries no scheme: the dark driver of the public page (Vuexy cookie or `prefers-color-scheme`) is to be established in implementation. This is technical, not a product question. |
| Q-BRAND | Another brand | `PUT /api/platform/theme` `primary_color #0F766E`, `primary_darken_color #0D655F` (mockup `accueil-light-marque-teal`). The server contrast check (`derivedContrast`) must accept it. A 422 is a finding. | Teal mockup exists for the light Accueil only (G3) |
| Q-REF | Mockup rendered at the same viewport and DPR, network blocked (`_generateur/shot.cjs` pattern) | HTML on the design branch, read with `git show` into the run's `E2E_OUT` (no copy into this branch) | **G2** no mockup for: catalogue, mine and register in nav variants; teal dark; dark for `convention`, `account` and `summary` → measured without a reference (listed, never invented) |
| Q-FID | Fidelity = DOM metrics of real vs mockup (nav width 264, entry 44, topbar 72, content max 1240 / padding 40, body 14/22, section 20/600, title 34/600, figures 38/600) + side-by-side composites for humans | `SHARPNESS-DIAGNOSIS.md` « Écarts de mesure »; R2.3 `captures/*-real-vs-svg.jpg` | **G4** no pixel-diff library (`pixelmatch` absent, `pngjs` transitive only) → metric comparison, not pixel diff (Q3). Tolerances to be confirmed (Q4) |
| Q-A11Y | axe WCAG 2.1 A/AA on page content | `@axe-core/playwright` (installed: the « si son installation est autorisée » condition is already met) | Serious or critical findings block in **light and dark** (MF-6 blocked in light only) |
| Q-CONTRAST | Every visible text against its effective background (gradient stops included) | `leezr-one-audit.js` `r21Lib` + `auditText` | — |
| Q-OVERFLOW | Zero overflow: `scrollWidth ≤ clientWidth`, `auditOverflow`, the 8 rules of `geometryAudit` after `stretchLabels` | `ui-geometry.js`, `leezr-one-audit.js` | — |
| Q-IPHONE | Owner's real iPhone (Safari) on the 4 screens, light and dark | manual; evidence = owner screenshots in `R2.6/captures/iphone/` | **G5** no WebKit installed for Playwright (`ms-playwright` holds ffmpeg only) → no Safari pre-check, Chromium 390 emulation only |
| Q-GUARD | Independent Design Guardian | `leezr-design-guardian` run by a session other than the implementer, on the composites | Report in `R2.6/RECEPTION.md` |

Never ported from the mockups: every fixture name and amount listed in R2.3 to R2.5 (« Transports Morel », 29/79/149 €, « 42 sur 45 », « 38 réglages »…). A reference is compared on **geometry and type**, never on text content.

## 2. Role and permission variants

The geometry of a screen differs per persona, so each persona is captured at 1440 and 390, light, default nav:

| Persona (fixture) | S1 Accueil | S2 / S3 Modules | S4 |
|---|---|---|---|
| Owner `owner@leezr.test` | full (B2 ≤ 4 cells, B3, B5, B4 if limit) | both views, prices, CTA | — |
| Manager `manager@leezr.test` | scoped B2, no B4 | **refused** (`expectRefused`) | — |
| `modules.manage` only | per permissions | CTA paid disabled with reason | — |
| `billing.manage` only | B4 if limit | read-only, list prices | — |
| Plain member `bob@leezr.test` | no B2, no price, plan or quota word | **refused**, `GET /modules` without prices | — |
| Anonymous | redirect to login | redirect to login | full flow |
| Platform admin `admin@leezr.com` | — | — | — (only writes the theme on the clone) |

## 3. States (captured at 1440 and 390, light and dark)

- **Loading**: throttled network (`route` delay), skeleton in the final shape, **CLS < 0.05** (`layout-shift` observer, DPR 2).
- **Empty**: a fresh company with no priorities, no recommendation and no module to configure → blocks absent, never an empty box or a 0 (R2.3 D3 n°4, R2.4 §3).
- **Error**: one source aborted (`route.abort`) → error in the same box + « Réessayer », the rest of the screen intact. The guard sees no uncaught JavaScript exception.
- Every state goes through the same checks (axe, contrast, overflow, geometry) as the nominal state.

## 4. Real time

- Re-run of the lots' two-session tests on the final build: R2.3 « shipment created in A reaches the day band of B » and R2.4 « module activated in A updates B ».
- « En direct » shown only when Echo is connected. With Reverb stopped (degraded mode), the label is absent and polling refreshes within its interval.
- Theme change: reload required (§1b Q-NAV). This is not tested as real time.
- `/register` is public: no Echo topic.

## 5. FR / EN / AR, RTL, widths

- FR and EN complete on the 4 screens: `auditRawKeys` = 0 raw key, no English on a French screen.
- AR: the product is at **4 % coverage** (`ARABIC-QUALIFICATION.md` §1) and is hidden to new accounts. The qualification covers **RTL layout**: `dir=rtl`, nav on the inline-end side, chevrons `flip-in-rtl`, amounts, SIRET and figures LTR-isolated with `-u-nu-latn`. Missing strings fall back to EN (Q5).
- Long labels: `stretchLabels` on each capture; wrap or ellipsis with `title`, never a spill.
- **Widths of the matrix** (DECOUPAGE: 390, 1024, 1280, 1440, 1920, 2560; DPR 1 and 2). The full cartesian product is about 2 300 cases, so the matrix is reduced to **92 cases** (Q2):
  - core: 4 screens × {390, 1280, 1440} × {light, dark}, semi-dark nav, Leezr brand, DPR 1 → 24 cases; then DPR 2 at 390 and 1440 → 16 → **40**;
  - nav: {light, collapsed, horizontal, bordered, boxed} × {S1, S2, S3} × {1440, 390} × light → **30** (S4 has no nav);
  - brand teal: 4 screens × {1440, 390} × {light, dark} → **16**;
  - large: {1024, 1920, 2560} × {S1, S2} × light, semi-dark → **6**.
- S4 is walked step by step inside each case. Each step is one measure, but the case count is unchanged.

## 6. Acceptance criteria (measurable)

1. WHEN the matrix is built THEN it holds exactly 92 cases, the 4 screens, and the widths 390/1024/1280/1440/1920/2560. S4 is never combined with a nav mode — anchor unit `qualificationMatrix`.
2. WHEN a mockup exists for (screen, scheme, nav, brand, step) THEN it is that file; otherwise `null`, listed as « without reference » — anchor unit `mockupFor`.
3. WHEN real and mockup are measured at the same viewport and DPR THEN each fidelity metric is within tolerance (proposal: boxes ±2 px, type ±0.5 px, line-height ±1 px). A metric missing on either side is a finding — anchor unit `fidelityDelta` + spec « fidelity ».
4. WHEN any visible text is measured THEN contrast ≥ 4.5:1, or ≥ 3:1 when large (≥ 24 px, or ≥ 18.66 px at weight ≥ 700), in light and dark — anchor unit `contrastFindings` + spec.
5. WHEN axe runs on each case THEN 0 serious or critical violation in light **and** dark — anchor unit `axeBlocking` + spec « axe ».
6. WHEN each case is rendered (long labels stretched) THEN `scrollWidth − clientWidth = 0`, `auditOverflow` = [], and `geometryAudit` = [] on the 8 rules — anchor unit `overflowFindings` + spec « zero overflow ».
7. WHEN the teal brand is written THEN `PUT /platform/theme` answers 200, and every case of the brand block passes criteria 4–6 — anchor spec « brand ».
8. WHEN the personas of §2 open S1–S3 THEN refused routes show the refusal page, and no price, plan or quota word appears for the plain member — anchor spec « personas ».
9. WHEN loading THEN CLS < 0.05 at 390 and 1440 (DPR 2); WHEN a source fails THEN its box stays and offers « Réessayer » — anchor spec « states ».
10. WHEN `dir=rtl` THEN the nav is on the inline-end side, and amounts and SIRET read LTR — anchor spec « RTL ».
11. Reception: `receptionVerdict` = GO only if every case has its captures and 0 finding, the owner's iPhone validation is recorded, and an independent Design Guardian verdict is GO (author ≠ implementer). Otherwise NO-GO with the missing list — anchor unit `receptionVerdict`.
12. Every Platform theme write is restored: the snapshot equals the final `GET /platform/theme` — anchor spec `afterAll`.
13. Non-regression: the 61 reference specs, `r23-company-home`, `r24-modules` and `r25-register` are green on a fresh clone. `node --test tests/js` is green except the R2.6 red file until implementation.

## 7. RED tests (this branch)

- `tests/js/r26-qualification.test.mjs`: pure contract of `tests/e2e/support/r26-qualification.js` (not yet written). It covers `qualificationMatrix`, `caseId`, `mockupFor`, `fidelityDelta`, `contrastFindings`, `axeBlocking`, `overflowFindings` and `receptionVerdict`. It fails by design.
- `tests/e2e/r26-qualification.spec.js`: skeleton that imports the same helper dynamically (plus `measureFidelity(page)`, the in-page metric reader of §1b Q-FID), plus the `r24-*` and `r25-*` anchors. It fails by design. Marked clone only (ADR-831), never DEV or PROD.

## 8. Blocking questions for ChatGPT

- **Q1 Order.** R2.6 needs R2.4 and R2.5 implemented, and they are preparation only. Do we receive R2.6 in one go after both, or in increments: S1 now (R2.3 is built), then S2/S3 and S4 as they land?
- **Q2 Matrix.** Do you accept the 92-case reduced matrix (§5) instead of the full product of about 2 300 cases (all widths × DPR × schemes × nav × brands)?
- **Q3 Fidelity proof.** DOM metrics plus side-by-side composites, or a pixel diff? A pixel diff needs a new dependency (`pixelmatch`), which needs the owner's authorisation.
- **Q4 Tolerances.** Boxes ±2 px, type ±0.5 px, line-height ±1 px against the mockup: confirm, or set other values?
- **Q5 Arabic.** RTL layout only, with an English fallback for missing strings (4 % coverage)? Or is a full Arabic translation of the 4 screens required for this reception?
- **Q6 Missing references (G2).** Screens without a mockup for a variant: is a measure against the same screen's default mockup (shell only) enough, or must mockups be produced first (dark register steps, teal dark, catalogue in nav variants)?
- **Q7 iPhone.** What is the minimum iPhone protocol: which model and iOS version, which screens and schemes? Who records the evidence?
