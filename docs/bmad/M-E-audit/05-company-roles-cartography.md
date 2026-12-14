# M-E · Axis 2: Company roles, cartography and target (audit only)

**Nature:** this is a **read-only** audit (M-E directive, `00-directive-checklist.md`, axis 2).
- No code, data, RBAC or preset was changed.
- The target (§5) and the migration (§6) are **proposals**; nothing is implemented.

**Date:** 2026-12-14. **Base:** working tree `~/Sites/leezr` (M-E reference SHA `8d0c29e1`).

**Out of scope:** Platform roles (`platform_roles`, `platform_role_user`, `platform_permissions`; migrations
`2026_02_11_400001`, `2026_02_12_600001`). They are a separate scope and stay untouched.

**Notation:**
- **[F]** = fact, read in the code or the migrations at the path given.
- **[ADR]** = fact stated by a decision in `docs/bmad/04-decisions.md`.
- **[H]** = hypothesis, or a point not proven by a test or a browser run in this audit.
- **[R]** = recommendation.

---

## 0. Summary

The company configures **who a person is at work** in two separate catalogues:
1. **Access roles** (`company_roles`: RBAC, plus historical document, field and tag rules).
2. **Positions / functions** (`workforce_job_roles`: work, activities, requirements, profile, smart contract, pay reference).

Leezr already decided, explicitly, that these are two different notions:
- ADR-817: « Poste = fonction … Rôle = accès au logiciel uniquement ».
- ADR-907 C2: « five notions kept apart: trade, position, convention, regime, access role ».
- ADR-962.67: « Rôle dans Leezr ≠ poste professionnel ».

The **separation of authority is sound**. The complaint about a « gas factory » comes from three things:
- the **user experience** keeps the two as two lists, often with the **same names**;
- the **legacy coupling** still lives on the access role (`doc_config`, `field_config`, `required_tags`, `archetype`);
- there is **no link** between a position and the access it normally needs.

The target (§5) keeps both engines. It presents **one « Role » object to the company**, made of:
- responsibilities (the position);
- an access profile (an RBAC role plus its perimeter);
- qualifications and documents (the requirements registry);
- its sector origin.

Contract classification and pay stay outside, and access is always granted explicitly.

---

## 1. Concept map

### 1.1 Table

| # | Concept | Storage | Configured in (UI · API) | Main consumers | Nature |
|---|---|---|---|---|---|
| C1 | **Membership** | `memberships` (`role` ∈ owner/user, `company_role_id`, `suspended_at`, `acceptance_pending_at`) — `app/Core/Models/Membership.php:14-29` | People › person › Access (`_PersonAccess.vue`) · `/company/members*`, `/workforce/employees/{id}/access*` | `SetCompanyContext` (suspension 403), `User::hasCompanyPermission` | Access (account ↔ company) |
| C2 | **CompanyRole** (access role) | `company_roles` (+ `company_role_permission`) — `app/Company/RBAC/CompanyRole.php:18` | Settings › Access › Roles & permissions `/company/roles` (`pages/company/roles.vue` → `people/_RolesSpace.vue`) · `/company/roles*` | Authorisation, workspace, dashboard, theme, document requests, field/doc overlays (legacy) | Access (+ legacy requirements) |
| C3 | **CompanyPermission** | `company_permissions`, generated from module manifests — `CompanyPermissionCatalog.php:19-35, 69-84` | Code only (ADR-832) | Route middleware `company.access:use-permission,*` | Access atom |
| C4 | **Capability / bundle** | Module manifests (`bundles[]`: `permissions`, `scope` own/team/collective, `is_admin`, `sensitive`) — e.g. `WorkforceModule.php:150-218` | Roles › « by capability » (`_RoleCapabilities.vue`), module setup « access » step · `/company/role-capabilities/*`, `/modules/{key}/setup/access` | `CapabilityAccessService` (ADR-803/803.1) | Access grouping (not stored on roles) |
| C5 | **Organisational perimeter** (own / team / company) | **Derived**: permission + `workforce_employees.manager_id` (one level) — `WorkforceAccess.php:27-41, 164-180, 208-221` | Indirect: by giving « view all » permissions; by setting each person's manager | Every Workforce read model and approval | Access scope |
| C6 | **Owner** | `memberships.role='owner'` + protected `owner` CompanyRole (backfill `2026_03_24_120226`) | Not editable; transfer at departure (`DepartureService.php:173-176, 213+`) | `User::hasCompanyPermission` bypass (`User.php:152-156`) | Access (absolute) |
| C7 | **Employee** (the person's HR file) | `workforce_employees` (`user_id` nullable, `job_role_id`, `department_id`, `manager_id`, `metadata.activities`) — `Employee.php`, migration `2026_05_20_000003` | People › person | HR, planning, payroll, requirements subjects | Work |
| C8 | **JobRole = position = « function »** | `workforce_job_roles` (`title`, `level`, `department_id`, `default_hourly_rate_cents`, `metadata.{activities, category, coefficient, sub_sector, staff_group, access_role}`, `source`, `preset_item_key`) — `JobRole.php:16-31` | Workforce › Organisation › Positions (`organization/[tab].vue`, `organization/positions/[id]/[[tab]].vue`) · `/workforce/job-roles*` | Requirements (position authority), FunctionActivity, smart contract, contract prefill, planning shifts, time policies, acts rates, onboarding, referral, pay fallback | Work (+ profile, + pay reference) |
| C9 | **Department** | `workforce_departments` (`parent_id`, `manager_id`) — `Department.php` | Organisation › Departments · `/workforce/departments*` | Filters, planning, requirement applicability `department_ids` (`EffectiveRequirementResolver.php:229`) | Structure (no access effect) |
| C10 | **Establishment / work location** | `workforce_establishments` (convention, sub-sector); contract `establishment_id` (`2026_12_31_000006`); work locations | Organisation › Establishments / Locations | Conventions, DSN, planning | Structure / contract |
| C11 | **Complementary function** | `workforce_employee_functions` (dated, temporary or permanent, suspendable, `allowance_cents`, `amendment_id`); `workforce_shifts.job_role_id` — migration `2026_12_31_000010` | Person › « Fonctions » card · `/workforce/employees/{id}/functions`, `/workforce/functions/{id}/{action}` | Planning (function exercised, `EmployeeFunctionService::assertHeld` :44), requirement **listing** per function (:172-195) | Work (secondary) |
| C12 | **Contract classification** | `workforce_employment_contracts.professional_category`, `classification_coefficient`, `category_ref_id`, `convention_collective_id`, `establishment_id` (`2026_12_31_000006`, `2026_12_31_000007`) + amendments | Person › contract / amendment (`_HireContract.vue:22-59`) · contract APIs | Conventions (population), payroll, DSN | Contract |
| C13 | **Pay references** | `JobRole.default_hourly_rate_cents` (fallback `Employee::effectiveHourlyRateCents` `Employee.php:237-277`), function `allowance_cents`, compensation plans | Positions (money field in `organization/[tab].vue`), compensation | Payroll | Pay |
| C14 | **Requirements registry** | `requirements` (`applicability`: `job_role_keys`, `job_role_ids`, `department_ids`, `contract_types`, `markets`; level; stage; versioned) — `2026_11_22_000001` | Settings › Requirements (`workforce/requirements/index.vue`), Position › Fields / Documents, Catalogs · `/workforce/requirements*` | `EffectiveRequirementResolver` (position authority), onboarding, functions | Requirements |
| C15 | **RequirementAuthority** | `company_document_settings.requirements_authority` (`role` by default, `position`) — `RequirementAuthority.php`, `2026_12_08_000002` | Requirements › authority (`_RequirementAuthority.vue`) · `PUT /workforce/requirements/authority` (`settings.manage`) | `DocumentResolverService::subjectMap` :94-101, `MandatoryContext` :40, `FunctionActivity` :163 | Switch between C14 and C16 |
| C16 | **Role-attached legacy rules** | `company_roles.doc_config`, `field_config`, `required_tags`, `archetype` (`2026_03_01_164001`, `2026_03_02_200001`, `2026_03_17_100001`) | Role drawer « Field configuration » (`_RolesManager.vue:500-560`); `doc_config` via API only (`CompanyRoleController.php:73-74, 133-134`) | `DocumentResolverService::requirementMap` (role authority), `FieldResolverService.php:104-111, 159-185`, `FieldValidationService.php:105+`, `WorkspaceResolver`, dashboard | Legacy requirements / UX |
| C17 | **Activities / tags** | `TagDictionary::ACTIVITIES` (driving, dispatching, management); `JobRole.metadata.activities`; `Employee.metadata.activities`; role `required_tags`; `company_document_settings.module_obligation_scope` | Position › activities (`positions/[id]/[[tab]].vue:56-65`) | `FunctionActivity` (ADR-861/862) → `MandatoryContext::isMandatory` | Qualification trigger |
| C18 | **JobDomain presets** | Legacy registry `JobdomainRegistry.php` (`archetypes` :113, `default_roles` :118-360 with `bundles`, `fields`, `doc_config`; `workforce_presets` :436+). Versioned presets (`rbac`, `organization`, `requirements`, `catalog`) and `JobdomainFunctions` (profile incl. `access_role`, `JobdomainFunctions.php:32`) | Platform › JobDomains › Functions (`platform/jobdomains/_JobdomainFunctions.vue`) | Company creation (`VersionedCompanyInitializer`), Organisation preset (`OrganizationPresetService.php:150-163`), smart contract (ADR-934) | Sector configuration |
| C19 | **Role-keyed UX settings** | Dashboard layout per `company_role_id` (`CompanyDashboardLayoutController.php:26-38`); theme visibility per role (`/theme/role-visibility`); workspace from archetype (`WorkspaceResolver.php:18-26`); document requests per role (`DocumentRequestController::batchByRole` :81-90) | Theme settings, dashboard, document requests | Home landing, widgets | UX tied to access role |

### 1.2 Relations diagram

```mermaid
flowchart LR
  subgraph ACCESS["Access (RBAC — kept)"]
    U[User account] -->|1 per company| M[Membership<br/>role owner/user<br/>suspended_at]
    M -->|company_role_id| CR[CompanyRole<br/>is_administrative · archetype · key]
    CR -->|company_role_permission| P[CompanyPermission]
    B[Manifest bundle / capability<br/>scope own·team·collective] -. groups .-> P
    CR -. legacy .-> L[doc_config · field_config<br/>required_tags]
    CR -. archetype .-> WS[Workspace · dashboard · theme]
  end
  subgraph WORK["Work (HR)"]
    E[Employee file<br/>user_id nullable] -->|job_role_id main| JR[JobRole = position/function<br/>activities · profile · hourly rate]
    E -->|manager_id| E
    E -->|department_id| D[Department<br/>manager_id]
    JR -->|department_id| D
    EF[Complementary function<br/>dated · allowance] --> JR
    E --> EF
    SH[Shift.job_role_id] --> JR
  end
  subgraph CONTRACT["Contract (separate)"]
    C[Employment contract<br/>category · coefficient · category_ref_id<br/>convention · establishment]
    A[Amendment type=position] -->|applies job_role_id| E
    C --> A
  end
  subgraph REQ["Requirements"]
    R[Requirements registry<br/>applicability job_role · department · contract_type]
    AUTH{RequirementAuthority<br/>role / position}
    FA[FunctionActivity<br/>tags]
  end
  subgraph SECTOR["JobDomain presets (Platform)"]
    PR[rbac preset / default_roles] --> CR
    PO[organization preset / functions<br/>profile.access_role] --> JR
    PQ[requirements preset] --> R
    PO -. "access_role (stored, unused by companies)" .-> CR
  end
  U -. "Employee.user_id" .- E
  AUTH -->|role| L
  AUTH -->|position| R
  R -->|job_role_ids| JR
  FA --> JR
  FA --> E
  FA -->|role authority only| L
  E -->|manager_id → perimeter team| M
  JR -. "profile prefill (proposal)" .-> C
```

**[F] No arrow goes from JobRole to CompanyRole in company data.** A position never grants, proposes or changes an access role:
- `AmendmentService.php:200-201` only updates `job_role_id`;
- this is tested in `Adr96267RoleVersusPositionTest` (ADR-962.67 R3).

---

## 2. Per-concept sheets

### C1 — Membership
- **Purpose.** Links a user account to a company. It carries:
  - the owner flag;
  - exactly one access role;
  - the account state (suspended, invitation pending).
- **Model.** `memberships`.
  - [F] The `admin` enum value was removed (`2026_02_25_200001`). « Administrative » is now `CompanyRole.is_administrative` (`Membership.php:69-82`).
  - [F] Non-owners must have a role (MySQL trigger `2026_02_25_200002`).
- **Configured.** Two entry points, with the same policy (`MembershipSecurityPolicy`, ADR-752):
  - Members API: `PUT /company/members/{id}`, `MembershipController.php:172-198`;
  - Workforce access API: `/workforce/employees/{id}/access*`, `routes/company.php:1066-1072`, `EmployeeAccessService.php:87-150`.
- **Consumers.**
  - `SetCompanyContext.php:54-61`: a suspended membership gets 403 everywhere.
  - `User::hasCompanyPermission` (`User.php:152-171`).
- **Overlaps.**
  - One account has one role per company: there is no « several access roles ».
  - Two APIs for the same lifecycle (see §3 D6).
- **Authorisation impact.** Total: it is the root of every permission check.
- **Contract impact.** [F] None. Revoking access unlinks `Employee.user_id` but keeps contracts and HR data (`EmployeeAccessService.php:124-149`).
- **History.** Audit only (`member.suspended`, `member.access_revoked`, role change in `MembershipController.php:198`). The membership row has no version history.
- **Technical necessity.** High: it is the tenant and authentication anchor.

### C2 — CompanyRole (access role)
- **Purpose.** A named set of permissions. It also carries:
  - `is_administrative` (management surface; anti-escalation and last-admin protection);
  - `archetype` (workspace, dashboard catalogue);
  - legacy `doc_config` / `field_config` / `required_tags`.
- **Configured.**
  - `/company/roles` (`roles.view` to read, `roles.manage` to write; `routes/company.php:256-281`).
  - Two views: « by capability » and « by role » (`_RolesSpace.vue`).
  - Module assistant access step (`routes/company.php:578`).
  - Theme visibility toggle (`routes/company.php:77-79`).
- **Consumers.**
  - `CompanyRole::hasPermission` (`CompanyRole.php:59-70`; pending module rights ignored, ADR-808).
  - `MembershipSecurityPolicy` (delegation: you cannot give what you do not hold, `roles.manage` is owner-only, `:43-73`, `:134-161`).
  - `WorkspaceResolver`, dashboard layout, theme, `DocumentRequestController::batchByRole`.
  - Field and document resolvers through the role `key` (C16).
- **Default access.**
  - [F] `CompanyRole::defaultAccess()` picks the non-admin `field_worker` role only if all its permissions are in `PERSONAL_PERMISSIONS` (`CompanyRole.php:109-125`, ADR-962.67 P4).
  - [F] As a result, the « Driver » preset role (with `members.view` and `settings.view`) is not preselected.
- **Overlaps.**
  - The sector presets name access roles after **jobs**: « Chauffeur-livreur », « Répartiteur », « Responsable d'exploitation » (`JobdomainRegistry.php:118-360`; FR names from migration `2026_12_07_000001`, `'driver' => ['Driver', 'Chauffeur-livreur']`).
  - Those are the same words as the positions (ADR-959.1: « 5 positions: Chauffeur-livreur, Chauffeur poids lourd… »).
  - The archetype labels are job labels too: `field_worker` = « Conducteur / Chauffeur », `operations_center` = « Exploitant / Dispatcher» (`JobdomainRegistry.php:113-117`).
- **« Administrative » ≠ administrator.**
  - [F] The Dispatcher preset role is `is_administrative => true`, « surface access for structure pages » (`JobdomainRegistry.php:224`, ADR-373).
  - Dispatchers therefore count as administrators for the last-admin protection (`MembershipSecurityPolicy::isLastActiveAdmin` :224-239) and for anti-escalation.
- **Contract impact.** [F] None (ADR-962.67 R3; ADR-907 C2: « access role (RBAC, no regulatory effect) »).
- **History.**
  - [F] Not versioned. Changes are audited (`role.capabilities_changed`, `CapabilityAccessService.php:222`; `ROLE_UPDATED`, `CompanyRoleController.php:176`).
  - Preset snapshots exist (`CompanyPresetSnapshot`).
- **Technical necessity.** High. This is the RBAC engine the owner wants to keep.

### C3 / C4 — Permissions and capability bundles
- **Purpose.**
  - A permission is an atomic right, owned by the code (ADR-832, `CompanyPermissionCatalog::sync`).
  - A bundle is a business-readable group, declared by the module, with a `scope` hint (`own`, `team`, `collective`) and the flags `is_admin` and `sensitive` (ADR-803/804).
- **Storage.** [F] Bundles are **not stored**. A role stores effective permissions; a capability is « held » when all its permissions are present (`CapabilityAccessService.php:13-25, 102-110`).
- **Consumers.** Route middleware; `CapabilityAccessService` (preview, fingerprint, `confirm_affected`).
- **Overlaps.** None in storage. In the interface, permissions are edited on four surfaces (§3 D7).
- **Technical necessity.** High. Keep as is.

### C5 — Organisational perimeter (scopes)
- **Purpose.** Decides on whom a right applies: oneself, the direct reports, or the whole company.
- **Storage.** [F] Nothing specific. The perimeter is derived:
  - `viewAllWith()` decides « company » from permissions (`WorkforceAccess.php:164-180`);
  - otherwise, self plus the direct reports (`employees.manager_id`, **one level**, `:208-221`, `:27-41`).
- **What is not a perimeter.**
  - [F] Departments, establishments, `departments.manager_id` and teams are **not** perimeters: there is no reference in `WorkforceAccess`.
  - [F] Bundle `scope` is a **declaration** used in the interface (« ADR-804 : soi + rapports directs »). It is not an enforced attribute of the grant.
- **Overlaps.** Two « manager » notions:
  - `workforce_departments.manager_id` (shown in Organisation › Departments);
  - `workforce_employees.manager_id` (drives the perimeter).
  - [F/H] No synchronisation code was found by grep (`Department::manager()` is only used for display).
- **Contract impact.** None.
- **Technical necessity.** Needed. The one-level rule is a known limit (ADR-699 « pas d'ABAC »).

### C6 — Owner
- **Purpose.** The legal holder of the account. Bypasses every permission (`User.php:154-156`).
- **Protections.**
  - The owner role is not editable (`MembershipSecurityPolicy.php:142-143`).
  - The owner cannot be suspended (`MemberAccessLifecycleUseCase.php:67-72`).
  - Ownership is transferred at departure, and the former owner keeps a non-administrative role (`DepartureService.php:173-176, 213-216`).
- **Overlap.** Ownership lives in two places: `memberships.role='owner'` **and** an `owner` CompanyRole holding all bundles (`JobdomainRegistry.php:119-136`).
  - [F] Bypass uses the first.
  - [F] The second exists for display, fields and documents (backfill ADR-390).
- **Contract impact.** None.

### C7 — Employee (HR file)
- **Purpose.** The person at work, with or without an account (`user_id` nullable).
- **Carries.** Main position, department, manager and declared activities.
- **Consumers.** Everything HR. It is also a requirements subject (`EffectiveRequirementResolver::subjects` :86-109). Accounts without an Employee appear as `user:` subjects.
- **Relations.** One account ↔ at most one Employee per company (`WorkforceAccess::requesterEmployee` :224-236).

### C8 — JobRole (position = « function »)
- **Purpose.** The work actually done. It carries:
  - `activities` (ADR-861/862);
  - the sector **profile**: `category`, `coefficient`, `sub_sector`, `staff_group`, `access_role` (ADR-934; copied at preset application, `OrganizationPresetService.php:153-162`);
  - a **pay reference**: `default_hourly_rate_cents`;
  - the smart-contract template key (`SmartContract::templateFor` :52-69 via `preset_item_key`).
- **Configured.**
  - Organisation › Positions list, with a create/edit drawer (`organization/[tab].vue`).
  - Position file with tabs Information, Fields, Documents, People, History/takeover (ADR-819 §3): `positions/[id]/[[tab]].vue`.
  - API `/workforce/job-roles*` (`workforce.view` to read, `workforce.manage` to write; `routes/company.php:874-881`).
- **Consumers.**
  - Requirements under position authority (`DocumentResolverService::positionMap` :103-120).
  - `FunctionActivity`; contract prefill (`/workforce/contract/smart/options`, `_HireContract.vue:32-34`; ADR-959.1).
  - Convention population inference (`PopulationInference.php`); planning (`shifts.job_role_id`); time policies (`scope = job_role`, `TimePolicyController.php:80`); acts rates (`ActController.php:55`).
  - Onboarding, referral, pay fallback (`Employee.php:237-277`).
- **Assignment paths.** [F] Several write paths for `employees.job_role_id`:
  - `EmployeeController` update, guarded by `EmployeePositionGuard` (403 `position_change_needs_amendment` under an active contract, otherwise an audited correction; `EmployeePositionGuard.php:31, 50`);
  - position amendment (`AmendmentService.php:200-201`);
  - bulk action `set_job_role` (`EmployeeBulkActionService.php:78, 160`, skips people under contract per ADR-962.67);
  - import (`EmployeeImportService.php:247`);
  - account link (`EmployeeAccountLinkController.php:31`);
  - onboarding (`OnboardingController.php:105`).
- **Contract impact.**
  - [F] The main position **is a contract term**: amendment type `position` (`EmploymentContractAmendment.php:34`). It is frozen in `original_terms` (`AmendmentService.php:190-191`) and rebuilt at a date (`ContractSituation.php:64`).
  - [F] Under position authority, a position change creates document requests (`Listeners/PositionChangeRequests.php:21-24`).
- **History.**
  - The person's position history comes through amendments.
  - [F] The JobRole itself is not versioned (title and activities are edited in place, audit only: `UpdateJobRoleUseCase.php:14`).
  - [F] Deletion is refused while employees hold it (`DeleteJobRoleUseCase.php:9-11`).
  - [H] Deletion was not checked against complementary functions (FK without `nullOnDelete`) or shifts.
- **Overlap.**
  - Same names as access roles (C2).
  - Classification data duplicated with the contract (C12).
  - Pay data mixed in (C13).
- **Technical necessity.** High. It is the natural anchor of the « role » the owner describes.

### C9 — Department
- **Purpose.** Organisational tree. Carries an optional manager.
- **Consumers.** Filters, planning, requirement applicability (`department_ids`).
- **No access effect.** [F] It is never a perimeter.
- **Overlap.** Manager notion (C5). `JobRole.department_id` is a default department for the position. [F] Nothing forces `Employee.department_id` to match.

### C10 — Establishment / work location
- **Purpose.** Legal establishment (convention, sub-sector) and the places where work happens.
- **Contract term.** `establishment_id` is a contract term (amendable, `EmploymentContractAmendment.php:37`).
- **No access effect.** [F] Not an access perimeter.

### C11 — Complementary functions
- **Purpose.** A person may hold other functions besides the main position (ADR-907 Lot 2):
  - dated, permanent or temporary;
  - suspendable;
  - optional allowance;
  - optional link to an amendment or document (« never imposed »).
- **Consumers.**
  - Planning: a shift states the function exercised, and the server checks it is held that day (`EmployeeFunctionService.php:44-51`).
  - Requirements: listed per function, as an explicit union (`:172-195`).
- **Gaps.**
  - [F] Requirements are **listed but not enforced**. `EffectiveRequirementResolver::subjects()` and `FunctionActivity::memo()` read only `employees.job_role_id` (`EffectiveRequirementResolver.php:88-89, 118-129`; `FunctionActivity.php:171-176`). A temporary « driver » function therefore does not make the driving licence required.
  - [F] No access effect, and no access proposal either.
- **History.** `history` JSON (dated actions, who, why) plus audit (`EmployeeFunctionService.php:198-204`).
- **Contract and pay.** Optional allowance: this is pay data attached to a work concept.

### C12 — Contract classification
- **Purpose.** Professional category, coefficient and convention category on the **contract** (ADR-907 C2: « one canonical column each … proposed, never imposed »).
- **Prefill.** [ADR] Prefilled from the position profile (ADR-959.1, « the person keeps the choice »).
- **History.** Frozen at the first amendment (`EmploymentContractAmendment.php:42-43`).
- **Overlap.** Three places hold « classification-like » data:
  - `JobRole.level` (free text);
  - `JobRole.metadata.category` / `coefficient` (proposal);
  - the contract columns (authority).
- **Assessment.** The separation itself is correct: the contract is the authority. The duplication is only a source of confusion.

### C13 — Pay references
- **Storage.**
  - `JobRole.default_hourly_rate_cents`: the last fallback of the effective hourly rate (`Employee.php:229-277`). It is masked without the compensation right (`EmployeeReadModel.php:91-95`).
  - Function `allowance_cents`.
- **Overlap.** Pay lives on the position entity. Any « role = position » unification must keep pay **out of** the access part.

### C14 / C15 — Requirements registry and authority
- **Registry.** One registry of person requirements:
  - sources: platform > market > company > module > preset > jobdomain;
  - levels; waivers; template copies; versioned rows (`EffectiveRequirementResolver.php:11-38`).
  - Applicability is **business-only**: « NEVER the RBAC role » (:17-19).
- **Authority.** Per company (ADR-818), with two values:
  - `role` is the default for every existing company (migration default);
  - `position` is set at creation for new companies through the versioned path (`VersionedCompanyInitializer.php:188-193`, ADR-820 §3), or by an explicit switch.
- **Switch.**
  - The switch previews documents only (`RequirementAuthoritySwitch.php:1-30, 85-104`).
  - Losses must be accepted explicitly.
  - It is reversible, and no request is regenerated.
- **Gap.** [F] The role `field_config` overlay is **still applied under position authority**:
  - `FieldResolverService.php:104-111, 159-185` loads the role whenever `$roleKey` is given, whatever the authority;
  - `FieldObligationSources.php:21-22` confirms: « historical per-role overlay … still applied by the form for the role of the account ».
  - `explicit_only` (`MandatoryContext.php:40`) neutralises only the jobdomain and role-**tag** obligations, not `field_config.required`.

### C16 — Role-attached legacy rules (`doc_config`, `field_config`, `required_tags`, `archetype`)
- **Origin.** ADR-164 (field_config), ADR-170 phases 1-4 (archetypes, tags, doc_config).
- **Editing.**
  - `field_config` is still editable in the role drawer, with a notice saying it is a historical overlay (`_RolesManager.vue:500-535`, ADR-858).
  - `doc_config` is no longer editable in the interface ([F]: grep finds no front-end use outside i18n), but it is still **accepted by the API** (`CompanyRoleController.php:74, 99, 134, 148`) and still written by the legacy preset path (`JobdomainGate.php:302-309`).
- **Takeover tools.** [F] They already exist:
  - `RequirementConfigService::legacyMapping()` (:230-260), with categories certain / proposed / ambiguous / needs_decision / conflict;
  - `PositionRequirementProposal`;
  - `FieldRuleMigrationPlanner` (with a backup, :87-125);
  - `requirements:compare --with-registry`;
  - `jobroles:quality-report`.

### C17 — Activities and tags
- **Who exercises an activity.** A person exercises it if any of these is true (`FunctionActivity.php:18-29`):
  - their **position** declares it;
  - their **file** declares it;
  - their **access role** requires the tag (role authority only).
- **Module evidence.** Module evidence is a hint, never a source (ADR-862).
- **Scope switch.** `module_obligation_scope`: `everyone` (default) or `function` (ADR-861).
- **Assessment.** This is the correct « qualification follows the work » mechanism.
- **Gap.** Complementary functions are ignored (C11).

### C18 — JobDomain presets
- **Platform defines, per trade:**
  - (a) an RBAC preset: access roles with bundles, fields, doc_config, dashboard widgets;
  - (b) an organisation preset: departments and positions, with activities and profile;
  - (c) a requirements preset (`job_role_keys`);
  - (d) a catalog preset;
  - (e) smart contracts per function (ADR-934).
- **The `access_role` link.** [F] The function profile `access_role` (`JobdomainFunctions.php:32, 62`; chosen in `_JobdomainFunctions.vue:430`) is copied into `JobRole.metadata`, but **no company code reads it**. It is only referenced by the Platform interface and validator (grep `access_role`).
  - **The sector already models « this function normally needs this access »; the company never sees it.**
- **Organisation preset at signup.** [ADR] It is applied only on an explicit decision (ADR-959.1). The RBAC preset is applied at creation, with sensitive roles to confirm (`VersionedCompanyInitializer.php:170-180`, ADR-808). A new company therefore gets **access roles named after jobs on day one, and positions only later**.

### C19 — UX keyed on access role
- **Workspace.** `field_worker` lands on `/home` (`WorkspaceResolver.php:18`).
- **Dashboard.** Layout and widget catalogue per role and archetype.
- **Theme.** Visibility per role.
- **Document requests.** Batch requests « by role » target **access roles** (`DocumentRequestController.php:81-90, 174-184`), whereas requirements per position use `job-roles/{id}/apply-requirements` (ADR-819 §3).

---

## 3. Where the company configures the same thing twice

| # | Same thing | Place A | Place B (and C…) | Effect | Proof |
|---|---|---|---|---|---|
| D1 | **The person's job** | Access role « Chauffeur-livreur », « Répartiteur », « Responsable d'exploitation » (Settings › Access › Roles) | Position « Chauffeur-livreur »… (Organisation › Positions) | Two lists, same names; « Add person » asks both (`_PersonAddDrawer.vue:39-57, 247-262`) | `JobdomainRegistry.php:118-360`; `2026_12_07_000001`; ADR-959.1; ADR-962.67 context |
| D2 | **Fields required of a person** | Role drawer › Field configuration (`_RolesManager.vue:500+`, `PUT /company/roles/{id}` `field_config`) | Position › Fields (`/workforce/requirements` scope `job_role:{id}`) · Catalogs › Fields « required for all » (`catalogs/[tab].vue:88, 206`) · module contributions | Under position authority, both A and B apply; the role overlay can also **hide** a field | `FieldResolverService.php:159-185`; `FieldObligationSources.php:21-22` |
| D3 | **Documents expected of a person** | `doc_config` per role (API and legacy preset; role authority) | Position › Documents; Requirements page; Catalogs › Documents | Two engines, chosen by a per-company switch (`_RequirementAuthority.vue`); existing companies stay on « role » | `DocumentResolverService.php:94-101`; `2026_12_08_000002` (default `role`) |
| D4 | **The activity (e.g. driving)** | Role `required_tags` (from the archetype) | Position `metadata.activities` · person `metadata.activities` · module evidence | Three declarations of « drives » | `FunctionActivity.php:18-29, 57-78` |
| D5 | **The access a position needs** | Platform function profile `access_role` | Company: a role picked by hand per person | The link is defined at sector level and lost at company level | `JobdomainFunctions.php:32`; `OrganizationPresetService.php:159-162` (copied, never read) |
| D6 | **Granting / suspending access** | Members API (`/company/members/{id}`, `/company/members/{id}/suspend`) | Workforce API (`/workforce/employees/{id}/access*`) | Same policy (ADR-752), two APIs and two use cases (`MemberAccessLifecycleUseCase` vs `EmployeeAccessService`) | `routes/company.php:298-338, 1066-1072` |
| D7 | **A role's permissions** | Roles › by capability | Roles › by role (`PermissionMatrix`) · module assistant access step (`/modules/{key}/setup/access`) · theme visibility (`/theme/role-visibility`) | One engine (ADR-803.1), four screens | `CapabilityAccessService.php:13-25`; `routes/company.php:77-79, 277-281, 578` |
| D8 | **Classification** | `JobRole.level` (free) | `JobRole.metadata.category`/`coefficient`/`staff_group` · contract `professional_category`/`classification_coefficient`/`category_ref_id` · inference from title | Three places; only the contract is authoritative | `JobRole.php:19-23`; `2026_12_31_000006/7`; `PopulationInference.php` |
| D9 | **Who manages whom** | Department manager (Organisation › Departments) | Person's manager (`employees.manager_id`) | Only B changes rights; A suggests otherwise | `WorkforceAccess.php:208-221`; `Department.php:44-47` |
| D10 | **Requesting a document** | Document requests « by role » (access role) | Position › apply requirements (preview + confirm) | The same campaign is addressable two ways | `DocumentRequestController.php:81-90`; `routes/company.php:877-878` |
| D11 | **Who is administrator** | `is_administrative` on the role (Dispatcher = true) | `archetype = management` · bundle `is_admin` · owner flag | « Admin » means four things | `JobdomainRegistry.php:224`; `MembershipSecurityPolicy.php:211-239` |

---

## 4. Edge cases

| Case | How it is handled today | Gaps |
|---|---|---|
| **Collaborator without an account** | [F] The Employee has `user_id = null`. Position requirements and activities apply (`FunctionActivity::tagsForEmployee` :70-78; subject `employee:{id}`). No membership, so no access. | Under **role authority**, role `doc_config` cannot apply (no role), so requirements differ by account presence. [H] The person's position requirements are honoured only after the authority switch. |
| **User without an employment contract** (accountant, external admin, owner without a file) | [F] Membership without Employee = subject `user:{id}` with no position (`EffectiveRequirementResolver.php:102-106`). Perimeter = empty unless « view all » (`employeeScopeFor` returns `[]`, `WorkforceAccess.php:33-35`). | A « team » role holder without a file sees nothing (correct, but silent). There is no notion of an « access-only role » (no work part); today such people get a job-named role (e.g. « Responsable »). |
| **Several responsibilities** | [F] One main position plus complementary functions (C11). One access role per membership. | Requirements of secondary functions are listed but not enforced (C11). There is no access proposal for a secondary function. A person who is both driver and team manager needs a **hand-made combined access role**. [H] This multiplies roles. |
| **Temporary replacement** | [F] Planning: shift replacement (`replaces_shift_id`, ADR-907 C3.1). Temporary complementary function (`permanent = false`, `ends_on`). | [F] There is no dated or temporary access: membership and role have no validity window, and grep finds no delegation or acting-manager mechanism. A stand-in manager must be given a role by hand and **remembered to be removed**. The `manager_id` perimeter cannot be delegated. |
| **Change of function** | [F] Under an active contract: dated amendment (ADR-962.67 R2). Direct edit = audited correction only. Access never changes (R3, tested). Position authority: document requests at the change (`PositionChangeRequests.php`). | Access stays stale after a promotion (driver → ops manager) unless someone changes it by hand. Nothing signals the mismatch (`jobroles:quality-report` flags it as a « clue », offline only: `JobRoleQualityReportCommand.php:13-19`). |
| **Immediate revocation** | [F] Suspend = `suspended_at` + 403 on the next request (`SetCompanyContext.php:54-61`; defence in depth in `User.php:164-168`). Revoke = delete the membership and unlink the Employee (`EmployeeAccessService.php:129-149`). Departure closes access at the exit or a kept date (`DepartureService.php:130-182`). | [H] The open session or token is not killed by suspension (`AccountSecurity::revokeSessions` exists, `AccountSecurity.php:23-41`; no call from suspend seen), but every company request is refused. Not tested in this audit. |
| **Company admins** | [F] `is_administrative` roles: anti-escalation, delegation limited to held rights, last active admin protected, `roles.manage` added only by the owner (`MembershipSecurityPolicy.php:21-35, 91-92`). | The Dispatcher counts as an « admin » (D11): the last-admin check may consider a dispatcher enough. The interface label is « management / operational » (`_RolesManager.vue:295-299`). |
| **Company owner** | [F] Full bypass; cannot be suspended or edited; transfer at departure with a successor (`OwnerHandover.php`). | Ownership is in two places (C6). The owner usually has no Employee file → no team perimeter, no position (no impact thanks to the bypass). |

---

## 5. Target proposal: one « Role » from the user's point of view

### 5.1 Principles
1. **One object in the interface, several authorities behind it.**
   - The company manages **Roles** (« Chauffeur-livreur », « Responsable d'exploitation », « Comptable externe »).
   - Each Role is a **composition**, not a new engine.
2. **The RBAC engine is unchanged:**
   - `CompanyRole`, `CompanyPermission`, bundles, `MembershipSecurityPolicy`, `CapabilityAccessService`;
   - `CompanyRole` is shown as the Role's **access profile**.
3. **Work comes first, access is derived as a proposal, and granting stays explicit.**
   - No position, function or amendment ever changes a membership by itself (keeps ADR-962.67 R3).
4. **What stays strictly outside the Role:**
   - contract classification (category, coefficient, `category_ref_id`, convention, establishment);
   - pay (compensation, hourly reference, allowances);
   - the contractual position (the contract keeps « which position », not « which access »);
   - ownership;
   - Platform roles.

### 5.2 Composition of a Role

| Facet | Source of truth (existing) | Shown in the Role editor as | Notes |
|---|---|---|---|
| Identity | `workforce_job_roles` (title, description, department by default, `preset_item_key`) | Name, description, default department, sector origin | The JobRole is the **anchor** of the Role (it already covers people without an account). |
| Responsibilities | JobRole `metadata.activities` (+ person-level declarations) | « What this role does » (driving, dispatching, management…) | Drives qualifications through `FunctionActivity`. |
| Access | `company_roles` linked **by reference** (new nullable link, §5.3) + bundles | « What this role can see and do »: capabilities, perimeter (own / team / company) | Several Roles may share one access profile (N:1). An « access-only » Role has no work facet (external accountant, admin). |
| Perimeter | Bundle `scope` (made explicit) + `employees.manager_id` (+ later department / establishment) | « On whom »: self / direct reports / company | Today derived from permissions (C5). The target makes it **visible**; enforcing department or establishment scopes would be a later, separate change. |
| Qualifications & documents | `requirements` rows `job_role:{id}` (position authority) | « Required / recommended » fields and documents, collection stage | Replaces role `doc_config` / `field_config` / `required_tags`. |
| Sector configuration | Versioned presets (organisation + rbac + requirements + smart contract) | « Proposed by your trade », update available | The function profile `access_role` becomes the **proposed** access profile. |
| Contract prefill (read only) | JobRole profile `category` / `coefficient` / `staff_group` | « Usually: Ouvriers, coef. … » (proposal) | Never written to a contract without the HR choice (ADR-959.1). |
| Pay reference | — (moved out of the Role editor) | Shown only in Pay / Compensation, under `workforce.compensation_*` | [R] Keep `default_hourly_rate_cents` stored but edited from the pay screens. |

### 5.3 Minimal additive model ([R], not implemented)
- **`workforce_job_roles.access_role_id`** (nullable FK to `company_roles`).
  - It is the access profile **proposed** for holders of the Role.
  - It replaces the unused `metadata.access_role` key.
- **Optional:** `company_roles.kind` ∈ {`access_profile`, `access_only_role`}.
  - Access-only Roles are listed with the Roles but have no position.
- **Optional, for replacements:** `membership_access_grants` (`membership_id`, `company_role_id`, `valid_from`, `valid_until`, `reason`, `granted_by`).
  - It would give temporary extra access with automatic expiry.
  - Effective permissions = base role ∪ active grants, still checked by `MembershipSecurityPolicy`.
  - [H] This needs an engine change in `hasCompanyPermission`. Owner decision.
- **Nothing is removed in the target.** The legacy columns become read-only and are then retired (§6).

### 5.4 Derived behaviour
- **Person added with a Role:**
  - the position is set (work);
  - if an account is requested, the access profile of the Role is **preselected**;
  - an administrative profile is never preselected (same rule as `defaultAccess()` P4);
  - the actor confirms, under the delegation policy.
- **Change of function (amendment):**
  - the contract changes through the amendment only;
  - after it is applied, Leezr **proposes** the access difference (« the new role usually has: + Planning team, − Deliveries own »), with preview and confirmation;
  - nothing is automatic, and the amendment is never blocked by access.
- **Complementary function:**
  - requirements of every held function are enforced (fixes C11);
  - an access proposal is offered and, if accepted, given as a **dated grant** that ends with the function.
- **Mismatch signal:** « access profile differs from the Role's usual profile » is shown on the person and on the Role. It turns `jobroles:quality-report` into a live hint.
- **Revocation:** unchanged, immediate (suspension). [R] Add session revocation on suspension.

### 5.5 What the user no longer sees
- Two lists of the same names.
- `field_config` in the access drawer.
- « Request a document by role » ambiguity (one « by Role » action, resolved by position).
- Four places to edit permissions: one Role editor, capability view first; the module assistant writes to the same Role.

---

## 6. Migration strategy ([R], explicitly NOT implemented)

### 6.1 Invariants checked at every phase
- **I1, no privilege elevation:** for every membership, the set of effective permissions after = before (byte-identical comparison per `user_id`, using `effectivePermissionKeys()`).
- **I2, no interruption:** no membership is suspended, deleted or reassigned; `company_role_id` is unchanged unless a person confirms the change.
- **I3, contracts untouched:** contracts, amendments and compensation are byte-identical (same proof style as ADR-907 C4 « byte-identical »).
- **I4, requirements:** no « newly required » without an explicit adoption; every « no longer required » needs an explicit acceptance (the `RequirementAuthoritySwitch` rule, extended to fields).
- **I5, Platform scope untouched.**

### 6.2 Phases

| Phase | Content | Writes | Exit criterion |
|---|---|---|---|
| **P0 — Inventory (dry run)** | A per-company report combining existing read-only tools: `jobroles:quality-report`, `rbac:least-privilege-report`, `requirements:compare --with-registry`, `RequirementConfigService::legacyMapping()`, `RequirementAuthoritySwitch::preview()`, `FieldRuleMigrationPlanner` (plan mode), `fields:rules-audit`. Plus a new matrix: position × access role (holders per pair). | None | Report reviewed per company |
| **P1 — Additive schema** | `workforce_job_roles.access_role_id` nullable; optional `company_roles.kind`; optional grants table. Backfill `access_role_id` **only** from the published function profile when the role key exists and is non-administrative, otherwise null. | Schema + proposals only | I1–I5 hold (nothing read yet) |
| **P2 — Mapping proposal** | Proposed access profile per position (rules §6.3); « access-only » candidates; requirement takeover categories. | Proposal rows / report only | Every position has a status: certain / proposed / to decide |
| **P3 — Company confirmation** | One review screen per company (owner or `roles.manage` + `settings.manage`): confirm the position → access link; confirm the requirement takeover (fields **and** documents); see the per-person impact. | Link + adopted requirement rows (versioned) | Explicit confirmation recorded and audited |
| **P4 — Authority switch** | Switch to `position` authority **including the `field_config` overlay** (fix the C14 gap: stop the role overlay when the authority is `position`), with the extended preview. Reversible. | Settings row | I4 holds; losses accepted explicitly |
| **P5 — Unified interface** | Role editor (composition §5.2) reading both engines; legacy columns shown read-only (« historical rule, taken over on … »). | None (interface) | Recette: owner, administrator, manager, driver, account-less person, external accountant |
| **P6 — Freeze legacy writes** | API refuses `doc_config` / `field_config` writes once the company is on position authority; legacy preset path stops writing them for those companies. | None (guards) | No legacy write in 30 days (audit) |
| **P7 — Retirement** | After N months and an owner decision: drop the reads of the legacy overlays; keep the columns (export / audit) or archive them. | Code | Owner GO |

### 6.3 Mapping rules (proposal)
- **M1 — position → access profile.** For each position, count the access roles of its active holders who have an account.
  - **Certain:** a single non-administrative role covering ≥ 90 % of holders, matching the sector profile.
  - **Proposed:** a majority role.
  - **To decide:** otherwise.
  - **Never certain:** administrative roles.
- **M2 — never auto-link an administrative or sensitive profile** (bundles `is_admin` / `sensitive`, ADR-804). These are always « to decide ».
- **M3 — memberships are not rewritten.** The link is a **proposal** for future grants. Existing holders keep their role. A mismatch is reported, never corrected silently.
- **M4 — access-only Roles.** Access roles whose holders have **no Employee** (or no position), for example the owner role, accountant or administrator, are proposed as « access-only Roles ».
- **M5 — legacy requirements.** `doc_config` / `field_config` entries map to `job_role:{id}` requirement rows via `legacyMapping()` categories:
  - `certain` → pre-ticked;
  - `proposed` → shown;
  - `ambiguous` / `needs_decision` / `conflict` → must be decided.
  - **Visibility rules (`visible: false`) are never carried over** (ADR-817: they are access rules). They are reported to the access part instead.
- **M6 — tags.** Role `required_tags` become position `activities` only when every holder of the role is on one position; otherwise they become a person-level declaration proposal (ADR-862).
- **M7 — names.** When a position and an access role share a name, the Role keeps the position's name, and the access profile is renamed « <name> — access » only on confirmation.

### 6.4 Conflict cases (listed in the dry run, never auto-resolved)
- The holders of one position have several access roles (e.g. drivers who are also team managers).
- A person's access role is administrative but their position is operational, or the reverse (`suspicion` in `JobRoleQualityReportCommand`).
- A `field_config` hides a field that a position requirement requires.
- A document is company-wide required while a role hides it (legacyMapping `conflict`).
- People without a position (`missing_position`), or people in several companies (`multi_company`).
- Complementary functions whose requirements would become enforced (newly required → adoption needed).
- A dispatcher counted as the last « administrator » (D11).

### 6.5 Dry run, report and rollback
- **Dry run:** per company, a JSON + readable report:
  - links proposed;
  - per-person access before/after (must be identical, I1);
  - requirement deltas per person (fields + documents);
  - conflicts.
  - It runs on a marked clone first (existing practice: ADR-861 « clone marqué »).
- **Snapshots:**
  - before P3/P4, snapshot role permissions, memberships, `doc_config` / `field_config` / `required_tags` and the settings row;
  - pattern: `FieldRuleMigrationPlanner` backup (:87-125) and `CompanyPresetSnapshot`.
- **Rollback:**
  - P1 columns are nullable and additive (drop = rollback);
  - P4 authority is reversible at once (ADR-818);
  - adopted requirement rows are versioned (deactivate = rollback);
  - links are proposals, so deleting them changes no access.
  - No phase deletes data before P7.

---

## 7. Open owner decisions
1. **Vocabulary.** Which word is shown to the company for the unified object: « Rôle », « Poste », or « Fonction »? Access profiles would then appear inside it as « Accès ».
2. **Link cardinality.** Each position gets one proposed access profile (N:1)? Or must a position be allowed to propose several (e.g. driver + team manager)?
3. **Temporary access.** Should Leezr have dated grants (§5.3, an engine change in `hasCompanyPermission`)? Or should replacements stay manual?
4. **Perimeters.** Keep `own` / `team` (direct reports, one level)? Or plan department and establishment perimeters? The latter is an RBAC change outside this axis.
5. **Existing companies.** Is the move to `position` authority company by company and opt-in, or proposed to all after the dry run?
6. **Legacy retirement.** Delay before freezing and retiring `doc_config` / `field_config` / `required_tags` (P6/P7)?
7. **« Administrative » semantics.** Should the Dispatcher stay « administrative » (ADR-373)? Or should « administrator » be redefined as « holds an `is_admin` bundle »? This affects the last-admin protection.
8. **Pay on positions.** Keep `default_hourly_rate_cents` on the position (edited from Pay only), or move it to pay references?
9. **Platform presets.** For each trade, should Platform publish the position ↔ access link as a **validated** preset item, rather than a free profile key?
10. **Session revocation.** Should suspension also revoke open sessions? This is a security decision; it overlaps axis 9.

---

### Sources consulted
- **Code:**
  - `app/Company/RBAC/*`, `app/Core/Models/{Membership,User}.php`, `app/Core/Workforce/{JobRole,Department,Employee,EmploymentContract,EmploymentContractAmendment}.php`;
  - `app/Core/Requirements/*`, `app/Core/Fields/{FunctionActivity,TagDictionary,MandatoryContext,FieldResolverService,FieldValidationService,FieldObligationSources}.php`, `app/Core/Documents/DocumentResolverService.php`;
  - `app/Core/Jobdomains/{JobdomainRegistry,Modernization/VersionedCompanyInitializer}.php`, `app/Modules/Platform/Jobdomains/JobdomainFunctions.php`;
  - `app/Modules/Workforce/{Security/WorkforceAccess,Functions/*,Contract/SmartContract,Contract/Amendments/AmendmentService,Organization/OrganizationPresetService,Requirements/*,Employees/Services/EmployeeAccessService,Departures/DepartureService}.php`;
  - `app/Modules/Core/{Roles,Members,Documents,Dashboard}/Http/*`, `app/Console/Commands/JobRoleQualityReportCommand.php`.
- **Routes:** `routes/company.php`.
- **Front end:**
  - `resources/js/pages/company/{roles.vue,people/roles.vue,people/_RolesSpace.vue,people/_RolesManager.vue,people/_PersonAccess.vue,people/_PersonAddDrawer.vue,people/_HireWizard.vue,people/_HireContract.vue}`;
  - `workforce/organization/[tab].vue`, `workforce/organization/positions/[id]/[[tab]].vue`, `workforce/requirements/*`, `catalogs/[tab].vue`;
  - `resources/js/pages/platform/jobdomains/_JobdomainFunctions.vue`.
- **Migrations:** the ones cited inline.
- **ADRs:** 164, 170, 357, 373, 390, 636, 699, 752, 767, 791, 792, 793, 803, 803.1, 804, 808, 816, 817, 818, 819, 820, 832, 858, 861, 862, 907 (C2, Lot 2), 934, 959.1, 962.67.
- **Not done in this audit (to complete under axes 7 and 9):** browser checks of the edge cases. Every [H] above is open.
