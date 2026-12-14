# M-E deliverable 6: information architecture and target navigation (axis 4)

> Read-only audit. Reference SHA `8d0c29e1`, working tree `~/Sites/leezr`, 2026-12-14. No code, configuration or data
> was changed.
> Labels: **[F]** fact read in the code (path:line) or in an earlier M-E deliverable; **[H]** hypothesis; **[R]**
> recommendation. Priorities: P0 security / integrity / money / critical blocker; P1 needed feature, blocking journey,
> commercial incoherence; P2 simplification, ergonomics, duplicate; P3 optional.
> Surface ids (PL-*, CO-*, EM-*, PU-*) are those of `02-surface-inventory.md` (§2). Settings-level detail is in
> `07-settings-map.md`; this file only deals with where things are reached.

**Owner decisions respected (not challenged here):**
- Markets live in Platform › Paramètres › International (ADR-962.63, `platform/settings/[tab].vue:38-40`).
- Platform billing settings are reached through the « Paramètres » button of Facturation (ADR-962.57,
  `platform/billing/[tab].vue:76,134`).
- DP-1 / DP-10 = b: no « À décider » menu entry and no decision badge; decisions are taken from the Home widget
  (`docs/bmad/04-decisions.md:31709,31731`; `WorkforceModule.php` comment above l.51).
- DP-2 = a: one structured Company Settings space (the hub, ADR-781/914 A); configuration lives inside the module
  concerned, no settings-only module.
- DP-16 = a: Company automations and integrations hidden until proven (`WorkflowsModule.php:20-23`).
- Navigation stays fed by module manifests → `NavBuilder` → `NavGroupRegistry` (`02` §1.1). Nothing below proposes a
  hard-coded menu.

---

## 1. Current menus per scope (facts)

### 1.1 Platform (11 manifest items, 10 visible at once)

Groups and order: `NavGroupRegistry.php:26-33`. FR labels: `resources/js/plugins/i18n/locales/fr.json` `nav.groups`,
`nav.platform`.

```
Cockpit
  Tableau de bord ........ dashboard            DashboardModule.php:21            → PL-DASH-overview|activity|funnel
  Messagerie ............. platform-messaging   EmailModule.php:28                → PL-MSG-inbox|templates|orchestration|logs|health|settings
  Live Cockpit ........... liveCockpit          DevicesModule.php:31              → PL-LC-*
  (Live Cockpit) ......... liveCockpitMetrics   LiveCockpitModule.php:29 (only when platform.devices is off)
Clients
  Entreprises ............ platform-companies   CompaniesModule.php:23            → PL-COMPANIES, PL-COMPANY-*, PL-COMPANY-CREATE
  Communications ......... communications       PlatformSupportModule.php:22      → PL-COMMS-support|documentation, PL-SUPPORT-TICKET, PL-DOC-ARTICLE
Finance
  Facturation ............ platform-billing     BillingModule.php:21              → PL-BILLING-* (16 tabs, 5 groups, l.71-77)
Gouvernance
  Catalogue .............. catalog              ModulesModule.php:21              → PL-CATALOG-* (7 tabs), PL-MODULE-*, PL-PLAN, PL-DOCTYPE, PL-JOBDOMAIN-*, PL-ORGPRESETS, PL-ORGPRESET
Système
  Opérations ............. operations           AlertsModule.php:31               → PL-OPS-* (8 tabs)
  Paramètres ............. settings             PlatformSettingsModule.php:22     → PL-SETTINGS-* (10 tabs), PL-MARKET
  Gestion des accès ...... platform-access      UsersModule.php:21                → PL-ACCESS-*, PL-USER
Avatar (hard-coded) : Mon compte                PlatformUserProfile.vue:65        → PL-ACCOUNT-account|security|inbox|notifications
Footer : Centre d'aide, Support                 PlatformDocumentationModule / PlatformSupportModule footerLinks
```

### 1.2 Company, manager (19 side entries + 17 hub entries)

Spaces: `NavGroupRegistry.php:38-39,67-84`; composition `NavBuilder.php:87-153`.

```
Accueil .................. dashboard                     Core/Dashboard/DashboardModule.php:25      → EM-HOME (CompanyHome)
[À décider]  (space declared, always empty: DP-1)       NavGroupRegistry.php:38,70
Équipe
  Personnes .............. people (structure)            Core/Members/MembersModule.php:23           → CO-PEOPLE, CO-PERSON-*
  Personnes .............. workforce-people (operational) WorkforceModule.php:40                     → same route company-people
  Embauches .............. workforce-hiring              WorkforceModule.php:42                      → CO-WF-HIRING, CO-WF-HIRING-FILE
  Annonces ............... workforce-communications      WorkforceModule.php:51                      → CO-WF-COMMS
  Contrats ............... workforce-contracts           WorkforceModule.php:54                      → CO-WF-CONTRACTS
  Discipline ............. workforce-discipline          WorkforceDisciplineModule.php:27            → CO-WF-DISCIPLINE-cases
  Parrainages ............ workforce-referrals           WorkforceReferralModule.php:28              → CO-WF-REFERRALS-applications
Planning & temps
  Aujourd'hui ............ workforce-cockpit             WorkforceModule.php:46                      → CO-WF-COCKPIT
  Temps & pointages ...... workforce-time                WorkforceModule.php:55                      → CO-WF-TIME-*, CO-WF-TIMESHEET
  Absences ............... workforce-leave               WorkforceLeaveModule.php:25                 → CO-WF-LEAVE-requests|files|calendar|balances
  Planning ............... workforce-planning            WorkforcePlanningModule.php:26              → CO-WF-PLANNING
Documents ................ documents                     Core/Documents/DocumentsModule.php:26       → CO-DOCS-todo|company|people|signatures|campaigns|payslips|compliance
Paie ..................... workforce-payroll             Payroll/WorkforcePayrollModule.php:27       → CO-WF-PAYROLL-*, CO-WF-PAYRUN, CO-WF-DSN
Logistique (spaceLabel)
  Expéditions ............ shipments                     Logistics/Shipments/ShipmentsModule.php:22  → CO-SHIP-*
[Modules] (space declared, always empty: item moved to Réglages by ADR-914 A, CoreModulesModule.php:21)
Réglages (hub, one link) → CO-SETTINGS, 17 entries in 6 sections (company/settings/index.vue:28)
  Entreprise ............. Profil de l'entreprise (SettingsModule.php:21), Données de l'entreprise (:25)
  Organisation & RH ...... Sites, services & postes (WorkforceModule.php:56), Paramètres RH (:61),
                           Types d'absence (WorkforceLeaveModule.php:27), Bibliothèque du planning (WorkforcePlanningModule.php:36),
                           Discipline (WorkforceDisciplineModule.php:28), Parrainage (WorkforceReferralModule.php:30)
  Dossiers & documents ... Catalogues (SettingsModule.php:27), Informations & documents demandés (WorkforceModule.php:60),
                           Relances & renouvellements (DocumentsModule.php:25), Modèles de documents (WorkforceContractModule.php:31),
                           Signature électronique (WorkforceSignatureModule.php:31)
  Accès & sécurité ....... Rôles & autorisations (RolesModule.php:24), Journal d'audit [advanced] (AuditModule.php:21)
  Fonctionnalités ........ Fonctionnalités (CoreModulesModule.php:21)
  Abonnement ............. Abonnement & factures (CoreBillingModule.php:21)
Avatar (manager) : Mon espace, Mon compte, Parrainage, Déconnexion   SettingsModule.php:30-31, WorkforceReferralModule.php:29
Footer : Support, Centre d'aide ; bell : CO-NOTIFICATIONS ; header widget : theme switcher (ThemeModule.php:25, theme.view)
Search-only : À décider, Assistant RH, Embaucher, Demander un congé, DSN, Factures, Notifications, Support, Nouvelle expédition (02 §1.3)
Hidden but shipped (DP-16) : CO-WORKFLOWS, CO-WORKFLOW, CO-INTEGRATIONS (WorkflowsModule.php:20-24)
```

### 1.3 Company, operational person / employee (no management entry)

`NavBuilder.php:105-120` puts the `personal` space in the side menu when the person has no management entry.

```
Accueil .................. EM-HOME (PersonalHome)
Mon espace ............... EM-MYSPACE-today|absences|documents|received|payslips|signatures|exit-documents|overview
Temps & pointages ........ CO-WF-TIME-entries|timesheets (if workforce.timesheet_view) — a manager page (08c J-09)
Mes livraisons ........... EM-DELIVERIES, EM-DELIVERY (logistics drivers)
Parrainage ............... EM-REFERRALS (employment + workforce_referral.refer)
Avatar : Mon compte (EM-ACCOUNT-account|security|notifications) ; bell ; footer
```

---

## 2. Problems found (facts, then reading)

| # | Problem | Evidence [F] | Reading | Prio |
|---|---|---|---|---|
| N-01 | **Five Company settings are tabs hidden inside operational pages**, reachable only from Réglages: leave `config`, discipline `settings`, referrals `settings`, documents `templates` and `settings`. Leave `config` is added to the tab bar **only** while it is the active tab (`leave/[[tab]].vue:702`), so it is never offered from the Absences page itself; the hub adds `from: 'settings'` to every link (`company/settings/index.vue:44`). | `02` §4.6; hub entries `WorkforceLeaveModule.php:27`, `WorkforceDisciplineModule.php:28`, `WorkforceReferralModule.php:30`, `WorkforceContractModule.php:31`, `DocumentsModule.php:25` | A manager working on Absences cannot see or reach the absence types from the page that uses them; once they leave the tab it disappears from the bar. The setting lives in the right module (ADR respected), but its entry point depends on a query string. | P2 |
| N-02 | **Page that exists only to reach one setting family:** `planning/library.vue` (14 l.) is `<PlanningPage library />`, entry « Bibliothèque du planning » in Réglages, while the same component is the Planning page. Guard mismatch: page `planning_view`, nav `planning_manage`. | `02` CO-WF-PLANNING-LIBRARY, §3.4; `WorkforcePlanningModule.php:36` | A configuration mode of an operational page presented as a separate setting. Blank for every profile at audit time (08c J-01, P0). | P2 |
| N-03 | **Single-tab tabbed shell:** `company/profile/[tab].vue` has one tab `overview`. | `02` CO-PROFILE-overview | Address `/company/profile/overview` for a single form. | P3 |
| N-04 | **« Rôle(s) » names three things** in the Company UI: RBAC roles (« Rôles & autorisations », hub; page header « Rôles », `fr.json:186,215`), job positions (tab key `roles` of `organization/[tab].vue:70`, labelled « Postes », `fr.json:10754`), and « Rôle dans Leezr » in the add-person drawer (`fr.json:5714`). Platform has « Rôles & permissions » (`fr.json:159`). | `02` §4.1; `05` D1 | Same word, different objects; the roles target in `05` §5 needs one vocabulary (owner decision `05` §7.1). | P1 (blocks the roles target) |
| N-05 | **Organisation label does not match its tabs:** hub « Sites, services & postes » (`fr.json:207`) opens tabs « Départements, Postes, Lieux, Établissements » (`fr.json:10753-10754`; `establishments.tab`). « Sites » ≠ « Lieux »/« Établissements », « services » ≠ « Départements ». | as cited | A user searching « services » in the hub finds the entry, then sees « Départements ». | P2 |
| N-06 | **Two words for settings in one path:** Réglages (hub, `fr.json:116`) › Organisation & RH › « Paramètres RH » (`fr.json:209`) › tab « Général ». Platform uses « Paramètres » (`nav.platform.settings`). Company `nav.company.settings` = « Paramètres » is a stale key. | as cited | Inconsistent vocabulary between scopes and inside Company. | P3 |
| N-07 | **The same label for two entries:** « Parrainage » = hub programme settings (`fr.json:226`) **and** the employee's « recommend » page (`fr.json:225`); « Discipline » = team entry and hub entry; « Personnes » = two manifest items on one route (`MembersModule.php:23`, `WorkforceModule.php:40`, mutually exclusive by surface). | as cited | Search and hub results ambiguous; two manifest items for one page is a maintenance trap. | P3 |
| N-08 | **The convention (a regulatory choice) is three levels deep:** Réglages › Organisation & RH › Paramètres RH › tab « Convention » (`settings/[tab].vue:320-334`, ADR-919 « the convention is chosen HERE only »). The hub hint of Paramètres RH says « Semaine, règles de temps, contrats et signature » (`settingsHub.hints.workforce-settings`) and does not mention the convention. | as cited | The most consequential HR setting is the least visible. See `07` F-C02. | P1 |
| N-09 | **Settings hub section « Organisation & RH » mixes 6 entries of different natures** (structure, HR rules, absence types, planning library, discipline scale, referral programme). Time rules (working time, convention, time tracking, counting method) have no entry of their own; they sit inside « Paramètres RH » tabs. | hub list §1.2; `settings/[tab].vue:280-341` | Grouped by module rather than by question (« comment on travaille », « comment on s'absente »). | P2 |
| N-10 | **« What is required of a person » reached from 3 hub entries + 2 pages:** Catalogues, Informations & documents demandés, Relances & renouvellements, plus the position file `reprise` tab and the role drawer field configuration. | `02` §4.4; `05` D2/D3 | One question, five places. | P1 (with `05`) |
| N-11 | **Dead navigation configuration:** spaces `decide` (DP-1: deliberately empty) and `modules` (item moved to `settings` by ADR-914 A) are still declared; their comments contradict the decisions (`NavGroupRegistry.php:69-70` « present only with a decision right », `:77-79` « never a setting »). Ten historical groups are kept « for compat » (`:41-53`). | as cited | Dead config that misleads the next reader; no user impact. | P3 |
| N-12 | **Hidden but shipped pages:** CO-WORKFLOWS, CO-WORKFLOW, CO-INTEGRATIONS work by URL for `automations.view` / `integrations.manage` holders; APIs live (`routes/company.php:656-665`). | `02` §3.1 | Accepted by DP-16; the risk is a user reaching a « not offered » feature through an old link. | P2 (owner to confirm guard-level hiding) |
| N-13 | **Orphan pages:** CO-BILLING-CONSOLIDATED and PL-BILLING-CONSOLIDATED have no inbound link. | `02` §3.1 | Either finish (link from the billing summary) or remove. | P3 |
| N-14 | **Employee served a manager page:** « Temps & pointages » for an employee shows a « Employé » filter and a manager empty state; own entries not shown. | `08c` J-09 | Personal time should live in « Mon espace ». | P1 |
| N-15 | **Managers who are also employees do not see « Mon espace » in the side menu**; the Home says « 1 demande vous attend dans votre espace » without a link. | `08d` J-04 (P2, corrected) | Discoverability. | P2 |
| N-16 | **Contract register without a create action**; contract creation = 5 screens, 8 clicks via the person file. | `08c` J-11 | Navigation dead end for the main HR action. | P2 |
| N-17 | **Module « Configurer » dead end:** Fonctionnalités › Préparation de la paie › « Configurer » opens « Ce module n'a aucun paramètre configurable ». | `08c` J-15 | Navigation promise without target. | P2 |
| N-18 | **Platform notifications in four places** (Paramètres › Notifications « Sujets de notification », Messagerie › Orchestration, Mon compte › Notifications, Mon compte › inbox « Mes notifications ») next to Messagerie › Réception (e-mail inbox). | `02` §4.7; `fr.json` `platformSettings.tabs.notifications` | Two « inbox » meanings; topic settings vs orchestration rules split. | P2 |
| N-19 | **Platform presets reached from three places** (Catalogue › Presets, standalone `/platform/organization-presets`, JobDomain › Règles › presets), with guard mismatches (`presets.view` → 403 on organization-presets). | `02` §3.4, §4.8 | Same object, three entries, one broken for a profile. | P2 |
| N-20 | **Platform access label mismatch:** nav « Gestion des accès » (`fr.json:125`) vs page family « Accès Platform » (`l7.access.family`); registry comment puts access/roles under `governance` (`NavGroupRegistry.php:30`) while the item declares `system`. | as cited | Cosmetic. | P3 |
| N-21 | **Platform feature flags gated by the theme permission** (`platform/settings/[tab].vue:44`). | `02` §3.4 | A designer allowed to change colours can switch product features. | P2 (axis 9 overlap) |
| N-22 | **Data extractions in three places** (Platform companies list view, company 360 tab, Company CO-DATA) and data recovery in two Company places (CO-BILLING-closure, CO-DATA). | `02` §4.3 | Acceptable per scope; the Company duplication is the one to simplify. | P3 |
| N-23 | **Audit/activity in four places** (PL-ACCESS-logs « the ONE journal », PL-DASH-activity, PL-COMPANY-activity, CO-AUDIT). | `02` §4.9 | Platform views are filtered presentations of one journal; acceptable if labelled as such. | P3 |
| N-24 | **Onboarding assistant reachable only by search or two buttons** (CO-WF-ONBOARDING: search entry `WorkforceModule.php:67`, buttons `organization/[tab].vue:274`, `settings/[tab].vue:273`). | `02` §3.1 | The company setup path is not discoverable. See `07` §7. | P1 |

---

**Counts (§2):** 24 problems — P1 5 (N-04, N-08, N-10, N-14, N-24), P2 11, P3 8. Migration table (§4): 53 rows.

---

## 3. Target navigation

Principles [R]:
1. **Menus answer user questions; the hub answers « how is it set ».** Operational entries stay as today (they are
   already intent spaces). The hub keeps one entry per module setting (DP-2 = a), but sections are re-labelled by
   question.
2. **Every setting tab that lives in an operational page also gets a « Paramètres » button in that page's header**,
   shown only with the setting permission — the pattern the owner chose for Platform billing (ADR-962.57). The tab is
   then a normal routed tab, always offered to holders of the setting permission. The hub entry stays.
3. **One word per object:** « Rôle » only for the RBAC access profile until the owner's vocabulary decision (`05` §7.1);
   positions are always « Postes »; settings are always « Réglages » in Company and « Paramètres » in Platform.
4. Everything stays declared in manifests (`navItems`, `settings.section`, `settings.level`); the only registry
   change is section keys and the removal of dead spaces.

### 3.1 Platform target tree

```
Cockpit
  Tableau de bord ................. PL-DASH-overview, PL-DASH-funnel ; PL-DASH-activity → link « Voir le journal » (PL-ACCESS-logs)
  Messagerie ...................... PL-MSG-inbox (Réception) | templates, orchestration (+ PL-SETTINGS-notifications topics) | logs, health, settings
  Live Cockpit .................... PL-LC-* (two manifest items kept, mutually exclusive)
Clients
  Entreprises ..................... PL-COMPANIES, PL-COMPANY-* (8 tabs), PL-COMPANY-CREATE
  Support & aide .................. PL-COMMS-support, PL-SUPPORT-TICKET, PL-COMMS-documentation, PL-DOC-ARTICLE   (label « Communications » → « Support & aide »)
Finance
  Facturation ..................... PL-BILLING-* (16 tabs) + « Paramètres » button (owner decision) ; PL-BILLING-CONSOLIDATED linked from PL-COMPANY-billing or removed
Gouvernance
  Catalogue ....................... Offre : PL-CATALOG-modules (PL-MODULE-*), PL-CATALOG-plans (PL-PLAN)
                                    Métiers : PL-CATALOG-jobdomains (PL-JOBDOMAIN-*), PL-CATALOG-presets (+ PL-ORGPRESETS/ORGPRESET as its sub-pages), PL-CATALOG-contract-templates
                                    Données demandées : PL-CATALOG-fields, PL-CATALOG-documents (PL-DOCTYPE)
Système
  Opérations ...................... PL-OPS-* (8 tabs, unchanged)
  Paramètres ...................... Identité : general, theme · Sécurité : sessions, maintenance · International : markets (PL-MARKET), languages, translations, fx-rates (owner decision)
                                    · Avancé : feature-flags (own permission)
  Accès Platform .................. PL-ACCESS-users (PL-USER), roles, logs, people   (label aligned with the page family)
Avatar : Mon compte ............... PL-ACCOUNT-account, security, inbox (« Mes notifications »), notifications (« Préférences de notification »)
```

### 3.2 Company target tree (manager)

```
Accueil ........................... EM-HOME (CompanyHome, decisions widget → CO-WF-REQUESTS, DP-1)
Équipe
  Personnes ....................... CO-PEOPLE, CO-PERSON-* (one manifest item, filtered by surface)
  Embauches ....................... CO-WF-HIRING, CO-WF-HIRING-FILE
  Contrats ........................ CO-WF-CONTRACTS (+ « Nouveau contrat » action opening the person picker)
  Annonces ........................ CO-WF-COMMS
  Discipline ...................... CO-WF-DISCIPLINE-cases (+ header button « Paramètres » → settings tab)
  Parrainages ..................... CO-WF-REFERRALS-applications (+ header button « Paramètres »)
Planning & temps
  Aujourd'hui ..................... CO-WF-COCKPIT
  Planning ........................ CO-WF-PLANNING (+ header button « Bibliothèque » → library mode; CO-WF-PLANNING-LIBRARY kept as an address)
  Temps & pointages ............... CO-WF-TIME-*, CO-WF-TIMESHEET (managers only)
  Absences ........................ CO-WF-LEAVE-requests|files|calendar|balances (+ header button « Types d'absence » → config tab, always offered with `leave_manage`)
Documents ......................... CO-DOCS-* (+ header button « Paramètres » → templates / settings tabs)
Paie .............................. CO-WF-PAYROLL-*, CO-WF-PAYRUN, CO-WF-DSN
Logistique ........................ CO-SHIP-* (module-fed; other trades contribute their own activity space)
Réglages (hub, one link — DP-2 = a), sections re-labelled by question:
  Entreprise ...................... Profil de l'entreprise (CO-PROFILE, single page), Données de l'entreprise (CO-DATA)
  Organisation .................... Organisation (CO-WF-ORG-departments|roles→« Postes »|locations|establishments, CO-WF-POSITION-*)
  Temps de travail ................ Convention collective (CO-WF-SETTINGS-convention), Durées & repos (CO-WF-SETTINGS-worktime, includes week start),
                                    Suivi du temps (CO-WF-SETTINGS-timetracking), Types d'absence (CO-WF-LEAVE-config), Bibliothèque du planning
  Équipe .......................... Discipline (CO-WF-DISCIPLINE-settings), Parrainage — programme (CO-WF-REFERRALS-settings)
  Dossiers & documents ............ Informations & documents demandés (CO-WF-REQUIREMENTS + CO-CATALOGS as its « Catalogue » tab),
                                    Relances & renouvellements (CO-DOCS-settings), Modèles & contrats (CO-DOCS-templates + CO-WF-SETTINGS-contract),
                                    Signature électronique (CO-WF-SETTINGS-signature)
  Accès & sécurité ................ Rôles & accès (CO-ROLES), Journal d'audit (CO-AUDIT, advanced)
  Fonctionnalités ................. Fonctionnalités (CO-MODULES, CO-MODULE)
  Abonnement ...................... Abonnement & factures (CO-BILLING-*)
  (header card) ................... « Assistant de mise en route » (CO-WF-ONBOARDING, see 07 §7) while setup is incomplete
Avatar : Mon espace, Mon compte, Recommander quelqu'un (EM-REFERRALS), Déconnexion
Hidden (DP-16) : CO-WORKFLOWS, CO-WORKFLOW, CO-INTEGRATIONS — hidden at guard level too (module off by default) [owner]
```

« Paramètres RH » disappears as a hub entry: its tabs become the « Temps de travail » entries (each manifest entry
points to its existing tab; the page and its addresses stay). Its « Général » tab (synthesis + week start + assistant
button) is replaced by the hub itself (status chips) and by the assistant card; the week start is kept only in
« Durées & repos » (see `07` F-C01).

### 3.3 Company target tree (employee / operational person)

```
Accueil ........................... EM-HOME (PersonalHome)
Mon espace ........................ EM-MYSPACE-today (clock in/out), absences, documents (« À fournir »), received, payslips, signatures,
                                    exit-documents, « Mes heures » (own timesheets: CO-WF-TIME-timesheets filtered to self, moved here),
                                    overview (« Mon dossier » : HR data read-only + « Demander une correction »)
Mes livraisons .................... EM-DELIVERIES, EM-DELIVERY (logistics only, module-fed)
Parrainage ........................ EM-REFERRALS
Avatar : Mon compte (identity, security, notification preferences)
```

For a manager who is also an employee, « Mon espace » stays in the avatar menu **and** the Home « votre espace »
sentence becomes a link (`08d` J-04).

---

## 4. Migration table (current entry → target node)

| # | Current entry (scope) | Surface ids | Target node | Decision | Justification | Prio |
|---|---|---|---|---|---|---|
| 1 | Tableau de bord (PL) | PL-DASH-overview, funnel | Cockpit › Tableau de bord | CONSERVER | Clear cockpit role. | – |
| 2 | Tableau de bord › Activité (PL) | PL-DASH-activity | link to Accès Platform › Journal | SIMPLIFIER | Filtered copy of the one journal (N-23). | P3 |
| 3 | Messagerie (PL) | PL-MSG-* | Cockpit › Messagerie | CONSERVER | Daily support inbox + delivery config in one module. | – |
| 4 | Paramètres › Notifications (PL) | PL-SETTINGS-notifications | Messagerie › Contenus envoyés (next to Orchestration) | DÉPLACER | Topics and orchestration rules are one question « what is sent » (N-18). Same module family `platform.notifications`. | P2 |
| 5 | Live Cockpit ×2 (PL) | PL-LC-* | Cockpit › Live Cockpit | CONSERVER | Mutually exclusive items (`unlessModule`), one label. | – |
| 6 | Entreprises (PL) | PL-COMPANIES, PL-COMPANY-*, PL-COMPANY-CREATE | Clients › Entreprises | CONSERVER | – | – |
| 7 | Communications (PL) | PL-COMMS-*, PL-SUPPORT-TICKET, PL-DOC-ARTICLE | Clients › Support & aide | AMÉLIORER | Label says what is inside (support + help centre). | P3 |
| 8 | Facturation (PL) | PL-BILLING-* | Finance › Facturation | CONSERVER | Owner decisions ADR-962.45/57. | – |
| 9 | consolidated-preview (PL, CO) | PL-BILLING-CONSOLIDATED, CO-BILLING-CONSOLIDATED | linked from company 360 billing / company billing summary, or removed | TERMINER | Orphans (N-13). | P3 |
| 10 | Catalogue (PL) | PL-CATALOG-*, PL-MODULE-*, PL-PLAN, PL-DOCTYPE, PL-JOBDOMAIN-* | Gouvernance › Catalogue | CONSERVER | Already grouped Offre / Métiers / Données (`catalog/[tab].vue:50-53`). | – |
| 11 | Presets d'organisation (PL, no nav) | PL-ORGPRESETS, PL-ORGPRESET | Catalogue › Presets (sub-pages) with the same guard | FUSIONNER | Three entries, guard mismatch (N-19). | P2 |
| 12 | Opérations (PL) | PL-OPS-* | Système › Opérations | CONSERVER | – | – |
| 13 | Paramètres (PL) | PL-SETTINGS-general…fx-rates, PL-MARKET | Système › Paramètres | CONSERVER | Markets placement = owner decision. | – |
| 14 | Paramètres › Fonctions expérimentales (PL) | PL-SETTINGS-feature-flags | same place, own permission | AMÉLIORER | Theme permission reused (N-21). | P2 |
| 15 | Gestion des accès (PL) | PL-ACCESS-*, PL-USER | Système › Accès Platform | AMÉLIORER | Label aligned with page family (N-20). | P3 |
| 16 | Mon compte (PL avatar) | PL-ACCOUNT-* | Avatar › Mon compte | AMÉLIORER | Rename tabs « Mes notifications » / « Préférences de notification » (N-18). | P3 |
| 17 | Accueil (CO) | EM-HOME | Accueil | CONSERVER | – | – |
| 18 | space `decide` (CO registry) | – | removed from `NavGroupRegistry::COMPANY_SPACES` | SUPPRIMER | Empty by DP-1; comment contradicts the decision (N-11). | P3 |
| 19 | Personnes ×2 (CO) | CO-PEOPLE, CO-PERSON-* | Équipe › Personnes (one manifest item with surface-dependent filters) | SIMPLIFIER | Two items, one route (N-07). | P3 |
| 20 | Embauches, Annonces (CO) | CO-WF-HIRING*, CO-WF-COMMS | Équipe | CONSERVER | – | – |
| 21 | Contrats (CO) | CO-WF-CONTRACTS | Équipe › Contrats + create action | AMÉLIORER | J-11 dead end (N-16). | P2 |
| 22 | Discipline (CO team + hub) | CO-WF-DISCIPLINE-cases, -settings | Équipe › Discipline (+ header « Paramètres ») ; hub Équipe › Discipline | AMÉLIORER | Settings tab reachable from its page (N-01). | P2 |
| 23 | Parrainages (CO team + hub) | CO-WF-REFERRALS-* | Équipe › Parrainages (+ header « Paramètres ») ; hub « Parrainage — programme » | AMÉLIORER | N-01, N-07. | P2 |
| 24 | Aujourd'hui (CO) | CO-WF-COCKPIT | Planning & temps › Aujourd'hui | CONSERVER | ADR-914 A placement. | – |
| 25 | Temps & pointages (CO manager) | CO-WF-TIME-*, CO-WF-TIMESHEET | Planning & temps › Temps & pointages (managers only) | CONSERVER | – | – |
| 26 | Temps & pointages (CO employee) | CO-WF-TIME-entries, timesheets | Mon espace › Mes heures | DÉPLACER | Manager page served to an employee (N-14, J-09). | P1 |
| 27 | Absences (CO) | CO-WF-LEAVE-requests…balances | Planning & temps › Absences | CONSERVER | – | – |
| 28 | Types d'absence (CO hub, hidden tab) | CO-WF-LEAVE-config | Absences header button + hub « Temps de travail › Types d'absence » ; tab always in the bar for `leave_manage` | AMÉLIORER | N-01. | P2 |
| 29 | Planning (CO) | CO-WF-PLANNING | Planning & temps › Planning (+ « Bibliothèque » button) | CONSERVER | – (J-01 P0 fixed separately). | – |
| 30 | Bibliothèque du planning (CO hub) | CO-WF-PLANNING-LIBRARY | hub « Temps de travail » + Planning button; page kept as address of the library mode; guard aligned to `planning_manage` for edits | SIMPLIFIER | N-02. | P2 |
| 31 | Documents (CO) | CO-DOCS-todo…compliance | Documents (+ header « Paramètres » for templates/settings) | AMÉLIORER | N-01. | P2 |
| 32 | Paie (CO) | CO-WF-PAYROLL-*, CO-WF-PAYRUN, CO-WF-DSN | Paie | CONSERVER | DSN out of first scope (DP-7) but page honest. | – |
| 33 | Expéditions / Mes livraisons (CO) | CO-SHIP-*, EM-DELIVER* | Logistique / employee entry | CONSERVER | Module-fed sector space. | – |
| 34 | space `modules` (CO registry) | – | removed | SUPPRIMER | Empty since ADR-914 A (N-11). | P3 |
| 35 | Réglages › Profil de l'entreprise | CO-PROFILE-overview | Réglages › Entreprise › Profil (single page, no tab shell) | SIMPLIFIER | N-03. | P3 |
| 36 | Réglages › Données de l'entreprise | CO-DATA (+ CO-BILLING-closure link) | Réglages › Entreprise | CONSERVER | Closure keeps a link only (N-22). | – |
| 37 | Réglages › Sites, services & postes | CO-WF-ORG-*, CO-WF-POSITION-* | Réglages › Organisation › « Organisation » | AMÉLIORER | Label/tab mismatch (N-05); tab key `roles` → `positions` canonical (N-04). | P2 |
| 38 | Réglages › Paramètres RH | CO-WF-SETTINGS-general…signature | split into Réglages › Temps de travail (convention, durées & repos, suivi du temps) and Dossiers & documents (contrat, signature) entries pointing at the existing tabs; « Général » tab removed | FUSIONNER | N-06, N-08, N-09; week start duplicate (07 F-C01). | P1 (convention visibility), P2 (rest) |
| 39 | Réglages › Catalogues + Informations & documents demandés | CO-CATALOGS-*, CO-WF-REQUIREMENTS, CO-WF-POSITION-reprise | one hub entry « Informations & documents demandés » with tabs Par poste / Catalogue | FUSIONNER | N-10; aligns with the roles target (`05` §5). | P1 |
| 40 | Réglages › Relances & renouvellements | CO-DOCS-settings | Dossiers & documents | CONSERVER | – | – |
| 41 | Réglages › Modèles de documents | CO-DOCS-templates (+ CO-WF-SETTINGS-contract) | Dossiers & documents › « Modèles & contrats » | FUSIONNER | Contract settings and templates are one question (`02` §4.6). | P2 |
| 42 | Réglages › Signature électronique | CO-WF-SETTINGS-signature | Dossiers & documents | CONSERVER | – | – |
| 43 | Réglages › Rôles & autorisations | CO-ROLES, CO-PEOPLE-ROLES-REDIRECT | Accès & sécurité › « Rôles & accès » | AMÉLIORER | Vocabulary per owner decision (N-04). | P1 |
| 44 | Réglages › Journal d'audit | CO-AUDIT | Accès & sécurité (advanced) | CONSERVER | – | – |
| 45 | Réglages › Fonctionnalités | CO-MODULES, CO-MODULE | Fonctionnalités | AMÉLIORER | Hide « Configurer » when a module has no panel (N-17). | P2 |
| 46 | Réglages › Abonnement & factures | CO-BILLING-* | Abonnement | CONSERVER | – | – |
| 47 | Assistant RH (search only) | CO-WF-ONBOARDING | hub header card + Home priority while setup is incomplete | DÉPLACER | N-24; see `07` §7. | P1 |
| 48 | Automations / integrations (hidden) | CO-WORKFLOWS, CO-WORKFLOW, CO-INTEGRATIONS | hidden | MASQUER | DP-16; recommend also refusing at guard level (module off) [owner]. | P2 |
| 49 | Mon espace (CO employee / avatar) | EM-MYSPACE-* | Mon espace (+ Home link for managers) | AMÉLIORER | N-15. | P2 |
| 50 | Mon espace › Mon profil | EM-MYSPACE-overview | « Mon dossier » (HR data read-only + correction request) | AMÉLIORER | J-02/J-06/J-08: self-service form edits HR-owned fields. | P1 |
| 51 | Mon compte (CO avatar) | EM-ACCOUNT-* | Avatar › Mon compte | CONSERVER | – | – |
| 52 | Parrainage (CO avatar/personal) | EM-REFERRALS | « Recommander quelqu'un » | AMÉLIORER | Label collision with the settings entry (N-07). | P3 |
| 53 | Historical groups `identity…operations`, `hr_*` (CO registry) | – | removed after a grep proves no manifest uses them | SUPPRIMER | Dead config (N-11). | P3 |

---

## 5. Recommendations (grouped lots, order)

| Lot | Content | Impact | Technical impact | Regression risk | Dependencies | Effort | Order |
|---|---|---|---|---|---|---|---|
| NAV-A (P1) | Vocabulary: « Rôle » only for access; « Postes » canonical tab key; Paramètres RH split into « Temps de travail » hub entries with the convention first. | Removes the 3-meaning word and surfaces the convention. | i18n + manifest `settings.section` keys + hub `SECTIONS` (`company/settings/index.vue:28`). | Low (addresses kept). | Owner vocabulary decision (`05` §7.1). | S | 1 |
| NAV-B (P1) | One « Informations & documents demandés » entry (requirements + catalogue tabs). | One place for one question. | Hub entries + page tabs. | Medium (permissions differ: `settings.manage`/`documents.configure`/`workforce.manage`). | `05` §6 migration phases. | M | 2 |
| NAV-C (P1) | Employee: own time moved into Mon espace; « Mon dossier » read-only with correction request. | Unblocks J-02, J-09. | New tab in `my-space/[tab].vue`, manifest filter on `workforce-time` (managers). | Medium. | J-02 fix. | M | 3 |
| NAV-D (P2) | « Paramètres » header buttons on Absences, Discipline, Parrainages, Documents, Planning; setting tabs always offered to their permission holders. | Settings reachable from where they are used. | Front only. | Low. | none | S | 4 |
| NAV-E (P2) | Platform: notifications topics next to orchestration, presets merged under Catalogue with one guard, feature-flags permission, labels. | Fewer places. | Front + permission catalogue. | Low/medium (permission). | axis 9 | S | 5 |
| NAV-F (P3) | Registry and manifest clean-up: `decide`, `modules`, historical groups, duplicate Personnes item, orphan consolidated previews, profile single-tab shell. | Maintainability. | Registry + manifests + tests (`Adr914PhaseANavigationTest`). | Low. | none | S | 6 |
