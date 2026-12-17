# MF-6 — Navigation: framing (preparation only)

Status: **prepared, not authorised**. Docs only, no product code. GO DEV per lot through ChatGPT.
Base checked: `origin/design/product-completion` @ `52121e15` (2026-12-16). Sources: `M-E-audit/01` §6 row 6,
`M-E-audit/11` (rows tagged MF-6), `M-E-audit/12` §2 MF-6, `M-F/MF-surface-registry.md`,
`ROADMAP-LEEZR-PRODUCT-COMPLETION.md` (R2, R4), `product-completion/R2-leezr-one/*`, branches `leezr-one/r2.*`.
Every file:line below was re-read on the base on 2026-12-17. « H » = hypothesis still to verify at lot start.

## 0. Which « MF-6 » this is

The label has two meanings in the repo:

| Meaning | Where | State |
|---|---|---|
| **MF-6 Navigation** (NAV-A to NAV-F) | `M-E-audit/12` §2, `MF-surface-registry.md` (6 surfaces) | **Open — framed here** |
| « MF-6 » art direction, `/register`, theme palettes, logo, status colours, 3 pilot screens | commits `f8b4aaac` → `415fd9c1`, `MF6-ART-DIRECTION.md`, `MF6-REGISTER-DIRECTION.md` | **Closed / absorbed by R2 LEEZR ONE** (R2.1–R2.6). Not reopened |
| « MF-6 généralisation par archétype » | `ROADMAP-LEEZR-PRODUCT-COMPLETION.md` R4 | Gated by the R2.6 reception (« aucune généralisation aux 243 surfaces avant cette réception », `R2-DECOUPAGE.md`). Not framed here |

## 1. Already covered elsewhere (stays closed)

| Item | Covered by | Evidence |
|---|---|---|
| NAV-C (R-018) | MF-2 | `M-E-audit/12` §2 MF-6 table |
| R-024 vocabulary (one « Rôle », Postes tab retired) | MF-5 | `9fafdbf4` (one Rôles space), `d049279c` (Organisation › Postes retired, one job-role page) |
| « Modules » as a main Company entry, removal of « Réglages › Fonctionnalités » | R2.4 / ADR-986 (accepted by ChatGPT 16/12, owner-validated) | `ADR-986-modules-main-entry.md`; reuses the `modules` space |
| Shell, side navigation, topbar, phone nav (visual) | R2.2 (`leezr-one/r2.2`, reception done) | `product-completion/R2.2/RECEPTION.md` |
| Vuexy footer, English strings in French screens | R2 row of the roadmap | `ROADMAP…` R2 |
| JobDomain change API (R-107 part) | Already refused | `CompanyJobdomainController::update` returns 422 once a JobDomain is set |

## 2. Open scope (verified on the base)

| Sub-lot | Finding | Verified reference (base) | Note |
|---|---|---|---|
| NAV-A | R-073 hub label | `resources/js/plugins/i18n/locales/fr.json:207` « Sites, services & postes » | The Postes tab has gone (MF-5): the label is now wrong, not only mismatched |
| NAV-A | R-074 glossary (nav part) | `fr.json:159` « Rôles & permissions », `:186` « Rôles », `:215` « Rôles & autorisations », `:209` « Paramètres RH » | Three words for the access entry after MF-5 |
| NAV-A | R-075 hub sections | `resources/js/pages/company/settings/index.vue:24-44` (`SECTIONS` l.28) | The hub moved out of `settings/[tab].vue` since the audit |
| NAV-B | R-026 « what is required of a person » | `resources/js/pages/company/workforce/requirements/index.vue` (`_RequirementsEditor`) + MF-5 job-role page « ce que le rôle demande » | H: MF-5 may have reduced 5 places to 2 — recount first |
| NAV-D | R-071 setting tabs hidden in pages | `resources/js/pages/company/workforce/leave/[[tab]].vue:701-703` (config tab only when opened from Réglages) | |
| NAV-D | R-072 planning library | `app/Modules/Workforce/WorkforcePlanningModule.php:36-37` (nav `planning_manage`) vs `pages/company/workforce/planning/library.vue:9` (page `planning_view`) | Guard mismatch confirmed |
| NAV-D | R-077 « Configurer » with nothing to configure | `resources/js/pages/company/modules/index.vue:911-922` (button for every module when `canManage`), `modules/[key].vue:235-248` (« no settings » card) | |
| NAV-D | R-066 no « Nouveau contrat » in the register | H: path changed by MF-5 — re-run `08c` J-11 | |
| NAV-E | R-078 notifications in four places, orchestration dead | `EmailOrchestrator` only used to render (`EmailTemplateController.php:82,111`) | |
| NAV-E | R-079 presets reached from three places | `resources/js/pages/platform/catalog/_CatalogPresets.vue:177-182` → `/platform/organization-presets` | Path is `catalog/`, not `settings/` as in the audit |
| NAV-E | R-080 feature flags gated by theme permission | `resources/js/pages/platform/settings/[tab].vue:44` (`manage_theme_settings`) | |
| NAV-E | R-133 extractions / recovery / audit in several places | `06` N-22, N-23 | Labelling only |
| NAV-E | R-057 billing reads with `view_companies` | `routes/platform.php` group `view_companies` | ⛔ OD-17 (owner) |
| NAV-F | R-131 dead spaces and groups | `app/Core/Navigation/NavGroupRegistry.php:38-40` (order incl. `decide`), `:70` (`decide`) | **Keep `modules` (`:79`)**: ADR-986 reuses it. Remove `decide` and the historical groups only |
| NAV-F | R-130 profile shell with one tab | `resources/js/pages/company/profile/[tab].vue` | |
| NAV-F | R-132 orphan previews | `pages/company/billing/consolidated-preview.vue`, `pages/platform/billing/consolidated-preview.vue` | |
| NAV-F | R-134 `/company/members/{id}` 403 | `pages/company/members/[id].vue:2` (`members.view`); only the list redirects (`additional-routes.js:78`) | |
| NAV-F | R-135 referentials redirect | `pages/platform/workforce/referentials/index.vue:5-16` (wide `anyPermission`, redirects to catalogue tab) | Latent |
| NAV-F | R-136, R-137 stale `routeNames`, nav i18n keys, unused partials | `additional-routes.js:74-82` | |
| NAV-F | R-076 automations / integrations reachable by URL | `routes/company.php:673-682` (module-gated only) | ⛔ OD-20 (ChatGPT) |

## 3. Dependencies

- **R2 merge first.** `leezr-one/r2.1` … `r2.6-prep` are not merged into `design/product-completion`; R2.2 and R2.4
  touch the shell, `settings/index.vue` and `Adr914PhaseANavigationTest.php:96`. MF-6 lots that touch navigation start
  from the merged base, otherwise they conflict.
- MF-1 link sweep (`me2-journeys-links.spec.js`, `me4-surface-sweep.spec.js`) is the regression net.
- NAV-A creates the hub slot that MF-7's « Cadre légal » fills (`MF7-FRAMING.md` lot C1).
- Owner: OD-17 (R-057). ChatGPT: OD-11 confirmation, OD-20.

## 4. Lots (in order)

| Lot | Content | Acceptance criteria (measurable) |
|---|---|---|
| **N0** Baseline | Link sweep per profile (5 company + 3 Platform), `Adr914PhaseANavigationTest` read, captures before | Baseline file committed; 0 product change |
| **N1** NAV-D contextual settings | R-071, R-072, R-077 (+ R-066 if confirmed) | Each setting tab reachable from its operational page by a holder of its permission (test per tab); nav and page guards equal for the library; « Configurer » rendered only when the module has a setup contract or a settings panel (count = modules with either) |
| **N2** NAV-F dead config | R-131 (not `modules`), R-130, R-132, R-134–R-137 | No manifest declares an empty space; every removed address redirects (test list); `/company/members/{id}` opens for every profile the person file accepts; 0 unused partial (import scan) |
| **N3** NAV-E Platform | R-078, R-079, R-080, R-133 | Presets: one entry, one guard, 0 × 403 for `presets.view`; feature flags under their own permission or hidden; labels state the scope |
| **N4** NAV-A vocabulary and hub | R-073, R-074 (nav), R-075; slot for « Cadre légal » | One word per object in fr/en/ar nav keys (glossary table); hub sections read as questions; search finds each entry under its visible word |
| **N5** NAV-B requirements | R-026 after recount | One entry « Informations & documents demandés » (tabs « Par poste », « Catalogue »); old addresses redirect |
| **N6** guard-level hiding | R-076 | Only if OD-20 = guard level: direct URLs refused by the server, not only hidden |
| (R-057) | billing reads | Only after OD-17 |

## 5. Gates (every lot)

- Full suite: PHPUnit SQLite + MariaDB (CI), JS unit; `--filter 'Invariant|Architecture|Boundary'` before any PHP push.
- MySQL clone recipe: `scripts/recipe/make-clone.sh`, then `migrate` → `system:sync` (pitfalls in memory: fresh clone,
  no `AUDIT_PASSWORD_FILE`); link sweep for every profile: 0 × 403, 0 blank page.
- Captures before / after, 1440 / 1024 / 390, light and dark, for each changed entry; owner's iPhone for employee entries.
- axe on changed pages (no new serious / critical finding).

## 6. Risks

- Merge conflicts with R2.2 / R2.4 (same files) → start after the R2 merge.
- Removing `routeNames` or i18n keys breaks deep links or the ar locale → redirect table + key scan in 3 locales.
- NAV-B merges entries with different permissions → union rule tested per profile.
- Deleting the `modules` space would break ADR-986 → explicitly excluded.

## 7. Questions

**For ChatGPT (product):**
1. Confirm the naming: « MF-6 » = Navigation; the art-direction « MF-6 » work is closed into R2.
2. Is OD-11 settled by the MF-5 delivery (« Rôle », access inside it)? If so, NAV-A uses it.
3. OD-20: automations and integrations refused at guard level, or menus only?
4. Start MF-6 only after the R2 merge (recommended), or run N3 (Platform only, no R2 overlap) now?
5. R-077 rule: « Configurer » only when a setup contract or a settings panel exists — confirm.

**For the owner only:**
1. OD-17: may operators with « view companies » read invoices, wallet and cards (security of financial data)?
