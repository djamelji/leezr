# M-E deliverable 10: feature maturity and presentation consistency (axis 10)

**Reference SHA:** `03f1ffc9` (HEAD on 2026-12-14). **Nature:** read-only audit. No code, configuration or data changed.

**Sources reused (not re-derived):**
- `docs/bmad/M-D-status-consolidated.md`: the A / B / C columns below are its « Operational / Awaiting validation /
  Not sellable » columns. Nothing in it is contradicted without evidence; §4 lists the deltas.
- `M-D-2-closure.md` and `M-D-3-TRM-cadrage.md`.
- M-E deliverables `02` (surfaces), `03` (modules map, CM-xx), `04` (universality, U-xx / D-xx), `08a` (commercial
  checks), `08c` (journeys, J-xx) and `08d` (J-02 to J-04 deep dive).

**New reads for this axis:**
- every presentation channel: the landing page, the public, company and employee help centre seed data, plan feature
  labels, the signup add-on step, the module catalogue copy and the JobDomain description;
- the engines behind each claim: shipments, workflows, signature, AI, support SLA, audit and retention;
- two read-only queries on the DEV database (help articles; billing policy and plans).

**Legend:**
- **A. OPERATIONAL:** works end to end in its announced scope. The evidence is tests, recipe or E2E specs, or 08c journeys.
- **B. WAITING:** built, but inert or limited until a named prerequisite exists: a legal review, ClamAV, an AI driver, a
  signature provider, Reverb, Net-Entreprises access, owner decision 1bis or rule datasets.
- **C. NOT SELLABLE:** missing, preview, withdrawn, not offered, or blocked by a defect on its main journey.

**Facts and hypotheses:**
- « Fact » means a cited file or line, a test or spec, or a [DB] read-only query.
- « Hypothesis » means an inference that was not reproduced. Hypotheses are labelled.
- The PROD configuration was **not** inspected (no `.env` read), so every « in production » statement comes from code
  defaults.

---

## 1. Counts

| Scope | A | B | C | Total |
|---|---|---|---|---|
| Core (company platform features) | 21 | 6 | 13 | 40 |
| Workforce | 26 | 13 | 7 | 46 |
| Logistics | 3 | 0 | 5 | 8 |
| Platform | 13 | 3 | 1 | 17 |
| **Total** | **63** | **22** | **26** | **111** |

**Presentation findings:** 26 MAT findings: 1 × P0, 9 × P1, 11 × P2 and 5 × P3 (§3).

---

## 2. Maturity matrix

Abbreviations:
- **T:** `tests/Feature` or `tests/Unit`.
- **E:** `tests/e2e`.
- **J:** journey in `08c` or `08d`.

### 2.1 Core

| # | Feature | State | Scope / limit | Evidence | Prerequisite or reason (B / C) |
|---|---|---|---|---|---|
| 1 | Login, 2FA, password reset, sessions | A | Company and platform | T `TwoFactorAuthTest`; E `auth-identity.spec.js`, `audit-relogin.spec.js` | — |
| 2 | Self-service signup (logistique) | A | Only `logistique` has `signup_available` | T `Adr809LogisticsSignupTest`, `RegistrationPaymentActivationTest`; E `adr9641-registration-recipe.spec.js` | — |
| 3 | Signup for any other trade | C | Refused (`RegisterRequest.php:39`, `JobdomainRegistry.php:429`) | `04` §1, §5 | ADR-818 « Logistics only » |
| 4 | Terms and privacy acceptance at signup | C | Absent | M-D status, Billing row | Owner texts |
| 5 | Add-on selection at signup | C | Offers preview modules with a price and internal modules at 0 €; activation refused silently | `08a` CM-02; `_RegisterStepAddons.vue:80-94` (no `commercial_status` badge) | No shared commercial authority (CM-02) |
| 6 | Company profile and legal identity | A | Code-defined JobDomains only (U-29) | T `Adr785LegalIdentityTest`; E `adr785-legal-identity.spec.js` | — |
| 7 | Members and invitations | A | — | T `InvitationTest`, `M7Lot2InvitationAcceptanceTest`; E `company-member-lifecycle.spec.js`; J C1+C2 | — |
| 8 | People directory and person file | A | Friction J-11, J-12 | T `PersonFilePhase1Test`, `Adr864OnePeopleInterfaceTest`; E `m7-lot2-people.spec.js` | — |
| 9 | Roles and permissions (custom roles) | A | English labels (J-13) | T `Adr8031UnifiedRbacTest`; E `adr786-rbac-recette.spec.js`; J C4b | — |
| 10 | Company audit log (read, filters) | A | — | `routes/company.php:599-601`; `02` CO-AUDIT | — |
| 11 | Company audit export | C | No route; only a platform billing audit export exists (`routes/platform.php:483`) | `routes/company.php:599-601` | Not built (claimed: MAT-19) |
| 12 | Settings hub, fields catalogue | A | — | T `FieldActivationTest`; E `ux5-settings.spec.js` | — |
| 13 | Home, dashboard, priorities | A | J-04 discoverability (P2) | T `Ux1HomePrioritiesTest`; E `ux1-home.spec.js`; J E1 | — |
| 14 | Company setup assistant | A | — | T `Adr796OnboardingTest`, `Adr918IntelligentOnboardingTest`; E `workforce-onboarding.spec.js` | — |
| 15 | Documents (catalogue, requests, renewals, reminders 30 / 7 days, vault, versions, campaigns, compliance) | A | Default reminders J-30 and J-7 (`CompanyDocumentSetting.php:44`) | T `DocumentRequestE2ETest`, `Adr772CompanyDocumentRenewalTest`, `CompanyDocumentVaultTest`, `DmsM4CampaignTest`, `DocumentComplianceTest`; E `company-documents.spec.js`, `dms-m*-captures`; J E6, C8 | — |
| 16 | Payslip import and distribution | A | — | T `DmsM51PayslipTest`, `DmsM52PayslipTest`, `Adr767PayslipPipelineTest` | — |
| 17 | Antivirus on uploads (DPAE and DSN proofs, receipts) | B | Fail-closed `none` by default; simulated refused in PROD | `config/documents.php:18`; `FileScannerManager.php:17`; E `md2-proof-antivirus.spec.js` | **ClamAV** on DEV and PROD |
| 18 | AI document extraction | B | Medical documents never analysed | `config/ai.php:15` default driver `null`; `DocumentAiAnalysisService.php` | **AI driver configured** (PROD not inspected) |
| 19 | Driver qualifications (FIMO, FCO, driver card, ADR) | A | Logistics only; U-28 fixed in `3ed337ae` | T `MD3Trm0DriverDocumentsTest` | — |
| 20 | Mandatory documents per transport population | B | — | M-D status | **Legal review** |
| 21 | Vehicle documents (carte grise, contrôle technique) | C | Absent | M-D status | Not built |
| 22 | Employee edits own profile | C | Requirement deadlock: HR-owned required fields block every save (J-02, still open: `UpdateProfileRequest.php` unchanged) | J-02; `08d` | Defect P1 |
| 23 | Personal space (today, documents, received, payslips, signatures list, exit documents) | A | J-09 manager wording | E `m7-lot3-self-service.spec.js`, `me2-journeys-employee.spec.js`; J E1, E3, E6, E8 | — |
| 24 | Billing (plans, plan change, invoices, payment, dunning, consolidated renewal, cancellation) | A | J-16, J-17 wording | T `Adr968BillingCanonicalTest`, `BillingRenewalCharacterizationTest`, `DunningEngineTest`; E `adr9645-*-recipe`, `lot6b-*-recipe`; J C10 | — |
| 25 | Module activation (quote, dependencies, deactivation credit) | A | Consent enforced by the UI only (P2, `08a`) | T `ModuleActivationEngineTest`, `P3aAddonDeactivationCreditTest`; E `company-module-toggle.spec.js`, `module-dependency.spec.js` | — |
| 26 | Per-employee billing | B | Shown, never billed (CM-01) | `ModuleQuoteCalculator.php:153-167` | **Owner decision 1bis** |
| 27 | « Included » display of priced defaults | B | Shown « Inclus » and billed (CM-03) | `08a` | **Owner reading of ADR-821** |
| 28 | « Contact sales » for out-of-offer modules | C | Opens a `mailto:` and then says « Demande envoyée » | `company/modules/index.vue:135-142` | No sales flow (CM-04) |
| 29 | Support tickets | A | 0 tickets on the clone | T `SupportTicketTest`; J P4 | — |
| 30 | Plan support tiers (community, priority, dedicated) | C | SLA depends only on ticket priority | `SupportTicket.php:44-49`; no plan reference in Support | Not built |
| 31 | Notifications (inbox, preferences) | A | — | T `NotificationSystemTest`; J E8 | — |
| 32 | Global search | A | — | T `Adr935GlobalSearchTest`; E `adr935-global-search.spec.js` | — |
| 33 | Data Extract (GDPR export) | A | Never deletes | T `DataExtract*Test` (about 20 files), `Adr982DataExtractSelectionTest`; E `adr982-p2-recipe.spec.js` | — |
| 34 | Data deletion and retention after contract end | C | « aucune suppression automatique » (`fr.json:15516`) | M-D status « BLOCKING COMMERCIAL » | **Owner policy** |
| 35 | Recruit onboarding retention | B | Dry run | `OnboardingRetentionCommand.php`; M-D status | Owner or legal |
| 36 | Help centre engine and access rules | A | — | T `DocumentationModuleTest`; `HelpCenterAccess.php` | — |
| 37 | Help centre content | C | Contradicts the product on pricing, GDPR, shipments, workflows and AI (§3); corrections never reach an existing database | `HelpCenterSeeder.php:24`; [DB] | Content debt |
| 38 | Workflows / automation | C | Withdrawn from the Company: URL only, `navItems: []` (ADR-914 A) | `WorkflowsModule.php:20-23` | « Until a real use is proven end to end » |
| 39 | Integrations (API, service accounts, webhooks) | C | Same withdrawal | `WorkflowsModule.php:24`; `02` CO-INTEGRATIONS ORPHAN? | Same |
| 40 | Payroll partner connectors (ADP, Silae, PayFit, SFTP) | C | `partner_access_required` / `not_delivered` (honest) | `ProviderCatalog.php:15-18` | **Partner access** |

### 2.2 Workforce

| # | Feature | State | Scope / limit | Evidence | Prerequisite or reason (B / C) |
|---|---|---|---|---|---|
| 41 | Employees (create, CSV import, export, bulk) | A | CSV template (not Excel) | T `WorkforceEmployeeImportTest`, `WorkforceEmployeeListExportTest`, `WorkforceEmployeeBulkActionTest`; E `workforce-wg2-employees.spec.js`; J C1 | — |
| 42 | Hiring files and wizard | A | — | T `Adr818HiringTest`, `Adr819CollaborativeHiringTest` | — |
| 43 | DPAE as a manual formality | A | Proof upload needs #17 | T `MD2DpaeFormalityTest`; E `md2-dpae.spec.js` | — |
| 44 | DPAE API transmission | C | — | M-D-2 §2.6 | **Urssaf access, owner** |
| 45 | Recruit onboarding (public file, no account) | A | — | T `Adr796OnboardingTest`; E `adr796-onboarding.spec.js` | — |
| 46 | Contracts and amendments (generation, state machine, templates) | A | 8 clicks (J-11) | T `WorkforceContractTest`, `Adr867SingleSourceAndAmendmentsTest`, `P4aContractClosureTest`; E `workforce-contract.spec.js`, `p4-contract-closure.spec.js`; J C3 | — |
| 47 | Contract `legal_status`, function templates | B | — | M-D status | **Legal review** |
| 48 | Organization (departments, establishments, locations) | A | — | T `WorkforceOrganizationTest`; E `organization-p2c-dev.spec.js` | — |
| 49 | Positions and requirements | A | — | T `Adr817PositionRequirementsTest`, `Adr791RequirementRegistryTest`; E `adr792-requirements.spec.js`; J C4 | — |
| 50 | Sector populations (TRM-0) | A | Logistics only | T `MD3Trm0PopulationsTest`, `MD3UniversalityTest`; E `md3-trm0-population.spec.js` | — |
| 51 | Population regimes (temps de service, équivalence, transport overtime thresholds) | B | « régime spécifique non établi » | M-D-3 §2.2-2.3 | **TRM-1 suspended; legal review** |
| 52 | Planning (shifts, publication, templates, library) | A | Blank page from `6d7e1c38` to its fix in `ce33f563` (J-01) | T `C221PlanningComplianceTest`, `MD1RoadCrewPlanningTest`; E `planning-smoke-recipe.spec.js` (added with the fix), `workforce-lot*-*.spec.js` | — |
| 53 | Planning legal-limit checks | B | Market limits | M-D status (0/11 validated) | **Legal review** |
| 54 | Driving and rest time checks | C | — | M-D-3 §2.4 | **TRM-2: tachograph or telematics source** |
| 55 | Shift swaps | A | — | T `Adr869ShiftSwapsTest` | — |
| 56 | Clock in / pause / out | A | — | E `workforce-clock-workflow.spec.js`; T `Adr829ResetClockDayTest`; J E3 | — |
| 57 | Timesheets (submit, approve, regulatory check) | A | The employee view uses manager wording (J-09) | T `WorkforceTimesheetB3Test`, `Adr912TimesheetBatchTest`; E `workforce-timesheet-workflow.spec.js` | — |
| 58 | Time cockpit and HR cockpit | A | — | T `Adr874HrCockpitTest`, `Adr892HrCockpitWorkspaceTest`; E `workforce-eb2-cockpit.spec.js` | — |
| 59 | Overtime qualification | B | — | T `OvertimeVentilationTest`; M-D status (overtime 0/11) | **Legal review** |
| 60 | Presence incidents and justification | A | Needs the scheduler (J-21 on the clone) | T `P0PresenceIncidentEngineTest`; E `final-r10-presence-automation.spec.js`, `ui962-76-*.spec.js` | — |
| 61 | Work incidents module | C | Built, never offered | T `Adr96279WorkIncidentsTest`; `03` CM-04 | No commercial status |
| 62 | Leave requests, approval, ledger, calendar, balances | A | Employee form anomalies (J-03, P2) | T `Adr926PaidLeaveTest`, `Adr9261LeaveHardeningTest`; E `workforce-leave-workflow.spec.js`; J C6 | — |
| 63 | Leave accrual and regularisation | A | Month just ended only (by design) | T `LeaveAccrualRegularisationTest`; E `adr9653-leave-regularisation-recipe.spec.js` | — |
| 64 | Paid-leave closing and carry-over | B | Refused | M-D-2 §2.5 | **Market rules validation** |
| 65 | Absence-type catalogue | B | — | M-D status | **Legal review** |
| 66 | RTT (company entitlement, year-end statement) | A | Calendar year | E `md2-rtt-period-end.spec.js`, `final-f02-rtt.spec.js` | — |
| 67 | RTT on a shifted reference period | C | — | M-D-2 §2.4 | Product limit (arbitration B) |
| 68 | Payroll preparation (periods, variables, snapshot, validation, regularisations, JSON or file export) | A | Contradictory statuses on screen (J-14) | T `Adr824PayrollValidationRulesTest`, `PayrollRegularizationTest`, `Adr977PayrollExportAtomicityTest`; E `workforce-payroll-workflow.spec.js`, `payroll-c2-recette.spec.js`; J C7 | — |
| 69 | Payroll and payslip references, minimum wage | B | 0/22 validated | M-D status | **Legal review** |
| 70 | Benefits in kind (input by amendment) | A | Company amount, no valuation | T `MD2BenefitsInputTest`, `MD1BenefitsNetTest`; E `md2-benefits.spec.js` | — |
| 71 | DSN mapping of benefits | B | DSN export refused with a non-zero benefit | M-D-2 §2.1 | **Validation** |
| 72 | Exit settlement (7 rules) | B | — | T `Adr942ExitSettlementTest`; M-D status | **Legal review** |
| 73 | Departures and exit documents | A | — | T `Adr940DepartureLifecycleTest`, `Adr943ExitCycleTest`; E `adr940-*`, `adr941-*`, `adr943-*.spec.js` | — |
| 74 | DSN generation, validator, supersession, history, uncertain outcome | A | The proof needs #17 | T `Adr981DsnSupersessionTest`, `MD2DsnOutcomeTest`, `DsnPreflightSnapshotContractTest`; E `md2-dsn-outcome.spec.js` | — |
| 75 | DSN real transmission | C | Off by default: `submit_enabled=false`, gateway `null` | `config/workforce.php:10,14` | **Net-Entreprises habilitation** |
| 76 | Conventions (resolution, KALI import, review workflow) | A | — | T `Adr915ConventionConfigurationEngineTest`, `Adr945LawImportTest`, `Adr927ConventionExtractionTest` | — |
| 77 | IDCC 16 rules and classifications | B | 143 rules, 0 validated | M-D status | **Legal review (TRM-3)** |
| 78 | Discipline (cases, sanctions, interviews) | C | Built, never offered; suspension linked to payroll and registered letter absent | T `Adr96281DisciplineCasesTest`, `Adr96282DisciplineSanctionsTest`; E `ui962-81..84-*.spec.js`; CM-04 | Owner offer |
| 79 | Discipline: protected employees | B | — | M-D status | **Legal review** |
| 80 | Referrals | C | Built, never offered | T `Adr819ReferralTest`; CM-04 | No commercial status |
| 81 | Communications (announcements, HR indicators) | A | — | T `Adr873ExtensionsTest`, `Adr898Lot7Test`; E `audit842-m5-recipe.spec.js` | — |
| 82 | Expenses with receipts | B | Receipts not uploadable without a scanner | M-D-2 §2.7; T `Adr873ExtensionsTest` | **ClamAV** |
| 83 | Acts (activity acts, presets) | A | Presets keyed by slug (U-01) | T `WfLot1ActsTest`, `WfLot1PayrollActsTest` | — |
| 84 | Electronic signature (requests, signer journey) | B | **No provider in production by code default** (see MAT-06). Fully exercised on DEV with the internal adapter | T `Adr767SignaturePipelineTest`, `PersonalSignatureTest`; E `workforce-signature.spec.js`, `wsig11-company-journey.spec.js`, `external-pades-two-browsers.spec.js` | **External signature provider integrated and configured** |
| 85 | Workforce settings (worktime, time tracking, geolocation) | A | — | E `workforce-hr-settings.spec.js`, `hr-settings-p2b-dev.spec.js` | — |
| 86 | Time, planning and absence exports | A | — | T `Adr844WorkforceTimeExportTest` | — |

### 2.3 Logistics

| # | Feature | State | Scope / limit | Evidence | Prerequisite or reason |
|---|---|---|---|---|---|
| 87 | Shipments (create, assign a person, schedule, status, audit history) | A | One origin and one destination, no vehicle, statuses draft / planned / in transit / delivered / canceled | `Shipment.php:13-24, 35-62`; T `ShipmentWorkflowTest`, `Adr956ShipmentPersonAndLocalTimeTest`, `Adr806ModuleCoherenceShipmentsTest` | — |
| 88 | My deliveries (driver), including undoing « delivered » | A | — | T `Adr9624DeliveredUndoTest`; `MyDeliveryController.php` | — |
| 89 | Logistics dashboard widgets | A | — | T `OperationsWidgetsTest` | — |
| 90 | « Failed / to retry » or incident status | C | Not in `STATUSES` | `Shipment.php:41-62`; M-D status | Not built |
| 91 | Proof of delivery (ePOD, photo, signature), vehicle assignment, multi-stop tours, live map | C | No code (no field, route or upload in `Logistics/Shipments`) | `Shipment.php:13-24`; `MyDeliveryController.php:13-63` | Not built (claimed: MAT-04) |
| 92 | Fleet | C | Preview: manifest only | `FleetModule.php:15-32` | ADR-732 preview |
| 93 | Tracking | C | Preview: manifest only | `03` §2 | ADR-732 preview |
| 94 | Analytics | C | Preview: manifest only | `03` §2 | ADR-732 preview |

### 2.4 Platform (internal operators; not sold)

| # | Feature | State | Scope / limit | Evidence | Prerequisite or reason |
|---|---|---|---|---|---|
| 95 | Companies (list, 360, creation wizard, lifecycle) | A | J-16, J-24 | E `mc2-company-record.spec.js`, `platform-crud.spec.js`; J P1 | — |
| 96 | Plans editor and price governance | A | — | E `platform-plan-pricing-governance.spec.js`, `platform-tariff-migration-wizard.spec.js` | — |
| 97 | Module catalogue and commercial status | A | Preview modules still priced, listed and sellable in the database (CM-07) | T `ModuleCommercialPolicyP0ATest`; E `commercial-catalog-p0a.spec.js`; J P2 | — |
| 98 | Platform billing (overview, invoices, payments, dunning, credit notes, coupons, reconciliation, forensics, wallets) | A | — | E `platform-billing-*.spec.js`, `adr9645-refund-platform-ui-recipe.spec.js`; T `AuditExportTest`; J P3 | — |
| 99 | Markets, dated rules, legal-review workflow | B | designatedCount = 0 | M-D status §2.1 | **A reviewer designated** |
| 100 | JobDomains (code-defined): configurator, company preview | A | — | T `Adr920JobdomainConfigurationCentreTest`, `Adr797JobdomainModernizationTest`; E `adr921-self-maintaining-jobdomain.spec.js` | — |
| 101 | Platform-created JobDomain | C | Gives 0 roles, 0 documents, no legal fields (U-29) | `04` §4-5; `CreateJobdomainUseCase.php:15-22` | Universality (M-F) |
| 102 | Presets (RBAC, requirements, planning, organisation) | A | — | T `Adr793PresetsTest`, `OrganizationPresetAdminTest`; E `platform-organization-presets.spec.js` | — |
| 103 | Contract templates catalogue | A | — | T `PlatformContractTemplateTest` | — |
| 104 | Support inbox and assignment | A | 0 tickets on the clone | T `SupportTicketTest`; J P4 | — |
| 105 | Messaging (inbound e-mail, templates, orchestration, logs) | A | Mailbox configuration not inspected | E `platform-email-*.spec.js` (13 files); T `ImapThreadingTest` | — |
| 106 | Live Cockpit and devices | B | Frozen (M-D status, out of scope) | T `Adr9671DevicePairingTest`, `Adr9673DeviceSupervisionTest`; E `adr9676-live-cockpit.spec.js`; `config/broadcasting.php:18` default `null` | **Realtime (Reverb) in PROD; unfreeze** |
| 107 | Operations (health, alerts, security, scheduled automations, realtime metrics) | A | — | T `Adr855PlatformCockpitTest`, `SchedulerFailureNotificationOnceTest`, `Adr972SchedulerInactiveTest` | — |
| 108 | AI gateway and usage | B | — | `config/ai.php:15` | **AI driver** |
| 109 | Documentation (help-article management) | A | It is the only way to correct deployed content (MAT-13) | T `DocumentationModuleTest` | — |
| 110 | Platform access (operators, roles, audit, 2FA, cross-tenant people) | A | — | E `mc1-platform-rights.spec.js`, `platform-rbac-workflow.spec.js`; T `Adr847PlatformAuditActorTest` | — |
| 111 | Platform data extracts | A | — | T `Adr982PlatformDataExtractsTest` | — |

---

## 3. Presentation consistency: where the product says more than the engine does

**Channels checked:**
1. Landing page: `resources/js/pages/index.vue` and `fr.json` `landing.*`.
2. Public help centre: `database/seeders/data/help-center-public.php`, 95 articles published in DEV [DB].
3. Company and employee help centre.
4. Plan labels: `PlanRegistry.php`.
5. Signup add-ons and the JobDomain card.
6. Company module catalogue and its preview drawer: `fr.json` `modulePreview.*` and `moduleCatalog.*`.
7. In-app messages.

**Positive facts (honest presentation, no finding):**
- The company catalogue labels a preview module « Bientôt disponible » (`fr.json:5032`, `company/modules/index.vue:205`).
- The payroll module says « à valider par votre gestionnaire de paie » (`fr.json:13185`).
- Payroll partners are labelled « accès partenaire non obtenu » (`ProviderCatalog.php:15-18`).
- The signature screen says « Aucun prestataire de signature n'est disponible » (`fr.json:14157`).
- The closing screen says « aucune suppression automatique » (`fr.json:15516`).
- The DSN screen shows the « honest gateway capability » (`02` CO-WF-DSN).
- The road crew is shown as « régime spécifique non établi ».

The defects are concentrated in the **pre-sale and help channels**, which were written before the product's current
honesty rules and were never realigned.

| id | prio | What the product says (where) | What the engine does | Evidence | Recommendation (M-F, owner / ChatGPT) |
|---|---|---|---|---|---|
| **MAT-01** | **P0** | Public help: GDPR rights « suppression … exerçables depuis votre espace », « Suppression complète sur demande », « Passé 90 jours, suppression définitive » | No deletion engine. Data Extract never deletes. The in-app closing screen says « aucune suppression automatique ». The owner policy is « BLOCKING COMMERCIAL » | `help-center-public.php:362, 416, 486, 597`; `fr.json:15516`; M-D status (GDPR row) | Remove or condition these sentences now, through Platform › Documentation (MAT-13). This is a published legal promise that cannot be kept; there is no data impact |
| **MAT-02** | P1 | Public help pricing: « par entreprise, pas par utilisateur; ajouter des membres ne fait pas augmenter la facture », « tarif fixe par module », « les plans supérieurs ajoutent workflows, IA, analytics », « Plan Entreprise sur mesure : API » | No plan includes a module (`03` §1). Analytics is a preview, removed from plan labels (ADR-962.29). Workforce and payroll are displayed per employee (CM-01). Starter is limited to 5 members. The third plan is « Business » at 79 € | `help-center-public.php:272-274, 296-297, 317`; `PlanRegistry.php:38-90`; `fr.json:6318` | Rewrite the pricing articles from `PlanRegistry` and the module catalogue, after the owner's decision 1bis |
| **MAT-03** | P1 | Public and company help sell **Workflows** (« quand… alors », predefined transport templates, automatic escalation, « Workflows avancés ») and an **API** module; the company help tells users to activate « Workflows » | The feature is withdrawn from the Company (ADR-914 A): URL only, no menu, no catalogue entry | `help-center-public.php:217-220, 317, 532`; `help-center-company-part1.php:34, 100`; `help-center-company-part2.php:41, 112`; `WorkflowsModule.php:20-23` | Unpublish these articles or state « non proposé aujourd'hui » |
| **MAT-04** | P1 | Shipments: « assignez … un chauffeur **et un véhicule** », « statut … **incident** », « **tournées multi-points** », « suivi en **temps réel** » (public help). The module drawer copy: « Assignez **automatiquement** les chauffeurs et véhicules », « bons de livraison et preuves de livraison (**ePOD**) », « suit les livraisons en direct **sur la carte** », « Traitez 2x plus d'expéditions » | One origin and one destination, a person (not a vehicle), no incident or failed status, no ePOD, map or auto-assignment. The drawer copy is shown for an **included** module (`modulePreview.${key}`) | `help-center-public.php:154-156`; `fr.json:5250-5258`; `company/modules/index.vue:153-165`; `Shipment.php:13-24, 41-62` | Align the copy with the shipped scope (create, assign a person, follow statuses, history) |
| **MAT-05** | P1 | Signup add-on step: Tracking 29 €, Fleet (per seat) and Analytics 19 € are offered and totalled without any « Bientôt » badge; internal modules are shown at 0 € | Activation is refused silently (`not_commercialisable`) or done for free. No charge is made | `08a` CM-02; `_RegisterStepAddons.vue:80-94`; `PublicAddonController.php:40-92`; `RegisterCompanyUseCase.php:117-119` | Already recommended in `03` §5.1 (one commercial authority). Listed here as a presentation finding |
| **MAT-06** | P1 | Landing: « Embauches, contrats … et **signatures électroniques** ». Catalogue: « Faire signer les documents RH émis, **quel que soit le prestataire** ». The module is offered at signup at 0 € | **In production no signature provider exists by default**: the internal adapter is DEV-only, the DEV certificate authority never issues in production, and the external provider is disabled by default. Every request then hits « Aucun prestataire de signature n'est disponible ». **Hypothesis:** the PROD configuration was not inspected | `fr.json:6382, 13173`; `SignatureProviderManager.php:17-21, 55`; `InternalSignatureAdapter.php:31-33`; `DevCertificateAuthority.php:53-54`; `SignerEnrollmentService.php:141-143`; `config/signature.php:44` | Owner: choose and contract a provider. Until then, say « signature électronique : prestataire à configurer ». This is **not** in the M-D status table: add a row |
| **MAT-07** | P1 | Landing hero: « avec les **règles du droit du travail appliquées pour vous** » | Legal limits 0/11 validated, IDCC 16 0/143, payroll references 0/22, no reviewer designated. The engines refuse to apply unvalidated rules, and the screens say so | `fr.json:6377`; M-D status §2.1 | Reword to what is true (« des règles à valider avec votre conseil, appliquées une fois validées ») |
| **MAT-08** | P1 | Landing: « Aujourd'hui pour les entreprises de transport … **et pour les sociétés de services** », plus a « Sociétés de services » industry tile | Signup is refused for every trade except logistique. A services company (`beta-services`) gets 0 roles, 0 documents and no legal fields | `fr.json:6395, 6400`; `index.vue:52-55`; `04` §4-5, U-29 | Remove the services claim until a services JobDomain is declared and can sign up |
| **MAT-09** | P1 | The employee self-profile shows HR fields as editable and « Enregistrer » | Every save is refused for logistics employees (required and HR-owned fields). Still open at `03f1ffc9` | J-02, J-06; `08d`; `UpdateProfileRequest.php:31-40`; `PersonFieldWriter.php:144-146` | Fix as `08d` recommends (required applies to owned fields only) |
| **MAT-10** | P1 | « Gratuit jusqu'à N salariés, puis X € par salarié » (signup and catalogue) and « Inclus » for priced defaults | Per seat: never billed (CM-01). « Inclus »: billed at renewal (CM-03) | `fr.json:6318`; `03` CM-01, CM-03; `08a` | Owner decisions 1bis and ADR-821 (already pending). The display must follow the decision |
| MAT-11 | P2 | Trial: « Plan Pro + **tous les modules**, rien de bridé : documents, expéditions, workflows, IA, analytics » and « **sans carte bancaire** » (help); landing « Aucune carte bancaire requise » | Preview modules can never be activated and Workflows is withdrawn. [DB] DEV `trial_requires_payment_method = true`, so a Pro or Business trial goes through checkout (`RegisterCompanyUseCase.php:198-202`). Only Starter (0 €) is card-free. **Hypothesis:** the PROD policy is unknown | `help-center-public.php:294, 337-338, 505, 532`; `fr.json:6412` | Bind the wording to the billing policy, or state « Starter sans carte » |
| MAT-12 | P2 | Document reminders: « 60, 30 et 7 jours » (public help) and « 30, 15 et 7 jours » (company help). Documents « associé à un membre **ou un véhicule** » | The default is J-30 and J-7, adjustable. Vehicle documents are not supported (C #21) | `help-center-public.php:119, 175-176`; `help-center-company-part1.php:438, 451, 469`; `CompanyDocumentSetting.php:44` | One sentence from the real default; remove « véhicule » |
| MAT-13 | P2 | The TRM-0 correction « Les documents des véhicules ne sont pas encore pris en charge » exists in the seed file | `HelpCenterSeeder` returns as soon as one group exists, so seed edits never reach an existing database. [DB] DEV article `a-qui-sadresse-leezr` does **not** contain the correction; 95 articles are published with the old text | `HelpCenterSeeder.php:24-28`; `help-center-public.php:54`; [DB] | Correct published content in Platform › Documentation, or add a versioned content migration. Seed edits are inert |
| MAT-14 | P2 | Plan labels « Community support / Priority support / Dedicated support »; help « Première réponse en 24 heures ouvrées » | Support has no plan linkage. The SLA depends on ticket priority only (normal = 8 h first response) | `PlanRegistry.php:49, 65, 81`; `SupportTicket.php:44-49`; `help-center-public.php:554` | Owner: define the tiers or remove them from the labels |
| MAT-15 | P2 | « Contacter les ventes » shows « **Demande envoyée !** Nous vous recontacterons rapidement » | Only a `mailto:` link is opened. Nothing is sent or recorded | `company/modules/index.vue:135-142`; `fr.json:5155` | Record a server-side request, or say « votre messagerie va s'ouvrir » |
| MAT-16 | P2 | Signup trade card: « Transport, **gestion de flotte**, répartition » | Fleet is a preview with no code | [DB] `jobdomains.description`; `JobdomainRegistry.php:40`; `fr.json:15310` | Remove « gestion de flotte » |
| MAT-17 | P2 | Public help: « **IA intégrée** », « Extraction IA » as standard, and « Traitement IA » as a plan or module | It depends on a configured AI driver (default `null`). There is no AI module or plan feature | `help-center-public.php:34, 177, 273, 296, 317`; `config/ai.php:15` | State it as an option that depends on the configuration |
| MAT-18 | P2 | Public help security: « Serveurs en France », daily backups kept 30 days, geographic redundancy, restoration in under 4 h, « une page de statut » | Not verifiable in the repository. No status page exists in the code. **Hypothesis:** the infrastructure claims are true | `help-center-public.php:414, 456-458, 465` | Owner or infra to confirm each claim, or remove it |
| MAT-19 | P3 | `core.audit` copy « Exportez les logs pour vos audits »; help « Export filtré en 30 secondes »; « données du tableau de bord … exportables » | There is no Company audit or dashboard export. The core copy is dormant: core modules are no longer shown as offers (ADR-962.29) | `fr.json:5245`; `help-center-public.php:122, 248`; `routes/company.php:599-601` | Delete the dormant copy; reword the help |
| MAT-20 | P3 | Company help: « activez le module **Documents** », « certificats **ATP** », « **lettres de voiture** » | Documents is core (always included). ATP and lettre de voiture are not in `DocumentTypeCatalog` | `help-center-company-part2.php:111-113` | Reword |
| MAT-21 | P2 | The company help centre covers start-up, members, documents, modules, billing and support only | **No article** on HR, planning, time, leave, payroll, DSN or DPAE, which are the main sold features. The employee help has 5 short articles | `help-center-company.php:3-5`; title list | Write the Workforce help (documentation debt) |
| MAT-22 | P3 | Public help: « Commissionnaires … Leezr suit les documents de chaque **partenaire** (sous-traitants) »; « import Excel/CSV des membres **et documents** » | There is no subcontractor entity. Import is a CSV of employees only; documents cannot be imported (except payslips) | `help-center-public.php:56, 85, 128` | Reword |
| MAT-23 | P2 | The employee leave form offers « Envoyer la demande » with « Solde insuffisant » or no contract, and shows the internal caveat « Le mode légal de décompte reste à valider » | The refusal is legitimate (J-03). The caveat is the B state seen in staff jargon | J-03, J-07; `08d` | Disable the action and explain the reason in the employee's words |
| MAT-24 | P3 | Driving and dispatch fields are justified by `required_by_modules: logistics_fleet / logistics_tracking` | Those modules are previews | `FieldDefinitionCatalog.php:372-421` (U-09) | Re-attach them to Shipments or populations |
| MAT-25 | P2 | The Platform module catalogue shows the preview modules priced, listed and sellable | `is_listed = 1`, `is_sellable = 1` in the database; no code | `03` CM-07; `ModuleProductConfigSeeder.php:47-79` | Unlist them (`03` §5.1) |
| MAT-26 | P3 | The plan label « Essential features and the business tools included in your plan » | Inclusion comes from the JobDomain, never from the plan | `PlanRegistry.php:48, 64`; `03` CM-09 | Already pending owner wording (ADR-962.31) |

---

## 4. Consistency with `M-D-status-consolidated.md`

No classification contradicts the status table. The deltas, each with evidence:

1. **Electronic signature is missing from the table.** It is built and fully exercised on DEV, but has **no provider in
   production** by code default (MAT-06). Proposed row: Awaiting, prerequisite « signature provider (owner) ».
2. **Workflows and Integrations are missing from the table.** They are withdrawn from the Company by ADR-914 A, which
   classifies them as Not sellable, while the help centre still sells them (MAT-03).
3. **Planning P0 (J-01) is fixed** in `ce33f563`, with a permanent `planning-smoke-recipe.spec.js`. The « Operational »
   status of Planning holds from that commit on.
4. **U-28 is fixed** in `3ed337ae`: FIMO, FCO, driver card and ADR are offered to logistics companies again.
5. **J-02 is still open** at `03f1ffc9`. The employee self-profile is classified C here. It is a journey defect, not a
   new legal blocker.
6. **Discipline.** The table puts « records, sanctions » under Operational and the offer under Not sellable. This
   matrix keeps one line, C, because nobody can buy it (CM-04). The engine itself is tested.
7. **Help-centre content** is a new blocker category. It is neither software nor legal: it is content debt, and the
   seeder cannot repair it (MAT-13).

## 5. Not verified, and why

- **PROD values** (signature provider, AI driver, scanner, billing trial policy, mailbox): no `.env` read. A
  secret-guard also blocks printing even non-secret config. Statements rely on code defaults and on DEV [DB] reads.
- **Infrastructure claims** in the security articles (MAT-18): outside the repository.
- **Read-only at the end of a trial or after closing:** the trial expiry marks the subscription expired
  (`BillingExpireTrialsCommand.php:58`). The resulting read-only access was not reproduced in a browser.
- **The platform help centre** (`help-center-platform.php`, operator audience) was not checked claim by claim. It
  serves internal operators and is not a commercial channel.

## 6. Top 10 presentation incoherences

1. **MAT-01 (P0):** the public help promises GDPR deletion and deletion 90 days after termination. No deletion engine
   exists, and the app itself says « aucune suppression ».
2. **MAT-02 (P1):** the public pricing help (per company not per user, fixed price per module, plans adding
   workflows / AI / analytics / API) contradicts `PlanRegistry` and the per-employee display.
3. **MAT-03 (P1):** the public and company help sell Workflows, automation templates, escalation and an API, all
   withdrawn from the Company (ADR-914 A).
4. **MAT-04 (P1):** Shipments copy promises vehicles, multi-stop tours, a live map, auto-assignment and ePOD. The engine
   is one person, one origin and destination, five statuses.
5. **MAT-05 (P1):** signup totals priced preview modules (Tracking, Fleet, Analytics) without a « Bientôt » badge, then
   drops them silently.
6. **MAT-06 (P1):** « signatures électroniques », offered at signup, have no provider in production by code default.
   This is absent from the M-D status.
7. **MAT-07 (P1):** the landing says labour-law rules are « appliquées pour vous ». 0/11 limits, 0/143 IDCC 16 rules and
   0/22 payroll references are validated.
8. **MAT-08 (P1):** the landing claims service companies are served today. Only logistique can sign up, and a services
   JobDomain gets no roles, documents or legal fields.
9. **MAT-09 (P1):** the employee profile form presents editable fields and « Enregistrer », but every save fails for
   logistics employees (J-02, still open).
10. **MAT-10 (P1):** « puis X € par salarié » is never billed, and « Inclus » is billed at renewal (CM-01 / CM-03,
    pending the owner).
