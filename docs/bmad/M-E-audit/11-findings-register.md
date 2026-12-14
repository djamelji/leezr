# M-E deliverable 11: findings and recommendations register (M-E.4 consolidation)

**Nature:** read-only consolidation, 2026-12-14. No code, configuration or data was changed for this document. No
`.env` file was read.

**Sources:** the M-E deliverables `00` (directive), `02` to `10` (including `08a` to `08d`), plus
`docs/bmad/M-D-status-consolidated.md` (« M-D status ») and `docs/bmad/decision-commerciale-962-h52.md` (« H5.2 »).
The code was not re-audited. It was re-read only to settle contradictions between documents (§5).

**How to read the register:**
- **One row per defect.** When several axes saw the same defect, the row lists every source id. For example, « Rôle »
  meaning three things appears in `02` §4.1, `05` D1 and `06` N-04 and is one row.
- **Priority** follows the directive (`00`):
  - P0: security, privacy, integrity, money, critical blocker;
  - P1: needed feature, blocking journey, commercial incoherence;
  - P2: simplification, ergonomics, duplicate;
  - P3: optional.

  « P0 fixed » means the defect was found during the audit and fixed on its own, with a ChatGPT GO.
- **Status** keeps facts and hypotheses apart:
  - **fixed**: corrected in a commit;
  - **open**: a fact, not yet corrected;
  - **owner decision**: a fact, but the fix depends on an owner ruling (§2);
  - **hypothesis to verify**: an inference that was not reproduced end to end.
- **Columns:**
  - **Impact U / Impact T**: the impact on the user, then the technical impact.
  - **Risk**: the regression risk of the fix (L low, M medium, H high).
  - **Effort**: S, M or L, relative.
  - **Lot**: the target lot in `12-mf-roadmap.md`. « — » means no M-F lot.
- **Axis numbers** (from `00`):

  | # | Axis |
  |---|---|
  | 1 | universality |
  | 2 | roles |
  | 3 | inventory |
  | 4 | navigation |
  | 5 | settings |
  | 6 | commercial |
  | 7 | journeys |
  | 8 | UX/UI |
  | 9 | security and access |
  | 10 | maturity |
- **Abbreviations in the cells:**
  - « emp. » employee, « reg. » regulatory, « dup. » duplicate;
  - « nav » navigation, « config » configuration, « perm. » permission, « UI » interface;
  - « ADR » Architecture Decision Record, a decision logged in `docs/bmad/04-decisions.md`;
  - « recipe » the test scenario run on the fictitious data clone.

---

## 1. Register

### 1.1 P0: found and fixed during the audit

| id | title | axes | source ids | prio | status | evidence | impact U | impact T | risk | deps | effort | lot |
|---|---|---|---|---|---|---|---|---|---|---|---|---|
| R-001 | Driver qualifications (FIMO, FCO, driver card, ADR) hidden from logistics companies | 1, 10 | U-28; `10` §4.4 | P0 fixed | fixed: `3ed337ae`, pushed to DEV | `04` §2 U-28; `JobdomainGate.php:66-75` reads DB `default_documents` (5 types) before the code declaration (`JobdomainRegistry.php:100-111`, 9 types) | Logistics companies could not request the mandatory driver qualifications | DB copy of JobDomain defaults diverged from code | L | — | S | — (MF-1 keeps a recipe) |
| R-002 | Planning page and Planning library blank for every profile | 7, 4 | J-01; N-02 (note); `09` status note; `10` §4.3 | P0 fixed | fixed: `ce33f563`, permanent recipe `cf411447`; delivery to DEV in progress | `08c` §TOP; commit `6d7e1c38` removed `can` but `planning/index.vue:3016` still provided it, so `setup` threw a ReferenceError | Nobody could create, edit or publish a shift; the employee planning was empty | One undefined variable in the template scope, which neither the build nor the tests detected | L | — | S | — (root cause → MF-1) |
| R-003 | Public help promised GDPR deletion and deletion 90 days after termination | 10, 6 | MAT-01 | P0 fixed | fixed: `01da74f4` (15 passages, targeted content migration); delivery to DEV in progress | `10` §3 MAT-01; `help-center-public.php:362, 416, 486, 597` versus `fr.json:15516` « aucune suppression automatique » | A published legal promise that could not be kept | Help content diverges from the engines (see R-052) | L | Deletion policy (OD-07) | S | — (policy → R-015) |

### 1.2 P1

| id | title | axes | source ids | prio | status | evidence | impact U | impact T | risk | deps | effort | lot |
|---|---|---|---|---|---|---|---|---|---|---|---|---|
| R-004 | Public signup catalogue ignores the commercial authority: preview modules priced and totalled, refusal silent, internal modules at 0 € | 6, 10 | CM-02; MAT-05; `08a` CM-02; `10` #5 | P1 | open | `03` §4; `08a`; `PublicAddonController.php:40-92` (no `ModuleCommercialPolicy`); `RegisterCompanyUseCase.php:117-119` ignores the result of `enable()` | Signup total includes 29 € or 19 € for a module never delivered; no refusal message; no charge (`08a`) | Two commercial filters (activation engine versus public catalogue) | M | — | M | MF-3 |
| R-005 | Per-employee prices shown, never billed | 6, 10 | CM-01; MAT-10 (part); H5.2 question 1bis; `08a` CM-01 | P1 | owner decision | `03` §4 CM-01; `ModuleQuoteCalculator.php:153-167` returns 0 for `per_seat`; `AddonBillingListener.php:70-72` | Screen says « N included, then X € », invoice never carries it | No seat counting in quote, renewal or `BillingRun` | H (money) | OD-02 | L if (a), S if (b)/(c) | MF-3 |
| R-006 | Shown « Inclus » but billed at renewal (ADR-821 « historical right ») | 6, 10 | CM-03; MAT-10 (part); H5.2 case #5; `08a` CM-03; CM-10 (outcome) | P1 | owner decision | `03` §4; `EntitlementResolver.php:63-75`; `RenewalQuote.php:191-195`; [DB] company #5 (fictitious, no payment) | Customer billed for what the screen calls included | Self-sustaining entitlement: activation creates the row that creates the right | H (money) | OD-01, OD-03 | M | MF-3 |
| R-007 | Three delivered modules nobody can buy (referral, incidents, discipline) | 6, 10 | CM-04; `10` #61, #78, #80; M-D status (Discipline row) | P1 | owner decision | `03` §4 CM-04: no `addon_pricing`, in no `default_modules`, so `CONTACT_SALES` for every company; [DB] 0 companies | Built, tested features cannot be sold or tried | « available » status means nothing commercially | L | OD-05 | S | MF-3 |
| R-008 | Public pricing help contradicts the product (per company not per user, fixed price per module, plans adding workflows / AI / analytics / API) | 10, 6 | MAT-02 | P1 | open | `10` §3; `help-center-public.php:272-274, 296-297, 317`; `PlanRegistry.php:38-90` | Prospect reads a price model that does not exist | Content debt | L | OD-01, OD-02 | S | MF-3 (phase B) |
| R-009 | Help centre sells Workflows, automation templates and an API, all withdrawn from the Company | 10, 6 | MAT-03; `10` #38, #39, §4.2 | P1 | open | `10` §3; `help-center-public.php:217-220, 317, 532`; company help part1 l.34, 100; part2 l.41, 112; `WorkflowsModule.php:20-23` | Users are told to activate a feature they cannot find | Withdrawn features absent from the M-D status table | L | — | S | MF-3 (phase A: unpublish) |
| R-010 | Shipments copy promises vehicles, multi-stop tours, live map, auto-assignment and ePOD | 10, 6 | MAT-04; `10` #90, #91 | P1 | open | `10` §3; `help-center-public.php:154-156`; `fr.json:5250-5258`; `Shipment.php:13-24, 41-62` | Logistics buyer expects features that do not exist | Copy not tied to the shipped scope | L | — | S | MF-3 |
| R-011 | Electronic signature advertised and offered at signup, but no provider exists in production by code default | 10, 6 | MAT-06; `10` §4.1 | P1 | owner decision; hypothesis to verify (PROD config not read) | `10` §3; `SignatureProviderManager.php:17-21, 55`; `InternalSignatureAdapter.php:31-33`; `config/signature.php:44` | Every signature request ends on « Aucun prestataire de signature n'est disponible » | Missing from the M-D status table | L | OD-06 | S (wording) | MF-3 |
| R-012 | Landing says labour-law rules are « appliquées pour vous » while 0/11 limits, 0/143 IDCC 16 rules and 0/22 payroll references are validated | 10, 6 | MAT-07 | P1 | open | `10` §3; `fr.json:6377`; M-D status §2.1 | Misleading regulatory promise | — | L | — | S | MF-3 |
| R-013 | Landing claims « sociétés de services » are served; only logistics can sign up | 10, 6, 1 | MAT-08; `10` #3; `04` §1 | P1 | open | `10` §3; `fr.json:6395, 6400`; `index.vue:52-55`; `RegisterRequest.php:39` (ADR-818 « Logistics only ») | A services prospect cannot sign up and would get an empty company (R-023) | — | L | — | S | MF-3 |
| R-014 | No terms or privacy acceptance at signup | 6, 10 | `10` #4; M-D status §1 (Billing row), §2.5 | P1 | owner decision | `10` §2.1 #4; M-D status | Commercial and legal blocker to selling | — | L | OD-08 (owner texts) | S once texts exist | MF-3 |
| R-015 | No data deletion or retention policy (Data Extract never deletes) | 6, 10, 9 | `10` #34; M-D status (GDPR row, « BLOCKING COMMERCIAL »); MAT-01 (residual) | P1 | owner decision | `10` §2.1 #34; `fr.json:15516` | GDPR answer to customers is missing | No deletion engine | H (data) | OD-07 | L | — (after OD-07) |
| R-016 | Prerequisites outside the software keep « waiting » features inert: no legal reviewer designated, ClamAV missing, no PROD authorisation, external accesses missing | 10, 5 | M-D status §2.1-2.4; `10` §1 (22 features in B) | P1 | owner decision | M-D status §2 (designatedCount = 0) | Market limits, payroll references, IDCC 16, DSN, DPAE API stay unusable | — | — | OD-09, OD-10 | — | — (owner) |
| R-017 | Employee cannot save their own profile (requirement deadlock) | 7, 5, 10 | J-02; MAT-09; F-U03; `10` #22; `06` migration row 50 | P1 | open | `08d` J-02; `UpdateProfileRequest.php:31-40` requires every activated field; `PersonFieldWriter.php:144-146` refuses HR-owned fields in self context | Every logistics employee fails to save anything (even a phone number) | Validation and write rules contradict in the generic field engine | M | — | S | MF-2 |
| R-018 | Employee « Temps & pointages » is a manager page and does not show the employee's own entries | 7, 4 | J-09; N-14; `06` row 26; NAV-C; `02` §4.5 (two personal time surfaces) | P1 | open | `08c` J-09: « Aucun pointage » although 3 entries exist; calls `GET /api/workforce/timesheets` only | Employee cannot check their own hours | Personal time lives in a manager page | M | — | M | MF-2 |
| R-019 | Population values hard-coded to transport (C6) in Workforce and in Platform JobDomain validators | 1 | U-02; U-07 | P1 | open | `04` §2; `PopulationSituation.php:20-21, 40-42`; `JobdomainFunctionsController.php:34`; `_JobdomainConfigurator.vue:23, 54, 167-181` | Other trades get transport choices and cannot declare their own (kitchen / dining room) | Sector constants inside the universal engine | M | — | M | MF-4 |
| R-020 | Latent: once an FR equivalence rule exists, every FR company gets a « staff_group to complete » task | 1, 5 | U-03 | P1 | hypothesis to verify | `04` §2; `PopulationInference.php:74, 87-93, 141-145` has no `conventions` filter, unlike `CountingRules.php:70-73`; [DB] no FR equivalence rule today | Restaurant or salon staff asked a transport question | Inference not filtered by convention or JobDomain | L | — | S | MF-4 |
| R-021 | Closed activity list (driving, dispatching, management) enforced server-side and hard-coded in two Vue files | 1, 2 | U-08; `05` C17 | P1 | open | `04` §2; `TagDictionary.php:16-22`; `JobRoleController.php:70`; `_PersonFile.vue:470`; `positions/[id]/[[tab]].vue:57` | A salon or shop cannot declare its activities; activity-scoped requirements work only for transport | Closed registry | M | — | M | MF-4 |
| R-022 | Legal identity fields (SIRET, NAF, VAT…) merged only into code-defined JobDomains | 1, 5 | U-29; F-C20 (part) | P1 | open (cause); hypothesis to verify (DSN and payslip consequence) | `04` §5; `JobdomainRegistry.php:386-391, 404-411`; [DB] `beta-services.default_fields = null` | Non-logistics companies may lack legal identity on DSN and payslips | Legal base attached to the JobDomain instead of Market or Core | M | — | M | MF-4 |
| R-023 | A Platform-created JobDomain starts empty: 0 roles, 0 documents, 0–1 fields, no presets, shallow creation | 1, 5, 10 | `04` §4-5; F-C20; `10` #101 | P1 | open | `04` §5; [DB] companies #5 and #58; `CreateJobdomainUseCase.php:15-22` | A non-logistics company must build everything by hand | Code-only capabilities cannot be set from Platform | M | R-019, R-021, R-022 | L | MF-4 |
| R-024 | « Rôle » means three things, and access roles and positions are two lists with the same job names | 2, 3, 4, 8 | `02` §4.1; `05` §0, D1; N-04; `06` row 43; UX-09 (part) | P1 | owner decision (vocabulary) | `05` §3 D1 (`JobdomainRegistry.php:118-360`; `_PersonAddDrawer.vue:39-57, 247-262`); `06` N-04 (`fr.json:186, 215, 5714, 10754`) | Users configure the same person twice under the same name | Two catalogues with no link | M | OD-11 | M | MF-5, MF-6 (NAV-A) |
| R-025 | No link from a position to the access it normally needs (the Platform function profile `access_role` is stored, never read) | 2 | `05` D5, C18 | P1 | open | `05` §2 C18; `JobdomainFunctions.php:32`; `OrganizationPresetService.php:159-162` | Access chosen by hand per person; no proposal when a person is added | Sector knowledge lost at company level | M | OD-11, OD-12 | M | MF-5 |
| R-026 | « What is required of a person » configured in up to five places, through several engines | 2, 3, 4, 5 | `02` §4.4; `05` D2, D3; N-10; `06` row 39; F-C10; NAV-B | P1 | open | `05` §3; `07` §4.4; `_RequirementsEditor.vue:209-224`; `DocumentResolverService.php:94-101` | One question, five screens; results depend on a hidden switch | Role overlays and position registry coexist | H | R-025, `05` §6 phases | L | MF-5, MF-6 (NAV-B) |
| R-027 | « Mode de calcul des exigences (rôle / poste) » exposed to the company owner | 5, 2 | F-C07; `07` §5 | P1 | open | `07` §6; `_RequirementAuthority.vue:20` | Owner must understand two internal engines | Engine migration switch in the UI | M | R-026 | S | MF-5 |
| R-028 | The collective agreement (convention), the most consequential HR setting, is three levels deep and set in three places | 4, 5 | N-08; F-C02; `06` row 38 | P1 | open | `06` N-08 (`settings/[tab].vue:320-334`); `07` F-C02 (WTS:174-259; `_OrganizationEstablishments.vue:251-277`) | Owner cannot find or check the convention | Three writers of one legal choice | M | — | M | MF-7 |
| R-029 | No guided company setup: the HR assistant is reachable only by search and two buttons | 4, 5 | N-24; F-C19; `02` §3.1 (CO-WF-ONBOARDING); `06` row 47; `07` §7 | P1 | open | `06` N-24; `WorkforceModule.php:67`; `organization/[tab].vue:274`; `07` §5 « not yet for setup » | A new owner meets internal notions before using the product | Setup contracts and readiness checks exist but are not orchestrated | M | R-028, R-025, R-022 | L | MF-7 |
| R-030 | Law import creates live Market rule versions with `manage_markets` only, bypassing proposal and four-eyes review | 5, 9 | F-M02 | P1 | open | `07` §6; `MarketLawSync.php:120-121`; `routes/platform.php:558` | Unreviewed legal values can go live | Governance bypass | M | OD-13 | S | MF-7 |
| R-031 | Daily social-model sync rewrites an existing rule version in place when `auto_apply` is on | 5 | F-M03 | P1 | open | `07` §6; `SocialModelSync.php:120`; `config/regulatory.php:6` | Past computations could change silently | Breaks « versions never edited in place » | M | OD-13 | S | MF-7 |
| R-032 | Public holidays editable only by seeder | 5 | F-M04 | P1 | open | `07` §6; `MarketPublicHolidaySeeder.php:9-13`; no route | No governed update, no local regimes | Reg. data outside the dated-rule workflow | L | OD-13 | M | MF-7 |
| R-033 | VAT has four sources (one dead), and the invoice snapshot may disagree with the computed tax | 5, 6 | F-P01 | P1 | open (sources); hypothesis to verify (disagreement) | `07` §6; `TaxResolver.php:39-44, 61`; `InvoiceIssuer.php:375, 404-405` | Possible wrong VAT on an invoice | Duplicate sources of a legal value | H (money) | — | M | MF-7 |
| R-034 | Legal invoice numbering freely editable, decrease included | 5, 6 | F-P02 | P1 | open | `07` §6; `_SettingsBilling.vue:291-346`; `PlatformBillingPolicyController.php:48-105` | A decrease breaks the legal continuity of numbering | Missing guard | L | OD-14 | S | MF-7 |
| R-035 | `weekly_hours_reference` is a free company setting with no legal bound, consumed by timesheets and payroll | 5 | F-C03 | P1 | open | `07` §6; `WorkforceRuleResolver.php:69`; `GenerateTimesheetUseCase.php:117`; `ComputePayrollUseCase.php:109` | A company can lower the reference below the legal value | Reg. value treated as config | M | OD-13 | S | MF-7 |
| R-036 | A company-created absence type in the paid-leave category has no legal floor | 5 | F-C04 | P1 | open | `07` §6; `LeaveTypeController.php:16-24, 87-98`; contradicts DP-3 | Statutory leave can be under-granted | Floor only on Market types | M | OD-13 | S | MF-7 |
| R-037 | Position default hourly rate (pay fallback) not checked against the Market minimum wage; same for act rates | 5, 2 | F-C06 | P1 | open; hypothesis to verify (act rates) | `07` §6; `JobRoleController.php:37-42`; `RuleDefinitionRegistry.php:28`; `Employee.php:241-257` | A rate below the minimum wage can feed payroll | Missing validation | M | OD-13 (warning or refusal) | S | MF-7 |
| R-038 | Closed drawers and dialogs stay in the keyboard Tab order (focus goes off-screen) | 8 | UX-01 | P1 | open (3 pages measured; other pages hypothesis) | `09` §3; `IX-keyboard.json`; 43 files keep `VNavigationDrawer temporary` mounted | Keyboard and screen-reader users lose the focus | Component pattern | M | — | M | MF-8 |
| R-039 | Form controls without an accessible name (filters announced « Ouvrir », unlabeled checkboxes, search fields) | 8 | UX-02 | P1 | open | `09` §3; axe `label` on 6 surfaces (44 checkboxes on PL-JOBDOMAIN-modules) | Screen readers cannot tell the controls apart | Placeholder used as label | L | — | M | MF-8 |
| R-040 | Colour contrast fails on 31 of 52 surfaces, worse in dark mode | 8 | UX-03 | P1 | open (cause = hypothesis: Vuexy tonal and caption opacities) | `09` §3; axe `color-contrast`; 80 nodes on CO-PEOPLE | Low readability | Theme tokens | M | — | S | MF-8 |
| R-041 | Durations in 7 formats and dates in 5, partly non-French; 117 raw `toLocaleDateString` calls | 8 | UX-04; J-20 | P1 | open | `09` §3; `@core/utils/formatters.js:29,44` hard-codes `en-US`; `08c` J-20 (« Mo » versus « MB ») | Hours and dates read differently on each screen | Formatting not centralised | M | — | M | MF-8 |
| R-042 | English labels, raw keys and enum values in the French UI (Driver / Dispatcher, « Select Sexe », `past_due`, `roles.user`, « Made With ♥ By ») | 8, 10 | UX-05; J-13; J-06 (messages part); U-21 (copy part) | P1 | open | `09` §3; `08c` J-13; screenshot `C4b-role-owner-desktop-05-role_filled.jpg` | Commercial credibility of a French B2B product | Labels come from seeds and manifests with no French label layer | L | — | M | MF-8 |
| R-043 | Pay-run detail inverts its hierarchy: 35 identical « Manquant » rows before stepper and KPIs; « incomplete » said 3 times | 8, 7 | UX-06 | P1 | open | `09` §3; capture `me3-CO-WF-PAYRUN-desktop.jpg` (1,219 words, 84 buttons) | Payroll manager cannot see the next action | Page structure | M | R-068 | M | MF-8 |
| R-044 | Convention screen exposes expert data (23 repeated legal paragraphs, LEGIARTI ids) and says « Confirmé » next to an empty select | 8, 5 | UX-07 | P1 | open | `09` §3; capture `me3-CO-WF-SETTINGS-convention-desktop.jpg` | Owner cannot tell what to decide | One screen serves two audiences | M | R-028 | M | MF-7 |

### 1.3 P2

| id | title | axes | source ids | prio | status | evidence | impact U | impact T | risk | deps | effort | lot |
|---|---|---|---|---|---|---|---|---|---|---|---|---|
| R-045 | Malformed or « internal » pricing makes `workforce_contract` and `workforce_signature` entitled and free for every company | 6 | CM-05 | P2 | open | `03` §4; [DB] `platform_modules`; `EntitlementResolver.php:90-103` | Intent (included or paid) undeclared | Non-standard `addon_pricing` shapes | M | OD-02 | S | MF-3 |
| R-046 | Preview modules (Tracking, Fleet, Analytics) still priced, listed and sellable in the DB; Fleet described as a working product | 6, 10, 1 | CM-07; MAT-25; MAT-16 | P2 | open | `03` §4; `ModuleProductConfigSeeder.php:47-79`; [DB] `jobdomains.description` « gestion de flotte » | Platform catalogue and signup card read as if sellable | Feeds R-004 | L | — | S | MF-3 |
| R-047 | Paid dependency forced (payroll → leave 19 €); consent enforced by the UI only, the API needs no acknowledgement of the quoted amount | 6, 9 | CM-08; `08a` « paid dependency consent » | P2 | open (UI quote verified in `08a`) | `08a`; `company/modules/index.vue:61-74, 420-453`; `CompanyModuleController.php:71-108` | Pricing transparency; a direct API call activates and pays without the quote | No quote echo | M | — | S | MF-3 |
| R-048 | Plans include no module, but plan copy suggests « business tools included »; support tiers in plan labels are not built | 6, 10 | CM-09; MAT-26; MAT-14; `10` #30 | P2 | owner decision | `03` §4; `PlanRegistry.php:38-90` (labels l.48-81); `SupportTicket.php:44-49` | Plan differentiation is unclear or untrue | — | L | OD-15 | S | MF-3 |
| R-049 | JobDomain start-up activates default modules without commercial checks; the outcome depends on the start-up path | 6, 1 | CM-10 | P2 | open | `03` §4; `JobdomainGate.php:118-170` | Same JobDomain, different billing state | Two activation paths | M | OD-01 | M | MF-3 |
| R-050 | Trial wording « tous les modules » and « sans carte bancaire » contradicts the billing policy | 10, 6 | MAT-11 | P2 | open (wording); hypothesis to verify (PROD policy) | `10` §3; [DB] DEV `trial_requires_payment_method = true`; `RegisterCompanyUseCase.php:198-202` | Prospect surprised at checkout | — | L | — | S | MF-3 |
| R-051 | Help centre factual errors: reminder defaults (60/30/7 and 30/15/7 versus 30/7), vehicle documents, ATP and lettres de voiture, subcontractors, document import | 10 | MAT-12; MAT-20; MAT-22 | P2 | open | `10` §3; `help-center-public.php:56, 85, 119, 128, 175-176`; company help part1 l.438-469, part2 l.111-113 | Users follow wrong instructions | — | L | R-052 | S | MF-3 (phase B) |
| R-052 | Help-centre seed edits never reach an existing database | 10 | MAT-13 | P2 | open | `10` §3; `HelpCenterSeeder.php:24-28` returns as soon as one group exists; [DB] 95 articles with old text | Corrections silently not published | Content has no versioned migration path | L | — | S | MF-3 |
| R-053 | « Contacter les ventes » shows « Demande envoyée ! » but only opens a `mailto:` | 10, 6 | MAT-15; `10` #28 | P2 | open | `10` §3; `company/modules/index.vue:135-142`; `fr.json:5155` | User believes a request was sent | No sales flow | L | OD-05 | S | MF-3 |
| R-054 | « IA intégrée » presented as standard; depends on a configured AI driver (default `null`) | 10 | MAT-17 | P2 | open | `10` §3; `config/ai.php:15` | Expectation not met when no driver is set | — | L | — | S | MF-3 (phase B) |
| R-055 | Infrastructure claims in the security help (servers in France, backups, < 4 h restoration, status page) not verifiable | 10 | MAT-18 | P2 | hypothesis to verify | `10` §3; `help-center-public.php:414, 456-458, 465`; no status page in code | Possible untrue claims | — | L | OD-16 | S | MF-3 (phase B) |
| R-056 | No company help article on HR, planning, time, leave, payroll, DSN or DPAE; the employee help has 5 short articles | 10 | MAT-21 | P2 | open | `10` §3; `help-center-company.php:3-5` | Main sold features undocumented | Documentation debt | L | After MF-6 to MF-8 (stable UI) | L | MF-3 (phase B) |
| R-057 | Platform company « Facturation » tab, wallet and payment methods readable with `view_companies` only; 13 of 16 billing tabs and all messaging tabs share one permission | 9, 3 | H5.2 annex H5.3a; `02` §3.4 (billing tabs) | P2 | owner decision | H5.3a; `routes/platform.php` (group `view_companies`); `companies/[id]/[[tab]].vue` `TAB_PERMISSION.billing` | Custom read-only operator roles see financial data | Coarse permission gates (Platform roles themselves untouched) | M (support journeys) | OD-17 | M | MF-6 (NAV-E) |
| R-058 | Platform 360 flags active modules « En service sans souscription » | 6, 7 | J-18; H5.2 case #1 | P2 | hypothesis to verify | `08c` J-18; H5.2 case #1 (DEV seeders, ADR-734 « preserve ») | Operators cannot tell noise from a billing gap | — | L | OD-02 | S | MF-3 |
| R-059 | Self-service profile shows HR-owned fields as editable inputs; raw validation messages | 7, 8 | J-06; UX-19 (account part); `06` row 50 | P2 | open | `08c` J-06; `09` UX-19: 25 of 31 fields carry « à demander à votre entreprise » yet look editable | Employee edits fields that the server refuses | No read-only rendering of owned-by-company fields | M | R-017 | M | MF-2 |
| R-060 | Leave form offered with no contract or no balance; administrator wording shown to the employee; « Solde insuffisant » before any date; internal caveat « mode légal de décompte reste à valider » | 7, 10 | J-03 (interface part); J-07; MAT-23 | P2 | open (refusals legitimate per `08d`) | `08c` J-03, J-07; `08d` J-03; `10` MAT-23 | Employee fills a form that cannot succeed | Form state not derived from eligibility | L | OD-18, OD-19 | S | MF-2 |
| R-061 | « 1 demande vous attend dans votre espace » is not a link; « Mon espace » only in the avatar menu for managers | 7, 4 | J-04 (corrected); N-15; `06` row 49 | P2 | open | `08d` J-04 (correction of `08c`); `NavBuilder.php:104-117` | Pending request hard to find | — | L | — | S | MF-2 |
| R-062 | « Demander un congé » shortcut does not open the form | 7 | J-05 | P2 | open (cause = hypothesis) | `08c` J-05; `MyWork.vue:78-80` | Second click needed | Mount-order condition | L | — | S | MF-2 |
| R-063 | Account identity and HR record diverge, so the name is asked twice and the greeting shows the company name | 7, 5, 3 | J-08; F-U04; `02` §4.12 | P2 | open | `08c` J-08 (`users.first_name` NULL, `workforce_employees` holds the name) | « Bonjour, Leezr Logistics »; name asked again | Two identity sources | M | — | M | MF-2 |
| R-064 | « Voir mon planning » goes through a redirect (`/company/workforce/me` → `my-space/today`) | 7 | J-10 | P2 | open | `08c` J-10 | Unexpected jump | Legacy address in a live link | L | — | S | MF-2 |
| R-065 | Document upload needs three actions; the empty state refers to a label that does not exist | 7, 8 | J-19 | P2 | open | `08c` J-19 | Friction on the most frequent employee action | — | L | — | S | MF-2 |
| R-066 | Contract register has no create action; creating a contract takes 5 screens and 8 clicks | 7, 4 | J-11; N-16; `06` row 21 | P2 | open | `08c` J-11; `/company/people/employee-1875/contracts` silently shows the overview | Main HR action hard to reach | — | L | — | S | MF-6 (NAV-D) |
| R-067 | Add-person flow: role not preselected (« Accès de base proposé » but empty), « Propriétaire » offered, submit disabled without explanation | 7, 2, 8 | J-12; UX-19 (drawer part); `05` C2 (default access) | P2 | open | `08c` J-12; `_PersonAddDrawer.vue:51`; `CompanyRole.php:109-125` | Friction and risk of granting the wrong access | Default access rule excludes the Driver preset | M | R-025 | S | MF-5 |
| R-068 | Payroll period shows « Calculé », « 0 salarié », « 51 manquants » and « À recalculer » at once | 7, 8 | J-14 | P2 | open | `08c` J-14; capture `C7-payroll-owner-desktop-02-period.jpg` | Payroll status unreadable | Status derivation | M | — | M | MF-8 |
| R-069 | The same counts differ between screens (members 22 / 59 / 23; invoices 9 / 0) | 7, 8 | J-16 | P2 | open | `08c` J-16 | Distrust of the figures | No shared definition of « member » | M | R-074 | M | MF-8 |
| R-070 | Company billing: a status inserted where a date belongs; stale period dates | 7, 8 | J-17 | P2 | open (wording); hypothesis to verify (dates = clone state) | `08c` J-17 | Billing sentence unreadable | Sentence template | L | — | S | MF-8 |
| R-071 | Five Company settings are tabs hidden inside operational pages, offered only from Réglages | 4, 5 | N-01; F-C25; `02` §4.6; `06` rows 22, 23, 28, 31 | P2 | open | `06` N-01; `leave/[[tab]].vue:702` | Absence types invisible from the Absences page | Entry depends on a query string | L | — | S | MF-6 (NAV-D) |
| R-072 | Planning library is a 14-line wrapper presented as a setting; page guard `planning_view` versus nav `planning_manage` | 4, 3 | N-02; `02` §3.4 (CO-WF-PLANNING-LIBRARY); `06` row 30 | P2 | open | `06` N-02; `WorkforcePlanningModule.php:36` | Configuration mode shown as a separate page | Guard mismatch | L | — | S | MF-6 (NAV-D) |
| R-073 | Hub label « Sites, services & postes » does not match the tabs (Départements, Postes, Lieux, Établissements); tab key `roles` holds positions | 4 | N-05; `06` row 37 | P2 | open | `06` N-05; `fr.json:207, 10753-10754` | Search finds the entry, then other words | — | L | — | S | MF-6 (NAV-A) |
| R-074 | No shared glossary: one concept has several names (Personne, Collaborateur, Employé, Salarié, Membre; Métier, Domaine d'activité, Profil sectoriel; Réglages, Paramètres, Préférences), and one name covers several entries (Parrainage, Discipline) | 8, 4 | UX-09; N-06; N-07; N-20; `06` rows 7, 15, 16, 52 | P2 | open | `09` UX-09 table; `06` N-06, N-07, N-20 | Users cannot tell whether two words mean one thing | No glossary layer | L | OD-11 | M | MF-6 (NAV-A), MF-8 |
| R-075 | Hub section « Organisation & RH » mixes six kinds of entries; time rules have no entry of their own | 4, 5 | N-09; `06` row 38 | P2 | open | `06` N-09; `settings/[tab].vue:280-341` | Settings grouped by module, not by question | — | L | R-028 | S | MF-6 (NAV-A) |
| R-076 | Hidden automations and integrations pages still work by direct URL and expose raw routes, request ids and secrets | 4, 5, 9, 3 | N-12; F-C18; `02` §3.1 (CO-WORKFLOWS, CO-WORKFLOW, CO-INTEGRATIONS); `06` row 48 | P2 | owner decision (guard-level hiding) | `06` N-12; `routes/company.php:656-665`; `integrations/index.vue:289, 447-454` | A « not offered » feature reachable through an old link | Hidden in menus only (DP-16) | L | OD-20 | S | MF-6 (NAV-F) |
| R-077 | « Configurer » shown on 7 modules with nothing to configure | 4, 5, 7, 8 | J-15; N-17; F-C17; UX-25 (part); `06` row 45 | P2 | open | `08c` J-15; `modules/index.vue:961-968`; `modules/[key].vue:237-247` | Dead end | — | L | — | S | MF-6 (NAV-D) |
| R-078 | Platform notifications in four places; e-mail orchestration rules are dead | 4, 5, 3 | N-18; F-P08; `02` §4.7; `06` rows 4, 16 | P2 | open (orchestration dead = hypothesis) | `06` N-18; `NotificationDispatcher.php:51, 95`; `EmailOrchestrator` uncalled | Operators look in the wrong place | Dead engine | L | — | S | MF-6 (NAV-E) |
| R-079 | Platform presets reached from three places; the presets tab links `presets.view` operators to a 403 | 4, 3, 9 | N-19; A-03; `02` §3.4, §4.8; `06` row 11 | P2 | open | `08b` A-03; `_CatalogPresets.vue:177-182`; `organization-presets/index.vue:9` | Same object, three entries, one broken for a profile | Guard mismatch | L | — | S | MF-6 (NAV-E) |
| R-080 | Platform feature flags gated by the theme permission and with no runtime reader | 4, 5, 9, 3 | N-21; F-P03; `02` §3.4; `06` row 14 | P2 | open | `07` F-P03; `settings/[tab].vue:44` | A designer can switch product features (that do nothing) | Permission reuse | L | — | S | MF-6 (NAV-E) |
| R-081 | The role `field_config` overlay is still applied under position authority and can hide a field a position requires | 2, 5 | `05` C14 gap, C16, D2 (engine part) | P2 | open | `05` §2 C14; `FieldResolverService.php:104-111, 159-185`; `FieldObligationSources.php:21-22` | Results contradict the chosen authority | Legacy overlay not gated by authority | M | R-026 | S | MF-5 |
| R-082 | Requirements of complementary functions are listed but not enforced | 2 | `05` C11, C17 (gap) | P2 | open | `05` §2 C11; `EffectiveRequirementResolver.php:88-89, 118-129`; `FunctionActivity.php:171-176` | A temporary driver function does not make the licence required | Resolver reads the main position only | M | Adoption rule I4 (`05` §6.1) | M | MF-5 |
| R-083 | The activity (e.g. driving) is declared in three places (role tags, position, person) | 2 | `05` D4 | P2 | open | `05` §3; `FunctionActivity.php:18-29, 57-78` | Three answers to « does this person drive » | — | M | R-021 | M | MF-5 |
| R-084 | A role's permissions are edited on four screens; the theme-visibility panel is unreachable | 2, 5 | `05` D7; F-C16 | P2 | open (F-C16 = hypothesis) | `05` §3; `routes/company.php:77-79, 277-281, 578`; `settingsPanelRegistry.js:10-12` | Users do not know where access is set | One engine, four UIs | L | — | M | MF-5 |
| R-085 | Two « manager » notions; only the person's manager drives the perimeter, the department manager suggests otherwise | 2 | `05` D9, C5 | P2 | open | `05` §3; `WorkforceAccess.php:208-221`; `Department.php:44-47` | Department managers expect rights they do not have | — | L | OD-21 | S | MF-5 |
| R-086 | Document requests « by role » target access roles, while position requirements use another action | 2 | `05` D10, C19 | P2 | open | `05` §3; `DocumentRequestController.php:81-90` | The same campaign is addressable two ways | — | L | R-026 | S | MF-5 |
| R-087 | « Administrator » means four things; the Dispatcher preset counts as administrative for the last-admin protection | 2, 9 | `05` D11, §4 (company admins), §7.7 | P2 | owner decision | `05` §3; `JobdomainRegistry.php:224`; `MembershipSecurityPolicy.php:211-239` | A dispatcher may be counted as the last admin | Overloaded flag | M | OD-22 | S | MF-5 |
| R-088 | No temporary or dated access; replacements are manual and must be remembered | 2, 9 | `05` §4 (temporary replacement), §5.3, §7.3 | P2 | owner decision | `05` §4 (grep finds no delegation mechanism) | Stand-in access stays after the replacement | Engine change in `hasCompanyPermission` | H | OD-23 | L | MF-5 (later phase) |
| R-089 | Access stays stale after a change of function; nothing signals the mismatch | 2 | `05` §4 (change of function), §5.4 | P2 | open | `05` §4; `JobRoleQualityReportCommand.php:13-19` (offline only) | Promoted or demoted people keep old access | — | L | R-025 | M | MF-5 |
| R-090 | Suspension may not revoke open sessions or tokens | 2, 9 | `05` §4 (immediate revocation), §7.10 | P2 | hypothesis to verify; owner decision | `05` §4: `AccountSecurity::revokeSessions` exists, no call from suspend seen; company requests are refused anyway | Residual session after suspension | — | M | OD-24 | S | MF-5 |
| R-091 | No « access-only » role: an external accountant gets a job-named role | 2 | `05` §4 (user without contract), §6.3 M4 | P2 | open | `05` §4 | Confusing role names for non-employees | — | L | OD-12 | S | MF-5 |
| R-092 | C5: act presets keyed by JobDomain slug inside Workforce; 2 of 3 keys are not real JobDomains | 1 | U-01 | P2 | open | `04` §2; `ActPresets.php:11-15`; `ActController.php:39` | Presets appear or not depending on a slug | Sector names in Workforce | L | — | S | MF-4 |
| R-093 | Road-crew derogating regime hard-wired in the universal planning engine | 1 | U-05 | P2 | open | `04` §2; `PlanningComplianceEngine.php:59-64, 152-165, 349` | None today | Concept tied to transport | M | R-019 | M | MF-4 |
| R-094 | Driving and dispatch fields live in the Core catalogue, justified by preview modules with no code | 1, 10 | U-09; MAT-24 | P2 | open | `04` §2; `FieldDefinitionCatalog.php:372-431` | Offered in every company's catalogue | — | L | — | S | MF-4 |
| R-095 | `hire_date` and `employee_status` mandatory only for logistics | 1 | U-10 | P2 | open | `04` §2; `FieldDefinitionCatalog.php:297, 307` | Universal HR fields optional elsewhere | Reverse contamination | M | R-022 | S | MF-4 |
| R-096 | `transport_license` not marked sectoral, so offered to every company | 1 | U-11 | P2 | open | `04` §2; `DocumentTypeCatalog.php:170-176`; `SectorDocuments.php:28-31` | A salon sees « Transport License » | — | L | — | S | MF-4 |
| R-097 | Shipment model in `App\Core\Models`; Core `Company` has a `shipments()` relation | 1 | U-13 | P2 | open | `04` §2; `Company.php:131-134` | None at runtime | Core compiles against a sector model | M | — | M | MF-4 |
| R-098 | Generic dashboard, workspace engine and employee home know logistics widget keys and cards | 1 | U-15; U-14; U-16 | P2 | open | `04` §2; `dashboard.store.js:87-130`; `workspaceSituation.js:9-59`; `PersonalHome.vue:39-131` | None visible | Each new trade needs generic UI edits | M | — | M | MF-4 |
| R-099 | Core depends on the Workforce option module (8 files) | 1 | D-01; U-27 | P2 | open | `04` §3 | Blocks a « Core without Workforce » company | Layering inversion | M | — | M | MF-4 |
| R-100 | Workforce depends on Platform-admin modules (`RuleLegalReviewService`, `RuleAutoValidator`, `JobdomainFunctions`) | 1 | D-04 | P2 | open | `04` §3 | None | Core service placed in `Modules/Platform` | M | — | M | MF-4 |
| R-101 | Market rule « under review »: `applicable()` does not filter, consumers mostly do; one edge reads `weekly_hours_legal` unchecked | 5 | F-M01 (reclassified P1 → P2 by the CC1 verification) | P2 | open | `07` « Verification by CC1 »; `TimeCountingEngine.php:177` (versus the guard at l.161) | Tranche boundaries could shift on an unreviewed value | Missing `validated` guard on one read | L | — | S | MF-7 |
| R-102 | The legacy timesheet does not flag complementary hours of part-time staff | 5 | F-C03b (P0 candidate, not confirmed, reclassified P2 by the CC1 verification) | P2 | open | `07` « Verification by CC1 »; `GenerateTimesheetUseCase.php:104-117`; `TimeCountingEngine.php:169-192` (`c4` engine, default `legacy`) | Complementary hours not raised for review on the legacy path | Covered once `c4` becomes the default | L | Validated rules (OD-09) | S | MF-7 |
| R-103 | Week start edited in two tabs and in the assistant with different choices; three week definitions | 5 | F-C01; UX-21 (Sunday week, hypothesis) | P2 | open | `07` F-C01; `[tab].vue:250-266`; `ShiftRuleValidator.php:137-141` | Saved value can disappear from the other selector | Three definitions of a week | M | — | S | MF-7 |
| R-104 | Two keys for the daily overtime threshold, no bound | 5 | F-C05 | P2 | open | `07` §6; `GenerateTimesheetUseCase.php:120-124` | — | Legacy key | L | — | S | MF-7 |
| R-105 | About 12 settings with no consumer; `max_balance` editable on system types returns 422 | 5 | F-C08; F-C29 | P2 | open | `07` §6 (each line cites the store) | Users change settings that do nothing | Dead config | L | — | S | MF-7 |
| R-106 | « c4 / legacy » counting engine switch exposed to companies | 5 | F-C09 | P2 | open | `07` §6; `_CountingMethodSection.vue:101-115`; `CountingSwitch.php:25` | Owner faces an engine migration choice | — | M | OD-09 | S | MF-7 |
| R-107 | Orphan APIs (legal structure, JobDomain change, billing day, role `doc_config`, disclosures, field-definition delete) | 5, 9 | F-C11 | P2 | open | `07` §6; `routes/company.php:201, 233, 251, 346-347` | A JobDomain change must stay impossible (one JobDomain per company) | Live write routes without UI | M | — | S | MF-7 |
| R-108 | HR « Contrats » tab holds no setting of its own; « Général » tab repeats the sibling tabs as cards | 5, 8 | F-C12; UX-18; `06` row 41 | P2 | open | `07` F-C12; `_ContractSettingsSection.vue:30-36, 198-207`; `09` UX-18 | Extra screens with nothing to set | — | L | — | S | MF-7 |
| R-109 | Site-zone geolocation cannot be configured from the UI | 5 | F-C13 | P2 | open | `07` §6; `planning/index.vue:2852, 2857`; `TimeClockGate.php:95` | Geofenced clock-in unusable | — | L | — | M | MF-7 |
| R-110 | Missing smart defaults and UI/backend default mismatches (pause 0, work days per week null, max consecutive days null, correction delay in two places, AI auto-reject default) | 5 | F-C14; F-C15; F-C21; F-C23; F-C24 | P2 | open | `07` §6 | Owners must enter what the system knows | Defaults in several places | M | — | M | MF-7 |
| R-111 | Presence tolerances fall back to a hidden layer with no UI | 5 | F-C22 | P2 | open | `07` §6; `PresenceRules.php:63-75` | Invisible behaviour | — | L | — | S | MF-7 |
| R-112 | Dead or lossy Platform settings: `world` settings, `billing.policies` keys, AI timeout and routing, FX rates; e-mail identity save dropped; `/billing/config` write wipes policies | 5 | F-P04; F-P05; F-P06; F-P07 | P2 | open (F-P05 part, F-P07 = hypothesis) | `07` §6; `BillingConfigCrudService.php:17-31`; `EmailSettingsController.php:173` | Operators change settings that do nothing or vanish | Latent data loss on one route | M | — | S | MF-7 |
| R-113 | `compatible_jobdomains_override` written by two screens | 5 | F-J02 | P2 | open | `07` §6; `routes/platform.php:251, 756` | Last writer wins | — | L | — | S | MF-7 |
| R-114 | `recovery_window_days` freely editable per Market | 5 | F-M05 | P2 | open | `07` §6; `ContractClosureService.php:28` | Legal window changeable without reference | — | L | OD-13 | S | MF-7 |
| R-115 | No stored user language: UI from a cookie, e-mails from the Market locale | 5 | F-U01 | P2 | open | `07` §6; `initCore.js:9-23`; `User.php:181` | Mixed languages | — | L | — | S | MF-7 |
| R-116 | Dark mode is gated by a company permission (`theme.manage`); employees get a 403 toast | 8, 5, 9 | UX-15; F-U02 | P2 | owner decision (permission gate) | `09` UX-15; `routes/company.php:70-72`; `ThemeModule.php:24-44` | A personal accessibility preference depends on an admin | Preference mixed with RBAC | L | OD-25 | S | MF-8 |
| R-117 | Homes and dashboards repeat counts (21 cards on the owner home, MRR twice on Platform) | 8 | UX-08 | P2 | open | `09` UX-08 | Overload, holes in the grid | Each provider adds its block | M | — | M | MF-8 |
| R-118 | Two confirm-dialog systems; the legacy one says « Action confirmée » before the server answers | 8 | UX-10 | P2 | open | `09` UX-10; `ConfirmDialog.vue:44, 50`; `useConfirm.js` (15 files) | False confirmation of destructive actions | Two generations | M | — | M | MF-8 |
| R-119 | Page headers inconsistent: `AppPageHeader` on 52 of 129 pages, missing `h1` | 8 | UX-11 | P2 | open | `09` UX-11 | Navigation by heading broken | — | L | — | M | MF-8 |
| R-120 | List pages stack four summary layers before row 1; 58 of 58 rows show a red action | 8 | UX-12 | P2 | open | `09` UX-12 (CO-PEOPLE) | Alarm fatigue; list below the fold | — | L | — | M | MF-8 |
| R-121 | Empty states mislead: default filter and team scope not stated | 8 | UX-13 | P2 | open | `09` UX-13 | « Aucune demande » next to « 6 Approuvées » | Server scope not returned to UI | M | — | M | MF-8 |
| R-122 | Nested tab bars (3 levels on the Platform catalogue; 8 tabs overflowing on the company 360) | 8, 4 | UX-17 | P2 | open | `09` UX-17 | Wrong card title; clipped tabs | — | L | — | M | MF-8 |
| R-123 | Weak or missing focus indicator (10 of 12 sidebar links) | 8 | UX-20 | P2 | open | `09` UX-20 | Keyboard users lose their place | Token | L | — | S | MF-8 |
| R-124 | Planning shows contradictory metrics (0 alerts, 68 to cover, « Aucune infraction ») and 368 buttons | 8 | UX-21 | P2 | open | `09` UX-21 | Unclear planning state | — | M | — | M | MF-8 |
| R-125 | Platform company 360 repeats the same status three times; billing tab has 14 cards | 8 | UX-22 | P2 | open | `09` UX-22 | Density | — | L | — | M | MF-8 |

### 1.4 P3

| id | title | axes | source ids | prio | status | evidence | impact U | impact T | risk | deps | effort | lot |
|---|---|---|---|---|---|---|---|---|---|---|---|---|
| R-126 | Preview modules are entitled (`source = addon`); only the activation engine applies the commercial status | 6 | CM-06 | P3 | open | `03` §4; `ModuleCommercialPolicy.php:17-18` | None (no code ships) | Defence in depth | L | — | S | MF-3 |
| R-127 | No sector module for trades other than logistics | 6, 1 | CM-11 | P3 | open (expected, ADR-818) | `03` §4 | — | — | — | R-023 | L | — (after MF-4) |
| R-128 | Audit and dashboard export claimed in copy and help; not built | 10 | MAT-19; `10` #11 | P3 | open | `10` §3; `routes/company.php:599-601` | Missing promised export | Dormant copy | L | — | S | MF-3 (phase B) |
| R-129 | Test dataset #6 writes subscriptions without activation | 6 | H5.2 case #6 | P3 | owner decision | H5.2 case #6 (`BillingRecetteSeeder`) | None (fictitious) | Misleading recipe data | L | OD-04 | S | MF-1 |
| R-130 | Company profile is a tabbed shell with one tab | 4 | N-03; `06` row 35 | P3 | open | `06` N-03 | — | — | L | — | S | MF-6 (NAV-F) |
| R-131 | Dead navigation config: spaces `decide` and `modules`, ten historical groups, two « Personnes » manifest items on one route | 4 | N-11; N-07 (Personnes part); `02` §1.3; `06` rows 18, 19, 34, 53 | P3 | open | `06` N-11; `NavGroupRegistry.php:38-53, 69-79` | None | Misleading comments contradict DP-1 / ADR-914 A | L | — | S | MF-6 (NAV-F) |
| R-132 | Orphan consolidated-preview pages (Company and Platform) | 4, 3 | N-13; `02` §3.1; `06` row 9 | P3 | open | `02` §3.1 (0 references) | Reachable by typed URL only | — | L | — | S | MF-6 (NAV-F) |
| R-133 | Data extractions in three places, data recovery in two, audit and activity in four | 4, 3 | N-22; N-23; `02` §4.3, §4.9; `06` row 2 | P3 | open | `06` N-22, N-23 | Acceptable per scope if labelled | — | L | — | S | MF-6 (NAV-E) |
| R-134 | Historic `/company/members/{id}` address gives a 403 to profiles the person file accepts | 9, 3 | A-01; `02` §3.4 (CO-MEMBER-REDIRECT) | P3 | open | `08b` A-01 (browser); `company/members/[id].vue:2`; the `02` estimate of « ~17 backend links » was **not confirmed** (0 found) | Old bookmarks only | Guard mismatch | L | — | S | MF-6 (NAV-F) |
| R-135 | Platform referentials redirect sends markets-only operators to a 403 | 9, 3 | A-02; `02` §3.4 (PL-REFERENTIALS-REDIRECT) | P3 | open (latent) | `08b` A-02; `platform/workforce/referentials/index.vue:5-16` | No such operator today | Guard mismatch | L | — | S | MF-6 (NAV-F) |
| R-136 | Stale manifest `routeNames` pointing to redirect stubs; about 60 nav i18n keys for 47 items | 3 | `02` §3.1 | P3 | open | `02` §3.1; `additional-routes.js:76-81` | None | Dead config | L | — | S | MF-6 (NAV-F) |
| R-137 | 3 partials imported nowhere; live code under retired page paths; cross-scope partial imports | 3 | `02` §3.2; `02` §4.14 | P3 | open | `02` §3.2 | None | Maintenance trap | L | — | S | MF-6 (NAV-F) |
| R-138 | Design-lab support components may still be compiled into production | 3 | `02` §3.3 | P3 | hypothesis to verify | `02` §3.3 (`components/design-lab/*`) | None | Bundle size | L | — | S | MF-1 |
| R-139 | Audience confirm and unsubscribe pages: no URL builder found | 3 | `02` §3.1 (PU-AUDIENCE-*) | P3 | hypothesis to verify | `02` §3.1; `MaintenanceMode.php:21-22` | Possibly unreachable pages | — | L | — | S | MF-1 |
| R-140 | Inventory « incomplete » signals not detailed elsewhere: payroll periods UI-only masking, discipline cases (D5a only), PU-404 alias | 3 | `02` summary of signals (INCOMPLETE?) | P3 | hypothesis to verify | `02` §4 summary | Unknown | — | L | — | S | MF-1 |
| R-141 | Accepted overlaps kept as they are (CONSERVER in `06`): one person reachable at three addresses, people across tenants, two Live Cockpit items, signup and Platform creation sharing partials | 3, 4 | `02` §4.2, §4.11, §4.13, §4.14; `06` rows 5, 6 | P3 | open (no action beyond labelling) | `02` §4; `06` §4 | — | — | L | — | — | — |
| R-142 | Two APIs and two use cases for one access lifecycle | 2 | `05` D6, C1 | P3 | open | `05` §3; `routes/company.php:298-338, 1066-1072` | None | Duplicate code path | M | — | M | MF-5 |
| R-143 | Classification in three places; pay reference stored on the position | 2 | `05` D8, C12, C13, §7.8 | P3 | owner decision | `05` §3; `JobRole.php:19-23` | Confusion; only the contract is authoritative | — | L | OD-26 | S | MF-5 |
| R-144 | Ownership stored in two places (membership flag and `owner` role) | 2 | `05` C6 | P3 | open | `05` §2 C6 | None (bypass uses the flag) | — | L | — | S | MF-5 |
| R-145 | Position deletion not checked against complementary functions or shifts | 2 | `05` C8 [H] | P3 | hypothesis to verify | `05` §2 C8 | Possible FK error | — | L | — | S | MF-5 |
| R-146 | Perimeter is one level (direct reports); departments and establishments are not perimeters | 2 | `05` C5, §7.4 | P3 | owner decision | `05` §2 C5 | Large teams need « view all » | RBAC change (out of scope) | H | OD-21 | L | — |
| R-147 | The « RH (sans paie) » preset cannot add a person | 2, 7 | J-22 | P3 | hypothesis to verify (fixture choice) | `08c` J-22 | HR profile narrower than expected | — | L | — | S | MF-5 |
| R-148 | Core dimension catalogue and convention extraction patterns are transport-shaped | 1 | U-04; U-06 | P3 | open | `04` §2; `ConventionPopulation.php:22-24`; `ArticleContext.php:57-63` | None today | Vocabulary | L | R-019 | S | MF-4 |
| R-149 | `medical_certificate` tagged DRIVING although the occupational-health notice is universal | 1 | U-12 | P3 | owner decision (product) | `04` §2; `DocumentTypeCatalog.php:39-48` | Scoped to drivers | — | L | OD-27 | S | MF-4 |
| R-150 | Logistics hooks registered globally (provider, central routes, Core personal permissions) | 1 | U-17; U-18 | P3 | open | `04` §2; `AppServiceProvider.php:97-98`; `CompanyRole.php:121-125` | None | New sectors need Core edits | L | — | S | MF-4 |
| R-151 | Dead JobDomain config: `landing_route`, `nav_profile`, `terminology` | 1 | U-19; U-20 | P3 | open | `04` §2 | Misleading extension points | — | L | — | S | MF-4 |
| R-152 | Transport examples in core module copy and generic hints | 1, 8 | U-21; U-22 | P3 | open | `04` §2; `fr.json:500, 5177-5227, 16128` | A salon owner reads driver examples | — | L | — | S | MF-4 |
| R-153 | Slug comparisons inside the JobDomain registry engine | 1 | U-25 | P3 | open | `04` §2; `JobdomainRegistry.php:429, 441` | None | A second code JobDomain needs engine edits | L | — | S | MF-4 |
| R-154 | Core depends on the Dashboard module; Core billing split across two namespaces | 1 | D-02; D-03 | P3 | open | `04` §3 | None | Layering | L | — | M | MF-4 |
| R-155 | Shipments uses Workforce code but declares `requires: []` | 1, 6 | D-06; `03` §5.5 | P3 | open | `04` §3; `ShipmentsSetupReadiness.php:10` | None today | Undeclared dependency | L | — | S | MF-4 |
| R-156 | Non-transport conventions (HCR, coiffure, retail, Syntec) have no rules | 1, 5 | `04` §4 | P3 | owner decision (legal data job) | `04` §4 [DB]: 143 rules for IDCC 16 only | Other trades get no convention automation | No regulatory value may be invented | — | OD-09 | L | — (legal) |
| R-157 | Minor Platform settings: languages edited twice, shared session settings, maintenance switch without confirmation, credentials as UI settings, Market overlays API-only, rule values typed as raw JSON | 5 | F-P09; F-P10; F-P11; F-J03; F-J04 | P3 | open | `07` §6 P3 | Operator friction | — | L | — | M | MF-7 |
| R-158 | No company logo setting | 5 | F-C21b | P3 | open | `07` §6 | Documents and invoices use Platform branding | — | L | — | S | MF-7 |
| R-159 | Legal form held in two places; legacy company columns still read | 5 | F-C26 | P3 | open | `07` §6; `EstablishmentService.php:65-67` | — | Two sources | M | R-022 | S | MF-7 |
| R-160 | Referral link validity and retention days exposed; three timezone levels | 5 | F-C27; F-C28 | P3 | open | `07` §6 | — | — | L | — | S | MF-7 |
| R-161 | Saving shows two identical toasts, worded « Préférence » for a company setting | 8 | UX-14 | P3 | open | `09` UX-14 | — | — | L | — | S | MF-8 |
| R-162 | Navbar: tooltips have no accessible name; on mobile every widget is labelled « Thème » | 8 | UX-16 | P3 | open | `09` UX-16; `NavbarGlobalWidgets.vue` | — | — | L | — | S | MF-8 |
| R-163 | Full-screen spinner on route change; skeletons used in 108 files with no common pattern | 8 | UX-23 | P3 | open | `09` UX-23 | — | — | L | — | M | MF-8 |
| R-164 | Module cards carry three actions; « Contacter les ventes » twice | 8 | UX-25 (« Configurer » part in R-077) | P3 | open | `09` UX-25 | — | — | L | — | S | MF-8 |
| R-165 | Absence detection inactive on the clone (scheduled tasks off), so « justify an absence » could not be tested | 7 | J-21 | P3 | hypothesis to verify (clone artefact) | `08c` J-21, §4 (E5) | — | Recipe environment | L | — | S | MF-1 |
| R-166 | HTTP 429 right after login in recipe runs | 7 | J-23 | P3 | open (explained: frozen clock freezes throttle expiry, `08d` note) | `08c` J-23; `08d` « Recipe environment note » | — | Recipe environment | L | — | S | MF-1 |
| R-167 | Platform company search returns look-alike recipe companies | 7 | J-24 | P3 | open (clone data) | `08c` J-24 | — | — | L | — | S | MF-1 |
| R-168 | Support-only and finance-reader operators cannot open the company 360 | 7, 9 | J-25 | P3 | hypothesis to verify (0 tickets on the clone) | `08c` J-25 | A support agent may not see the company behind a ticket | Platform roles stay untouched | — | — | — | — (owner) |
| R-169 | One undecryptable stored credential turns the whole Platform payment-modules and AI-providers pages into a 500 | 8, 9 | SW-01 | P3 | open | `13` §3; `PaymentModuleController::index`, `PlatformAiController::providers` (DecryptException « MAC is invalid ») | After an APP_KEY rotation or a restored backup, the operator loses the whole page instead of the one affected entry | Decrypt per entry and flag the broken one | low | — | S | MF-7 |
| R-170 | The position « Reprise » tab is hidden for users without configure rights, but its direct URL still calls the API and gets a 403 | 9 | SW-02 | P3 | open | `13` §3; `positions/[id]/[[tab]].vue:34,180` | Not reachable from the UI; a pasted link shows a refused call | Guard the tab fetch with `canConfigure` | low | — | S | MF-6 |
| R-171 | Old `/platform/modules/{tab}` addresses redirect to the catalogue after a 404 API call | 4 | SW-03 | P3 | open | `13` §3; routes of PL-MODULE-* in `02` | Stale bookmarks land on the catalogue silently | Remove the stale aliases or redirect without the call | low | — | S | MF-6 |

---

## 2. Owner decisions (consolidated)

These are decisions only the owner can take: pricing, regulatory and legal validation, access semantics. Product
arbitrations that ChatGPT may settle are marked « product (ChatGPT) ». Each recommendation comes from the cited source,
or is marked « synthesis » when it is this document's proposal.

| id | question | options | recommendation | blocks | source |
|---|---|---|---|---|---|
| OD-01 | Which reading of the ADR-821 « historical right »? | 1 acquired advantage; 2 temporary compatibility (date); 3 resolution anomaly | Display follows the subscription first: « Souscrit » whenever an active subscription exists (`03` §5.3). This matches reading 3 for new activations. Never remove an existing right automatically (H5.2) | R-006, R-049, R-008 | H5.2 question 1; `03` CM-03; `08a` |
| OD-02 | Per-employee prices are shown but never billed: what now? | (a) build seat billing; (b) flat price; (c) present as included | ChatGPT recommends (a) if seat pricing is the intended offer. Until then, display « gratuit pendant le lancement » or unlist (`03` §5.2) | R-005, R-045, R-008, R-058 | H5.2 question 1bis; `03` CM-01 |
| OD-03 | Open invoices of case #5 type in PROD, if any | maintain; cancel; credit note | Run the read-only PROD query in H5.2 first; no retroactive action | R-006 | H5.2 question 2 |
| OD-04 | Recipe dataset #6 (subscriptions without activation) | leave; fix the seeder | Fix the seeder so it activates what it bills (synthesis) | R-129 | H5.2 question 3 |
| OD-05 | Commercial status of referral, incidents and discipline | price; include in a plan or JobDomain; `beta` / `internal` | Give each an explicit status so that « available » means buyable (`03` §5.4); no price invented | R-007, R-053 | `03` CM-04; M-D status §2.5 |
| OD-06 | Electronic signature provider | choose and contract a provider; or say « prestataire à configurer » | Wording now; provider when contracted (`10` MAT-06) | R-011 | `10` MAT-06 |
| OD-07 | Data deletion and retention policy | define a policy (deletion engine to build); keep « aucune suppression » and say so | Owner policy first; the help text is already neutral since `01da74f4` | R-015 | M-D status (GDPR row) |
| OD-08 | Terms and privacy texts at signup | owner texts | Needed before any sale | R-014 | M-D status §2.5 |
| OD-09 | Designate a legal reviewer | designate (internal or counsel) | The largest single blocker: 0/11 limits, 0/22 payroll references, 0/143 IDCC 16 rules | R-016, R-102, R-106, R-156 | M-D status §2.1 |
| OD-10 | External prerequisites: ClamAV, PROD authorisation, Net-Entreprises, Urssaf (DPAE API), tachograph source, payroll partners | per item | Carried over from M-D; not part of M-F | R-016 | M-D status §2.2-2.4 |
| OD-11 | Vocabulary of the unified company object | « Rôle », « Poste » or « Fonction », with access shown as « Accès » | Synthesis: « Rôle » (the owner's own word and the `05` §5 target), with « Accès » inside it and « Poste » kept for the contract. Until decided, « Rôle » = access only (`06` §3) | R-024, R-025, R-074, NAV-A | `05` §7.1; `06` N-04 |
| OD-12 | Link cardinality position → access profile | N:1; several per position | Synthesis: N:1, plus « access-only » roles; several responsibilities via dated grants later (OD-23) | R-025, R-091 | `05` §7.2 |
| OD-13 | Regulatory governance of Market data and company overrides: validated rules only; law import and social sync through proposals and four-eyes review; bounds on weekly reference and paid-leave types; minimum-wage check as warning or refusal; recovery window as a dated rule | per item (legal) | Route every regulatory write through the existing proposal and four-eyes workflow; values themselves stay with legal review (no value invented) | R-030, R-031, R-032, R-035, R-036, R-037, R-114 | `07` §6, §8 items 2 and 4 |
| OD-14 | Invoice numbering | lock once an invoice exists; increase only with an audit reason | Increase only, with reason (`07` F-P02) | R-034 | `07` F-P02 |
| OD-15 | Plan copy and support tiers | define tiers; remove them from labels; include modules in plans | Change the copy so it no longer implies plan-included tools, unless modules are put in plans (`03` §5.6); define or remove support tiers | R-048 | `03` CM-09; `10` MAT-14, MAT-26; ADR-962.31 |
| OD-16 | Infrastructure claims in the security help | confirm each; remove | Confirm with the host, otherwise remove | R-055 | `10` MAT-18 |
| OD-17 | Platform financial data readable with `view_companies` (H5.3a) | keep ADR-834; restrict to `view_billing` | Run the read-only PROD role query first, then apply the H5.3a orientation (identity = `view_companies`; invoices and wallet = `view_billing`) | R-057 | H5.2 annex H5.3a |
| OD-18 | Leave types in employee self-service | add a non-deducted type (unpaid, sickness); keep paid leave and RTT only | product (ChatGPT) | R-060 | `08d` J-03 |
| OD-19 | Backdated contract: prompt for an opening balance or a « to regularise » entry? | prompt; keep as designed | Prompt HR (synthesis); never credit automatically | R-060 | `08d` J-03 |
| OD-20 | Hide automations and integrations at guard level too | module off by default + guard refusal; menus only (today) | Guard level, consistent with DP-16 (`06` row 48) | R-076 | `06` N-12; `07` F-C18 |
| OD-21 | Perimeters | keep own / team (one level); add department and establishment scopes | Keep as is in M-F; department and establishment scopes would be an RBAC change | R-146, R-085 | `05` §7.4 |
| OD-22 | « Administrative » semantics: is the Dispatcher still administrative (ADR-373)? | keep; « administrator » = holds an `is_admin` bundle | Synthesis: `is_admin` bundle, after the dry run shows the last-admin impact | R-087 | `05` §7.7 |
| OD-23 | Temporary access (dated grants) | build `membership_access_grants`; keep replacements manual | Defer until after the unified role screen; it changes `hasCompanyPermission` (RBAC engine kept) | R-088 | `05` §7.3 |
| OD-24 | Revoke open sessions on suspension | yes; no | Yes (security) | R-090 | `05` §7.10 |
| OD-25 | Theme as a personal preference for everyone | yes; keep company permission | Yes (`09` UX-15, `07` F-U02) | R-116 | `09` UX-15 |
| OD-26 | Pay reference on positions | keep stored, edit from Pay only; move to pay references | Keep stored, edit from Pay only (`05` §5.2) | R-143 | `05` §7.8 |
| OD-27 | `medical_certificate` tagged DRIVING | untag; split into a universal notice and a driver fitness certificate | product (ChatGPT) with legal input | R-149 | `04` U-12 |
| OD-28 | Existing companies and position authority | opt-in per company; proposed to all after the dry run | Proposed to all after the dry run, confirmed per company (`05` §6.2 P3) | R-026, R-027 | `05` §7.5 |
| OD-29 | Delay before freezing and retiring role `doc_config` / `field_config` / `required_tags` | N days or months | At least 30 days with no legacy write (P6 exit), then owner GO (P7) | R-026, R-081 | `05` §7.6 |
| OD-30 | Platform presets: publish the position ↔ access link as a validated preset item | yes; free profile key | Yes (`05` §7.9) | R-025 | `05` §7.9 |

**Count:** 30 decisions:
- 27 are the owner's;
- 2 are product arbitrations for ChatGPT (OD-18, OD-27);
- OD-10 is carried over from M-D unchanged.

**Already ruled (respected here, not reopened):**
- one JobDomain per company;
- no giant `JobdomainRegistry`;
- RBAC engine kept;
- Platform roles untouched;
- Markets placement unchanged;
- one Company Settings hub;
- no « À décider » menu;
- automations and integrations hidden;
- leave counting on validated rules only;
- TRM-1/2/3 suspended;
- P500 and Mission 3 frozen;
- no PROD;
- no regulatory value invented.

---

## 3. Coverage

### 3.1 What was audited (real counts from the sources)

| Measure | Count | Source |
|---|---|---|
| Surfaces inventoried (page + routed tab): Platform 114, Company 96, Employee 15, public 18 | **243**, from 129 routable files and 141 routed tab keys | `02` §1.2 |
| Module manifests dumped | 56 | `02` §1.1 |
| Navigation entries (manifests): Platform 11, Company 19 side + 17 hub, Employee 3 personal | 47 | `02` §1.2-1.3 |
| Entries classified with a decision (CONSERVER … MASQUER) | **53** migration rows, covering every menu, hub, avatar and search-only entry of the three scopes | `06` §4 |
| Surfaces exercised in a browser for UX | **48** distinct surfaces (52 surface × profile pairs), 84 captures (52 desktop, 20 mobile, 12 dark) | `09` §TOP, §2 |
| Business journeys run in a browser | Employee 7 journeys × desktop and mobile; owner 10 journeys; 3 partial-rights profiles on the same spec; Platform 4 journeys × 3 profiles | `08c` §2 |
| Links followed for ADR-418 (zero 403 on normal paths) | 91 links shown to 7 company profiles: **0 × 403**; blank pages only from J-01 | `08c` §2.2 |
| Access characterisation | 4 historic addresses in a browser (A-01), 2 guard mismatches in code (A-02, A-03) | `08b` |
| Commercial checks on the clone | 7 checks (signup, refusal, first invoice, « Inclus », dependency, consent, per seat) | `08a` |
| Settings inventoried | ≈ 468 editable keys at 6 levels | `07` §0 |
| Features classified A / B / C | 111 (63 / 22 / 26) | `10` §1 |
| Company role concepts mapped | 19 concepts, 11 duplicates, 7 edge cases | `05` §1-4 |
| JobDomains checked | `logistique` (code and DB) and `beta-services` (DB); restaurant, salon, retail and services derived from code paths | `04` §4-5 |

**Union of browser-exercised surfaces.** Computed by the `13` coverage sweep: **222 of the 243 surfaces** were loaded
in a browser on the recipe clone (all routable surfaces, with real ids), as Platform admin (105), Company owner (92),
a partial-rights manager (the same 92), the employee (15) and anonymous (10): 314 visits. The 21 others are login,
reset, token, signature, display and error-catch-all routes that need a token or an external link, plus 8 detail routes
with no data on the clone (support tickets, workflows, devices, cockpit profiles, hiring file). In depth (journeys,
design, accessibility), 48 surfaces were examined (`09`, `08c`); the sweep checks render, errors and access only.

### 3.2 What was not examined, or only partly

- **Platform scope journeys are partial.**
  - Only 4 journeys were run, with no Platform write.
  - The plans editor was not opened.
  - Support ticket handling was not exercised (0 tickets on the clone).
  - The Platform help centre was not checked claim by claim (`10` §5).
  - Of the 80 Platform routed tabs, about 15 were captured in `09`.
- **The ops and pay company profiles** were covered by the link sweep only (`08c` §4).
- **Journeys not reproduced** (`08c` §4):
  - E5 « justify an absence »: absence detection is inactive on the clone, so there is nothing to justify. The reason
    cannot be reproduced in the recipe as configured.
  - E7 « sign a document »: empty state only.
  - C2 invitation acceptance: needs the e-mail token.
  - C8 document request: not sent.
  - C9 paid activation: never confirmed, by instruction.
  - C6 approval for the manager and rh-nopay profiles.
  - Planning journeys C5 were blocked by J-01 at the time. After the fix, Planning was only rendered (`09`) and covered
    by the `cf411447` recipe. The full C5 journey was not rerun.
- **Frozen or out-of-scope features:** Live Cockpit and Device Manager were not exercised (frozen, M-D status).
  P500 and Mission 3 are frozen.
- **Devices:** mobile was checked at 390 px in desktop Chrome, not on the owner's iPhone (`09` §1.3). Dark mode was
  checked on 12 captures. The keyboard walk covered 3 pages.
- **PROD:** nothing in PROD was read (no `.env`). The signature provider, AI driver, scanner and trial policy
  statements rely on code defaults (`10` §5).
- **Roles edge cases:** every `05` [H] point stays open. Session revocation on suspension was not tested (`05` §4).
- **Non-logistics JobDomains:** no restaurant, salon, retail or services company exists. Their behaviour is derived
  from code paths and confirmed only on `beta-services` (`04` §5).
- **Other gaps:**
  - read-only access after trial end (`10` §5);
  - infrastructure claims (`10` MAT-18);
  - accessibility contrast on gradients and images (`09` §1.3).

### 3.3 Directive closure criteria (`00`)

| Criterion | Verdict | Evidence |
|---|---|---|
| Every inventoried route is classified | **Partly met** | All 243 surfaces have an inventory row with signals (`02` §2), and 222 were loaded in a browser by `13` with 0 blank page and 0 uncaught JS error. Decisions exist for every navigation entry (53 rows, `06` §4). There is no individual decision for each of the 243 surfaces: tabs inside a CONSERVER entry inherit its decision; labs, redirects and error pages are classified by signal only. |
| The three scopes and several JobDomains are covered | **Partly met** | The three scopes are covered (`08c`, `09`), Platform only partly. JobDomains: only `logistique` and `beta-services` exist; the other four configurations are analysed in the code, not run (`04` §5). |
| The roles target is documented | **Met** | `05` §5 (target), §6 (migration in phases P0–P7 with invariants, dry run and rollback; not implemented), §7 (decisions). |
| Duplicates are identified and settings mapped | **Met** | `02` §4 (14 overlap themes); `05` §3 (D1–D11); `06` §2 (24 problems); `07` (≈ 468 settings, 54 findings). |
| Incomplete features are listed | **Met** | `10` §2: 26 not sellable and 22 waiting, with prerequisites; `10` §4 (deltas with the M-D status). |
| The main journeys are reproduced | **Partly met** | Employee, owner and 7 link-sweep profiles were run. E5, E7, C2, C8 and C9 were not. C5 Planning was blocked at the time (now fixed, rendered only). |
| The M-F plan is usable | **Met, subject to owner decisions** | `12-mf-roadmap.md`: 8 lots with scope, dependencies, safeguards and acceptance criteria; owner gates marked. |
| A real count of audited surfaces and of the remaining scope is given | **Met** | §3.1 and §3.2 above; the browser union is computed by `13` (222 of 243 loaded, 48 in depth). |

---

## 4. Counts

**Unique findings: 171** (168 from the axis documents, plus 3 from the `13` coverage sweep) (from about 230 source ids; same defect seen by several axes = one row).

| Priority | fixed | open | owner decision | hypothesis to verify | total |
|---|---|---|---|---|---|
| P0 (fixed during the audit) | 3 | 0 | 0 | 0 | **3** |
| P1 | 0 | 32 | 8 | 1 | **41** |
| P2 | 0 | 72 | 6 | 3 | **81** |
| P3 | 0 | 34 | 5 | 7 | **46** |
| **Total** | **3** | **138** | **19** | **11** | **171** |

How rows are counted:
- A row is counted under its leading status.
- Several « open » rows also carry a secondary hypothesis on a consequence (for example R-022, R-033, R-037).
- R-011 is counted as an owner decision even though the PROD configuration is a hypothesis.

Per target lot (a row may feed two lots; counted under its first lot):

| Lot | rows |
|---|---|
| MF-1 | 7 |
| MF-2 | 9 |
| MF-3 | 26 |
| MF-4 | 22 |
| MF-5 | 21 |
| MF-6 | 22 |
| MF-7 | 31 |
| MF-8 | 23 |
| — (no M-F lot / owner / closed) | 10 |

---

## 5. Contradictions between source documents, and how they were settled

| # | Contradiction | Settlement |
|---|---|---|
| 1 | `08c` J-04 says the pending request is unreachable (P1). | `08d` corrects it: « Mon espace » is in the avatar menu, so it is a discoverability issue, **P2** (R-061). |
| 2 | `07` §6 lists F-C03b as a **P0 candidate** (part-time overtime threshold). | `07` « Verification by CC1 »: not confirmed. The 35 h threshold is right in French law; complementary hours are computed by the `c4` engine. Only the legacy timesheet flag is missing: **P2** (R-102). |
| 3 | `07` §6 lists F-M01 as **P1** (a rule under review applies at its date), and `07` §8 item 2 repeats it. | `07` « Verification by CC1 »: mostly refuted, since consumers check the review status. One unchecked read remains (`TimeCountingEngine.php:177`): **P2** (R-101). The governance parts of item 2 (F-M02, F-M03) stay P1. |
| 4 | `04` classes U-28 as **P2**, ambiguous, hypothesis. | It was confirmed during the audit, treated as **P0** (driver qualifications hidden from logistics companies) and fixed in `3ed337ae` (`10` §4.4) (R-001). |
| 5 | `02` §3.4 estimates « ~17 backend links » to `/company/members/{id}`. | `08b` A-01: 0 found (grep and 1,355 clone notifications). The P3 classification holds (R-134). |
| 6 | `08c` classes J-03 (leave refused) as **P1**. | `08d`: both refusals are legitimate (no contract; monthly accrual, backdated contract). Only the interface is at fault: **P2** (R-060). |
| 7 | `08c` classes J-09 (employee time page) **P2**; `06` N-14 and NAV-C class it **P1**. | Kept at **P1**: the employee cannot see their own recorded time, which is a needed feature, and `06` is the later analysis (R-018). |
| 8 | `03` CM-02 leaves open whether a refused signup module is invoiced; `03` CM-08 leaves open whether the dependency quote is shown. | `08a` settles both: no charge is made, and the UI quote lists the dependencies. The remaining issues are the display and the API consent (R-004, R-047). |
| 9 | `08c` reports J-01 as reproduced; `09` reports Planning rendering normally. | Not a contradiction: `09` ran after the fix `ce33f563` (`09` reads the code at `03f1ffc9`). |
| 10 | M-D status puts Discipline « records, sanctions » under Operational; `10` classes Discipline **C**. | Both stand: the engine works, but nobody can buy it (CM-04). Registered as a commercial finding (R-007). |
| 11 | M-D status has no row for electronic signature or for Workflows and Integrations. | `10` §4 adds them (signature: waiting on a provider; Workflows and Integrations: not sellable). Registered under R-011 and R-009. |
| 12 | `09` announces « 24 findings », but the ids run from UX-01 to UX-25. | Not a contradiction: UX-24 does not exist. The 24 findings are all registered. |
