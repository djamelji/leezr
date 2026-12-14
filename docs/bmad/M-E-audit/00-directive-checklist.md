# M-E: exhaustive product, architecture and UX audit (directive checklist)

**Source:** ChatGPT directive « M-E — AUDIT EXHAUSTIF », 2026-12-14. Reference SHA: `8d0c29e1` (M-D closed on DEV).

**Nature:** a **read-only** audit of the product.
- Allowed: reports, captures, isolated characterisation tests.
- Not allowed:
  - no redesign;
  - no change to the business engines;
  - no real data migration;
  - no page deletion;
  - no RBAC change;
  - no price change.
- A **P0** (security, privacy, data integrity, financial error, critical blocker) is reported at once, with an isolated
  fix proposal.

**Method:**
- Audit the three scopes (Platform, Company, Employee), beyond the menus:
  - direct routes, tabs, dialogs, wizards, forms and settings;
  - secondary links, historical pages, orphan components;
  - conditional features, empty states, mobile.
- Cross-check each finding against:
  - backend code, frontend code, routes, manifests, permissions;
  - migrations and models, tests, documentation and ADRs;
  - **real behaviour in the browser**.
- Documentation alone is not proof.
- Work only on an isolated recipe clone with fictitious data.

**Order:** M-E.1 → M-E.2 → M-E.3 → M-E.4, with no systematic intermediate validation. M-F needs a separate validation.

## Axes

| # | Axis | Key questions |
|---|---|---|
| 1 | Universal architecture | Hard-coded sector conditions in generic engines; forbidden dependencies; C5 `ActPresets`, C6 population dimensions, K1–K4 coherence. Configurations to test: logistics, restaurant, beauty salon, retail, services; say which JobDomains really exist. One JobDomain per Company. No giant JobdomainRegistry. |
| 2 | Company roles (owner priority) | Map roles, permissions, RBAC, functions, job positions, departments, memberships, employee assignments, contract classifications, secondary functions, JobDomain presets, access scopes and document requirements. For each: real use, relations, consumers, duplicates, authorisation, contract and history impact. Target: one role definition from the user's point of view (responsibilities, permissions, scopes, qualifications, documents, sector config). Keep the RBAC engine. An access change never silently changes a contract. Edge cases: person without account, user without contract, several responsibilities, temporary replacement, change of function, immediate revocation, Company admins and owner. Platform roles untouched. Migration strategy written, **not implemented**. |
| 3 | Page inventory | One registry of every surface: id, scope, URL, module, nav group, permissions, real function, audience, data source, actions, dependencies, working state, UX coherence, duplicates, problems, recommendation. Decision: CONSERVER / AMÉLIORER / FUSIONNER / DÉPLACER / SIMPLIFIER / SUPPRIMER / MASQUER / TERMINER. |
| 4 | Information architecture and navigation | Menus of the three scopes; pages that exist only for one setting; tabs duplicating a page; features scattered across menus. Target navigation per scope. Do not challenge owner decisions such as the Markets placement. |
| 5 | Configuration and settings | Platform / Market / JobDomain / Company / module / user preference. Find settings that are useless, redundant, contradictory, misplaced, technical, in need of a smart default, automatable, or regulatory and therefore not free. Company setup assistant by JobDomain. |
| 6 | Modules, plans, commercial offer | Plans, included and premium modules, options, dependencies, presets, JobDomain eligibility, activation and deactivation, billing, history, reactivation. ADR-821 (shown as included but billed). Per-employee billing. Modules that cannot be subscribed to, or are shown while incomplete. Dependency activation goes through ModuleActivationEngine only. |
| 7 | Business journeys | Platform, Company and Employee journeys, end to end. For each: screens, clicks, information asked twice, useless steps, blockers, errors, unexpected redirects, ambiguous actions. |
| 8 | UX/UI and design system | Modern Web Guidance, Vuexy, Vue 3, Vuetify. Overloaded screens; design problems told apart from functional-architecture problems. No design change. |
| 9 | Security and permissions | Tenant isolation, the three permission scopes, organisational scopes, direct URLs, revocation, disabled modules, suspended or closed accounts, step-up authentication, exports, audit trail. ADR-418, zero 403 on normal journeys. Test partial-rights profiles. |
| 10 | Feature maturity | A operational / B waiting / C not sellable, checked against the UI, help centre, offers, presets, docs and messages. Reuse `M-D-status-consolidated.md`. |

## Deliverables (this folder)

1. Executive summary.
2. Page and surface inventory.
3. Module and dependency map.
4. Multi-JobDomain universality audit.
5. Company roles target architecture.
6. Target navigation (Platform / Company / Employee).
7. Settings map.
8. Business journeys audit.
9. UX/UI audit with real captures.
10. Feature maturity matrix.
11. Findings and recommendations register.
12. M-F roadmap proposal.

**Rules for findings:**
- Every finding carries a verifiable proof: file path, route, test, capture, reproduced behaviour or document reference.
- Facts, hypotheses and recommendations are kept apart.
- Priority:
  - P0: security, privacy, integrity, money, critical blocker;
  - P1: needed feature, blocking journey, commercial incoherence;
  - P2: simplification, ergonomics, duplicate;
  - P3: optional.
- Each recommendation states its impact, technical impact, regression risk, dependencies, relative effort and order.
- Coherent fixes are grouped into a few lots.

**Closure criteria:**
- every inventoried route is classified;
- the three scopes and several JobDomains are covered;
- the roles target is documented;
- duplicates are identified and settings mapped;
- incomplete features are listed;
- the main journeys are reproduced;
- the M-F plan is usable;
- a real count of audited surfaces and of the remaining scope is given.
