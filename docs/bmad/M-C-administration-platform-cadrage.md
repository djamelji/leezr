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
