# ADR-919 — Interface rationalisation, Platform + Company (complete pass)

Architecture kept : **Platform** = shared referentials, JobDomains, SaaS administration · **JobDomain** = trade
configuration and links · **Company** = uses the results. One source of truth per setting. No new page, no new menu.

Method : 107 routes (37 Platform, 70 Company) from the router files ; a browser crawl following the REAL links
(Platform 260 screens as super admin, Company 120 as owner), every tab clicked (149 tab screens), then the same crawl
for 10 Company profiles and 8 Platform operators — any refused page or refused API call reachable from a visible link
is a defect.

## Owner decisions applied

| Decision | Result |
|---|---|
| Presets : Catalogue = shared definitions, JobDomain = associations / conditions / variants, never two editors | already true (ADR-802) : a family recommended by a JobDomain is read-only in Catalogue › Presets and edited only from that JobDomain ; conditional links (convention, territory, category, dates) live in JobDomain › Conventions ; Organisation keeps its specialised editor (one editor, the JobDomain only links it) |
| Contract templates : one home each | shared documentary templates → Platform › Modèles de contrat (one editor, legal governance) ; contract TYPES → product constants (EmploymentContract), no screen ; application → attributes of the template (market, JobDomain) + company copy / default per type in Documents › Modèles (Paramètres RH › Contrats only links there) |
| Referentials : one legal source, views per right, no gigantic list | Conventions collectives : search, filter (used / to review), provisions on demand ; Markets › Règles : search + « à revoir uniquement » ; read-only country view kept only for an operator without Market access |
| Company : no useless technical configuration | raw JSON editor of module settings removed (read by no engine, empty everywhere) ; convention chosen in one place |

## First pass (commit 972265d0)


| Page / place (before) | Problem | Decision | Status |
|---|---|---|---|
| Platform › Référentiels Workforce › **Contrats & modèles** | product constants (contract types, work models, time modes) shown read-only ; nothing to decide | **delete** (the lists live in the code and are used where they matter) | done |
| Référentiels › **Pointage** | read-only copy of the Market rules (prepared / reviewed in Markets › Règles) | **delete** the copy ; kept read-only ONLY for an operator holding the referentials right without Market access (permission preserved) | done |
| Référentiels › **Congés** | default absence types per country, separate from the country | **move** to Markets › [pays] › Règles (« Ressources humaines dans ce pays ») | done |
| Référentiels › **Compatibilité** | Workforce readiness per Market, again separate from the Market | **move** to the same Market card (chip « RH proposable ») | done |
| Référentiels › **Conventions** + **Suivi des conventions** (ADR-918) | two tabs listing the same conventions (review vs supervision) | **merge** : one list — per convention its correspondence, texts, waiting decisions, import, categories and provisions with legal review ; latest runs below | done |
| Platform nav « Référentiels Workforce » | page now has one subject | **rename** « Conventions collectives » (same route, same permissions) | done |
| Company › Paramètres RH › **Temps de travail** (section A « Cadre applicable ») and › **Convention** | the convention chosen in one tab, followed in another | **one place** : the convention (section A of the SAME assistant) lives in the Convention tab ; Temps de travail keeps rhythm / rest / hours / behaviour ; guided assistants keep the full flow ; Home step points to Convention | done |
| Platform › Catalogue › **Presets** · JobDomain › **Configuration initiale** · **/platform/organization-presets** | the same preset families edited from three places (library, JobDomain, organisation presets pages) | **proposal** : edit presets only from the JobDomain (library becomes a read-only index linking to the owning JobDomain ; organisation presets folded into JobDomain › Configuration initiale) | superseded by the owner's decision — see « Owner decisions applied » (nothing moved) |
| Platform › Gouvernance › **Modèles de contrat** | legal templates library outside the Catalogue « Données » group | **proposal** : move under Catalogue › Données next to document types (same permissions) | superseded by the owner's decision — see « Owner decisions applied » (nothing moved) |
| Platform › Paramètres › Notifications vs Messagerie › Notifications | checked : platform notification topics (admin) vs the operator's own notifications | keep (different data) | — |
| Platform › Facturation › Offres vs Catalogue › Offres | checked : billing only links to Catalogue › Plans | keep | — |
| Company navigation, Réglages hub | reworked in phase A (ADR-914.3) ; checked again : entries are links to one page each | keep | — |


## Second pass — corrections

| Place | Defect | Correction |
|---|---|---|
| Links to a module / a company from a tabbed page (company file, Catalogue, JobDomain, dashboard, alerts, module file…) | vue-router reuses the CURRENT tab : /platform/companies/1/modules → /platform/modules/x/**modules** (unknown section) | written as paths (13 files) + invariant test |
| Platform menu « Catalogue » | shown only with a module right ; a trades / documents / presets reader had no way in | menu rights = rights of its tabs (invariant test) |
| Catalogue › Modules | payment providers + routing rules (manage_billing) inside the product catalogue → refused calls for catalogue operators | moved to Paramètres › Facturation (same components, same API) |
| Company file › Facturation | KPI widgets asked without view_dashboard → refused call | asked only with the right |
| Cockpit « Aujourd'hui » | « À décider », « tout voir », « avenants », « signatures » shown to profiles the target refuses (Consultation, Manager, Planning…) | `useCan().canOpen(to)` = the router guard rules (module, permission, anyPermission, structure surface) ; link shown only if it opens |
| Organisation › « Assistant de configuration » | shown to RH-sans-paie (workforce.manage, operational level) → 403 | same check |
| Catalogues › « Exigé pour » chips | link to the position file for a profile without workforce.view → 403 | same check |
| Platform module file | English module names in a French interface | translated name (same as the catalogue) |
| Documentation API | non-numeric id → 500 | 404 |

Second crawl of the 12 affected profiles : **0 refused page, 0 refused call** ; the trades reader reaches 24 screens (was 1).

## To arbitrate (not changed)

- **D-1 Document types edited in two places** — Documents › Outils › Types & réglages and Réglages › Catalogues ›
  Types de documents call the same API (activate, required for everyone, custom types). Proposal : Catalogues is the
  single place (it also shows « exigé pour » per position) ; Documents keeps reminders and AI settings and links to it.
  Needs : adding to Catalogues the edit / archive / delete of custom types and **deciding whether the manual order of
  document types is kept** (used for display order ; only Documents can change it today).
- **D-2 Module settings API** (`/company/modules/{key}/settings`, config_json) : no screen and no reader left ; removal = backend change.
- Remaining anomalies : security alert types and statuses shown as raw codes (Opérations › Sécurité) ; DSN code 9999
  « CC Beta » still listed in the Platform referential (already filtered on Company side) ; two clone operators
  (legal reviewer, usage-only) could not sign in with the recipe password — their views were not crawled.

## Inventory (every route)

| Route | Status | Note |
|---|---|---|
| `/platform/403` | vérifiée, conservée | parcourue, onglets cliqués, aucun 403 ni erreur API |
| `/platform/access/[tab]` | vérifiée, conservée | parcourue, onglets cliqués, aucun 403 ni erreur API |
| `/platform/account/[tab]` | vérifiée, conservée | parcourue, onglets cliqués, aucun 403 ni erreur API |
| `/platform/billing/[tab]` | vérifiée, conservée | parcourue, onglets cliqués, aucun 403 ni erreur API |
| `/platform/billing/consolidated-preview` | vérifiée, conservée | parcourue, onglets cliqués, aucun 403 ni erreur API |
| `/platform/billing/invoices/[id]` | vérifiée, conservée | parcourue, onglets cliqués, aucun 403 ni erreur API |
| `/platform/catalog/[tab]` | simplifiée | menu ouvert à tous les droits de ses onglets (Métiers, Presets, Champs, Documents, Plans) ; paiements sortis de Modules |
| `/platform/communications/[tab]` | vérifiée, conservée | parcourue, onglets cliqués, aucun 403 ni erreur API |
| `/platform/companies/[id]/[[tab]]` | simplifiée | liens modules sans héritage d’onglet ; indicateurs facturation non demandés sans view_dashboard |
| `/platform/companies/create` | vérifiée, conservée | parcourue, onglets cliqués, aucun 403 ni erreur API |
| `/platform/companies/index` | vérifiée, conservée | parcourue, onglets cliqués, aucun 403 ni erreur API |
| `/platform/contract-templates/index` | vérifiée, conservée | emplacement canonique des modèles documentaires partagés |
| `/platform/dashboard/[tab]` | vérifiée, conservée | parcourue, onglets cliqués, aucun 403 ni erreur API |
| `/platform/design-lab/components` | technique | prototype devOnly (ADR-854), hors produit |
| `/platform/design-lab/index` | technique | prototype devOnly (ADR-854), hors produit |
| `/platform/design-lab/matrix` | technique | prototype devOnly (ADR-854), hors produit |
| `/platform/design-lab/widgets` | technique | prototype devOnly (ADR-854), hors produit |
| `/platform/documentation/[slug]` | vérifiée, conservée | identifiant non numérique → 404 (était 500) |
| `/platform/documents/[id]` | vérifiée, conservée | parcourue, onglets cliqués, aucun 403 ni erreur API |
| `/platform/forgot-password` | vérifiée, conservée | parcourue, onglets cliqués, aucun 403 ni erreur API |
| `/platform/index` | alias | → tableau de bord |
| `/platform/jobdomains/[id]/[tab]` | vérifiée, conservée | associations conventions/presets/modules ; liens modules corrigés |
| `/platform/jobdomains/[id]/index` | alias | → onglet du métier |
| `/platform/login` | vérifiée, conservée | parcourue, onglets cliqués, aucun 403 ni erreur API |
| `/platform/markets/[key]` | simplifiée | Règles : reçoit congés par défaut + état RH ; recherche et filtre « à revoir » |
| `/platform/messaging/[tab]` | vérifiée, conservée | parcourue, onglets cliqués, aucun 403 ni erreur API |
| `/platform/modules/[key]/[[tab]]` | simplifiée | titre traduit ; liens de section par chemin |
| `/platform/operations/[tab]` | vérifiée, conservée | parcourue, onglets cliqués, aucun 403 ni erreur API |
| `/platform/organization-presets/[id]` | vérifiée, conservée | idem |
| `/platform/organization-presets/index` | vérifiée, conservée | éditeur spécialisé de la famille Organisation (une seule source, le métier s’y rattache) |
| `/platform/plans/[key]` | vérifiée, conservée | parcourue, onglets cliqués, aucun 403 ni erreur API |
| `/platform/presentation-lab` | technique | prototype devOnly (ADR-854), hors produit |
| `/platform/reset-password` | vérifiée, conservée | parcourue, onglets cliqués, aucun 403 ni erreur API |
| `/platform/settings/[tab]` | fusionnée | Facturation reçoit modules et règles de paiement (droit manage_billing) |
| `/platform/support/[id]` | vérifiée, conservée | parcourue, onglets cliqués, aucun 403 ni erreur API |
| `/platform/users/[id]` | vérifiée, conservée | parcourue, onglets cliqués, aucun 403 ni erreur API |
| `/platform/workforce/referentials/index` | fusionnée | Conventions collectives : conventions + suivi en une liste ; recherche, filtre, dispositions repliées ; copie des règles pays retirée |
| `/company/403` | technique | page de refus |
| `/company/audit/index` | vérifiée, conservée | parcourue, onglets cliqués, aucun 403 ni erreur API |
| `/company/billing/[tab]` | vérifiée, conservée | parcourue, onglets cliqués, aucun 403 ni erreur API |
| `/company/billing/consolidated-preview` | vérifiée, conservée | parcourue, onglets cliqués, aucun 403 ni erreur API |
| `/company/billing/index` | alias | → facturation |
| `/company/billing/invoices/[id]` | vérifiée, conservée | parcourue, onglets cliqués, aucun 403 ni erreur API |
| `/company/billing/pay` | vérifiée, conservée | parcourue, onglets cliqués, aucun 403 ni erreur API |
| `/company/catalogs/[tab]` | à arbitrer | types de documents aussi gérés dans Documents › Types & réglages (même API) ; liens postes vérifiés |
| `/company/design-lab/cockpit` | technique | prototype devOnly (ADR-854), hors produit |
| `/company/design-lab/integrations` | technique | prototype devOnly (ADR-854), hors produit |
| `/company/design-lab/people` | technique | prototype devOnly (ADR-854), hors produit |
| `/company/design-lab/planning` | technique | prototype devOnly (ADR-854), hors produit |
| `/company/design-lab/widgets` | technique | prototype devOnly (ADR-854), hors produit |
| `/company/design-lab/workspace` | technique | prototype devOnly (ADR-854), hors produit |
| `/company/dev-lab` | technique | devOnly, hors périmètre |
| `/company/documents/[tab]` | à arbitrer | Types & réglages = doublon partiel de Catalogues (voir décision D-1) |
| `/company/integrations/index` | vérifiée, conservée | parcourue, onglets cliqués, aucun 403 ni erreur API |
| `/company/members/[id]` | alias | → fiche personne |
| `/company/members/index` | alias | → personnes |
| `/company/module-unavailable` | technique | module indisponible |
| `/company/modules/[key]` | simplifiée | éditeur JSON brut retiré (réglages lus par aucun moteur) |
| `/company/modules/index` | vérifiée, conservée | parcourue, onglets cliqués, aucun 403 ni erreur API |
| `/company/my-deliveries/[id]` | vérifiée, conservée | parcourue, onglets cliqués, aucun 403 ni erreur API |
| `/company/my-deliveries/index` | vérifiée, conservée | parcourue, onglets cliqués, aucun 403 ni erreur API |
| `/company/my-referrals/index` | vérifiée, conservée | parcourue, onglets cliqués, aucun 403 ni erreur API |
| `/company/my-space/[tab]` | vérifiée, conservée | parcourue, onglets cliqués, aucun 403 ni erreur API |
| `/company/notifications/index` | vérifiée, conservée | parcourue, onglets cliqués, aucun 403 ni erreur API |
| `/company/people/[personRef]/[[tab]]` | vérifiée, conservée | parcourue, onglets cliqués, aucun 403 ni erreur API |
| `/company/people/hr` | alias | → personnes |
| `/company/people/index` | alias | → personnes |
| `/company/people/roles` | vérifiée, conservée | parcourue, onglets cliqués, aucun 403 ni erreur API |
| `/company/plan` | alias | → facturation/plan |
| `/company/profile/[tab]` | vérifiée, conservée | parcourue, onglets cliqués, aucun 403 ni erreur API |
| `/company/roles` | alias | → personnes/rôles |
| `/company/settings/index` | vérifiée, conservée | parcourue, onglets cliqués, aucun 403 ni erreur API |
| `/company/shipments/[id]` | vérifiée, conservée | parcourue, onglets cliqués, aucun 403 ni erreur API |
| `/company/shipments/create` | vérifiée, conservée | parcourue, onglets cliqués, aucun 403 ni erreur API |
| `/company/shipments/index` | vérifiée, conservée | parcourue, onglets cliqués, aucun 403 ni erreur API |
| `/company/support/[id]` | vérifiée, conservée | parcourue, onglets cliqués, aucun 403 ni erreur API |
| `/company/support/index` | vérifiée, conservée | parcourue, onglets cliqués, aucun 403 ni erreur API |
| `/company/workflows/[id]` | vérifiée, conservée | parcourue, onglets cliqués, aucun 403 ni erreur API |
| `/company/workflows/index` | vérifiée, conservée | parcourue, onglets cliqués, aucun 403 ni erreur API |
| `/company/workforce/cockpit/index` | simplifiée | liens vers pages refusées masqués (canOpen) |
| `/company/workforce/communications/index` | vérifiée, conservée | parcourue, onglets cliqués, aucun 403 ni erreur API |
| `/company/workforce/configuration` | alias | → paramètres RH |
| `/company/workforce/contract/templates` | alias | → documents/modèles |
| `/company/workforce/contracts/index` | vérifiée, conservée | parcourue, onglets cliqués, aucun 403 ni erreur API |
| `/company/workforce/documents/index` | alias | → documents |
| `/company/workforce/dsn/[id]` | vérifiée, conservée | parcourue, onglets cliqués, aucun 403 ni erreur API |
| `/company/workforce/dsn/index` | vérifiée, conservée | parcourue, onglets cliqués, aucun 403 ni erreur API |
| `/company/workforce/employees/[id]` | alias | → fiche personne |
| `/company/workforce/employees/index` | alias | → personnes |
| `/company/workforce/hiring/[id]` | vérifiée, conservée | parcourue, onglets cliqués, aucun 403 ni erreur API |
| `/company/workforce/hiring/index` | vérifiée, conservée | parcourue, onglets cliqués, aucun 403 ni erreur API |
| `/company/workforce/index` | alias | → accueil |
| `/company/workforce/leave/[[tab]]` | vérifiée, conservée | parcourue, onglets cliqués, aucun 403 ni erreur API |
| `/company/workforce/me` | vérifiée, conservée | parcourue, onglets cliqués, aucun 403 ni erreur API |
| `/company/workforce/onboarding` | vérifiée, conservée | parcourue, onglets cliqués, aucun 403 ni erreur API |
| `/company/workforce/organization/[tab]` | simplifiée | Assistant affiché seulement s’il s’ouvre |
| `/company/workforce/organization/positions/[id]/[[tab]]` | vérifiée, conservée | parcourue, onglets cliqués, aucun 403 ni erreur API |
| `/company/workforce/payroll/[[tab]]` | vérifiée, conservée | parcourue, onglets cliqués, aucun 403 ni erreur API |
| `/company/workforce/payroll/[id]` | vérifiée, conservée | parcourue, onglets cliqués, aucun 403 ni erreur API |
| `/company/workforce/planning/index` | vérifiée, conservée | parcourue, onglets cliqués, aucun 403 ni erreur API |
| `/company/workforce/referrals/[[tab]]` | vérifiée, conservée | parcourue, onglets cliqués, aucun 403 ni erreur API |
| `/company/workforce/requests/index` | vérifiée, conservée | parcourue, onglets cliqués, aucun 403 ni erreur API |
| `/company/workforce/requirements/index` | vérifiée, conservée | parcourue, onglets cliqués, aucun 403 ni erreur API |
| `/company/workforce/settings/[tab]` | fusionnée | convention dans le seul onglet Convention |
| `/company/workforce/signature/index` | alias | → documents/signatures |
| `/company/workforce/time/[[tab]]` | vérifiée, conservée | parcourue, onglets cliqués, aucun 403 ni erreur API |
| `/company/workforce/time/[id]` | vérifiée, conservée | parcourue, onglets cliqués, aucun 403 ni erreur API |

## Captures
`before-*.jpg` / `after-*.jpg` (desktop and phone) in this folder.
