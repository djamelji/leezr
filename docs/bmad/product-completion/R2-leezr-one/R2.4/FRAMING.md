# R2.4 — Catalogue et Mes modules (LEEZR ONE) : framing

Branch `leezr-one/r2.4-prep` (from `origin/leezr-one/r2.3-prep`, `7148a737`). Status: **implemented** (GO ChatGPT 2026-12-17). Rulings Q1–Q7 and the COM-FIX × BILL-SEAT merge interactions are in `DECISIONS.md`, which takes precedence over §8. `feeds[]` = active modules that `require` this one (Q6, computed client-side from `requires`). The column is `show_as_upcoming`.
Sources: `preparation/R2.4-PREPARATION.md` (audit 16/12 on `dev 7bfd2d2e` + architect decisions D-1…D-6), `R2-DECOUPAGE.md` §R2.4,
mockups `catalogue-light.html` / `catalogue-dark.html` / `votre-leezr-light.html` / `votre-leezr-dark.html`, sovereign sketches
`reference-sketches/sketch-4-catalogue-{top,bottom}` + `svg-originals/catalogue-mobile.svg`, measured pairs `nettete/maquette-{catalogue,modules}-*` (design branch).
Directing rule: **no new business service, no price outside the server, no Growth Engine** (`CommercialOffer`, `PlacementRegistry`,
`OfferEvent`, `OfferResolver` = R3). A gap = an additive field of `ModuleCatalogReadModel` / the manifest, never a « catalogue » endpoint.
**Base prerequisite**: COM-FIX-01 (`origin/fix/com-fix-01`, `8c6c37b1`) is **not** in this base — it carries CF1 (server filtering of
commercial data by permission) and CF2 (`workforce_discipline` = `preview`, P-1). R2.4 implementation starts on a base that contains it (Q1).

## 1. Blocks, sources, gaps

Route stays `/company/modules` (page `pages/company/modules/index.vue`, 2 287 lines, to split into `_CatalogueView`, `_YourLeezrView`, `_QuoteDialog`, `_DeactivationDialog`).
One payload for both views: `GET /modules` (`ModuleCatalogReadModel::forCompany`). Two views on `?view=catalogue|mine` (ADR-986, D-4: tabs extensible, 2 active).

| # | Block | Source (existing) | Gap (additive only) |
|---|---|---|---|
| C1 | Header + tabs Découvrir · Mes modules (n) | `?view=`; n = rows of V3 (same projection) | « Intégrations », « Nouveautés » not rendered (D-4, no data) |
| C2 | Banner « Sélection pour votre activité » + hub | `recommended_for_jobdomain` (`:155`), hub = `is_active` + `requires`/`dependents` | **G1** `jobdomains.recommended_modules` empty for `logistique` (Platform data, no code). Motivating figure (« 38 conducteurs… ») = R3 → generic i18n sentence per JobDomain. 0 recommendation → no banner |
| C3 | Search, domains + counts, sort Recommandées/Nom/Prix | `searchQuery` exists; `category` is technical (`deriveCategory`) | **G2** manifest `domain` (closed list `hr/time/compliance/logistics/recruitment/finance`, i18n). **G3** server `list_price` for the Prix sort |
| C4 | Row: identity, name, benefit, domain, availability, price | `icon_type/icon_name`, `display_state`, `is_included`, `purchasable`, `purchase_mode`, `upgrade_target_plan` | **G4** manifest `identity` (token `--id-*`). **G5** i18n `modules.<key>.benefit` FR/EN/AR (seeded descriptions are English). **G3** `list_price {amount_cents, currency, interval, tax:'excl'}` from `ModuleQuoteCalculator::computeAmount`, `null` for `per_seat` / non purchasable; front stops reading `addon_pricing` (`index.vue:354-385`, « € HT » hard-coded) |
| C5 | « Afficher 6 solutions de plus » | — | front only (≈ 12 sellable modules) |
| C6 | « En préparation » (D-1: yes, Platform editorial control) | server drops non-`available` modules not owned (`ModuleCatalogReadModel.php:78-81`, ADR-818) | **G6** `upcoming[]` in the same payload: `key`, name, benefit, domain only — **no** price, `purchase_mode`, action; JobDomain-relevant; Platform flag (ADR-818 targeted revision) |
| C7 | Future integrations | none (ADR-987 §1) | **Not rendered** (D-2: no third-party name presented as available or partner) |
| C8 | Footer « Prix HT, indicatif… » | text | exact amount = `GET /modules/quote` `charged_now_ttc` / `charged_until` |
| C9 | Dot on « Modules » nav entry (D-3) | `setup_status` | conditional on `modules.manage`, accessible text (not colour only) |
| V1 | Banner « n module(s) à configurer » | `setup_status ∈ {to_configure, needs_review}` + wizard ADR-803 | progress sentence only where `setup.readiness` exists, else generic |
| V2 | « Votre capacité » | `MemberQuota` (`/company` `member_quota`), `StorageQuotaService` | unlimited plan → storage only, no member gauge (mockup « 42 sur 45 » on Pro is wrong); `billing.manage` only |
| V3 | Table Module · Formule · Activation · État · Alimente · Action + counters | `display_state`/`is_included`/`is_subscribed` · `is_active`/`activation_state` · `setup_status`/`market_not_ready` | **G7** `feeds[]` = active `dependents` ∪ manifest navItems. « Dernière activité » **not rendered** (no source) |
| V4 | One primary action per row, rest in ⋮ | `[key].vue`, `activation-preview`, `deactivation-preview`, quote | — |

Mockup content never ported: 14,99 / 9,99 / 4,99 / 19,99 €, Multi-sites, Notes de frais, Formations obligatoires, `logistics_analytics` as « Formule supérieure », Mobilic/Geotab/Amazon, « 42 sur 45 » on Pro, « 38 conducteurs ».

## 2. Role and permission variations (D-5: see ≠ activate ≠ spend)

| Persona | Entry + page | Prices | Activate free | Activate paid | V2 |
|---|---|---|---|---|---|
| Owner (`owner@leezr.test`) | yes | list + quote | yes | yes (quote + `quote_hash`) | yes |
| `modules.manage` only | yes | list price, **no contracted amounts** | yes | CTA disabled, reason « Un responsable facturation doit valider » (server 403 `billing_permission_required`) | no |
| `billing.manage` only | yes (`anyPermission`, ADR-986) | list price | no — read-only, reason | no (`/modules/quote` = `modules.manage`) | yes |
| Manager / plain member (`bob@leezr.test`) | **no entry, route denied** | **never** (CF1: no `addon_pricing`, `list_price`, plan name, amount) | — | — | — |

Invariants: `purchasable=false` ⇒ no CTA; `upcoming` ⇒ no price and no CTA; `per_seat` never shown as free (no amount, « Prix communiqué au devis » only if a real quote path exists, else not purchasable — D-6); historical contracted price shown as `contracted_amount_cents` (OD-01).

## 3. States

- **Loading**: skeleton of the exact shape (C4 rows 6 × row height, V3 table rows = last known count or 6). Tabs, header, search painted without network.
- **Empty**: search with no result → one line « Aucune solution pour « … » » + reset; no recommendation → no C2; no upcoming → no C6; no module to configure → no V1/dot.
- **Error**: `GET /modules` failure replaces the list **in the same box** + « Réessayer »; quote failure stays inside the dialog, never activates.
- **Quote drift**: 409 `quote_changed`/`quote_required` → re-quote in place, new amount shown, explicit re-consent (existing `index.vue:652-654`).
- **CLS** < 0.05 at 390 and 1440, DPR 2, throttled network.

## 4. Real time

| Event (existing `TopicRegistry`) | Effect |
|---|---|
| `modules.changed`, `module.activated`, `module.deactivated` → invalidates `features:modules`, `features:nav` | both views + counters + nav dot refetch from the one payload, no reload |
| `plan.changed` | availability column (`locked_plan` → `included`) and V2 refresh |
- Two sessions: owner activates a free module in A → B (same company) shows it « Activé » in V3, the C4 row changes, counters move, without reload (≤ polling interval when `degraded`).
- No « En direct » label on this screen (no live figure); no optimistic state on a paid activation (server result only).

## 5. FR / EN / AR, long labels, widths

- Strings under `modules.catalogue.*`, `modules.mine.*`, `modules.<key>.benefit`, `modules.domain.*`; FR/EN complete; AR = RTL check (`dir=rtl`, mirrored hub, chevrons, ⋮ menu side), plurals via i18n (`1 solution` / `n solutions`; AR plural forms).
- Amounts via `Intl.NumberFormat(locale, {style:'currency', currency})` with the **server** currency, tabular figures; never a literal « € ».
- Long labels: module name and benefit ×2, EN strings, AR strings; rows ellipsize with `title`, never spill; 6 domain chips wrap or scroll horizontally inside their own box.
- 1440: C2 banner + hub side by side, rows in one column of ≈ 940 px (mockup), V3 six columns. 1280: same grid. 390: single column, chips scroll, V3 becomes stacked rows (name, availability, state, action), no horizontal page scroll, bottom bar not overlapping the last row.

## 6. Acceptance criteria (measurable)

1. WHEN `/company/modules?view=catalogue|mine` loads at 1280/1440/390 FR/EN/AR (+ long labels) THEN `ui-geometry-guard` reports 0 finding on the 8 rules — anchor `ui-geometry-guard.spec.js` (`E2E_GEOMETRY_PAGES=/company/modules`) + `r24-modules.spec.js`.
2. WHEN any row shows an amount THEN it equals the server `list_price` formatted in the server currency; the DOM never contains a hard-coded « € » outside `Intl` output — anchor unit `priceLabel` + spec « server price ».
3. WHEN a module is not purchasable or upcoming THEN no activate/buy control exists — anchor unit `primaryAction` + spec « no CTA ».
4. WHEN `modules.manage` without `billing.manage` opens a paid module THEN the CTA is disabled with its reason and no request to `/modules/{key}/enable` is sent — anchor spec « persona modules.manage ».
5. WHEN a plain member requests `/company/modules` THEN access is denied and `GET /modules` returns no `addon_pricing`/`list_price` — anchor spec « member never sees prices ».
6. WHEN V3 renders THEN counters (en service + à configurer + indisponible + non activé) = row count = tab count — anchor unit `mineCounters` + spec.
7. WHEN a domain chip is selected THEN its count equals the rows shown (before pagination) — anchor unit `domainFacets`.
8. WHEN sort = Prix THEN rows with a server price come first ascending, `per_seat`/quote rows last — anchor unit `sortModules`.
9. WHEN a module is activated in session A THEN session B updates without reload — anchor spec « two sessions ».
10. WHEN loading THEN skeleton has the list shape and CLS < 0.05 — anchor spec « CLS ».
11. Non-regression: the **17 reference specs (61 tests)** stay 61/61 on a fresh clone; `commercial-catalog-p0a`, `mf3a/mf3b-commercial-recipe`, `company-module-toggle`, `module-dependency`, `p3-module-lifecycle`, `ux6-modules-nav`, `adr794-module-proposals` migrated in the same lot when their anchors move, behaviour identical; quote = invoice test replayed; `node --test tests/js` green except the R2.4 red file until implementation.

## 7. RED tests (this branch)

- `tests/js/r24-modules.test.mjs` — pure contract of `resources/js/core/modules/moduleCatalog.js` (not yet written): `availability`, `priceLabel`, `primaryAction`, `domainFacets`, `sortModules`, `paginate`, `mineCounters`, `navIndicator`. Fails by design.
- `tests/e2e/r24-modules.spec.js` — skeleton on `data-test="r24-*"` anchors; fails by design. Marked clone only (ADR-831).

## 8. Blocking questions for ChatGPT

- **Q1** Base: rebase R2.4 on a branch containing COM-FIX-01 (CF1 permission filtering + Discipline `preview`) before implementation, or wait for COM-FIX-01 in `dev`?
- **Q2 (G3)** Add `list_price {amount_cents, currency, interval}` to `ModuleCatalogReadModel` (computed by `computeAmount`, null for `per_seat`) in R2.4 — confirm it is in scope and that `per_seat` modules are shown **non-purchasable** until OD-02 (no « Prix communiqué au devis » without a real quote path, D-6)?
- **Q3 (G6, D-1)** « En préparation » source: a Platform flag per module (`platform_modules.show_upcoming`, editorial control) + `upcoming[]` in `GET /modules` — or a fixed list from `commercialStatus = preview` filtered by JobDomain?
- **Q4 (G2/G4/G5)** Manifest fields `domain` + `identity` and i18n `benefit` keys: who writes the benefit sentences (FR/EN/AR) — the product (ChatGPT) or we draft and ChatGPT validates? Is AR required for R2.4 acceptance or RTL layout only?
- **Q5 (G1)** `recommended_modules` for `logistique` (Platform data): which module(s)? Without it the banner is not rendered.
- **Q6 (V3)** « Alimente » = active `dependents` ∪ manifest navItems — accept, or drop the column in 1.0? « Dernière activité » dropped (no source) — confirm.
- **Q7 (D-5)** `billing.manage`-only persona: read-only page with list prices and capacity, no quote — confirm; or allow `GET /modules/quote` for `billing.manage` (ADR-986 Q1)?
