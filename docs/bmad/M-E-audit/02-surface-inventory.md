# M-E — 02 · Surface inventory (Axis 3)

> Read-only audit of the code at `8d0c29e1` (2026-12-14). No code, configuration, test or data was changed.
> Scope: every routable Vue page and every routed tab of the Platform, Company, Employee and public surfaces.
> Status of the claims: **FACT** = read in the code (path and line given). **HYP** = hypothesis inferred from the code and
> still to be checked in the browser recipe (M-E.3). No decision (CONSERVER / FUSIONNER / …) is taken here. The
> "Signals" column only flags candidates for the decision step.
> Traceability: the "962" ids in the Notes column (P-0xx, C-0xx, E-0xx, X-0xx) are the ids of the previous code
> inventory, `docs/bmad/ui-audit-962/01…03-*.md` (2026-12-09).

---

## 1. Method, sources of truth and counts

### 1.1 Sources of truth (FACT)

| Concern | Source of truth | Evidence |
|---|---|---|
| Routes | File-based routing (`unplugin-vue-router`) on `resources/js/pages/**/*.vue`. Files whose name starts with `_` are excluded, so they are partials and never routes. The 13 dev-only pages are excluded **from the production build**. | `vite.config.js:18-23` (`DEV_ONLY_PAGES`), `vite.config.js:41` (`exclude`) |
| Route names | PascalCase name changed to kebab-case. Some names are overridden by `definePage({ name })` (for example `company-workforce-leave` or `platform-companies-id`). | `vite.config.js:30-35`; the `definePage` call in each page |
| Redirects and legacy addresses | There are 39 redirect entries and no extra route. | `resources/js/plugins/1.router/additional-routes.js:18-98` |
| Front guard | `meta.devOnly` redirects to `/` outside DEV (l.36). Platform: `meta.module` must not be inactive, then `meta.permission` (a string or an "any of" array) and `meta.anyPermission` (l.83-101). Company: a suspended company only reaches `SUSPENDED_ROUTES` (l.12, l.138-144); `surface:'structure'` requires `roleLevel ≠ operational` (l.148-157); `meta.module` must be active or readable as history (l.159-170); then `permission` and `anyPermission` (l.172-182). | `resources/js/plugins/1.router/guards.js` |
| Platform `hasPermission(array)` | An array means "any of". | `resources/js/core/stores/platformAuth.js:64-69` |
| Menu engine (Platform and Company) | `NavBuilder` is the only engine. It reads `Capabilities::navItems` from every `ModuleManifest`, then filters by: active module, plan, jobdomain, `permission` / `anyPermission` / `allPermissions`, `excludePermission`, personal facts (`requires`), and surface or role level (`structure` = management only, `operationalOnly` = hidden from management). It then groups the items. | `app/Core/Navigation/NavBuilder.php:251-440`; `app/Core/Navigation/NavItem.php:15-58`; `app/Core/Modules/Capabilities.php:10-33` |
| Groups and intent spaces | Platform groups: `cockpit`, `clients`, `finance`, `governance`, `system`, plus the `management` fallback. Company spaces: `home`, `decide`, `team`, `time`, `documents`, `payroll`, `activity`, `modules`, `settings` (a **hub**: one link to `company-settings`) and `personal` (side menu for a person with no management entry, avatar menu otherwise). | `app/Core/Navigation/NavGroupRegistry.php:24-84`; `NavBuilder.php:87-153` (`composeSpaces`) |
| Front menu adapters | The menu has no hard-coded item. Avatar menus: the Company avatar menu is built from the `personal` space and falls back to `account-settings`. The Platform avatar menu has a hard-coded link to `platform-account-tab`. | `resources/js/composables/useCompanyNav.js:46-100`; `resources/js/composables/usePlatformNav.js:37-80`; `resources/js/layouts/components/UserProfile.vue:15-27`; `resources/js/layouts/components/PlatformUserProfile.vue:65` |
| Other entry points | Footer links: `core.support`, `core.documentation`, `platform.support`, `platform.documentation`. Global search `searchEntries`: 8 Company entries. Home priorities and decision providers. Notifications (bell). E-mail links built in the backend. | `ModuleRegistry` dump (see 1.3); `NavBuilder::searchEntriesForCompany` (l.221) |
| Backend enforcement | Company API: the `routes/company.php` group (809 `Route::` lines) is mounted under `api` with `auth:sanctum`, `company.context`, `business.access`, `contract.open` and `session.governance` (`bootstrap/app.php:15-17`). Inside, the middlewares are `company.access:use-module,<key>`, `company.access:use-permission,<perm>` and `company.access:manage-structure` (for example `routes/company.php:71-171` and `routes/company.php:656`). Platform API: `routes/platform.php` (568 lines) with `auth:platform`, `platform.permission:<perm>` and `module.active:<key>` (for example `routes/platform.php:91-150` and `routes/platform.php:877-885`). | as cited |

Method:
1. A Python walk listed every routable file. Its `definePage` block was extracted with balanced parentheses. Scripts in the session scratchpad: `dp.py`, `refs.py`, `count.py`, `partials.py`.
2. Each tabbed page was read to list its real tab keys: `tabs` / `SECTIONS` / `SPACES` arrays, `VWindowItem value`, legacy maps, and per-tab `permission`.
3. All 56 module manifests were dumped through `ModuleRegistry::definitions()` with a read-only `php artisan tinker`. This gave `navItems`, `searchEntries`, `routeNames`, footer links and header widgets.
4. Inbound links: for every route, `rg` searched `resources/js`, `app`, `routes`, `config` and `resources/views` for the quoted route name and the static path prefix.
5. Partials: for every `_*.vue`, `rg` searched for an import path (`/_Name(.vue)?['"]`) in `resources/js`.

### 1.2 Real counts (FACT)

| Measure | Platform | Company (manager) | Employee | Public / system | Total |
|---|---|---|---|---|---|
| Routable `.vue` files | 46 (`pages/platform/**`) | 59 | 6 (4 under `pages/company/my-*`, plus `home.vue` and `account-settings/[tab].vue`) | 18 (other top-level files) | **129** (`pages/company/**` = 63) |
| of which dev-only (`meta.devOnly`, excluded from the build) | 5 | 7 | 0 | 1 (`ui-lab.vue`) | **13** |
| of which redirect-only or dispatcher stubs | 3 (`index`, `jobdomains/[id]/index`, `workforce/referentials`) | 4 (`members/[id]`, `people/roles`, `workforce/employees/[id]`, `workforce/dsn/index`) | 0 | 0 | 7 |
| of which error or access pages | 2 (403, missing) | 3 (403, missing, module-unavailable) | 0 | 1 (`[...error]`) | 6 |
| Pages with a routed `[tab]` / `[[tab]]` | 12 | 13 | 2 (`my-space`, `account-settings`) | 0 | **27** |
| Routed tab keys (current, legacy aliases excluded) | 80 | 50 | 11 | 0 | **141** |
| **Surfaces (page + tab)** = files − tabbed pages + tabs | **114** | **96** | **15** | **18** | **243** |
| Manifest nav entries | 11 (at most 10 visible together: `liveCockpit` and `liveCockpitMetrics` exclude each other through `unlessModule`) | 36: 19 side-menu entries and 17 Settings-hub entries (they include the 3 `personal` entries, see the Employee column) | 3 `personal` entries (`my-space`, `account-settings`, `my-referrals`), plus `home`, `my-deliveries`, and `workforce-time` for own timesheets | footer: help centre | 47 |
| Global-search-only entries (`searchEntries`) | 0 | 9 | (1 of them: `search-request-leave`) | – | 9 |
| `_*.vue` partials | 129 | 155 under `pages/company/**` | (shared with Company) | 16 (`help-center` 6, `register` 9, `shared` 1) | **300** |
| Partials imported nowhere | 0 | 2 | – | 1 | **3** |

Routed tab keys per tabbed page (FACT, each page file):

| Page | Tab keys (default first) | n |
|---|---|---|
| `platform/access/[tab]` | users, roles, logs, people | 4 |
| `platform/account/[tab]` | account, security, inbox, notifications | 4 |
| `platform/billing/[tab]` | overview, subscriptions, approvals, invoices, payments, dunning, scheduled-debits, credit-notes, coupons, settings, wallets, forensics, governance, recovery, reconciliation, tariff-review | 16 |
| `platform/catalog/[tab]` | modules, jobdomains, presets, contract-templates, fields, documents, plans | 7 |
| `platform/communications/[tab]` | support, documentation | 2 |
| `platform/companies/[id]/[[tab]]` | overview, configuration, billing, modules, members, support, extractions, activity | 8 |
| `platform/dashboard/[tab]` | overview, activity, funnel | 3 |
| `platform/jobdomains/[id]/[tab]` | modules, functions, contracts, rules, file. The legacy keys general/setup/experience/publication/references/presets/configuration/overview/automatic/conventions/exceptions/fields are remapped, l.69-70. | 5 |
| `platform/messaging/[tab]` | inbox, templates, orchestration, logs, health, settings | 6 |
| `platform/modules/[key]/[[tab]]` | general, features, dependencies, permissions, commercial, companies, advanced | 7 |
| `platform/operations/[tab]` | health, alerts, security, ai, usage, automations, realtime, integrations | 8 |
| `platform/settings/[tab]` | general, theme, sessions, maintenance, notifications, markets, languages, translations, fx-rates, feature-flags | 10 |
| `company/billing/[tab]` | plan, invoices, payment-methods, closure, plus activity (secondary page, not in the tab bar). Legacy: overview→plan, history→invoices?view=operations. | 5 |
| `company/catalogs/[tab]` | fields, documents | 2 |
| `company/documents/[tab]` | todo, company, people, signatures (main); campaigns, payslips, compliance (tools); templates, settings (configuration, not offered on the page). Legacy: overview, vault, requests, hr. | 9 |
| `company/people/[personRef]/[[tab]]` (via `_PersonFile.vue:105-110`) | overview, profile, documents, time, access (the server decides the sections) | 5 |
| `company/profile/[tab]` | overview | 1 |
| `company/workforce/discipline/[[tab]]` | (cases), settings | 2 |
| `company/workforce/leave/[[tab]]` | requests, files, calendar, balances, config (only when opened from Settings) | 5 |
| `company/workforce/organization/[tab]` | departments, roles (= **job positions**; legacy `positions`), locations, establishments | 4 |
| `company/workforce/organization/positions/[id]/[[tab]]` | overview, people, reprise (legacy requirements/fields/documents→overview) | 3 |
| `company/workforce/payroll/[[tab]]` | periods, regularizations, declarations (alias `dsn`) | 3 |
| `company/workforce/referrals/[[tab]]` | (applications), settings | 2 |
| `company/workforce/settings/[tab]` | general, worktime, convention, timetracking, contract, signature (served by the server). Legacy organization/leave/planning/documents/rules are redirected. | 6 |
| `company/workforce/time/[[tab]]` | cockpit, entries, timesheets (legacy `planning` → planning page) | 3 |
| `company/my-space/[tab]` | today, absences, documents, received, payslips, signatures, exit-documents, overview | 8 |
| `account-settings/[tab]` | account, security, notifications (legacy documents→my-space, preferences→account) | 3 |

Non-routed view switches (local state or a query string, not counted as surfaces):
- `platform/companies/index.vue:35-38`: companies / extractions.
- `company/workforce/communications/index.vue:18,75-79`: announcements / indicators.
- `company/modules/index.vue:31`: catalogue filters.
- `company/billing` invoices `?view=operations`.
- `company/documents` people `?view=generated`.
- `platform/access` logs `?scope=companies`.
- `LiveCockpitNav.vue:17-20`: section bar overview / devices / profiles / metrics. These are routed pages, counted as pages.

### 1.3 Navigation per scope (FACT, `ModuleRegistry` dump; `file:line` = the item's `'key' =>` line)

**Platform** (11 manifest items). Groups follow `NavGroupRegistry.php:26-33`.

| Group | Item key → target | Permission | Source |
|---|---|---|---|
| cockpit | `dashboard` → `platform-dashboard-tab/overview` | view_dashboard | `app/Modules/Platform/Dashboard/DashboardModule.php:21` |
| cockpit | `platform-messaging` → `platform-messaging-tab/inbox` (unread badge) | manage_email | `app/Modules/Platform/Email/EmailModule.php:28` |
| cockpit | `liveCockpit` → `platform-live-cockpit-overview` | any view_devices / manage_devices / view_live_cockpit | `app/Modules/Platform/Devices/DevicesModule.php:31` |
| cockpit | `liveCockpitMetrics` → `platform-live-cockpit-metrics` (only when `platform.devices` is off) | view_live_cockpit | `app/Modules/Platform/LiveCockpit/LiveCockpitModule.php:29` |
| clients | `platform-companies` → `platform-companies` | any view_companies / create_companies | `app/Modules/Platform/Companies/CompaniesModule.php:23` |
| clients | `communications` → `platform-communications-tab/support` | any manage_support / assign_support / manage_documentation | `app/Modules/Platform/Support/PlatformSupportModule.php:22` |
| finance | `platform-billing` → `platform-billing-tab/overview` | view_billing | `app/Modules/Platform/Billing/BillingModule.php:21` |
| governance | `catalog` → `platform-catalog-tab/modules` | any of 10 (modules, jobdomains, presets, fields, documents, plans, legal review) | `app/Modules/Platform/Modules/ModulesModule.php:21` |
| system | `operations` → `platform-operations-tab/health` | any of 8 | `app/Modules/Platform/Alerts/AlertsModule.php:31` |
| system | `settings` → `platform-settings-tab/general` | any of 8 | `app/Modules/Platform/Settings/PlatformSettingsModule.php:22` |
| system | `platform-access` → `platform-access-tab/users` | any manage_platform_users / manage_roles / view_audit_logs / view_company_users | `app/Modules/Platform/Users/UsersModule.php:21` |
| avatar (hard-coded) | Mon compte → `platform-account-tab/account` | none | `resources/js/layouts/components/PlatformUserProfile.vue:65` |
| footer | help centre (`/help-center`), support (`platform-communications-tab/support`, manage_support) | – | `PlatformDocumentationModule`, `PlatformSupportModule` (footerLinks) |

**Company side menu**: 19 entries grouped by intent space.

| Space | Item key → target | Permission and filters | Source |
|---|---|---|---|
| home | `dashboard` → `home` | none | `app/Modules/Core/Dashboard/DashboardModule.php:25` |
| team | `people` → `company-people` | any members.view / workforce.view / roles.view; surface **structure** (management only) | `app/Modules/Core/Members/MembersModule.php:23` |
| team | `workforce-people` → `company-people` (**same target**) | workforce.view; `operationalOnly` | `app/Modules/Workforce/Employees/WorkforceModule.php:40` |
| team | `workforce-hiring` → `company-workforce-hiring` | workforce.manage | `WorkforceModule.php:42` |
| team | `workforce-communications` → `company-workforce-communications` | workforce.view + any announcements_manage / view_all | `WorkforceModule.php:51` |
| team | `workforce-contracts` → `company-workforce-contracts` | workforce.contracts + all workforce.view | `WorkforceModule.php:54` |
| team | `workforce-discipline` → `company-workforce-discipline` | workforce_discipline.open | `app/Modules/Workforce/Discipline/WorkforceDisciplineModule.php:27` |
| team | `workforce-referrals` → `company-workforce-referrals` | workforce_referral.review | `app/Modules/Workforce/Referral/WorkforceReferralModule.php:28` |
| time | `workforce-cockpit` ("Aujourd'hui") → `company-workforce-cockpit` | workforce.view | `WorkforceModule.php:46` |
| time | `workforce-time` → `company-workforce-time` | workforce.timesheet_view | `WorkforceModule.php:55` |
| time | `workforce-leave` → `company-workforce-leave` | any leave_view_all / leave_approve / leave_manage | `app/Modules/Workforce/WorkforceLeaveModule.php:25` |
| time | `workforce-planning` → `company-workforce-planning` | workforce.planning_view | `app/Modules/Workforce/WorkforcePlanningModule.php:26` |
| documents | `documents` → `company-documents-tab/todo` | any documents.view / workforce_documents.view / workforce_signature.view; structure | `app/Modules/Core/Documents/DocumentsModule.php:26` |
| payroll | `workforce-payroll` → `company-workforce-payroll` | workforce.payroll_prepare | `app/Modules/Workforce/Payroll/WorkforcePayrollModule.php:27` |
| activity (`spaceLabel` logistics) | `shipments` → `company-shipments` | shipments.view | `app/Modules/Logistics/Shipments/ShipmentsModule.php:22` |
| activity | `my-deliveries` → `company-my-deliveries` | shipments.view_own; hidden from shipments.view holders | `ShipmentsModule.php:23` |
| personal | `my-space` → `company-my-space-tab/today` | personal fact `personal_space` | `app/Modules/Core/Settings/SettingsModule.php:30` |
| personal (tag `avatar`) | `account-settings` → `account-settings-tab/account` | none | `SettingsModule.php:31` |
| personal | `my-referrals` → `company-my-referrals` | workforce_referral.refer; fact `employment` | `WorkforceReferralModule.php:29` |

Spaces that are declared but always empty:
- `decide`: no `navItem`. "À décider" (`company-workforce-requests`) is only a search entry (`WorkforceModule.php:66`) and a home or cockpit link.
- `modules`: the `modules` item declares `group: settings`.

Both facts come from `NavGroupRegistry.php:38-39,70,79` and the manifest dump.

**Company Settings hub** (`company/settings/index.vue`, sections `company / organization / documents / access / features / billing` plus advanced, l.28-57): 17 entries.

| Section · level | Item key → target | Permission | Source |
|---|---|---|---|
| company · essential | `company-profile` → `company-profile-tab/overview` | settings.view | `SettingsModule.php:21` |
| company · regular | `company-data` → `company-data` | any data_extract.request / supervise; `requires` or `orRequires` company_data_delivery | `SettingsModule.php:25` |
| organization · essential | `workforce-organization` → `company-workforce-organization-tab/departments` | workforce.view + any of 5 | `WorkforceModule.php:56` |
| organization · regular | `workforce-settings` → `company-workforce-settings-tab/general` | workforce.view + any of 5 | `WorkforceModule.php:61` |
| organization · regular | `settings-leave-types` → `company-workforce-leave/config` | workforce.leave_manage | `WorkforceLeaveModule.php:27` |
| organization · regular | `planning-library` → `company-workforce-planning-library` | workforce.planning_manage | `WorkforcePlanningModule.php:36` |
| organization · regular | `settings-discipline` → `company-workforce-discipline/settings` | workforce_discipline.settings | `WorkforceDisciplineModule.php:28` |
| organization · regular | `settings-referrals` → `company-workforce-referrals/settings` | workforce_referral.manage | `WorkforceReferralModule.php:30` |
| documents · essential | `company-catalogs` → `company-catalogs-tab/fields` | any settings.manage / documents.configure / workforce.manage | `SettingsModule.php:27` |
| documents · essential | `workforce-requirements` → `company-workforce-requirements` | any settings.manage / documents.configure | `WorkforceModule.php:60` |
| documents · regular | `settings-documents` → `company-documents-tab/settings` | documents.configure | `DocumentsModule.php:25` |
| documents · regular | `settings-templates` → `company-documents-tab/templates` | workforce_contract.view | `app/Modules/Workforce/Contract/WorkforceContractModule.php:31` |
| documents · regular | `settings-signature` → `company-workforce-settings-tab/signature` | workforce_signature.admin + workforce.view | `app/Modules/Workforce/Signature/WorkforceSignatureModule.php:31` |
| access · regular | `settings-roles` → `company-roles` | roles.view | `app/Modules/Core/Roles/RolesModule.php:24` |
| access · advanced | `audit` → `company-audit` | audit.view | `app/Modules/Core/Audit/AuditModule.php:21` |
| features · essential | `modules` → `company-modules` | modules.manage | `app/Modules/Core/Modules/CoreModulesModule.php:21` |
| billing · regular | `billing` → `company-billing-tab/plan` | billing.manage | `app/Modules/Core/Billing/CoreBillingModule.php:21` |

**Company global search entries** (9):
- `search-billing-invoices` (`CoreBillingModule.php:26`)
- `search-notifications` (`NotificationsModule.php:21`)
- `search-support` (`SupportModule.php:23`)
- `search-shipment-create` (`ShipmentsModule.php:28`)
- `search-workforce-requests`, `search-workforce-onboarding` and `search-hire` (`WorkforceModule.php:66-68`)
- `search-request-leave` (`WorkforceLeaveModule.php:31`)
- `search-dsn` (`WorkforcePayrollModule.php:31`)

`search-dsn` opens a payroll tab (FACT, dump).

**Company footer**: support (`company-support`, support.view) and help centre (`/help-center`). **Header widget**: theme switcher (theme.view).

**Employee menu (FACT, composition rule `NavBuilder.php:105-120`)**:
- A person with **no management entry** sees, as side entries: Accueil, Mon espace, Parrainage (if `employment` and `workforce_referral.refer`), Mes livraisons (if shipments.view_own), and Temps & pointages (if `workforce.timesheet_view`).
- "Mon compte" (`account-settings`, tag `avatar`) is always in the avatar menu.
- A manager who is also an employee finds Mon espace, Mon compte and Parrainage in the avatar menu.

---

## 2. Surface tables

Columns:
- **File**: relative to `resources/js/pages/`, with the line count.
- **Module**: the `definePage` `meta.module` (otherwise the manifest declaring the route name).
- **Nav**: group › item key. "hub" = Company Settings hub. "–" = not in nav.
- **Perm**: the front guard (`P:` permission, `A:` anyPermission, `S` = surface structure).

Signal codes:
- **DUP?** possible duplicate or overlap
- **LAB/DEV** dev-only page
- **ORPHAN?** no inbound link found besides the manifest `routeNames`
- **SETTING-ONLY?** a page or tab that exists for configuration reached only from Settings
- **INCOMPLETE?** stub, placeholder or empty or inconsistent guard
- **REDIRECT** address kept only to redirect

### 2.1 Platform (46 files, 114 surfaces)

| ID | URL | File (l.) | Module | Nav | Perm | What it does (code) | Audience | Key actions | Notes | Signals |
|---|---|---|---|---|---|---|---|---|---|---|
| PL-ROOT | `/platform` | `platform/index.vue` (36) | platform.dashboard | – | none | Dispatcher: goes to the dashboard if allowed, else to the first nav entry, else to Mon compte (l.19-31). | all operators | – | Fallback of every refused page (962: P-001). | – |
| PL-403 | `/platform/403` | `platform/403.vue` (31) | – | – | none | Explicit refusal page (missing profile right or module switched off). | all | back, first page | 962: P-002 | – |
| PL-404 | `/platform/:missing(.*)` | `platform/[...missing].vue` (27) | – | – | none | In-layout "page not found". | all | back to cockpit | – | – |
| PL-LOGIN | `/platform/login` | `platform/login.vue` (258) | – | – | public, unauth-only | Operator login with 2FA (OTP) step. | operators | sign in | 962: P-024 | – |
| PL-FORGOT | `/platform/forgot-password` | `platform/forgot-password.vue` (168) | – | – | public | Password reset request. | operators | send link | 962: P-021 | – |
| PL-RESET | `/platform/reset-password` | `platform/reset-password.vue` (246) | – | – | public (no unauth-only) | Set a new password from the e-mail token (`app/Platform/Models/PlatformUser.php`). | operators | reset | 962: P-033 | – |
| PL-ACCESS-users | `/platform/access/users` | `platform/access/[tab].vue` (105) → `_UsersTab` | platform.users | system › platform-access | A: 4 perms; tab: manage_platform_users | List and invite platform operators. | super admin, admins | invite, open user | 962: P-003 | – |
| PL-ACCESS-roles | `/platform/access/roles` | same → `_RolesTab` | platform.roles | idem | tab: manage_roles | Platform roles and permission matrix (`shared/_PermissionMatrix.vue`). | admins | edit role | The matrix is shared with Company roles. | DUP? (shared matrix, see §4.1) |
| PL-ACCESS-logs | `/platform/access/logs` | same → `_PlatformLogsTab` / `companies/_CompanyLogsTab` | platform.audit | idem | tab: view_audit_logs | The ONE audit journal; `?scope=companies&company=` gives the company logs (l.47-53). | auditors | filter | `/platform/audit` redirects here (`additional-routes.js:23`). | – |
| PL-ACCESS-people | `/platform/access/people` | same → `_PeopleTab` | platform.users (+ platform.companies active) | idem | tab: view_company_users | Every company user account across tenants (was Entreprises › Membres). | support, admins | search | `?tab=members` on Companies redirects here (`companies/index.vue:32`). | DUP? (vs PL-COMPANY-members) |
| PL-ACCOUNT-account | `/platform/account/account` | `platform/account/[tab].vue` (84) → `_AccountGeneral` | platform.settings | avatar | none | Own operator profile. | every operator | edit profile | 962: P-004 | – |
| PL-ACCOUNT-security | `/platform/account/security` | same → `_AccountSecurity` | idem | avatar | none | Password and 2FA (forced by `RequirePlatform2FA`). | every operator | change password, 2FA | – | – |
| PL-ACCOUNT-inbox | `/platform/account/inbox` | same → `_AccountInbox` | idem | avatar; bell | none | "Mes notifications": the single page of one's notifications. | every operator | read | `/platform/messaging/notifications` redirects here (`additional-routes.js:30`). | DUP? (naming vs PL-MSG-inbox) |
| PL-ACCOUNT-notifications | `/platform/account/notifications` | same → `_AccountNotifications` | idem | avatar | none | Personal notification preferences. | every operator | toggle channels | – | DUP? (vs PL-SETTINGS-notifications) |
| PL-BILLING-overview | `/platform/billing/overview` | `platform/billing/[tab].vue` (312) → `_BillingDashboard` | platform.billing | finance › platform-billing | P: view_billing | Billing dashboard (KPIs, switches to other tabs). | finance | drill to tab | 16 tabs in 5 groups (l.45-60). 962: P-005 | – |
| PL-BILLING-subscriptions | `…/subscriptions` | same → `_BillingSubscriptionsTab` | idem | idem | view_billing | Subscriptions list. | finance | approve, change | – | – |
| PL-BILLING-approvals | `…/approvals` | same → `_BillingSubscriptionsTab initial-status="pending"` (l.256) | idem | idem | view_billing | The same component as subscriptions, pre-filtered on pending. | finance | approve | – | DUP? (filtered view of the subscriptions tab) |
| PL-BILLING-invoices | `…/invoices` | `_BillingInvoicesTab` | idem | idem | view_billing | All invoices. | finance | open, bulk actions | – | – |
| PL-BILLING-payments | `…/payments` | `_BillingPaymentsTab` | idem | idem | view_billing | Payments ledger. | finance | – | – | – |
| PL-BILLING-dunning | `…/dunning` | `_BillingDunningTab` | idem | idem | view_billing | Dunning queue. | finance | retry, remind | – | – |
| PL-BILLING-scheduled-debits | `…/scheduled-debits` | `_BillingScheduledDebitsTab` | idem | idem | view_billing | Upcoming SEPA or card debits. | finance | – | – | – |
| PL-BILLING-credit-notes | `…/credit-notes` | `_BillingCreditNotesTab` | idem | idem | view_billing | Credit notes. | finance | – | – | – |
| PL-BILLING-coupons | `…/coupons` | `_BillingCouponsTab` | idem | idem | tab: manage_billing | Coupon management. | finance admins | create coupon | – | – |
| PL-BILLING-settings | `…/settings` | `../settings/_SettingsBilling` | idem | idem | tab: manage_billing | Billing configuration (moved from Paramètres, ADR-962.46). | finance admins | edit settings | `/platform/settings/billing` redirects here. | SETTING-ONLY? |
| PL-BILLING-wallets | `…/wallets` | `_BillingWalletsTab` | idem | idem | view_billing | Company wallets or credits. | finance | – | – | – |
| PL-BILLING-forensics | `…/forensics` | `_BillingForensicsTab` | idem | idem | view_billing | Billing event forensics. | finance | – | – | – |
| PL-BILLING-governance | `…/governance` | `_BillingGovernanceTab` | idem | idem | view_billing | Billing governance checks. | finance | – | – | – |
| PL-BILLING-recovery | `…/recovery` | `_BillingRecovery` | idem | idem | view_billing | Recovery actions (switches tabs). | finance | recover | – | – |
| PL-BILLING-reconciliation | `…/reconciliation` | `_BillingReconciliationTab` | idem | idem | view_billing | Provider reconciliation. | finance | – | – | – |
| PL-BILLING-tariff-review | `…/tariff-review` | `_BillingTariffReviewTab` | idem | idem | tab: manage_billing | Tariff review queue. | finance admins | decide | – | – |
| PL-BILLING-CONSOLIDATED | `/platform/billing/consolidated-preview` | `platform/billing/consolidated-preview.vue` (293) | platform.billing | – | view_billing | Preview of a company's next consolidated invoice (`billing-invoices.store.js:57`). | finance | back | **No inbound link found** (rg on name and path). 962: P-006 | ORPHAN? |
| PL-BILLING-INVOICE | `/platform/billing/invoices/:id` | `platform/billing/invoices/[id].vue` (831) | platform.billing | – (navActive billing) | view_billing | Invoice detail, "mirror of the Company page" (comment l.436 of the extract). | finance | refund, credit, back | Linked from the invoices tab and notifications. 962: P-007 | DUP? (code mirror of CO-BILLING-INVOICE) |
| PL-CATALOG-modules | `/platform/catalog/modules` | `platform/catalog/[tab].vue` (105) → `modules/_CatalogModules` | platform.modules | governance › catalog | A: 10; tab: manage/view_modules | Module catalogue. | product | open module | 3 groups offer / trades / data (l.48-52). 962: P-008 | – |
| PL-CATALOG-jobdomains | `…/jobdomains` | → `jobdomains/_CatalogJobdomains` | platform.jobdomains | idem | manage/view_jobdomains, review_market_rules_legal | Trades (JobDomains) list. | product, legal | open trade | – | – |
| PL-CATALOG-presets | `…/presets` | → `_CatalogPresets` | platform.jobdomains | idem | manage_jobdomains, presets.view, view_jobdomains | Versioned presets library (RBAC, requirements, planning); links to org presets (`_CatalogPresets.vue:178`). | product | publish, compare | Overlaps PL-ORGPRESETS and the jobdomain spaces. | DUP? INCOMPLETE? (guard mismatch, §3.4) |
| PL-CATALOG-contract-templates | `…/contract-templates` | → `_CatalogContractTemplates` (imports `company/workforce/contract/_ContractEditor`) | platform.jobdomains | idem | manage/view_jobdomains | Contract templates (was its own page). | product, legal | edit template | `/platform/contract-templates` redirects here. | – |
| PL-CATALOG-fields | `…/fields` | → `_CatalogFields` | platform.fields | idem | manage_field_definitions | Field definitions catalogue. | product | edit field | – | – |
| PL-CATALOG-documents | `…/documents` | → `documents/_CatalogDocuments` | platform.documents | idem | manage/view_document_catalog | Document types catalogue. | product | open type | – | – |
| PL-CATALOG-plans | `…/plans` | → `_CatalogPlans` | platform.plans | idem | manage_plans | Plans list. | product, finance | open plan | – | – |
| PL-COMMS-support | `/platform/communications/support` | `platform/communications/[tab].vue` (90) → `_CommunicationsSupport` + `_SupportAssignmentQueue` | platform.support | clients › communications; footer | manage_support / assign_support | Support tickets queue and assignment. | support | assign, open ticket | 962: P-009 | – |
| PL-COMMS-documentation | `…/documentation` | → `_CommunicationsDocumentation` | platform.documentation | idem | manage_documentation | Help-centre article management. | content | edit article | – | – |
| PL-COMPANIES | `/platform/companies` | `platform/companies/index.vue` (112) → `_CompaniesTab`, `PlatformExtracts`, `_MyCreatedCompanies` | platform.companies | clients › platform-companies | A: view_companies / create_companies | Companies list, plus a local "extractions" view (all companies). A creator-only operator sees "my created companies" (l.52). | sales, support | create, open | 962: P-010 | DUP? (extractions vs PL-COMPANY-extractions) |
| PL-COMPANY-overview | `/platform/companies/:id` | `platform/companies/[id]/[[tab]].vue` (1793) | platform.companies | – (navActive companies) | A: view_companies / create_companies | Company 360°: bio panel, attention items, lifecycle. | support, sales | suspend, open tabs | 8 tabs, `TAB_PERMISSION` l.78. 962: P-011 | – |
| PL-COMPANY-configuration | `…/:id/configuration` | same | idem | – | tab: manage_companies | Company configuration (separated from the summary, ADR-821). | admins | edit | – | – |
| PL-COMPANY-billing | `…/:id/billing` | same (`_CompanyBillingTab`) | platform.billing data | – | tab: view_companies | The company's subscription and ledger (the `/platform/billing/ledger` address redirects to the companies list). | finance | adjust, deferred payment | – | DUP? (vs PL-BILLING-* filtered per company) |
| PL-COMPANY-modules | `…/:id/modules` | same | idem | – | view_companies | Active modules of the company. | support | toggle | – | – |
| PL-COMPANY-members | `…/:id/members` | same | idem | – | none extra | Company members. | support | – | – | DUP? (vs PL-ACCESS-people) |
| PL-COMPANY-support | `…/:id/support` | same | platform.support | – | manage_support + module | The company's tickets. | support | open ticket | – | – |
| PL-COMPANY-extractions | `…/:id/extractions` | same | – | – | view_companies | The company's data extracts (`routes/platform.php:149-150`). | support | read | – | DUP? |
| PL-COMPANY-activity | `…/:id/activity` | same | platform.audit | – | view_companies | Activity journal (platform or company source). | support, audit | filter | – | DUP? (vs PL-ACCESS-logs scope companies) |
| PL-COMPANY-CREATE | `/platform/companies/create` | `platform/companies/create.vue` (597) | platform.companies | – (button on the list; search) | P: create_companies | 7-step wizard (activity, convention, subscription, modules, admin, init, summary); reuses `register/_RegisterStepCompany` and `_RegisterStepPlan`. | sales | create company | 962: P-012 | DUP? (shares steps with PU-REGISTER) |
| PL-DASH-overview | `/platform/dashboard/overview` | `platform/dashboard/[tab].vue` (100) → `_DashboardOverview` | platform.dashboard | cockpit › dashboard | P: view_dashboard | Cockpit overview. | all ops | drill | 962: P-014 | – |
| PL-DASH-activity | `…/activity` | → `_DashboardActivity` | platform.activity | idem | tab: view_audit_logs | Recent activity feed. | ops | – | – | DUP? (vs PL-ACCESS-logs) |
| PL-DASH-funnel | `…/funnel` | → `_DashboardFunnel` | idem | idem | tab: view_usage_monitoring | Registration funnel. | growth | – | – | – |
| PL-DOC-ARTICLE | `/platform/documentation/:slug` | `platform/documentation/[slug].vue` (357) | platform.documentation | – | P: manage_documentation | Edit one help article. | content | save, publish | Linked from PL-COMMS-documentation. 962: P-019 | – |
| PL-DOCTYPE | `/platform/documents/:id` | `platform/documents/[id].vue` (448) | platform.documents | – | P: [manage, view]_document_catalog | Edit or archive a document type (targeting). | product | save, archive | 962: P-020 | – |
| PL-JOBDOMAIN-REDIRECT | `/platform/jobdomains/:id` | `platform/jobdomains/[id]/index.vue` (24) | platform.jobdomains | – | A: 3 | Redirects legacy `?tab=` to `[tab]` (l.19). | – | – | 962: P-022 | REDIRECT |
| PL-JOBDOMAIN-modules | `/platform/jobdomains/:id/modules` | `platform/jobdomains/[id]/[tab].vue` (1286) | platform.jobdomains | – (navActive catalog) | A: manage/view_jobdomains, review_market_rules_legal | Trade identity, modules and offers, initial setup (sections general / modules / setup). | product | prepare, publish | 5 spaces (l.60-66), 12 legacy keys remapped. 962: P-023 | – |
| PL-JOBDOMAIN-functions | `…/functions` | same | idem | – | trade right | Business functions and classifications. | product | edit | – | – |
| PL-JOBDOMAIN-contracts | `…/contracts` | same | idem | – | trade right or legal reviewer | Smart contracts of the trade (`SECTIONS_OF.contracts = []`, content rendered outside the sections). | product, legal | review | – | – |
| PL-JOBDOMAIN-rules | `…/rules` | same | idem | – | trade right or legal reviewer | Conventions, legal referential, preset variants. | legal, product | sync, legal review | `/platform/workforce/referentials` leads to the catalog. | – |
| PL-JOBDOMAIN-file | `…/file` | same | idem | – | trade right | Fields and documents linked to the trade. | product | link models | – | – |
| PL-LAB-DESIGN | `/platform/design-lab` | `platform/design-lab/index.vue` (91) | – | – | view_dashboard, devOnly | Design entry point that lists the labs. | designers (DEV) | – | **No inbound link.** Build-excluded. 962: P-015 | LAB/DEV |
| PL-LAB-COMPONENTS | `/platform/design-lab/components` | `platform/design-lab/components.vue` (391) | – | – | devOnly | Shared components proposal. | DEV | – | 962: P-016 | LAB/DEV |
| PL-LAB-MATRIX | `/platform/design-lab/matrix` | `platform/design-lab/matrix.vue` (18) | – | – | devOnly | Platform widget matrix (real data). | DEV | – | 962: P-017 | LAB/DEV |
| PL-LAB-WIDGETS | `/platform/design-lab/widgets` | `platform/design-lab/widgets.vue` (170) | – | – | devOnly | Widget library proposal. | DEV | – | 962: P-018 | LAB/DEV |
| PL-LAB-PRESENTATION | `/platform/presentation-lab` | `platform/presentation-lab.vue` (68) | platform.dashboard | – | devOnly | Playwright resize harness. | DEV/tests | – | 962: P-032 | LAB/DEV |
| PL-LC-OVERVIEW | `/platform/live-cockpit/overview` | `platform/live-cockpit/overview.vue` (356) | platform.devices | cockpit › liveCockpit | A: view_devices / manage_devices / view_live_cockpit | Live Cockpit entry: fleet counters, alerts, shortcuts; each block has its own permission. | device ops | pair, open | New since 962 (LC-1.3). `/platform/live-cockpit` and `/platform/devices` redirect here or to the device list. | – |
| PL-LC-DEVICES | `/platform/live-cockpit/devices` | `…/devices/index.vue` (398) | platform.devices | – (LiveCockpitNav) | A: view/manage_devices | Fleet inventory with presence. | device ops | filter, open | – | – |
| PL-LC-DEVICE | `/platform/live-cockpit/devices/:id` | `…/devices/[id]/index.vue` (888) | platform.devices | – | A: view/manage_devices | Device sheet: identity, telemetry, history, audit. | device ops | revoke or transfer (step-up) | – | – |
| PL-LC-DEVICE-CONTENT | `…/devices/:id/content` | `…/devices/[id]/content.vue` (518) | platform.devices | – | P: manage_devices | The application and content a screen shows. | device ops | change content (step-up) | – | – |
| PL-LC-PAIR | `/platform/live-cockpit/devices/pair/:code?` | `…/devices/pair.vue` (537) | platform.devices | – | P: manage_devices | Approves a device pairing (RFC 8628). | device ops | approve (2FA) | The QR `/platform/devices/pair?code=` is redirected. | – |
| PL-LC-METRICS | `/platform/live-cockpit/metrics` | `…/metrics.vue` (278) | platform.live_cockpit | cockpit › liveCockpitMetrics (when devices are off); LiveCockpitNav | P: view_live_cockpit | Measures catalogue with values. | ops | filter | – | – |
| PL-LC-PROFILES | `/platform/live-cockpit/profiles` | `…/profiles/index.vue` (163) | platform.live_cockpit | – (LiveCockpitNav) | A: view/manage_devices | Display profiles list. | device ops | new, open | – | – |
| PL-LC-PROFILE | `/platform/live-cockpit/profiles/:id` | `…/profiles/[id].vue` (22) | platform.live_cockpit | – | A: view/manage_devices | Wrapper around `ProfileEditor`. | device ops | edit | – | – |
| PL-LC-PROFILE-NEW | `/platform/live-cockpit/profiles/new` | `…/profiles/new.vue` (17) | platform.live_cockpit | – | P: manage_devices | Wrapper around `ProfileEditor` (create). | device ops | create | – | – |
| PL-MARKET | `/platform/markets/:key` | `platform/markets/[key].vue` (760) | platform.markets | – (navActive settings) | A: manage/view_markets, publish_market_rules | Market editor: general, legal status, dated rules, companies. | legal, admins | save, publish rules | Linked from PL-SETTINGS-markets. 962: P-025 | – |
| PL-MSG-inbox | `/platform/messaging/inbox` | `platform/messaging/[tab].vue` (88) → `email/_EmailInboxTab` | platform.email | cockpit › platform-messaging | P: manage_email (no per-tab gate) | Inbound e-mail inbox (unread badge). | support | reply | 6 tabs in 3 groups. 962: P-026 | DUP? (name vs PL-ACCOUNT-inbox) |
| PL-MSG-templates | `…/templates` | → `_EmailTemplatesTab` | platform.email | idem | manage_email | E-mail templates. | content | edit | – | – |
| PL-MSG-orchestration | `…/orchestration` | → `_EmailOrchestrationTab` | platform.notifications | idem | manage_email | Which events send what. | ops | toggle | – | DUP? (vs PL-SETTINGS-notifications) |
| PL-MSG-logs | `…/logs` | → `_EmailLogsTab` | platform.email | idem | manage_email | Send log. | ops | – | – | – |
| PL-MSG-health | `…/health` | → `_EmailHealthTab` | platform.email | idem | manage_email | Deliverability health. | ops | – | – | – |
| PL-MSG-settings | `…/settings` | → `_EmailSettingsTab` | platform.email | idem | manage_email | Mail transport settings. | ops | save | – | SETTING-ONLY? |
| PL-MODULE-general | `/platform/modules/:key` | `platform/modules/[key]/[[tab]].vue` (1743) | platform.modules | – (navActive catalog) | P: [manage, view]_modules | Module sheet: identity. | product | edit | 7 sections; empty ones are hidden but still addressable (l.27-34). 962: P-027 | – |
| PL-MODULE-features | `…/:key/features` | same | idem | – | idem | Nav items, contributions, data needs, setup steps. | product | – | – | – |
| PL-MODULE-dependencies | `…/dependencies` | same | idem | – | idem | Requires and dependents. | product | – | – | – |
| PL-MODULE-permissions | `…/permissions` | same | idem | – | idem | Declared permissions and bundles. | product | – | – | – |
| PL-MODULE-commercial | `…/commercial` | same | idem | – | idem | Commercial status and add-on pricing. | product, finance | edit pricing | – | – |
| PL-MODULE-companies | `…/companies` | same | idem | – | idem | Companies using the module. | product | – | – | – |
| PL-MODULE-advanced | `…/advanced` | same | idem | – | idem | Technical editor. | product | edit | – | – |
| PL-OPS-health | `/platform/operations/health` | `platform/operations/[tab].vue` (116) → `_OperationsHealth` | platform.alerts | system › operations | A: 8; tab: view_system_health | System health. | ops | – | 8 tabs in 4 groups. 962: P-028 | – |
| PL-OPS-alerts | `…/alerts` | `_OperationsAlerts` | platform.alerts | idem | view_alerts | Alerts. | ops | ack | – | – |
| PL-OPS-security | `…/security` | `_OperationsSecurity` | platform.security | idem | security.alerts.view | Security alerts. | security | – | – | – |
| PL-OPS-ai | `…/ai` | `_OperationsAi` (+ `platform/ai/_*` 5 partials) | platform.ai | idem | view_ai | AI gateway. | ops | configure | – | – |
| PL-OPS-usage | `…/usage` | `_OperationsUsageConsumption` | platform.ai | idem | any view_usage_monitoring / view_ai | Usage and consumption. | ops | – | – | – |
| PL-OPS-automations | `…/automations` | `_OperationsAutomations` | platform.automations | idem | manage_automations | Scheduled automations and runs (`routes/platform.php:877-881`). | ops | run, toggle | – | – |
| PL-OPS-realtime | `…/realtime` | `_OperationsRealtime` | platform.realtime | idem | realtime.metrics.view | Realtime metrics. | ops | – | – | – |
| PL-OPS-integrations | `…/integrations` | `_OperationsIntegrations` | platform.automations | idem | any view_integrations / manage_automations | Supervision of company integrations (`routes/platform.php:885`). | ops | – | Company side is hidden (CO-INTEGRATIONS). | DUP? |
| PL-ORGPRESETS | `/platform/organization-presets` | `platform/organization-presets/index.vue` (282) | platform.jobdomains | – (navActive catalog) | P: [manage, view]_jobdomains | Org presets catalogue: draft, publish, duplicate, archive. | product | create draft | 962: P-029 | DUP? (vs PL-CATALOG-presets) |
| PL-ORGPRESET | `/platform/organization-presets/:id` | `platform/organization-presets/[id].vue` (400) | platform.jobdomains | – | idem | Visual department or position tree editor. | product | save, publish | 962: P-030 | – |
| PL-PLAN | `/platform/plans/:key` | `platform/plans/[key].vue` (765) | platform.plans | – | P: manage_plans | Plan editor: commercial info, features, limits, public-price governance. | product, finance | save, publish price | 962: P-031 | – |
| PL-REFERENTIALS-REDIRECT | `/platform/workforce/referentials` | `platform/workforce/referentials/index.vue` (21) | platform.markets | – | A: 5 (incl. view_markets) | Redirects to `catalog/jobdomains` (l.17). | – | – | 962: P-037 | REDIRECT, INCOMPLETE? (guard mismatch §3.4) |
| PL-SETTINGS-general | `/platform/settings/general` | `platform/settings/[tab].vue` (194) → `_SettingsGeneral` | platform.settings | system › settings | A: 8; tab: manage_theme_settings | General platform settings. | admins | save | 10 tabs in 5 groups. 962: P-034 | – |
| PL-SETTINGS-theme | `…/theme` | `_SettingsTheme` | idem | idem | manage_theme_settings | Theme. | admins | save | – | – |
| PL-SETTINGS-sessions | `…/sessions` | `_SettingsSession` | idem | idem | manage_session_settings | Session governance. | admins | save | – | – |
| PL-SETTINGS-maintenance | `…/maintenance` | `_SettingsMaintenance` | idem | idem | manage_maintenance | Maintenance mode (drives PU-MAINTENANCE). | admins | toggle | – | – |
| PL-SETTINGS-notifications | `…/notifications` | `_SettingsNotifications` | platform.notifications | idem | manage_notifications | Platform notification settings. | admins | save | – | DUP? (vs PL-MSG-orchestration, PL-ACCOUNT-notifications) |
| PL-SETTINGS-markets | `…/markets` | `international/_TabMarkets` | platform.markets | idem | any manage/view_markets, publish_market_rules | Markets list (owner decision ADR-962.63). | legal, admins | open market | `/platform/markets` redirects here. | – |
| PL-SETTINGS-languages | `…/languages` | `international/_TabLanguages` | platform.markets | idem | manage_markets | Languages. | admins | – | – | – |
| PL-SETTINGS-translations | `…/translations` | `international/_TabTranslations` | platform.translations | idem | manage_translations | Translation overrides. | content | edit | – | – |
| PL-SETTINGS-fx-rates | `…/fx-rates` | `international/_TabFxRates` | platform.markets | idem | manage_markets | FX rates. | finance | – | – | – |
| PL-SETTINGS-feature-flags | `…/feature-flags` | `_SettingsFeatureFlags` | platform.settings | idem | manage_theme_settings | Feature flags. | admins | toggle | Gated by the theme permission. | INCOMPLETE? (HYP: odd permission reuse) |
| PL-SUPPORT-TICKET | `/platform/support/:id` | `platform/support/[id].vue` (482) | platform.support | – (navActive comms) | P: manage_support | Support ticket thread. | support | reply, close | 962: P-035 | – |
| PL-USER | `/platform/users/:id` | `platform/users/[id].vue` (568) | platform.users | – (navActive access) | P: manage_platform_users | Platform user: profile, credentials, roles (rules l.613-614 of the extract). | admins | edit roles | 962: P-036 | – |

### 2.2 Company — manager surfaces (59 files, 96 surfaces)

| ID | URL | File (l.) | Module | Nav | Perm | What it does (code) | Audience | Key actions | Notes | Signals |
|---|---|---|---|---|---|---|---|---|---|---|
| CO-403 | `/company/403` | `company/403.vue` (89) | – | – | none | Refusal page, including the "right pending confirmation" variant. | all | back, home | 962: C-001 | – |
| CO-404 | `/company/:missing(.*)` | `company/[...missing].vue` (22) | – | – | none | In-app not found. | all | home | – | – |
| CO-MODULE-UNAVAILABLE | `/company/module-unavailable` | `company/module-unavailable.vue` (93) | – | – (guard target) | none | Explains a module that is not activated, not in the plan or not available; the CTA depends on rights. | all | activate, see plans | Only `guards.js` links here. 962: C-020 | – |
| CO-AUDIT | `/company/audit` | `company/audit/index.vue` (203) | core.audit | hub › access › audit (advanced) | S, P: audit.view | Company audit log with filters. | admins | filter | 962: C-002 | SETTING-ONLY? |
| CO-BILLING-plan | `/company/billing/plan` | `company/billing/[tab].vue` (167) → `_BillingOverview` | core.billing | hub › billing › billing | S, P: billing.manage | Subscription summary. | owner, billing admin | change plan | `/company/billing`, `/company/plan` and `?tab=` redirect here. 962: C-003 | – |
| CO-BILLING-invoices | `…/invoices` | → `_BillingInvoices` / `_BillingHistory` (`?view=operations`) | core.billing | – | idem | Invoices and payments (2 views). | idem | pay, download | `history` is a legacy key. | – |
| CO-BILLING-payment-methods | `…/payment-methods` | → `_BillingPaymentMethods` | core.billing | – | idem | Saved payment methods. | idem | add card or SEPA | – | – |
| CO-BILLING-closure | `…/closure` | → `_BillingClosure` | core.billing | (suspended landing, guards.js:143) | idem | Data and end of contract; links to CO-DATA (`_BillingClosure.vue:136`). | owner | export, close | – | DUP? (vs CO-DATA) |
| CO-BILLING-activity | `…/activity` | → `_BillingTimeline` | core.billing | – (from the summary) | idem | Billing activity journal (secondary page, not in the tab bar, l.141-152). | idem | back | – | – |
| CO-BILLING-CONSOLIDATED | `/company/billing/consolidated-preview` | `company/billing/consolidated-preview.vue` (320) | core.billing | – | S, billing.manage | Next consolidated invoice preview (`billing.store.js:93`). | owner | – | **No inbound link found.** 962: C-004 | ORPHAN? DUP? (962 noted `_BillingNextInvoice`) |
| CO-BILLING-INVOICE | `/company/billing/invoices/:id` | `company/billing/invoices/[id].vue` (928) | core.billing | – | S, billing.manage | Invoice detail (V2 consolidated sections). | owner | pay, download | Also opened from e-mails and search. 962: C-006 | DUP? (mirror PL-BILLING-INVOICE) |
| CO-BILLING-PAY | `/company/billing/pay` | `company/billing/pay.vue` (1030) | core.billing | – | S, billing.manage | Pay invoices or a regularisation (Stripe; already-paying invoices listed apart). | owner | pay | 962: C-007 | – |
| CO-CATALOGS-fields | `/company/catalogs/fields` | `company/catalogs/[tab].vue` (695) | core.settings (manifest) | hub › documents › company-catalogs | A: settings.manage / documents.configure / workforce.manage | What the company can collect (fields), with origin badges. | admins, HR | activate, custom field | `/company/catalogs` redirects here. 962: C-008 | DUP? (§4.4) |
| CO-CATALOGS-documents | `…/documents` | same | idem | – | idem | Document types catalogue. | idem | activate, custom type | – | DUP? |
| CO-DATA | `/company/data` | `company/data/index.vue` (752) | core.settings (manifest) | hub › company › company-data | none (server decides) | Data extracts: request, follow, download. | owner, delegated | request, revoke | Open while suspended (`guards.js:12`). | DUP? (vs CO-BILLING-closure) |
| CO-LAB-COCKPIT | `/company/design-lab/cockpit` | `company/design-lab/cockpit.vue` (741) | – | – | devOnly | Live HR cockpit prototype (simulated). | DEV | – | No inbound link. 962: C-009 | LAB/DEV |
| CO-LAB-INTEGRATIONS | `/company/design-lab/integrations` | `…/integrations.vue` (744) | – | – | devOnly | Integrations settings prototype. | DEV | – | No inbound link. 962: C-010 | LAB/DEV |
| CO-LAB-PEOPLE | `/company/design-lab/people` | `…/people.vue` (486) | – | – | devOnly | People list proposal. | DEV | – | Linked from PL-LAB-DESIGN only. 962: C-011 | LAB/DEV |
| CO-LAB-PLANNING | `/company/design-lab/planning` | `…/planning.vue` (993) | – | – | devOnly | Live collaborative planning prototype. | DEV | – | No inbound link. 962: C-012 | LAB/DEV |
| CO-LAB-WIDGETS | `/company/design-lab/widgets` | `…/widgets.vue` (15) | – | – | devOnly | Company widget matrix (real data of the clone). | DEV | – | No inbound link. 962: C-013 | LAB/DEV |
| CO-LAB-WORKSPACE | `/company/design-lab/workspace` | `…/workspace.vue` (638) | – | – | devOnly | Workspace proposal. | DEV | – | Linked from PL-LAB-DESIGN. 962: C-014 | LAB/DEV |
| CO-LAB-DEV | `/company/dev-lab` | `company/dev-lab.vue` (276) | workforce | – | P: workforce.view, devOnly | Responsive primitives lab. | DEV | – | Linked from PL-LAB-DESIGN. 962: C-015 | LAB/DEV |
| CO-DOCS-todo | `/company/documents/todo` | `company/documents/[tab].vue` (416) → `_DocumentsTodo` | core.documents | documents › documents | S, A: documents.view / workforce_documents.view / workforce_signature.view; tab: documents.view or signatures | "À traiter": submitted requests (badge). | HR, admins | review | `/company/documents` and legacy `overview` redirect here. 962: C-016 | – |
| CO-DOCS-company | `…/company` | → `_DocumentsVault` | core.documents | – | documents.view | Company documents vault. | admins | deposit | legacy `vault` | – |
| CO-DOCS-people | `…/people` | → `_DocumentsRequests` + `workforce/documents/_HrDocumentsView` | core.documents + workforce_documents | – | documents.manage or workforce_documents.view | Collaborators' documents: requests, or HR generated documents (`?view=generated`). | HR | request, generate | legacy `requests` / `hr` | DUP? (vs CO-PERSON-documents) |
| CO-DOCS-signatures | `…/signatures` | → `workforce/signature/_SignaturesView` | workforce_signature | – | module + workforce_signature.view | Signature requests. | HR | send for signature | `/company/workforce/signature` redirects here. | – |
| CO-DOCS-campaigns | `…/campaigns` | → `_DocumentsCampaigns` | core.documents | – | documents.manage | Bulk document campaigns. | HR | new campaign | Tool view. | – |
| CO-DOCS-payslips | `…/payslips` | → `_DocumentsPayslipImport` | core.documents | – | payslips.import / review | Payslip import batches. | payroll | import | Tool view. | – |
| CO-DOCS-compliance | `…/compliance` | → `_DocumentsCompliance` | core.documents | – | documents.view | Compliance overview. | HR | – | Tool view. | – |
| CO-DOCS-templates | `…/templates` | → `_HrDocumentsView only=templates` | workforce_contract | hub › documents › settings-templates | module + workforce_contract.view | Document and contract templates. | HR admins | edit template | Not offered on the page (l.60-66). `/company/workforce/contract/templates` redirects here. | SETTING-ONLY? |
| CO-DOCS-settings | `…/settings` | → `_DocumentsSettings` | core.documents | hub › documents › settings-documents | documents.configure | Reminders and renewals. | admins | save | Not offered on the page. | SETTING-ONLY? |
| CO-INTEGRATIONS | `/company/integrations` | `company/integrations/index.vue` (561) | core.workflows | **– (withdrawn ADR-914 A)** | S, P: integrations.manage | Service accounts, webhooks, API journal. | admins | create token, webhook | Only reference: `WorkflowsModule.php:24` routeNames (nav emptied l.17-20). 962: C-017 | ORPHAN? |
| CO-MEMBER-REDIRECT | `/company/members/:id` | `company/members/[id].vue` (34) | core.members | – | **S, P: members.view** | Resolves a membership id to the person file (l.14-25). | – | – | Backend links still use it (`count.py`: 17 path refs in `app/`). `/company/members` → people. 962: C-018 | REDIRECT, INCOMPLETE? (guard stricter than target, §3.4) |
| CO-MODULES | `/company/modules` | `company/modules/index.vue` (2028) | core.modules | hub › features › modules | S, P: modules.manage | Offer catalogue (non-core modules), filtered by state; quote and contact sales. | owner | activate, quote | The `modules` space is empty (the item is in the hub). 962: C-022 | DUP? (offers vs CO-BILLING-plan, HYP) |
| CO-MODULE | `/company/modules/:key` | `company/modules/[key].vue` (255) | core.modules | – | S, P: modules.manage | One module's settings panels and mandatory fields. | admins | save settings | Linked through `settingsPanelRegistry.js` and `ModuleHistoryBanner`. 962: C-021 | – |
| CO-NOTIFICATIONS | `/company/notifications` | `company/notifications/index.vue` (355) | core.notifications | – (bell, search) | module only | Notification inbox by category (filtered by permissions). | all users | mark read | 962: C-023 | – |
| CO-PERSON-overview | `/company/people/:personRef` | `company/people/[personRef]/[[tab]].vue` (10) → `_PersonFile.vue` (1471) | core.members | – (from the list) | A: members.view / workforce.view | Person file: overview and history. | managers, HR | actions bar | Server-driven sections (`_PersonFile.vue:94-110`). 962: C-024 | – |
| CO-PERSON-profile | `…/:personRef/profile` | same | idem | – | section rights | Personal and employment info. | HR | edit | – | – |
| CO-PERSON-documents | `…/documents` | same | idem | – | section rights | Contract, documents, payslips. | HR | request, sign | – | DUP? (vs CO-DOCS-people) |
| CO-PERSON-time | `…/time` | same | idem | – | section rights | Planning, time and leave of the person. | managers | – | – | – |
| CO-PERSON-access | `…/access` | same | idem | – | section rights | Account and access (roles). | admins | invite, change role | – | DUP? (vs CO-ROLES, §4.1) |
| CO-PEOPLE | `/company/people` | `company/people/index.vue` (23) → `_PeopleSpace` | core.members | team › people **and** team › workforce-people | A: members.view / workforce.view / roles.view | People directory with filters; hire wizard. | managers | hire, import, open | `?tab=roles` → CO-ROLES. `/company/members`, `/people/hr` and `/workforce/employees` redirect here. 962: C-026 | DUP? (two nav items, one target) |
| CO-PEOPLE-ROLES-REDIRECT | `/company/people/roles` | `company/people/roles.vue` (14) | core.members | – | A: 3 | Redirects to `company-roles` (l.9). | – | – | Still in `MembersModule` routeNames. 962: C-027 | REDIRECT |
| CO-PROFILE-overview | `/company/profile/overview` | `company/profile/[tab].vue` (84) → `_CompanyProfileOverview` | core.settings | hub › company › company-profile | S, P: settings.view | Company legal identity and profile. | admins | edit | **A `[tab]` page with a single tab** (l.17-23). 962: E-005 | SETTING-ONLY? INCOMPLETE? (single-tab shell) |
| CO-ROLES | `/company/roles` | `company/roles.vue` (24) → `people/_RolesSpace` | core.roles | hub › access › settings-roles | S, P: roles.view | Roles and permissions (RBAC) with `shared/_PermissionMatrix`. | admins | edit role, confirm access | 962: C-029 | DUP? (§4.1) |
| CO-SETTINGS | `/company/settings` | `company/settings/index.vue` (320) | – | settings space (hub link) | none (entries are pre-filtered) | Settings hub: the server's settings entries by section and level, with search. | managers | open entry | 962: C-030 | – |
| CO-SHIP-LIST | `/company/shipments` | `company/shipments/index.vue` (389) | logistics_shipments | activity › shipments | P: shipments.view | Shipments list. | dispatch | create, open | Logistics jobdomain. 962: C-033 | – |
| CO-SHIP-CREATE | `/company/shipments/create` | `company/shipments/create.vue` (180) | logistics_shipments | – (search action, list) | P: shipments.create | Create a shipment, optionally assign a driver. | dispatch | create | 962: C-032 | – |
| CO-SHIP | `/company/shipments/:id` | `company/shipments/[id].vue` (521) | logistics_shipments | – | P: shipments.view | Shipment detail, assignment, scheduling. | dispatch | assign, schedule | 962: C-031 | – |
| CO-SUPPORT | `/company/support` | `company/support/index.vue` (245) | core.support | – (footer, search) | P: support.view | Company tickets to the Platform. | users with support.view | new ticket | Open while suspended. 962: C-035 | – |
| CO-SUPPORT-TICKET | `/company/support/:id` | `company/support/[id].vue` (259) | core.support | – | P: support.view | Ticket thread. | idem | reply | 962: C-034 | – |
| CO-WORKFLOWS | `/company/workflows` | `company/workflows/index.vue` (216) | core.workflows | **– (withdrawn ADR-914 A)** | P: automations.view | Automation rules list. | admins | create rule | Only reached by URL (`WorkflowsModule.php:17-24`). API live (`routes/company.php:656-665`). 962: C-037 | ORPHAN? |
| CO-WORKFLOW | `/company/workflows/:id` | `company/workflows/[id].vue` (523) | core.workflows | – | P: automations.view | Rule editor and logs. | admins | edit | 962: C-036 | ORPHAN? |
| CO-WF-COCKPIT | `/company/workforce/cockpit` | `company/workforce/cockpit/index.vue` (263) | workforce | time › workforce-cockpit ("Aujourd'hui") | P: workforce.view (surface hr) | HR live view: day planning, work centre (requests), watch list. | managers | decide in place | Also from the home band (`WorkforceTodayBand.vue:38`). 962: C-038 | DUP? (§4.5 "today" views) |
| CO-WF-COMMS | `/company/workforce/communications` | `…/communications/index.vue` (297) | workforce | team › workforce-communications | P: workforce.view + A: announcements_manage / view_all | Announcements, plus an HR indicators view (local tabs). | HR | publish, CSV | Nav only. 962: C-039 | – |
| CO-WF-CONTRACTS | `/company/workforce/contracts` | `…/contracts/index.vue` (329) | workforce | team › workforce-contracts | P: workforce.contracts | Contract register (read; the state machine lives on the person file). | HR | open contract | 962: C-042 | DUP? (vs CO-PERSON-documents contract) |
| CO-WF-DISCIPLINE-cases | `/company/workforce/discipline` | `…/discipline/[[tab]].vue` (334) | workforce_discipline | team › workforce-discipline | P: workforce_discipline.open | Disciplinary cases and the "to handle" queue (preparation only, D5a). | HR | open case | New since 962. | INCOMPLETE? ("nothing pronounced before D5b", l.1-4 of the extract) |
| CO-WF-DISCIPLINE-settings | `…/discipline/settings` | same | workforce_discipline | hub › organization › settings-discipline | tab: workforce_discipline.settings (else cases) | Sanction scale from the validated Market catalogue; four-eyes. | admins | confirm scale | Reached from the hub and a page button. | SETTING-ONLY? |
| CO-WF-DSN-REDIRECT | `/company/workforce/dsn` | `…/dsn/index.vue` (18) | workforce_payroll | – | P: payroll_prepare | Redirects to `payroll/declarations`. | – | – | 962: C-045 | REDIRECT |
| CO-WF-DSN | `/company/workforce/dsn/:id` | `…/dsn/[id].vue` (588) | workforce_payroll | – | P: payroll_prepare (API needs payroll_export) | One DSN declaration: steps, organisation answers, honest gateway capability. | payroll | submit, follow | 962: C-044 | – |
| CO-WF-EMPLOYEE-REDIRECT | `/company/workforce/employees/:id` | `…/employees/[id].vue` (22) | workforce | – | P: workforce.view | Redirects to `/company/people/employee-{id}`. | – | – | It sits in a folder holding 21 live partials. 962: C-046 | REDIRECT |
| CO-WF-HIRING | `/company/workforce/hiring` | `…/hiring/index.vue` (226) | workforce | team › workforce-hiring | P: workforce.manage | Hiring files with server-computed buckets. | HR | hire | 962: C-049 | – |
| CO-WF-HIRING-FILE | `/company/workforce/hiring/:id` | `…/hiring/[id].vue` (462) | workforce | – | P: workforce.manage | One hiring file (revision-checked writes). | HR | verify, finalise | 962: C-048 | – |
| CO-WF-LEAVE-requests | `/company/workforce/leave` | `…/leave/[[tab]].vue` (2126) | workforce_leave | time › workforce-leave | A: leave_view_all / approve / manage | Leave requests. | managers | approve, reject, declare absence | 962: C-051 | – |
| CO-WF-LEAVE-files | `…/leave/files` | → `_AbsenceFilesQueue` | workforce_leave | – | leave_approve or leave_manage | Absence files to handle. | managers | decide | – | – |
| CO-WF-LEAVE-calendar | `…/leave/calendar` | → `_LeaveCalendar` | workforce_leave | – | page | Leave calendar. | managers | – | – | DUP? (vs planning, HYP) |
| CO-WF-LEAVE-balances | `…/leave/balances` | same | workforce_leave | – | page | Balances. | HR | adjust | – | – |
| CO-WF-LEAVE-config | `…/leave/config` | same (policy fields, closing, accruals) | workforce_leave | hub › organization › settings-leave-types | nav: leave_manage | Absence types, acquisition, closing. | HR admins | configure | Tab shown **only** when opened from Settings (l.700-702). | SETTING-ONLY? |
| CO-WF-ONBOARDING | `/company/workforce/onboarding` | `…/workforce/onboarding.vue` (347) | workforce | – (search entry; links in org and settings) | S, P: workforce.manage | HR setup assistant (steps by active modules). | HR admins | resume steps | `organization/[tab].vue:274`, `settings/[tab].vue:273`. 962: C-052 | DUP? (vs module setup flows, HYP) |
| CO-WF-ORG-departments | `/company/workforce/organization/departments` | `…/organization/[tab].vue` (1014) | workforce | hub › organization › workforce-organization | P: workforce.view + A: 5 | Departments tree. | HR | create, delete | 962: C-053 | – |
| CO-WF-ORG-roles | `…/organization/roles` | same | workforce | – | page | **Job positions** (tab key `roles`; `positions` is an alias, l.70). | HR | create position | Name collides with RBAC roles. | DUP? (naming, §4.1) |
| CO-WF-ORG-locations | `…/organization/locations` | → `_OrganizationLocations` | workforce_planning | – | planning module + planning_view | Work locations (moved from Planning). | HR | edit | – | – |
| CO-WF-ORG-establishments | `…/organization/establishments` | → `_OrganizationEstablishments` | workforce | – | page | Legal establishments. | HR | edit | – | – |
| CO-WF-POSITION-overview | `/company/workforce/organization/positions/:id` | `…/positions/[id]/[[tab]].vue` (756) | workforce | – | P: workforce.view | Position file: duties, requirements read (links to requirements). | HR | edit info | 962: C-054 | – |
| CO-WF-POSITION-people | `…/positions/:id/people` | same | workforce | – | page | People holding the position. | HR | – | – | – |
| CO-WF-POSITION-reprise | `…/positions/:id/reprise` | same | workforce | – | settings.manage / documents.configure | Adopt the rules that roles impose today on this position. | admins | adopt | – | – |
| CO-WF-PAYROLL-periods | `/company/workforce/payroll` | `…/payroll/[[tab]].vue` (616) | workforce_payroll | payroll › workforce-payroll | P: payroll_prepare | Payroll periods (amounts masked in the UI only; comment l.1-6 of the extract). | payroll | compute, validate | 962: C-055 | INCOMPLETE? (UI-only masking acknowledged) |
| CO-WF-PAYROLL-regularizations | `…/payroll/regularizations` | → `_PayrollRegularizations` | workforce_payroll | – | page | Post-validation adjustments. | payroll | create | – | – |
| CO-WF-PAYROLL-declarations | `…/payroll/declarations` | → `_PayrollDeclarations` | workforce_payroll | – (search-dsn) | payroll_export | DSN declarations (the DSN's single place). | payroll | prepare DSN | alias `dsn` | – |
| CO-WF-PAYRUN | `/company/workforce/payroll/:id(\d+)` | `…/payroll/[id].vue` (658) | workforce_payroll | – | P: payroll_prepare | Payroll run detail, guidance, validation. | payroll | validate, export | 962: C-056 | – |
| CO-WF-PLANNING | `/company/workforce/planning` | `…/planning/index.vue` (3704) | workforce_planning | time › workforce-planning | P: planning_view | Planning (4 modes), applies templates. | planners | publish, swap | Largest page. 962: C-057 | – |
| CO-WF-PLANNING-LIBRARY | `/company/workforce/planning/library` | `…/planning/library.vue` (14) → `<PlanningPage library />` | workforce_planning | hub › organization › planning-library | P: planning_view (nav: planning_manage) | Templates, week templates, task types, import. | planners | edit templates | Same component as the planning page. | SETTING-ONLY? DUP? |
| CO-WF-REFERRALS-applications | `/company/workforce/referrals` | `…/referrals/[[tab]].vue` (455) | workforce_referral | team › workforce-referrals | P: workforce_referral.review | Referral applications review; convert to a hiring file. | HR | decide, convert | 962: C-058 | – |
| CO-WF-REFERRALS-settings | `…/referrals/settings` | same | workforce_referral | hub › organization › settings-referrals | tab: workforce_referral.manage | Programme settings. | HR admins | save | – | SETTING-ONLY? |
| CO-WF-REQUESTS | `/company/workforce/requests` | `…/requests/index.vue` (105) | workforce | **– (`decide` space empty)**; search, home, cockpit | A: 13 decision rights | "À décider" inbox (GET /decisions; `routes/company.php:96`). | deciders | decide | `HomePrioritiesSection.vue:54`, `cockpit/_WorkCenter.vue:67`. 962: C-059 | DUP? (vs CO-WF-COCKPIT work centre) |
| CO-WF-REQUIREMENTS | `/company/workforce/requirements` | `…/requirements/index.vue` (29) | workforce | hub › documents › workforce-requirements | S, A: settings.manage / documents.configure | THE editor of what each position asks (`?scope=job_role:id`). | admins, HR | edit rules, adopt | 962: C-060 | DUP? (§4.4) |
| CO-WF-SETTINGS-general | `/company/workforce/settings/general` | `…/settings/[tab].vue` (361) | workforce | hub › organization › workforce-settings | S, P: workforce.view + A: 5 | HR settings centre: general (read-only without manage). | HR admins | save | Server sections (`WorkforceSettingsController.php:37-47`). `/workforce/configuration` → worktime. 962: C-061 | – |
| CO-WF-SETTINGS-worktime | `…/worktime` | → `_WorkingTimeSetup`, `_WorkforceRulesSection` | workforce | – | workforce module | Working time rules (single source). | HR admins | save | legacy `rules` | – |
| CO-WF-SETTINGS-convention | `…/convention` | → `_ConventionChangesSection`, `_ConventionCompliance` | workforce | – | workforce module | Convention changes to decide. | HR admins | decide | – | – |
| CO-WF-SETTINGS-timetracking | `…/timetracking` | → `_TimeTrackingSection` | workforce | – | workforce module | Time-tracking policies, channels, geolocation. | HR admins | save | – | – |
| CO-WF-SETTINGS-contract | `…/contract` | → `_ContractSettingsSection` | workforce_contract | – | module + workforce_contract.view | Contract settings. | HR admins | save | – | DUP? (vs CO-DOCS-templates) |
| CO-WF-SETTINGS-signature | `…/signature` | → `_SignatureSettingsSection` | workforce_signature | hub › documents › settings-signature | module + workforce_signature.admin | E-signature provider. | admins | configure | – | – |
| CO-WF-TIME-cockpit | `/company/workforce/time` | `…/time/[[tab]].vue` (1667) → `_TimeCockpit` | workforce | time › workforce-time | A: timesheet_view / planning_view; tab: timesheet_view + manages time | "Écarts" planned vs actual for the team. | managers | correct | A planning-only user is redirected to planning (l.44). 962: C-063 | DUP? (§4.5) |
| CO-WF-TIME-entries | `…/time/entries` | same | workforce | – | timesheet_view | Presence entries (own for an employee). | managers, employees | correct | – | DUP? (vs EM-MYSPACE-today, HYP) |
| CO-WF-TIME-timesheets | `…/time/timesheets` | → `_TimesheetBatchApprove` | workforce | – | timesheet_view | Timesheets (submit or approve). | managers, employees | approve batch | – | – |
| CO-WF-TIMESHEET | `/company/workforce/time/:id(\d+)` | `…/time/[id].vue` (566) | workforce | – | P: timesheet_view | Timesheet detail and validation with a regulatory check. | managers | approve | 962: C-064 | – |

### 2.3 Employee (6 files, 15 surfaces)

Employee surfaces also include shared pages already listed above:
- CO-NOTIFICATIONS, CO-SUPPORT (support.view), the help centre (PU-HELP*);
- CO-WF-TIME-entries and CO-WF-TIME-timesheets (own data with `timesheet_view`).

| ID | URL | File (l.) | Module | Nav | Perm | What it does (code) | Audience | Key actions | Notes | Signals |
|---|---|---|---|---|---|---|---|---|---|---|
| EM-HOME | `/home` | `home.vue` (34) → `CompanyHome` / `PersonalHome` | core.dashboard | home › dashboard | none | THE single Company home: a manager gets CompanyHome (with the personal block when employed); others get PersonalHome. | everyone | personal actions, priorities | `/dashboard` and `/company/workforce` redirect here. 962: C-066 / E-006 | DUP? (§4.5) |
| EM-MYSPACE-today | `/company/my-space/today` | `company/my-space/[tab].vue` (285) → `MyWork` | (none: `/profile/space` capabilities) | personal › my-space | none; capability `employment` | Today: clock, shifts, swaps, acts, expenses, incidents. | employees | clock in or out, swap | `/company/my-space` and `/company/workforce/me` redirect here. 962: E-001 | DUP? (vs CO-WF-TIME-entries, HYP) |
| EM-MYSPACE-absences | `…/absences` | same | – | – (search action `request-leave`) | `employment` | My absences, request leave. | employees | request leave | – | – |
| EM-MYSPACE-documents | `…/documents` | → `AccountSettingsDocuments` | – | – | cap `documents` | "À fournir": requested documents (badge). | employees | upload | `/account-settings/documents` redirects here. | – |
| EM-MYSPACE-received | `…/received` | same | – | – | cap `hr_documents` | Documents issued by the company. | employees | download | – | – |
| EM-MYSPACE-payslips | `…/payslips` | → `MyPayslips` | – | – | cap `payslips` | My payslips. | employees | download | – | – |
| EM-MYSPACE-signatures | `…/signatures` | → `MySignatures` | – | – | cap `signatures` | Documents to sign (links to PU-SIGN). | employees | sign | – | – |
| EM-MYSPACE-exit-documents | `…/exit-documents` | → `MyExitDocuments` | – | – | cap `exit_documents` | End-of-contract documents. | leavers | download | – | – |
| EM-MYSPACE-overview | `…/overview` | same | – | – | cap `profile` | "Mon profil": contract summary plus links to Mon compte. | employees | open account | – | DUP? (vs EM-ACCOUNT-account) |
| EM-DELIVERIES | `/company/my-deliveries` | `company/my-deliveries/index.vue` (290) | logistics_shipments | activity › my-deliveries | P: shipments.view_own (history readable) | Driver's delivery cards with the next step. | drivers | advance status | Hidden from shipments.view holders (`excludePermission`). 962: E-002 | – |
| EM-DELIVERY | `/company/my-deliveries/:id` | `company/my-deliveries/[id].vue` (298) | logistics_shipments | – | P: shipments.view_own | Delivery detail and confirmation. | drivers | deliver, undo | 962: E-003 | DUP? (vs CO-SHIP, a different audience) |
| EM-REFERRALS | `/company/my-referrals` | `company/my-referrals/index.vue` (447) | workforce_referral | personal › my-referrals | P: workforce_referral.refer; fact employment | Open positions, recommend a contact, follow one's referrals. | employees | refer, withdraw | Nav only. 962: E-004 | – |
| EM-ACCOUNT-account | `/account-settings/account` | `account-settings/[tab].vue` (92) | core.settings (manifest) | personal (avatar) › account-settings | none | Identity. | every user | edit | `/account-settings` and `/profile` redirect here; legacy `preferences` → account. 962: X-011 | – |
| EM-ACCOUNT-security | `…/security` | same | idem | avatar | none | Password, 2FA, sessions. | every user | change password | – | – |
| EM-ACCOUNT-notifications | `…/notifications` | same | idem | avatar | none | What the person receives (preferences). | every user | toggle | – | DUP? (naming vs CO-NOTIFICATIONS inbox) |

### 2.4 Public and system pages (18 files, 18 surfaces)

| ID | URL | File (l.) | Module | Nav | Perm | What it does (code) | Audience | Key actions | Notes | Signals |
|---|---|---|---|---|---|---|---|---|---|---|
| PU-LANDING | `/` | `index.vue` (399) | – | – | public | Marketing landing; offers only the trades actually served. | prospects | register | 962: X-001 | – |
| PU-404 | `/:error(.*)` (alias `/pages/misc/not-found/:error(.*)`) | `[...error].vue` (74) | – | – | public | Global not found; sends a signed-in person to their home. | all | home | The alias is a Vuexy template leftover (HYP). 962: X-007 | INCOMPLETE? (stale alias) |
| PU-LOGIN | `/login` | `login.vue` (274) | – | – | public, unauth-only | Company login (2FA) and workspace landing. | users | sign in | 962: X-002 | – |
| PU-FORGOT | `/forgot-password` | `forgot-password.vue` (180) | – | – | public, unauth-only | Reset request (anti-enumeration). | users | send | 962: X-003 | – |
| PU-RESET | `/reset-password` | `reset-password.vue` (245) | – | – | public | New password and account activation (`AccountActivationNotification`). | users | set password | 962: X-004 | – |
| PU-REGISTER | `/register` | `register/index.vue` (1241) + 9 `_RegisterStep*` | – | – | public, unauth-only | Self-service sign-up wizard with dynamic steps (industry, company, convention, scope, prepared, plan, add-ons, account, summary). | prospects | create company | Steps are shared with PL-COMPANY-CREATE. 962: X-019 | DUP? |
| PU-INVITATIONS | `/invitations` | `invitations.vue` (42) | – | – (guard target if 0 company) | public (identity checked by the server) | Accept a pending membership invitation. | invitees | accept | 962: X-005 | – |
| PU-ONBOARDING | `/onboarding#t=` | `onboarding/index.vue` (435) | – | – | public, token in the fragment | A recruit's onboarding file without an account. | recruits | fill, upload | 962: X-017 | – |
| PU-REFERRAL | `/referral#t=` | `referral/index.vue` (247) | – | – | public, token in the fragment | Candidate application through referral (consent). | candidates | apply | 962: X-018 | – |
| PU-SIGN | `/sign/:token` | `sign/[token].vue` (290) | – | – | public token | Signer journey (PAdES, non-extractable key). | signers | sign | 962: X-020 | – |
| PU-AUDIENCE-CONFIRM | `/audience/confirm` | `audience/confirm.vue` (112) | – | – | public | Confirms a mailing-list subscription (POST `/api/audience/confirm`, `routes/api.php:78-83`). | subscribers | confirm | No front or back builder of this link found by `rg` (HYP: the token is returned to the subscribe caller, `AudienceSubscribeService.php`). 962: X-012 | ORPHAN? (HYP) |
| PU-AUDIENCE-UNSUB | `/audience/unsubscribe` | `audience/unsubscribe.vue` (123) | – | – | public | Explicit-click unsubscribe. | subscribers | unsubscribe | Same as above. 962: X-013 | ORPHAN? (HYP) |
| PU-MAINTENANCE | `/maintenance` | `maintenance.vue` (363) | – | – | public | Maintenance page with a newsletter subscribe. | all | subscribe | Driven by PL-SETTINGS-maintenance. 962: X-006 | – |
| PU-DISPLAY | `/display/:application?` | `display.vue` (919) | – | – | public (device, never a user session) | Generic display shell for paired screens (RFC 8628 code, browser_cookie mode, single leader tab). | devices | show code | New since 962 (DM-3). | – |
| PU-HELP | `/help-center` | `help-center/index.vue` (361) | (core/platform.documentation footer) | footer | public | Help centre home with quick actions by audience. | all | search | 962: X-014 | – |
| PU-HELP-TOPIC | `/help-center/:topicSlug` | `help-center/[topicSlug]/index.vue` (190) | – | – | public | Topic articles. | all | open | 962: X-015 | – |
| PU-HELP-ARTICLE | `/help-center/:topicSlug/:articleSlug` | `help-center/[topicSlug]/[articleSlug].vue` (437) | – | – | public | Article with TOC, related articles, feedback. | all | feedback | 962: X-016 | – |
| PU-UILAB | `/ui-lab` | `ui-lab.vue` (144) | – | – | devOnly (company scope) | "Leezr Premium" reference preview (fixtures). | DEV | – | Linked from PL-LAB-DESIGN and PL-LAB-COMPONENTS. 962: X-008 | LAB/DEV |

---

## 3. Orphan and suspicious items

### 3.1 Routable pages with no navigation entry and no inbound link (FACT: `rg` on the route name and the static path, file itself excluded)

| Surface | Evidence | Comment |
|---|---|---|
| CO-BILLING-CONSOLIDATED `company/billing/consolidated-preview.vue` | 0 references to `company-billing-consolidated-preview` or `/company/billing/consolidated-preview`. Only the store and API call exist (`modules/company/billing/billing.store.js:93`, `routes/company.php:148`). | Reachable by typed URL only. |
| PL-BILLING-CONSOLIDATED `platform/billing/consolidated-preview.vue` | 0 references. Store at `modules/platform-admin/billing/billing-invoices.store.js:57`, API at `routes/platform.php:339`. | Its own comment speaks of "return where the operator came from", but no caller exists. |
| CO-WORKFLOWS, CO-WORKFLOW, CO-INTEGRATIONS | Only `app/Modules/Core/Automations/WorkflowsModule.php:24` (`routeNames`). Nav emptied by ADR-914 A (l.17-20). APIs are live (`routes/company.php:656-665`). | Deliberately hidden, but the pages and guards are still shipped and work by direct URL for `automations.view` or `integrations.manage` holders. |
| PL-LAB-DESIGN and 4 company labs (cockpit, integrations, planning, widgets) | 0 references. The other labs are linked only from `platform/design-lab/index.vue`. | Dev-only (see 3.3). |
| CO-WF-ONBOARDING | No nav item. Reached only through the search entry `WorkforceModule.php:67` and buttons `organization/[tab].vue:274` and `settings/[tab].vue:273`. | Low discoverability (HYP). |
| CO-WF-REQUESTS ("À décider") | No nav item (the `decide` space is empty). Linked from home, cockpit and search. | Not orphan, but the declared space `decide` (`NavGroupRegistry.php:70`) is dead. |
| PU-AUDIENCE-CONFIRM, PU-AUDIENCE-UNSUB | No URL builder found in `app/` or `resources/views`. Only the maintenance allowlist `app/Modules/Platform/Maintenance/MaintenanceMode.php:21-22`. | HYP: the e-mail link may be built outside (provider template). Check in the recipe. |
| Error and access pages (CO-403, CO-404, PL-403, PL-404, CO-MODULE-UNAVAILABLE, PU-404) | Reached by the guards and the catch-all only. | Expected. |

Pages reachable **only** through one nav entry and nothing else (FACT, `count.py`): CO-WF-COMMS, EM-REFERRALS, CO-WF-REFERRALS-*, CO-WF-DISCIPLINE-* (plus one automation link). This is not an anomaly; it is listed for the navigation axis.

Stale manifest `routeNames` still pointing to redirect stubs (FACT):
- `core.members` → `company-people-roles` and `company-members-id`;
- `workforce_documents` → `company-workforce-documents`. That name is defined only by a redirect, `additional-routes.js:76-81`.

Stale nav i18n keys (FACT, `resources/js/plugins/i18n/locales/fr.json` `nav.platform` and `nav.company`): about 60 keys for 47 items. Examples: `members`, `plan`, `workflows`, `integrations`, `workforce-me`, `workforce-dsn`, `platform-supervision`, `plans`, `fields`. They are historic entries.

### 3.2 `_` partials not imported anywhere (FACT, `partials.py`; `rg` without the path also finds no other use)

| Partial | Lines | Probable former use |
|---|---|---|
| `resources/js/pages/company/documents/_DocumentsActivityTimeline.vue` | 91 | Documents activity view (the documents hub no longer has an activity tab) |
| `resources/js/pages/company/workforce/employees/_EmployeeAccessCard.vue` | 98 | The retired employee page (C-046, ADR-962.26) |
| `resources/js/pages/help-center/_HelpCenterQuickActions.vue` | 104 | Help-centre quick actions (now inline in `help-center/index.vue`, HYP) |

Structural observations (FACT):
- Ten directories contain only partials and no route: `platform/ai` (5), `platform/jobdomains` (15), `platform/modules` (3), `platform/email` (9), `platform/international` (4), `company/dashboard` (3), `company/workforce/contract` (2), `company/workforce/signature` (4), `company/workforce/documents` (3), `shared` (1). In addition, `company/workforce/employees` holds 21 live partials next to a redirect stub. Live code therefore sits under the paths of retired pages.
- Cross-scope partial imports:
  - `shared/_PermissionMatrix.vue` → `platform/access/_RolesTab.vue` and `company/people/_RolesManager.vue`;
  - `company/workforce/contract/_ContractEditor.vue` → `platform/catalog/_CatalogContractTemplates.vue` and `platform/jobdomains/_JobdomainContractDialog.vue`;
  - `register/_RegisterStepCompany.vue` → `platform/companies/create.vue`;
  - `register/_RegisterStepPlan.vue` → `platform/companies/_CreateStepSubscription.vue`.

### 3.3 Lab, design and test pages: production guard (FACT)

- The 13 pages are:
  - `ui-lab.vue`, `company/dev-lab.vue` and `platform/presentation-lab.vue`;
  - `platform/design-lab/{index,components,matrix,widgets}.vue`;
  - `company/design-lab/{cockpit,integrations,people,planning,widgets,workspace}.vue`.
- **Double guard:**
  1. Excluded from compilation on `vite build`: `vite.config.js:18-23`, `vite.config.js:41`.
  2. Every one declares `meta.devOnly`, and `guards.js:36` redirects to `/` when `!import.meta.env.DEV`.
- So they are **not shipped in production builds**. In a DEV server, any signed-in Company user can reach the Company labs; `dev-lab` also requires `workforce.view`. The Platform labs require `view_dashboard`.
- Supporting components outside `pages/` are still compiled in production if they are imported elsewhere: `resources/js/components/design-lab/{LabBanner,LabTrendDemo,WidgetMatrix}.vue`. HYP: imported only by labs, which is tree-shaken, but to be confirmed.
- No partial is imported only by a lab (`partials.py` found none).

### 3.4 Guard inconsistencies found while inventorying (FACT from the code; behaviour = HYP until checked in the recipe)

| Item | Evidence | Expected effect (HYP) |
|---|---|---|
| CO-MEMBER-REDIRECT is stricter than its target | `company/members/[id].vue:2` needs `surface:'structure'` and `members.view`. The target `company/people/[personRef]/[[tab]].vue:5` needs any of members.view / workforce.view. | An operational-level manager or a `workforce.view`-only user who follows an old `/company/members/{id}` link (17 backend path references) gets a 403 instead of the file. |
| PL-REFERENTIALS-REDIRECT | `platform/workforce/referentials/index.vue` allows `view_markets`, `manage_markets`, `publish_market_rules` and `view_workforce_referentials`, then redirects to `platform-catalog-tab/jobdomains`. That page's anyPermission (`catalog/[tab].vue`) has none of the first three markets rights and no `view_workforce_referentials`. | A markets-only operator lands on the 403. |
| PL-CATALOG-presets → PL-ORGPRESETS | The presets tab is offered for `presets.view` (`catalog/[tab].vue:32`) and links to `/platform/organization-presets` (`_CatalogPresets.vue:178`). That page needs `manage_jobdomains` or `view_jobdomains` (`organization-presets/index.vue` meta). | 403 for a `presets.view`-only operator. |
| CO-WF-PLANNING-LIBRARY | Page `planning_view`, nav item `planning_manage` (`WorkforcePlanningModule.php:36`). | A reader reaches it by URL: read-only by design (comment l.1-4). |
| PL-SETTINGS-feature-flags | Gated by `manage_theme_settings` (`settings/[tab].vue:44`). | Permission reuse; check the intent. |
| Billing tabs | 13 of 16 Platform billing tabs share `view_billing`. 6 messaging tabs share `manage_email` (`messaging/[tab].vue:29-36`, no per-tab gate). | Coarse-grained access (Axis 9). |

---

## 4. Overlaps worth checking (FACT = code evidence; whether it is a real duplicate = HYP)

1. **"Roles" means three different things.**
   - `company/roles.vue` (RBAC roles, `RolesSpace`, `roles.view`).
   - `company/people/roles.vue` (a redirect to it).
   - The **`roles` tab of `company/workforce/organization/[tab].vue` = job positions** (l.70: `positions → roles`).
   - The person file's `access` group (account and role).
   - Platform `access/roles` shares `shared/_PermissionMatrix.vue`.
   - The position file's `reprise` tab shows "what access roles impose on this position" (`positions/[id]/[[tab]].vue` header comment).
   - This is a core input for Axis 2 (one role definition).
2. **One person, three addresses.** `company/members/[id]` (membership id → resolve API) and `company/workforce/employees/[id]` (employee id → `employee-{id}`) both lead to `company/people/[personRef]/[[tab]]` (`_PersonFile.vue`, 1471 l.). Two manifest entries (`people` with surface structure, and `workforce-people` operationalOnly) point to the same `company-people` route (`MembersModule.php:23`, `WorkforceModule.php:40`). Documents also appear in three places: CO-PERSON-documents, CO-DOCS-people and EM-MYSPACE-*. The contract appears in CO-WF-CONTRACTS (register; the "state machine stays on the person file") and CO-PERSON-documents.
3. **Billing in both scopes.**
   - Company: `billing/[tab]` (5 tabs), `billing/invoices/[id]` (928 l.), `billing/pay` (1030 l.), `billing/consolidated-preview` (orphan).
   - Platform: `billing/[tab]` (16 tabs), `billing/invoices/[id]` (831 l., "mirror of the Company page"), `billing/consolidated-preview` (orphan), and `companies/[id]/billing` (the company ledger; `/platform/billing/ledger` redirects to the companies list).
   - Platform `billing/approvals` is `_BillingSubscriptionsTab` with `initial-status="pending"` (`platform/billing/[tab].vue:256`).
   - Data recovery appears in both CO-BILLING-closure and CO-DATA (`_BillingClosure.vue:136` links to `company-data`).
   - Data extracts appear three times on the Platform side: `companies/index` extractions view, `companies/[id]/extractions`, and the Company-side CO-DATA.
4. **"What is required / collected" is configured in up to five places:**
   - `company/catalogs/[tab]` (fields and documents availability, plus company-wide obligation);
   - `company/workforce/requirements` (per position: "the ONE place", C-060);
   - the `reprise` tab of `positions/[id]` (adopt the role rules);
   - `company/documents/settings` (reminders and renewals);
   - Platform `catalog/fields`, `catalog/documents` and jobdomain `file`.

   Settings hub entries: `company-catalogs`, `workforce-requirements`, `settings-documents`, `settings-templates`, `settings-signature` (all section `documents`).
5. **"Today" and home views.**
   - `home.vue` (CompanyHome or PersonalHome).
   - `workforce/cockpit` (nav "Aujourd'hui": day planning plus the work centre that holds the requests inbox).
   - `workforce/time/cockpit` (tab "Écarts", planned vs actual).
   - `workforce/requests` ("À décider", the same `/decisions` store as the cockpit work centre and the home block, per `requests/index.vue` header).
   - `my-space/today` (personal).

   An employee also records time in `my-space/today` (`MyWork`) and in `workforce/time/entries` or `timesheets` when holding `timesheet_view`. HYP: two personal time surfaces.
6. **Settings scattered (Company).**
   - The hub has 17 entries, which open:
     - 6 standalone pages: profile, data, catalogs, requirements, roles, audit;
     - 2 pages that are also operational menus: modules and billing;
     - 2 multi-tab settings pages: `workforce/settings` (6) and `workforce/organization` (4);
     - **5 tabs hidden inside operational pages**: leave `config`, discipline `settings`, referrals `settings`, documents `templates` and `settings`;
     - 1 wrapper of an operational page: `planning/library` = `<PlanningPage library />`.
   - `company/profile/[tab]` is a tabbed shell with a single tab.
   - HR settings `contract` and `signature` sit next to documents `templates` and documents `signatures`.
   - HR onboarding assistant (`workforce/onboarding.vue`) vs module setup steps (`ModuleManifest::$setup`, ADR-803). HYP overlap.
7. **Settings scattered (Platform).**
   - `settings/[tab]` (10 tabs, including markets, languages, translations and FX).
   - `billing/settings` (moved from Settings).
   - `messaging/settings` (mail transport).
   - Notifications appear four times: `settings/notifications`, `messaging/orchestration`, `account/notifications` (personal preferences) and `account/inbox` (personal inbox), next to `messaging/inbox` (e-mail inbox).
8. **Presets and trade configuration (Platform).**
   - `catalog/presets` (versioned library), `organization-presets/index` and `[id]` (org tree editor), and the jobdomain `functions` and `rules` spaces, which hold the recommended families (`_CatalogPresets.vue` header: "UN endroit pour éditer un preset … depuis la fiche de ce JobDomain").
   - Contract templates appear in `catalog/contract-templates` and the jobdomain `contracts` space, both through `company/workforce/contract/_ContractEditor.vue`.
9. **Audit and activity.**
   - Platform: `access/logs` (the ONE journal, scope platform or companies), `dashboard/activity` and `companies/[id]/activity`.
   - Company: `company/audit`.
10. **Integrations and automations.** Company `integrations` and `workflows` (hidden, still live), Platform `operations/integrations` and `operations/automations`, and the `company/design-lab/integrations` prototype.
11. **People across tenants.** Platform `access/people` (all company users) vs `companies/[id]/members`.
12. **Account versus personal profile (Employee).** `my-space/overview` ("Mon profil") links to `account-settings/account` and `security` (`my-space/[tab].vue:103-104`). `account-settings/notifications` (preferences) vs `company/notifications` (inbox).
13. **Live Cockpit (Platform).**
   - Two manifest nav items with the same label "Live Cockpit": `liveCockpit` (Devices module) and `liveCockpitMetrics` (Live Cockpit module, only when Devices is off; `LiveCockpitModule.php:29`).
   - A local section bar `LiveCockpitNav.vue:17-20` (overview, devices, profiles, metrics).
   - The profile pages `[id]` and `new` are 22-line and 17-line wrappers of `ProfileEditor`.
14. **Registration vs Platform company creation.** `register/index.vue` and `platform/companies/create.vue` share `_RegisterStepCompany` and `_RegisterStepPlan`. This is reuse rather than a duplicate, but it creates a coupling between public and Platform scopes.

---

### Summary of signals (counts over the 243 surfaces)

| Signal | Count | Surfaces |
|---|---|---|
| LAB/DEV | 13 | 5 Platform, 7 Company, `ui-lab` |
| REDIRECT | 6 | PL-ROOT is not counted (dispatcher). PL-JOBDOMAIN-REDIRECT, PL-REFERENTIALS-REDIRECT, CO-MEMBER-REDIRECT, CO-PEOPLE-ROLES-REDIRECT, CO-WF-DSN-REDIRECT, CO-WF-EMPLOYEE-REDIRECT |
| ORPHAN? | 7 (5 FACT, 2 HYP) | CO-BILLING-CONSOLIDATED, PL-BILLING-CONSOLIDATED, CO-WORKFLOWS, CO-WORKFLOW, CO-INTEGRATIONS; audience confirm and unsubscribe (HYP) |
| SETTING-ONLY? | 12 | PL-BILLING-settings, PL-MSG-settings, CO-AUDIT, CO-DOCS-templates, CO-DOCS-settings, CO-PROFILE-overview, CO-WF-DISCIPLINE-settings, CO-WF-LEAVE-config, CO-WF-PLANNING-LIBRARY, CO-WF-REFERRALS-settings, plus the hub-only CO-DATA and CO-CATALOGS (flagged DUP?) |
| INCOMPLETE? | 8 | CO-MEMBER-REDIRECT, PL-REFERENTIALS-REDIRECT, PL-CATALOG-presets (guards), CO-PROFILE-overview (single tab), CO-WF-DISCIPLINE-cases (D5a only), CO-WF-PAYROLL-periods (UI-only masking), PL-SETTINGS-feature-flags, PU-404 (alias) |
| DUP? | about 45 rows | grouped into the 14 overlap themes of §4 |
