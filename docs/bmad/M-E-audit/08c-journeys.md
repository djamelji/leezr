# M-E.2: real user journeys in a browser (employee, company, platform)

## TOP: P0 found

**J-01 (P0, critical blocker): the Planning page is blank for every profile.** It throws a JavaScript error and
nothing renders.

- **Fact, browser.** `/company/workforce/planning` renders only the sidebar. The console shows
  `ReferenceError: can is not defined at setup (…/build/assets/index-BhPDbjP0.js)`.
  - Reproduced for owner, manager and rh-nopay: spec `me2-journeys-company.spec.js`, test `C5 plan a shift`.
    Screenshots: `C5-planning-owner-desktop-01-planning.jpg` and `C5-planning-manager-desktop-01-planning.jpg`.
  - The ADR-418 sweep (`me2-journeys-links.spec.js`) finds the same blank page from every place it is linked:
    - from `/home` for owner, manager, rh-nopay and ops;
    - `/company/workforce/planning/library?from=settings`, linked from Réglages, for owner, manager and ops.
- **Cause, code (fact).**
  - Commit `6d7e1c38` (2026-12-13) replaced `const { can } = useCan()` with `const { canWrite } = useCan()` in
    `resources/js/pages/company/workforce/planning/index.vue`.
  - Yet `can` is still listed in the object passed to `provide` (line 3016), so `setup` throws.
  - `planning/library.vue` imports `./index.vue`, so the Planning library is dead too.
- **Impact.** No one can create, edit or publish a shift. The employee's « Mon planning » can only show
  « Aucun créneau publié ». The owner's onboarding step « Programmer le premier créneau » cannot be done.
- No security or privacy P0 was observed. No profile saw data from another company. The employee never saw another
  person's personal data. No action was allowed beyond a profile's rights (see the profile probe in J-02 and the
  ADR-418 sweep).

---

## 1. Method and environment

- **Clone.** Recipe clone `leezr_recipe_md1`, served at `http://127.0.0.1:8983`. Identity probe:
  `{"clone":true,"scanner":"simulated"}`. The front build is at `7c291a43`.
- **Clock.**
  - The server clock is frozen at `2027-01-20T06:00:00Z` (`RECIPE_CLOCK_FILE`).
  - Each spec sets the browser clock to the same instant (`page.clock.setFixedTime`). Otherwise the header shows the
    real date (14 Dec) while the data are in January.
  - Side effect: clock-in and clock-out happen at the same minute, so the durations are 0 min.
- **Tooling.** Playwright with Chrome headless, locale `fr-FR`, timezone `Europe/Paris`. Viewports: 1440×900 desktop
  and 390×844 mobile (employee).
- **Specs** (characterisation only: they record and measure, with sanity assertions only):

  | Spec | What it covers |
  |---|---|
  | `tests/e2e/me2-journeys-recon.spec.js` | Landing page and sidebar for 7 company and 3 platform profiles |
  | `tests/e2e/me2-journeys-employee.spec.js` | E1–E9 desktop and mobile, plus probes E2b and E9b |
  | `tests/e2e/me2-journeys-company.spec.js` | C1–C10; profile chosen with `ME2_PROFILE` |
  | `tests/e2e/me2-journeys-links.spec.js` | ADR-418 sweep: every link shown on `/home`, Réglages and Mon espace, with sidebar groups opened, is followed once |
  | `tests/e2e/me2-journeys-platform.spec.js` | P1–P4 for admin, finance-reader and support-only |
  | `tests/e2e/me2-journeys-explore.spec.js` | On-demand page dump used during exploration |
  | `tests/e2e/me2-journeys-lib.js` | Shared recorder (a helper module, not a spec) |

- **What the recorder captures, per journey:**
  - the distinct pathnames navigated;
  - clicks and inputs made by the spec (the login counts as 2 inputs and 1 click);
  - API responses ≥ 400 (method, path, status), page errors and console errors;
  - 403 pages reached;
  - horizontal overflow (`scrollWidth > innerWidth`);
  - one screenshot per step.
- **Artefacts.** Screenshots and the per-journey JSON (`J-*.json`) are in
  `/private/tmp/claude-501/s/330569825461/scratchpad/me2/journeys/`.
  - Some screenshots whose name ends in `_blocked` come from early selector iterations. The final run of each
    journey is the one in its `J-*.json`.
- **Writes in the clone** (fictitious data, through the UI):
  - the employee: 3 clock periods, 1 identity-card upload, leave requests (refused);
  - the owner:
    - persons « Inès Fictive3xxxxx » (employee 1875 and others), with an invitation sent to an `@example.test` address;
    - positions « Préparateur NNNNNN »;
    - roles « Chef de quai NNNNNN »;
    - an active CDI for employee 1875 and for the salarie (employee 1237);
    - approval of Bob Dupont's pending leave (`POST /api/workforce/leaves/2/approve 200`).
- **Not done.** No paid activation was confirmed. No platform write. No `.env` file or secret was read. No password
  was written anywhere.
- **Recurring noise, not counted as a finding per journey.** `GET /api/live/config 429` and `GET /api/public/plans 429`
  appear in about half the runs, right after the login (see J-23).

## 2. Results per scope

Units: **screens** = distinct pathnames (login excluded); **clicks** and **inputs** = actions by the user. Status 429
is excluded from the errors column.

### 2.1 Employee (`salarie@leezr.test`): 7 journeys, desktop and mobile

| Journey | Viewport | Screens | Clicks | Inputs | Errors / 403 | Blockers | Info asked twice | Notes |
|---|---|---|---|---|---|---|---|---|
| E1 first landing | D / M | 1 | 1 / 2 | 2 | none / 0 | — | — | « Bonjour, Leezr Logistics » (J-08); « 1 demande vous attend » |
| E2 my planning | D / M | 2–3 | 3 / 4 | 0 | none / 0 | Empty planning (J-01) | — | « Voir mon planning » → `/company/workforce/me` → redirected to `/company/my-space/today`; « Temps & pointages » list empty (J-10) |
| E3 clock in / pause / out | D / M | 1 | 5 | 0 | none / 0 | — | — | Works from the home card and the app-bar clock; « Action pointage effectuée » |
| E4 request a leave | D / M | 2 | 4 | 2 | `POST /api/workforce/me/leaves 422` (twice), `POST …/deduction-preview 422` (twice, before the contract existed) / 0 | **Yes (J-03)** | — | The deep link does not open the form (J-05) |
| E5 justify an absence | D / M | 2 | 0 | 0 | none / 0 | Not reproducible | — | No presence incident: absence detection is inactive on the clone (banner) |
| E6 documents (+ E7 signatures) | D / M | 5 | 6 | 1 file | none / 0 | — | — | Upload `POST /api/profile/documents/id_card 200`, status « Transmis »; Reçus, Bulletins and Signatures are empty |
| E8 notifications | D / M | 2 | 2 | 0 | none / 0 | — | — | Bell → « Aucune notification » → centre (empty) |
| E9 edit my information | D / M | 2 | 3 | 1 | `PUT /api/profile 422` / 0 | **Yes (J-02)** | Name (J-08) | HR fields shown editable (J-06) |

- **Mobile (390×844).** No horizontal overflow on any step. The navigation drawer opens with
  `#vertical-nav-toggle-btn`. The documents table switches to cards. On mobile the section tabs are shortened to
  Aujourd'hui, Absences, Documents and Profil.

### 2.2 Company

**Owner (`owner@leezr.test`):**

| Journey | Screens | Clicks | Inputs | Errors / 403 | Blockers | Info asked twice | Notes |
|---|---|---|---|---|---|---|---|
| C1+C2 create a person and invite | 3 | 8 | 3 | none / 0 | — | Entry date (C1), then contract start (C3) | `POST /api/workforce/employees 201` → person file `/company/people/employee-1875`, « Invitation envoyée ». Owner first gets a 2-choice menu (J-12). « Rôle dans Leezr » not preselected (J-12) |
| C3 create a contract | 5 | 8 | 1 | none / 0 | — | Start date, prefilled | The contracts list has no create action (J-11). Path: Personnes → search → preview → full file → « Documents & contrats » → « Ajouter un contrat » → « Créer et activer ». `POST /api/workforce/employees/1875/contracts 201` |
| C4 create a position | 2 | 4 | 1 | none / 0 | — | — | `POST /api/workforce/job-roles 201`; « Niveau » is free text |
| C4b create a role | 3 | 4 | 1 | none / 0 | — | — | Réglages → « Rôles & autorisations » → « Par rôle (avancé) » → « Ajouter un rôle ». `POST /api/company/roles 201`. English labels (J-13) |
| C5 plan a shift | 2 | 2 | 0 | console ReferenceError / 0 | **Yes (J-01)** | — | Blank page |
| C6 approve a leave | 2 | 4 | 0 | none / 0 | — | — | Includes opening the « Planning & temps » group. Confirmation dialog. `POST /api/workforce/leaves/2/approve 200` |
| C7 payroll period | 3 | 2 | 0 | none / 0 | — | — | Contradictory statuses (J-14) |
| C8 request a document | 3 | 3 | 0 | none / 0 | — | — | Nouveau → « Demander un document » → form (type, scope Tous / rôle / membre). Not sent |
| C9 module activation screen | 4 | 3 | 0 | none / 0 | — | — | 6 active, 1 option, 1 « Hors offre » (« Contacter les ventes »). Dead-end « Configurer » (J-15). Nothing confirmed |
| C10 billing (read) | 6 | 4 | 0 | none (429 only) / 0 | — | — | 4 tabs; wording and counts (J-16, J-17) |

**Partial-rights profiles.** The same spec was run for each (`ME2_PROFILE=…`). A 403 reached only by typing an address
that is not in the profile's menu is not a normal path. It is noted « direct » and is not an ADR-418 breach.

| Journey | manager | rh-nopay | consultation |
|---|---|---|---|
| C1 add a person | List OK; no « Ajouter une personne » (no `members.invite` or `workforce.manage`) | Same (J-22) | Same |
| C3 contract | No Contrats entry | List OK, no create action; the person-preview selector timed out (not concluded) | No entry |
| C4 position / role | 403 direct | Page OK, read-only | 403 direct |
| C5 planning | **Blank (J-01)** | **Blank (J-01)** | No entry |
| C6 approve a leave | List OK; nothing pending (consumed by the owner, see §4) | Same | No entry |
| C7 payroll | No entry | No entry | No entry |
| C8 document request | No entry | Documents OK; « Nouveau » not offered | No entry |
| C9 / C10 modules, billing | 403 direct (not linked) | 403 direct (not linked) | 403 direct (not linked) |

**ADR-418 sweep** (`me2-journeys-links.spec.js`). Links shown, then followed:

| Profile | Links shown | 403 | Blank | Other |
|---|---|---|---|---|
| owner | 47 | **0** | 2 (planning, planning library) | `public/plans` 429 |
| manager | 9 | **0** | 2 | — |
| rh-nopay | 13 | **0** | 1 | — |
| ops | 10 | **0** | 2 | — |
| consultation | 3 | **0** | 0 | — |
| pay | 2 | **0** | 0 | — |
| salarie | 7 | **0** | 0 | — |

- **Fact.** Zero 403 on the links each company profile is shown. The only breakage on normal paths is J-01.

### 2.3 Platform

| Journey | admin | finance-reader | support-only |
|---|---|---|---|
| P1 company 360 | 3 screens, 2 clicks, 1 input, 0 error. Search « Logistics » opened company 11, « [RECETTE] Leezr Logistics (aperçu) » (J-24). `/platform/companies/1` and its 8 tabs open | No menu entry; 403 direct | No menu entry; 403 direct |
| P2 plans and modules | Catalogue → Modules (28 modules: 14 « à activer », 14 « toujours inclus ») | 403 direct | 403 direct |
| P3 billing | Overview: MRR 442 €, 26 « À traiter » | Menu entry, OK (1 click) | 403 direct |
| P4 support inbox | Support (0 tickets) and Messagerie OK | 403 direct | Lands on Support (0 tickets, empty state); Messagerie 403 direct |

- No page error and no API ≥ 400 (other than 429) in any platform run.
- The landing page per profile is consistent: dashboard for admin and finance-reader, Support for support-only.
- 403s occur only on addresses that are not in the operator's menu.

## 3. Findings

Labels used below: « Fact » = observed in the browser, or read in code or in the clone database. « Hypothesis » =
inference still to be verified.

### P0
- **J-01**: Planning and Planning library are blank for every profile (`ReferenceError: can is not defined`). Details
  at the top.

### P1

**J-02: The employee cannot save any change to their own information (requirement deadlock).**
- **Fact, browser** (spec E9, desktop and mobile, step `after-save`):
  - Changing only « Téléphone » and clicking « Enregistrer les modifications » returns `PUT /api/profile 422`.
  - The errors: prénom, nom, `dynamic_fields.license_number`, `license_category`, `license_expiry` and `vehicle_type`
    are required.
  - Screenshots: `E9-profile-salarie-desktop-02-after_save.jpg` and `E9-profile-salarie-mobile-02-after_save.jpg`.
- **Fact, probe E9b.** It replays the form's own PUT with the app session, with every required field filled and the
  hire date changed. The answer is 422:
  - `dynamic_fields.vehicle_type`: « Information managed by your company: ask HR to change it. »
  - `dynamic_fields.hire_date`: « This information is managed in the employee's employment or contract (single source
    of truth). »
- So « Type de véhicule » is mandatory to save, and refused when sent. The employee can never save their profile.
- **Positive fact.** The server refuses the hire-date change. There is no integrity breach.
- **Evidence:** `J-E9-profile-salarie-*.json` and `J-E9b-hr-field-probe-salarie-desktop.json`.

**J-03: The employee cannot request any leave on the clone. The form is offered, then refused.**
- **Fact** (spec E4, desktop and mobile):
  1. Without a contract: `POST /api/workforce/me/leaves 422`, « Ce collaborateur n'a pas de contrat en cours :
     enregistrez d'abord son contrat. »
     - This is wording for an administrator, shown to the employee in a toast that covers the drawer title.
     - Screenshot: `E4-leave-salarie-desktop-06-leave_sent.jpg`.
  2. After the owner created a contract (C3b, `POST /api/workforce/employees/1237/contracts 201`):
     `POST /api/workforce/me/leaves 422`, « Solde insuffisant : 0 jour(s) disponible(s) pour 2 jour(s) demandé(s). »
     - The form shows « Solde insuffisant » before any date is chosen, yet keeps « Envoyer la demande » enabled.
     - Types offered: only « Congés payés » and « RTT ». There is no unpaid or sick-leave type in self-service.
- The « Mon profil » section also says « Aucun contrat actif » before C3b.
- **Hypothesis.**
  - A 0-day balance for an employee « hired » on 2026-01-01 (« Pris 0 j · acquis 0 j ») suggests the monthly accrual
    did not run on the clone: the absence banner says scheduled tasks are inactive.
  - Whether the type list must include a non-deducted type (e.g. maladie, sans solde) is a product decision.

**J-04: A pending request is announced but unreachable for 5 profiles.** *(Corrected in `08d-j02-j04-deep-dive.md`: « Mon espace » is in the avatar menu for these profiles, so the request is reachable. The remaining issue is discoverability, P2.)*
- **Fact** (recon and explore spec):
  - Home says « 1 demande vous attend dans votre espace » for manager, ops, rh-nopay, consultation and pay.
  - None of them has a « Mon espace » menu entry. The sentence is not a link. The avatar menu offers only « Mon compte »
    and « Déconnexion ».
  - At `/company/my-space/documents`, consultation has an overdue « Carte d'identité » request (« Échéance : 26 nov.
    2026 · En retard »).
- **Evidence:** `recon-consultation.json` (links: Accueil, Personnes, Aujourd'hui), `explore-cons.json` and screenshot
  `recon-consultation-landing.jpg`.

### P2

- **J-05: the « Demander un congé » shortcut does not open the form.**
  - **Fact.** The home link `/company/my-space/absences?action=request-leave` lands on « Mes absences » with the drawer
    closed, on desktop and mobile (note `deep-link-opened-form: false`). A second click on « Demander un congé » is
    needed.
  - The code intends to open it (`MyWork.vue:78-80`).
  - **Hypothesis.** The `hasLeaveModule` or `employee` condition is not ready when `onMounted` runs.
- **J-06: the self-service profile shows HR fields as editable** that the server then refuses or controls.
  - **Fact.** These are editable inputs (`isEditable`): « Date d'embauche », « Intitulé de poste », « IBAN »,
    « N° de sécurité sociale », plus the selects « Type de contrat », « Statut » and « Type de véhicule ».
  - The PUT body sends `hire_date`, `employee_status` and `contract_type` (see J-02).
  - The messages and labels are partly raw or in English: « Le champ dynamic fields.license number est obligatoire »,
    « Select Catégorie de permis », and the English server messages in J-02.
- **J-07: the employee's leave form carries internal or legal caveats and a premature warning.**
  - « Le mode légal de décompte reste à valider. »
  - « Solde insuffisant » is shown before any date is chosen.
- **J-08: account identity and HR record diverge, so the name is asked twice.**
  - **Fact, clone database.** `users.first_name` and `last_name` are NULL for the 6 recipe accounts.
    `workforce_employees` 1237 holds « Sal Arie ».
  - **Fact, browser.**
    - The greeting says « Bonjour, Leezr Logistics » (the company name), while the avatar shows « Salarie ».
    - The owner's documents queue shows `salarie@leezr.test` as « MEMBRE ».
    - The profile form demands Prénom and Nom although the company already holds them on the HR record.
- **J-09: the employee's « Temps & pointages » presents a manager page.**
  - **Fact.** The page has an « Employé » filter and the empty state says « Les pointages apparaîtront ici quand vos
    employés commenceront à pointer ».
  - It shows « Aucun pointage » although the clone holds 3 of the employee's entries for 2027-01-20
    (`workforce_time_entries` 1390–1392).
  - Probe E2b: the page calls `GET /api/workforce/timesheets…` and no time-entries endpoint.
- **J-10: « Voir mon planning » is an unexpected redirect.** It points to `/company/workforce/me`, which redirects to
  `/company/my-space/today`. The data shown are « Mon planning: Aucun créneau publié » (see J-01). This is minor on its
  own; recorded as part of E2.
- **J-11: creating a contract takes 8 clicks.**
  - **Fact.** `/company/workforce/contracts` says « Les actions se font sur la fiche du collaborateur » and offers no
    create action.
  - The C3 path is 5 screens and 8 clicks, through the search, the preview, the full file and the
    « Documents & contrats » tab.
  - The address `/company/people/employee-1875/contracts` silently shows the overview tab.
- **J-12: the add-person flow has avoidable friction.**
  - **Fact.** With hiring rights, « Ajouter une personne » first opens a choice menu (embauche guidée or ajout rapide).
  - « Rôle dans Leezr * » is empty, although the help text says « Accès de base proposé ». The comment
    `_PersonAddDrawer.vue:51` intends a preselection.
  - The list of 11 roles includes « Propriétaire ».
  - The submit button stays disabled until a role is chosen.
- **J-13: English labels in a French interface.**
  - In the role editor: module groups « Workforce Leave », « Workforce Documents », « Workforce Planning », « Workforce »,
    « Theme »; field names « Phone », « License Number », « Hire Date »…
  - System role names: « Driver », « Dispatcher », « Operations Manager ».
  - In the person preview, the documents « Driving License » and « Identity Card » (elsewhere « Permis de conduire » and
    « Carte d'identité »).
  - Screenshot: `C4b-role-owner-desktop-05-role_filled.jpg`.
- **J-14: the payroll period shows contradictory statuses.**
  - **Fact.** The period « 01 nov. 2026 — 30 nov. 2026 » is shown as « Calculé », « 0 salarié »,
    « 51 attendu(s) / 0 calculé(s) / 51 manquant(s) » and « À recalculer », all at once.
  - The list shows « EMPLOYÉS 0 » and « ANOMALIES 52 ».
  - Screenshot: `C7-payroll-owner-desktop-02-period.jpg`.
- **J-15: dead-end « Configurer » on a module.** In Fonctionnalités, « Préparation de la paie » offers « Configurer »,
  but `/company/modules/workforce_payroll` says « Ce module n'a aucun paramètre configurable ».
- **J-16: the same counts differ from screen to screen.**
  - **Fact, member counts.**
    - Company billing: « Membres 22 / Illimité ».
    - People page: « 59 personnes · 53 actives ».
    - Platform 360: « 23 Membres ».
  - **Fact, invoice count.** In the platform 360 header, « Factures » reads 9 on Synthèse and Abonnement, and 0 on the
    Membres and Modules tabs (`explore-adm.json`).
- **J-17: company billing has a broken sentence and stale period dates.**
  - « Prochain prélèvement (estimation) 34,80 € TTC le Renouvellement en attente »: a status is inserted where a date
    belongs.
  - The period « 1 oct. 2026 — 31 oct. 2026 » and « Prochain renouvellement : 31 oct. 2026 » are shown on 20 Jan 2027
    with no explanation on the company side. The platform side says « Bloqué ».
  - **Hypothesis.** The clone's billing state, not a code defect, for the dates. The wording is a defect either way.
- **J-18: active modules flagged « sans souscription » (to verify; money).**
  - **Fact.** The platform 360 Modules tab shows active modules (for example « Absences et congés », « Documents RH »)
    as « En service sans souscription — À vérifier : aucune souscription trouvée ».
  - The page says these alerts are informative.
  - **Hypothesis.** These modules are included in the Pro plan and the flag is noise. If not, they are paid modules in
    use without a subscription. To verify against the plan definition.
- **J-19: document upload repeats the action.** « Téléverser » → file chooser → dialog « Confirmer l'upload » →
  « Téléverser » again. That is 3 actions for one file.
  - The « Reçus » empty state refers to « Tout voir », a label that does not exist on that screen (the tab is
    « À fournir »).

### P3

- **J-20: unit and label inconsistencies.** « Max 10 Mo » (employee) versus « Max 10 MB » (person file).
- **J-21: absence detection is inactive on the clone.**
  - **Fact.** The banner « La détection automatique ne s'exécute pas (tâches planifiées inactives) ».
  - **Hypothesis.** A clone artefact. It is why E5 (justify an absence) has nothing to justify.
- **J-22: the « RH (sans paie) » preset is surprisingly narrow.**
  - **Fact, database.** The preset holds `workforce.admin`, `workforce.contracts` and `workforce.compensation_manage`,
    but not `workforce.manage` or `members.invite`.
  - So this HR profile cannot add a person, and the positions page is read-only for it.
  - **Hypothesis.** A recipe fixture choice; to confirm against the intended HR preset.
- **J-23: HTTP 429 right after login.**
  - `GET /api/live/config 429` (twice) and `GET /api/public/plans 429` right after login.
  - In one run `/api/public/plans` raised a page error: `[GET] "/api/public/plans": 429 Too Many Requests`.
  - **Hypothesis.** The throttle is hit by the campaign's burst of logins and full reloads. To check under real use.
- **J-24: the platform company search returns several look-alikes.** Searching « Logistics » returns several
  « Leezr Logistics » entries. The first row opened is company 11, « [RECETTE] Leezr Logistics (aperçu) ». This is
  clone data; the slug is visible only on the 360.
- **J-25: support-only and finance-reader have no company 360 (403 direct).**
  - **Hypothesis.** A support agent cannot open the company behind a ticket. Not testable: 0 tickets on the clone.
  - support-only does not see the « Documentation » tab that the admin sees under Communications.

### Positive facts (no finding)

- Employee journeys E1, E3, E6 and E8 work end to end, on desktop and mobile, with no error and no overflow.
- Owner journeys C1, C3, C4, C4b, C6 and C10 succeed with 201 or 200 on every write.
- ADR-418: zero 403 on shown links for 7 company profiles. On the platform, 403 only on addresses not in the menu.
- The server enforces the « single source of truth » on HR fields in self-service (J-02 probe).

## 4. Journeys not (fully) reproduced, and why

| Journey | Status | Reason |
|---|---|---|
| E5 justify an absence | Not reproducible | The « Justifier » action appears only on a presence incident. None exists (detection inactive, J-21) |
| E7 sign a document | Empty state only | No pending signature for the salarie (« Aucune signature ») |
| C5 plan a shift (all profiles) | Blocked | J-01 |
| C6 approve a leave (manager, rh-nopay) | List reached, nothing approved | The only pending request was approved in the owner run. The employee cannot create a new one (J-03) |
| C2 invitation acceptance (invitee side) | Not done | Needs the invitation e-mail or token; out of the UI |
| C8 send a document request | Form opened, not sent | « Envoyer » is disabled until a type is chosen; stopped there to keep the campaign short |
| C9 paid activation | Screen only | Per instruction, never confirmed. The only « Hors offre » module offers « Contacter les ventes » |
| C3 contract (rh-nopay) | Not concluded | The person-preview step timed out in the spec. The profile does reach the contracts list. Not a product finding |
| P2 platform plans editor | Modules list only | The « Plans » tab was not opened (selector); no write intended |
| P4 support ticket handling | Inbox only | 0 tickets on the clone |
| ops, pay company journeys | Link sweep only | Covered by `me2-journeys-links.spec.js` (0 × 403; ops also hits J-01) |
