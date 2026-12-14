# M-C.0 — Platform administration: targeted mapping and target structure (2026-12-14)

Scope set by ChatGPT (GO M-C.0): the Platform administration area only, with no global functional audit and no
large-scale redesign before this structure is validated. Goal: an authorised administrator drives a company
**from one coherent Company record**. Fewer pages and settings, not more.

## 1. What exists (code mapping, file paths in the annex)

**Navigation.**
- Built by the server from module manifests (`NavBuilder::forAdmin`, groups in `NavGroupRegistry`).
- 6 groups, 12 entries, each opening a page with tabs. The navigation is already "fed by the module configurations".

**Companies.**
- List with 3 tabs (Companies, Members = every user on the platform, Extractions).
- Company record `companies/[id]/[[tab]]`: a left bio panel plus 8 tabs. Overview, onboarding, configuration, billing, modules (P3-c), members, extractions and activity.
- Building blocks are already parameterised by `companyId`. They are reusable without a rewrite.

**What is scattered** (the core of the problem):

| Action or data | Today | Problem |
|---|---|---|
| Ledger, financial freeze, preset application, jobdomain compatibility | global tools where you **type a company ID** (Billing › Control, Catalog) | outside the record; the company's context is lost |
| Company log | record › activity (`PlatformAuditLog`) **and** Access › Logs › companies (`CompanyAuditLog`) | two sources, two screens |
| Members | Companies › Members (every user) **and** record › members (memberships) | two sources |
| Invoices: void, retry, credit note | record › billing, Billing › Invoices, Billing › Dunning | three entry points |
| Suspend / reactivate | list row and left panel | acceptable (list quick action), but the label and the dialog must be shared |
| Owner hand-over | Operations › Alerts | outside the record |
| Company support tickets | Communications › support only; the record shows only a counter | outside the record |
| Lifecycle (commercial, operational, P4 closure) | read-only card **buried in the billing tab** | central information, hidden |
| Live Cockpit | two entries in two manifests (exclusive) | one menu entry must remain |
| Markets | Settings › Markets (no menu entry of its own) | catalogue, not settings |

**Defects found** (to fix in M-C, each checked in the code):
1. **Confidentiality (priority).** `GET /platform/audit/companies` (`view_audit_logs`) returns `CompanyAuditLog` rows **without any redaction**.
   - The diffs contain, for example, the free text of an **absence reason** (`workforce.absence_declared.reason`, which can be medical) and the details of amendments.
   - `DiffEngine` only hides technical secrets (password, token…).
   - This breaks "no implicit visibility on confidential company HR data".
2. **Rights not reflected in the UI.** `_CompanyBillingTab.vue` shows every action (cancellation, wallet, payment methods, invoices) whatever the person's rights; only the server refuses.
   - The ADR-962.44 comment claims the opposite.
   - A `view_companies` operator sees buttons that fail.
3. **Dead route names** in the manifests (`platform-plans`, `platform-activity`, `platform-realtime`, `platform-automations`, `platform-documentation`, `platform-ai-tab`).
4. **Unused** pages and components:
   - `billing/consolidated-preview.vue`, which nothing links to;
   - `_OperationsUsage`, `_AiUsageTab` and 4 AI widgets, `_MarketOverlaySelector`.
5. **Billing disputes:** API only (`/billing/disputes`), no Platform screen.

**What is sound and stays:**
- Rights per action and domain on the server (`platform.permission`, `platform.company.scope`).
- Platform is not reserved to super_admin.
- Two-person approval for exceptional extraction.
- One JobDomain per company, set at creation.
- Module activation through the canonical engine (P3-c).

## 2. Target navigation (6 groups → 5, 12 entries → 11)

| Group | Entries | Change |
|---|---|---|
| Operations dashboard | Dashboard · Live Cockpit · Messaging | a single Live Cockpit entry |
| Clients | **Companies** (list + record = hub) · Support | Companies › Members tab removed: the "every user" view moves to Access |
| Finance | Billing (global queues: to handle, operations, control, configuration) | per-company tools move into the record |
| Catalog | Offers (plans, modules, add-ons) · Job domains (presets, fields, documents, **contract templates**) · **Markets** | Contract templates join Job domains; Markets leaves Settings |
| System | Access (users, roles, logs, **people**) · Operations · Settings | Settings keeps only true settings |

The manifests stay the source: entries are moved, never hard-coded.

## 3. Target Company record (the single cockpit for one company)

**Header:**
- identity, status chips (commercial / operational / P4 closure);
- one action menu: suspend/reactivate, resend invitation, hand over ownership, open support. Each action shown according to its right.

| Tab | Content (existing blocks reused) | New in the record |
|---|---|---|
| **Overview** | stats, needs attention, subscription, active modules | **lifecycle card moved here** (state, closure, deadline, retention) |
| **Subscription & billing** | plan, deferred payment, wallet, payment methods, next due date, invoices | **ledger and financial freeze of THIS company** (no typed ID); disputes for this company, read-only |
| **Modules** | P3-c unchanged | — |
| **Configuration** | profile, legal fields, market and jobdomain read-only | **preset application + compatibility check for THIS company**; feature-flag overrides (read-only) |
| **Members & access** | memberships, onboarding (merged) | **ownership hand-over** (moved from Operations › Alerts) |
| **Support** | — | **this company's tickets** (same component as Communications, filtered) |
| **Data & lifecycle** | extractions (P2), suspension, P4 closure | the existing extractions tab, renamed |
| **Log** | — | **one source**: Platform actions targeting the company + company log, **with confidential HR redaction** |

**Rules:**
- every button exists only if the person holds the right;
- the server still decides;
- no HR data beyond what is already shown (names, email, role, counters).

## 4. Implementation split (proposed, without micro-lots)

| Lot | Content | Why this order |
|---|---|---|
| **M-C.1 — Fixes** | (1) confidential HR redaction on every Platform view of the company log, plus a test that fails if a confidential key comes out; (2) actions in the record and in Billing shown according to rights; (3) dead route names and unused components removed | defects, no structural change |
| **M-C.2 — Record = cockpit** | header + action menu; lifecycle in the overview; per-company tools moved into the record (ledger, freeze, presets, compatibility); Support tab; single Log tab; ownership hand-over in Members | the heart of the goal; global tools stay for cross-company use |
| **M-C.3 — Navigation** | single Live Cockpit; Markets and Contract templates in Catalog; Members moves to Access; old addresses redirected | after M-C.2, so links already land in the record |

Each lot:
- SQLite / MariaDB / JS suites green, E2E on a marked clone;
- per-right checks (super_admin, admin, `view_companies`-only operator);
- Vuexy presets and the Modern Web Guidance.

## 5. Arbitrations requested
1. **Job domain and market after creation:** keep them immutable in Platform (today's state, consistent with "one activity per company")? Proposed: **yes**. A change stays a dedicated procedure, out of M-C.
2. **Billing disputes:** company disputes **read-only** in the record (no new global page)? Proposed: **yes**.
3. **Impersonation** ("log in as"): none today. Proposed: **none** (confidentiality); support goes through tickets and the record.
4. **Fixing the confidentiality defect (M-C.1 point 1):** urgent enough to go to DEV first, before the rest of M-C? Proposed: **yes**.

## 6. Delivery (2026-12-14), after ChatGPT approval (4 arbitrations approved, GO M-C.1 → M-C.3)

**M-C.1 — fixes**
- Confidentiality: `PlatformCompanyAuditProjection`, a restrictive read-time projection.
  - Details are shown only for listed administrative events and keys. Any other event is withheld by default.
  - Company members' IP and user agent are never shown.
  - Test `MC1PlatformCompanyAuditProjectionTest`: fails before the fix, passes after.
- Rights in the UI:
  - the record's actions were already hidden (`v-platform-can`, which corrects M-C.0);
  - the next-due and deferred-payment cards were no longer to be mounted without `view_billing`;
  - a forbidden tab in a link now shows the overview **and** its address.
- Dead code removed after proof:
  - 7 components with no import (excluded from routing);
  - 11 route names absent from typed-router.
  - Contract test `test_platform_route_names_exist`.
- E2E recipe `mc1-platform-rights` 7/7 (super_admin, administrator, companies reader, finance, support, direct URL, revoked right).

**M-C.2 — Company record = entry point**
- Header: status chips (lifecycle read once) plus one Actions menu (suspend / reactivate).
- Overview: "end of contract and data" card.
- Billing:
  - "Financial control" panels: ledger, disputes (read only), periods / freeze / drifts. `view_billing`; each panel loads when opened.
  - Global Ledger tab removed; `/platform/billing/ledger` redirects to Companies.
  - Billing › Control › Governance keeps the cross-company reconciliation only.
- Configuration: compatibility with the job domain (component shared with the job domain page).
- Members & access: start of service, members (`view_companies`), and the blocked owner hand-over (dialog shared with Operations › Alerts). `/onboarding` → `/members`. A direct link to members / activity now loads its data.
- Support: this company's tickets (same list, filtered, no global SLA figures).
- Log: two sources kept apart (Platform actions / company log via the M-C.1 projection, `view_audit_logs`).
- E2E recipe `mc2-company-record` 5/5.
- Non-regression: P2 3/3, P3 2/2 (fresh clone), P4, M-C.1 7/7.
- Captures: `docs/bmad/M-C-captures/before` (old build) and `after`.

**M-C.3 — navigation (NavBuilder + manifests remain the source)**
- 5 groups, 10 entries for a super_admin: Cockpit (Dashboard, Messaging, Live Cockpit) · Clients (Companies, Communications) · Finance (Billing) · Governance (Catalog) · System (Access, Operations, Settings).
- Settings joins System. The single-entry "Configuration" group is removed.
- Contract templates become a Catalog › Trades tab, next to the job domains.
- The users of every company leave Companies for Access › People (`view_company_users`, which now also opens Access).
- Live Cockpit: already a single entry (ADR-967.9), unchanged (DM/LC maintenance only).
- **Markets stay in Settings › International.** That is the owner's decision ADR-962.63; the move to Catalog proposed in §2 is withdrawn.
- Old addresses redirected: `/platform/contract-templates`, `/platform/companies?tab=members`, `/platform/billing/ledger`; `/platform/markets` is kept.
- E2E recipe `mc3-navigation` 4/4 (counts, tabs, old addresses, `view_company_users`-only reader).
- Cumulative M-C.1 + M-C.2 + M-C.3 run: 16/16.
