# Audit UI 962 — 01 · Inventaire de l'espace Platform (administration SaaS)

> Audit **en lecture seule** du code au 2026-12-09 (branche `dev`, HEAD `6829f014`). Périmètre : `resources/js/pages/platform/**` (37 pages routées + 137 sous-composants `_*.vue`).
> Sources : `definePage()` de chaque page, imports réels (recherche exhaustive dans `resources/js`), menu produit par `NavBuilder::forAdmin(null)` (exécuté via tinker) et `navItems` des manifestes `app/Modules/Platform/**/*Module.php`, libellés `resources/js/plugins/i18n/locales/fr.json`.
> Les constats sont **visibles dans le code** ; aucun n'a été vérifié en navigateur (recette visuelle = étape suivante).

## 0. Menu Platform réel (`NavBuilder::forAdmin`)

| Groupe (fr) | Entrée (fr, `nav.platform.*`) | Route cible | Permission nav |
|---|---|---|---|
| Cockpit | Tableau de bord | `platform-dashboard-tab` (overview) | `view_dashboard` |
| Cockpit | Messagerie | `platform-messaging-tab` (inbox) | `manage_email` |
| Clients | Entreprises | `platform-companies` | any `view_companies`, `create_companies` |
| Clients | Communications | `platform-communications-tab` (support) | any `manage_support`, `assign_support` |
| Finance | Facturation | `platform-billing-tab` (overview) | `view_billing` |
| Gouvernance | Catalogue | `platform-catalog-tab` (modules) | any de 10 permissions (modules, jobdomains, presets, champs, documents, plans, revue juridique) |
| Gouvernance | Gestion des accès | `platform-access-tab` (users) | any `manage_platform_users`, `manage_roles`, `view_audit_logs` |
| Gouvernance | Modèles de contrat | `platform-contract-templates` | any `manage_jobdomains`, `view_jobdomains` |
| Configuration | Paramètres | `platform-settings-tab` (general) | any de 7 permissions |
| Système | Opérations | `platform-operations-tab` (health) | any de 8 permissions |
| Menu avatar | Mon compte | `platform-account-tab` (account) | — |
| Pied de page | Support / Centre d'aide | `platform-communications-tab` / `href: /help-center` | `manage_support` / — |

9 entrées latérales + 1 avatar + 2 liens de pied de page. Toutes les cibles existent.

## 1. Pages routées

Légende : **L** = lignes du fichier de la page ; **Σ** = lignes page + tous ses sous-composants (récursif). Permissions : `perm` = `meta.permission` (un tableau = « l'une de »), `any` = `meta.anyPermission`. Toutes les pages authentifiées déclarent `layout: 'platform'` et les 3 pages d'auth `layout: 'blank'` → **BMUI-001 respecté partout**.

| ID | Route | Fichier | Rôle | Permission(s) | Entrée de menu | Compose (`_*.vue`) | Liens sortants | Problèmes ergonomiques visibles dans le code |
|---|---|---|---|---|---|---|---|---|
| P-001 | `/platform` | `index.vue` (36) | Répartiteur : redirige vers le dashboard, sinon 1ʳᵉ entrée autorisée, sinon Mon compte | aucune (module `platform.dashboard`) | hors menu (racine) | — | dashboard, account | Page vide (`<div />`) — OK, purement technique. |
| P-002 | `/platform/403` | `403.vue` (31) | Accès refusé | aucune | hors menu | — (`AppAccessState`) | — | Pas de `module` déclaré (seule page authentifiée sans). |
| P-003 | `/platform/access/:tab` | `access/[tab].vue` (76) | Hub accès : utilisateurs plateforme, rôles, journaux | any `manage_platform_users`, `manage_roles`, `view_audit_logs` | Gouvernance › Gestion des accès | `_UsersTab`, `_RolesTab` (→`_PermissionDetail`), `_PlatformLogsTab` | users/[id] | Onglet « Logs plateforme » (anglicisme) ; journal d'audit éclaté sur 4 écrans (cf. §5). `_RolesTab` = 2 tiroirs à largeur fixe 450/500. |
| P-004 | `/platform/account/:tab` | `account/[tab].vue` (74) | Profil personnel : compte, sécurité (MFA, mots de passe), notifications | aucune (module `platform.settings`) | Menu avatar › Mon compte | `_AccountGeneral`, `_AccountSecurity`, `_AccountNotifications` | — | `_AccountSecurity` = 4 dialogues ; `_AccountNotifications` : `<th style="width: 400px">` + `VTable` sans gestion mobile ni état vide. 3ᵉ écran « Notifications » de la plateforme (cf. §5). |
| P-005 | `/platform/billing/:tab` | `billing/[tab].vue` (252, Σ 6 750) | Hub facturation SaaS : 15 pages en 5 groupes (vue d'ensemble, abonnements, factures/paiements, offres, contrôle) | perm `view_billing` (coupons / revue tarifaire : `manage_billing`) | Finance › Facturation | 15 onglets (cf. P-005.a→o) | settings/billing, catalog/plans, invoices/[id], consolidated-preview, companies/[id] | **Écran le plus lourd de la plateforme** (Σ 6 750 l.) ; **2 niveaux d'onglets** (groupes pilules + pages) ; 15 pages dont 5 « contrôle » très techniques (Forensique, Gouvernance, Grand livre, Récupération, Anomalies & rapprochement) ; `_BillingInvoicesTab` 1 071 l. et 5 dialogues ; paramètres de facturation renvoyés dans Paramètres (P-034) → fonction coupée en deux. |
| P-006 | `/platform/billing/consolidated-preview` | `billing/consolidated-preview.vue` (281) | Simulation de facture consolidée d'une entreprise (`?company=`) | perm `view_billing` | hors menu (lien depuis Factures) | — | invoices/[id] | Atteignable seulement par un lien de ligne dans `_BillingInvoicesTab` ; absent de la fiche entreprise › Facturation ; `VTable` sans état vide. |
| P-007 | `/platform/billing/invoices/:id` | `billing/invoices/[id].vue` (825) | Détail facture (lignes, paiements, avoirs, grand livre, snapshot) | perm `view_billing` | hors menu (Facturation) | — | billing | 825 l., 5 tableaux sur une page ; non relié depuis la fiche entreprise (les factures y ouvrent l'URL du prestataire de paiement). |
| P-008 | `/platform/catalog/:tab` | `catalog/[tab].vue` (99, Σ 3 449) | Hub catalogue : modules, plans, métiers, presets, champs, documents (3 groupes) | any de 10 permissions | Gouvernance › Catalogue | `_CatalogModules`, `_CatalogPlans`, `_CatalogJobdomains`, `_CatalogPresets` (→`_PresetEditorDialog`), `_CatalogFields`, `_CatalogDocuments` | modules/[key], plans/[key], jobdomains/[id], organization-presets, documents/[id] | Libellé « Presets » (jargon) ; « Domaines d'activité » (onglet) vs « Métiers » (groupe, en-têtes) pour le même objet ; sous-onglets internes (Champs : 2, Modules : 2, Documents : 3) → 3 niveaux ; `_PresetEditorDialog` 980 px de large. |
| P-009 | `/platform/communications/:tab` | `communications/[tab].vue` (82) | Support (tickets + file d'assignation) et documentation (articles) | any `manage_support`, `assign_support`, `manage_documentation` | Clients › Communications | `_CommunicationsSupport`, `_SupportAssignmentQueue`, `_CommunicationsDocumentation` | support/[id], documentation/[slug] | **Entrée de menu plus restrictive que la page** : un gestionnaire `manage_documentation` sans droit support n'a pas d'entrée de menu. `_CommunicationsDocumentation` 738 l., 4 sous-onglets, 2 tiroirs, 4 `VDataTable` sans état vide. « Messagerie » (e-mail) est dans un autre groupe (Cockpit). |
| P-010 | `/platform/companies` | `companies/index.vue` (115) | Liste des entreprises clientes + utilisateurs d'entreprises + journaux d'entreprises | any `view_companies`, `create_companies` | Clients › Entreprises | `_CompaniesTab`, `_MyCreatedCompanies`, `_MembersTab`, `_CompanyLogsTab` | companies/create, companies/[id] | `_CompaniesTab` (`VDataTableServer`, 592 l.) sans slot `no-data` ; recherche « par nom ou slug » (jargon) ; onglets transverses « Utilisateurs d'entreprise » / « Logs entreprises » doublonnent les onglets de la fiche (P-011). |
| P-011 | `/platform/companies/:id/:tab?` | `companies/[id]/[[tab]].vue` (1 407, Σ 3 817) | Fiche entreprise : synthèse, onboarding, configuration, facturation, modules, membres, activité | any `view_companies`, `create_companies` | hors menu (Entreprises actif) | `_CompanyBioPanel`, `_CompanyLifecycleCard`, `_CompanyOnboardingTab`, `_CompanyBillingTab` (→`_CompanyDeferredPaymentCard`), `_CompanyMembersTab`, `_CompanyActivityTab` | modules/[key], companies | **2ᵉ plus gros fichier (1 407 l.)** : onglets Synthèse/Configuration/Modules codés en ligne ; 7 onglets + 3 dialogues ; `_CompanyBillingTab` 1 155 l., 4 dialogues, 2 tableaux sans état vide, liens externes prestataire au lieu des écrans internes ; `<td style="width:100px">` répétés. |
| P-012 | `/platform/companies/create` | `companies/create.vue` (597, Σ 1 551) | Assistant de création d'entreprise (7 étapes) | perm `create_companies` | hors menu (Entreprises actif) | `_CreateStepActivity`, `_CreateConventionBlock`, `_CreateStepSubscription`, `_CreateStepModules`, `_CreateStepAdministrator`, `_CreateStepInitialization`, `_CreateStepSummary` | companies, companies/[id] | Seul écran Platform avec gestion mobile explicite (`useDisplay`). RAS majeur. |
| P-013 | `/platform/contract-templates` | `contract-templates/index.vue` (279) | Catalogue des modèles de contrat (Tiptap, cycle de vie, gouvernance juridique) | perm [`manage_jobdomains`, `view_jobdomains`] | Gouvernance › Modèles de contrat | — (`ContractEditor` partagé) | — | Doublon fonctionnel avec Métier › Contrats (P-023) ; sous-titre « par Market et JobDomain » (jargon) ; dialogue 640 px fixe. |
| P-014 | `/platform/dashboard/:tab` | `dashboard/[tab].vue` (100) | Cockpit : vue d'ensemble, activité (audit), parcours d'inscription | perm `view_dashboard` (activité : `view_audit_logs`, funnel : `view_usage_monitoring`) | Cockpit › Tableau de bord | `_DashboardOverview`, `_DashboardActivity`, `_DashboardFunnel` + widgets `billing/_Last*Widget` via `widgetComponentMap.js` | billing, companies/create, operations, invoices/[id], users/[id] | Libellé fr « …(ADR-849) » affiché (`platform.widgets.signupsDesc`) ; 11 anciens widgets billing + 4 widgets IA orphelins (remplacés par `views/platform-dashboard/cockpit`). |
| P-015 | `/platform/design-lab` | `design-lab/index.vue` (91) | Labo design (DEV) : sommaire | perm `view_dashboard`, `devOnly` | hors menu | — | design-lab/*, presentation-lab, `/ui-lab`, `/company/dev-lab` | Outil interne ; affiche des numéros d'ADR (normal pour un labo). Pas de `module`. |
| P-016 | `/platform/design-lab/components` | `design-lab/components.vue` (391) | Labo : composants partagés | perm `view_dashboard`, `devOnly` | hors menu | — | — | Outil interne. |
| P-017 | `/platform/design-lab/matrix` | `design-lab/matrix.vue` (18) | Labo : matrice des widgets (données réelles) | perm `view_dashboard`, `devOnly` | hors menu | — | — | Outil interne. |
| P-018 | `/platform/design-lab/widgets` | `design-lab/widgets.vue` (170) | Labo : bibliothèque de widgets (tailles fixes 300→1100 px) | perm `view_dashboard`, `devOnly` | hors menu | — | presentation-lab | Outil interne. |
| P-019 | `/platform/documentation/:slug` | `documentation/[slug].vue` (357) | Éditeur d'un article / thème de documentation | perm `manage_documentation` | hors menu (Communications actif) | — | communications | Tiroir 600 px ; `VDataTable` sans état vide. |
| P-020 | `/platform/documents/:id` | `documents/[id].vue` (448) | Fiche d'un type de document du catalogue | perm [`manage_document_catalog`, `view_document_catalog`] | hors menu (Catalogue actif) | — | catalog | Formulaire long sans sous-composant ; libellés « Formats », « Tags » (anglicismes). |
| P-021 | `/platform/forgot-password` | `forgot-password.vue` (168) | Mot de passe oublié | public, `layout: 'blank'` | hors menu (auth) | — | login | Carte 468 px (max) — RAS. |
| P-022 | `/platform/jobdomains/:id` | `jobdomains/[id]/index.vue` (24) | Redirection héritée vers `…/:id/:tab` (anciens `?tab=`) | any `manage_jobdomains`, `view_jobdomains`, `review_market_rules_legal` | hors menu | — | jobdomains/[id]/[tab] | Page stub (`<div />`) maintenue pour compatibilité. |
| P-023 | `/platform/jobdomains/:id/:tab` | `jobdomains/[id]/[tab].vue` (1 286, Σ 6 495) | Centre de configuration d'un métier : 5 espaces (Modules, Fonctions, Contrats, Règles de travail, Dossier) regroupant 7 sections | any `manage_jobdomains`, `view_jobdomains`, `review_market_rules_legal` | hors menu (Catalogue actif) | 17 sous-composants (cf. P-023.a→q) | catalog, markets/[key], modules/[key], organization-presets | **2ᵉ écran le plus lourd (Σ 6 495 l., 18 composants)** ; table de correspondance de ~17 anciennes adresses (`SPACE_OF`) = signe de 4 refontes successives (ADR-797/799/919/921/930/934) ; exceptions en dialogue + aperçu Company en panneau + configurateur en tiroir qui ouvre lui-même un dialogue (`_MarketRuleReviewDialog` 820 px) → **empilement tiroir › dialogue** ; nombreux libellés « preset », « Configuration historique », « bibliothèque de départ » ; largeurs fixes 760/860 px. |
| P-024 | `/platform/login` | `login.vue` (257) | Connexion Platform | public, `layout: 'blank'` | hors menu (auth) | — | forgot-password | RAS. |
| P-025 | `/platform/markets/:key` | `markets/[key].vue` (734, Σ 1 885) | Fiche pays (Market) : général, statuts juridiques, langues, règles datées, entreprises | any `manage_markets`, `view_markets`, `publish_market_rules` | **hors menu** (Paramètres actif) | `_MarketGeography`, `_MarketRules` (→`_MarketLawImport`, `_Rule*`), `_MarketWorkforceDefaults` | companies/[id], catalog, settings/international, workforce/referentials | Référentiel réglementaire (SMIC, PASS, règles légales) **enfoui à 3 niveaux** : Paramètres › International › Marchés › fiche ; bouton retour des profils lecture seule pointe vers `platform-workforce-referentials`, **page-stub qui redirige** vers Catalogue › Métiers (rebond) ; onglet « Langues » doublonne Paramètres › International › Langues ; pas de composant d'en-tête commun (`AppPageHeader` absent). |
| P-026 | `/platform/messaging/:tab` | `messaging/[tab].vue` (94, Σ 5 295) | Messagerie e-mail : boîte de réception, templates, orchestration, notifications, logs, santé, paramètres SMTP/IMAP | perm `manage_email` | Cockpit › Messagerie | 10 sous-composants (cf. P-026.a→j) | — | 7 onglets / 3 groupes ; libellés anglais « Templates », « Orchestration », « Logs » ; boîte de réception 851 l. ; `_EmailTemplatesTab` et `_EmailOrchestrationTab` = `VTable` sans état vide ; onglet « Notifications » doublonne Paramètres › Notifications et Mon compte › Notifications. |
| P-027 | `/platform/modules/:key/:tab?` | `modules/[key]/[[tab]].vue` (1 683) | Fiche module : général, fonctionnalités, dépendances, permissions, commercialisation, sociétés, avancé | perm [`manage_modules`, `view_modules`] | hors menu (Catalogue actif) | aucun (monolithe) | catalog, jobdomains/[id], companies/[id] | **Plus gros fichier Platform (1 683 l.) sans aucun sous-composant** ; section « Avancé » = éditeurs JSON bruts (`addon_pricing (JSON)`, `settings_schema (JSON)`), libellés « Slug », « manifest », « default_modules », « jobdomain » exposés. |
| P-028 | `/platform/operations/:tab` | `operations/[tab].vue` (116, Σ 4 119) | Exploitation : santé, temps réel, alertes, sécurité, consommation, IA, automatisations, intégrations | any de 8 permissions | Système › Opérations | 15 sous-composants (cf. P-028.a→o) | billing, companies/[id], invoices/[id], support/[id] | 8 onglets / 4 groupes + IA à 4 sous-onglets (**3 niveaux**) ; libellés « Providers », « Routing », « Queue », « scheduler » ; en-tête de colonne `t('realtime.topics')` pointe sur un **objet** i18n → la clé brute s'affiche ; `_OperationsAlerts` 737 l., `_OperationsAutomations` 722 l. |
| P-029 | `/platform/organization-presets` | `organization-presets/index.vue` (280) | Catalogue des presets d'organisation (départements/postes) | perm [`manage_jobdomains`, `view_jobdomains`] | **hors menu** (Catalogue actif) | — | organization-presets/[id] | Retiré du menu (ADR-802) mais toujours page autonome ; 3ᵉ endroit où l'on gère des « presets » (Catalogue › Presets, Métier › Règles › presets) ; libellés « Preset », « Secteur (JobDomain) ». |
| P-030 | `/platform/organization-presets/:id` | `organization-presets/[id].vue` (400) | Éditeur visuel d'un preset d'organisation | perm [`manage_jobdomains`, `view_jobdomains`] | hors menu (Catalogue actif) | — | organization-presets | Pas d'`AppPageHeader` (en-tête incohérent avec P-029). |
| P-031 | `/platform/plans/:key` | `plans/[key].vue` (765) | Fiche plan tarifaire : infos commerciales, fonctionnalités, limites, modules, migration tarifaire | perm `manage_plans` | hors menu (Catalogue actif) | `_PlanModules`, `_TariffMigrationWizard` | catalog, companies/[id], modules/[key] | Assistant de migration en dialogue 780 px ; plans gérés dans Catalogue alors que leur revue (« Abonnements à vérifier ») est dans Facturation. |
| P-032 | `/platform/presentation-lab` | `presentation-lab.vue` (68) | Banc de recette visuelle du rendu adaptatif (DEV) | **aucune permission**, `devOnly` | hors menu | — | — | Seule page authentifiée sans permission ni garde métier (DEV uniquement). Remplacée par design-lab/widgets selon P-015. |
| P-033 | `/platform/reset-password` | `reset-password.vue` (246) | Réinitialisation du mot de passe | public, `layout: 'blank'` | hors menu (auth) | — | login | Pas de `unauthenticatedOnly` (contrairement à login/forgot). |
| P-034 | `/platform/settings/:tab` | `settings/[tab].vue` (162, Σ 5 880) | Paramètres : identité/thème, sessions, maintenance, facturation, notifications, international, feature flags | any de 7 permissions | Configuration › Paramètres | 15 sous-composants (cf. P-034.a→o) | settings (interne) | **Jusqu'à 4 niveaux d'onglets** : groupes › International › Traductions › Matrice/Surcharges/Import-Export ; groupe « Facturation et notifications » mélange deux sujets ; `_SettingsBilling` 905 l. embarque modules et règles de paiement (fichiers de `modules/`) ; onglet « Feature Flags » en anglais ; Marchés (référentiel légal) rangé ici. |
| P-035 | `/platform/support/:id` | `support/[id].vue` (482) | Ticket de support : conversation, réponse / note interne | perm `manage_support` | hors menu (Communications actif) | — | communications | `assign_support` atteint la file mais pas le ticket (permission page = `manage_support` seul) — à confirmer côté produit. |
| P-036 | `/platform/users/:id` | `users/[id].vue` (535) | Fiche utilisateur plateforme : général, champs personnalisés, identifiants | perm `manage_platform_users` | hors menu (Gestion des accès actif) | — (`DynamicFormRenderer`) | access/users | Dialogue 500 px ; RAS majeur. |
| P-037 | `/platform/workforce/referentials` | `workforce/referentials/index.vue` (21) | Ancienne page « Référentiels Workforce » → redirection vers Catalogue › Métiers | any de 5 permissions | hors menu | — | catalog | **Page morte** conservée pour d'anciens liens ; encore utilisée comme cible « retour » par P-025. Libellé `nav.platform.workforceReferentials` orphelin. |

## 2. Sous-composants `_*.vue`

Règle d'attache : le composant est rattaché à la page routée qui l'atteint (directement ou via un autre `_*.vue`) ; s'il est partagé, à la **première page dans l'ordre des chemins**, l'autre usage est indiqué. Les orphelins (importés nulle part dans `resources/js`) portent l'ID `P-000.x`.

| ID | Fichier | Lignes | Parent | Nature | Remarques |
|---|---|---|---|---|---|
| P-003.a | `access/_UsersTab.vue` | 512 | P-003 | onglet Utilisateurs | 1 tiroir, `VDataTable` |
| P-003.b | `access/_RolesTab.vue` | 427 | P-003 | onglet Rôles | 2 tiroirs 450/500 px |
| P-003.c | `access/_PermissionDetail.vue` | 121 | P-003 via `_RolesTab` | panneau détail permission | — |
| P-003.d | `access/_PlatformLogsTab.vue` | 202 | P-003 | onglet Journaux plateforme | doublon structurel de `_CompanyLogsTab` |
| P-004.a | `account/_AccountGeneral.vue` | 124 | P-004 | onglet Compte | — |
| P-004.b | `account/_AccountSecurity.vue` | 594 | P-004 | onglet Sécurité | 4 dialogues (600/450 px) |
| P-004.c | `account/_AccountNotifications.vue` | 283 | P-004 | onglet Notifications | `th` 400 px fixe, pas d'état vide |
| P-005.a | `billing/_BillingDashboard.vue` | 577 | P-005 | page Tableau de bord facturation | doublon partiel du cockpit (P-014) |
| P-005.b | `billing/_BillingSubscriptionsTab.vue` | 356 | P-005 | page Abonnements | 1 dialogue |
| P-005.c | `billing/_BillingTariffReviewTab.vue` | 189 | P-005 | page Abonnements à vérifier | dialogue 560 px |
| P-005.d | `billing/_BillingInvoicesTab.vue` | 1 071 | P-005 | page Factures | **5 dialogues**, 1 071 l. |
| P-005.e | `billing/_BillingPaymentsTab.vue` | 179 | P-005 | page Paiements | — |
| P-005.f | `billing/_BillingScheduledDebitsTab.vue` | 257 | P-005 | page Prélèvements programmés | — |
| P-005.g | `billing/_BillingDunningTab.vue` | 538 | P-005 | page Relances | 3 dialogues |
| P-005.h | `billing/_BillingCreditNotesTab.vue` | 175 | P-005 | page Avoirs | — |
| P-005.i | `billing/_BillingWalletsTab.vue` | 128 | P-005 | page Portefeuilles | — |
| P-005.j | `billing/_BillingCouponsTab.vue` | 701 | P-005 | page Coupons | 1 tiroir + 1 dialogue |
| P-005.k | `billing/_BillingReconciliationTab.vue` | 139 | P-005 | page Anomalies & rapprochement | 3 `VTable` sans état vide |
| P-005.l | `billing/_BillingRecovery.vue` | 707 | P-005 | page Récupération | jargon webhook/payload/cron ; dialogue 720 px |
| P-005.m | `billing/_BillingForensicsTab.vue` | 572 | P-005 | page Forensique | « snapshot » |
| P-005.n | `billing/_BillingGovernanceTab.vue` | 498 | P-005 | page Gouvernance | 4 tableaux |
| P-005.o | `billing/_BillingLedgerTab.vue` | 411 | P-005 | page Grand livre | 2 `VDataTable` sans état vide |
| P-008.a | `modules/_CatalogModules.vue` | 497 | P-008 | onglet Modules | sous-onglets company/platform |
| P-008.b | `catalog/_CatalogPlans.vue` | 328 | P-008 | onglet Plans | — |
| P-008.c | `jobdomains/_CatalogJobdomains.vue` | 261 | P-008 | onglet Domaines d'activité | placeholder `mon_domaine` (clé technique) |
| P-008.d | `catalog/_CatalogPresets.vue` | 460 | P-008 | onglet Presets | lien vers éditeur dédié P-029 |
| P-008.e | `catalog/_PresetEditorDialog.vue` | 695 | P-008 via `_CatalogPresets` | dialogue éditeur de preset (980 px) | **partagé** avec P-023 (`_JobdomainPresetTab`) |
| P-008.f | `catalog/_CatalogFields.vue` | 696 | P-008 | onglet Champs | 2 sous-onglets ; « portée platform_user » |
| P-008.g | `documents/_CatalogDocuments.vue` | 413 | P-008 | onglet Documents | 3 sous-onglets |
| P-009.a | `communications/_CommunicationsSupport.vue` | 303 | P-009 | onglet Support | — |
| P-009.b | `communications/_SupportAssignmentQueue.vue` | 137 | P-009 | file d'assignation | — |
| P-009.c | `communications/_CommunicationsDocumentation.vue` | 738 | P-009 | onglet Documentation | 4 sous-onglets, 2 tiroirs, pas d'état vide |
| P-010.a | `companies/_CompaniesTab.vue` | 592 | P-010 | onglet Entreprises | `VDataTableServer` sans `no-data` |
| P-010.b | `companies/_MyCreatedCompanies.vue` | 84 | P-010 | liste « mes entreprises créées » (opérateur de création) | — |
| P-010.c | `companies/_MembersTab.vue` | 184 | P-010 | onglet Utilisateurs d'entreprise | doublon de P-011.f |
| P-010.d | `companies/_CompanyLogsTab.vue` | 203 | P-010 | onglet Logs entreprises | doublon de P-003.d / P-011.g |
| P-011.a | `companies/_CompanyBioPanel.vue` | 248 | P-011 | panneau identité | — |
| P-011.b | `companies/_CompanyLifecycleCard.vue` | 305 | P-011 | carte cycle de vie | dialogue 560 px |
| P-011.c | `companies/_CompanyOnboardingTab.vue` | 258 | P-011 | onglet Onboarding | pas d'état vide |
| P-011.d | `companies/_CompanyBillingTab.vue` | 1 155 | P-011 | onglet Facturation | **1 155 l.**, 4 dialogues, liens externes prestataire |
| P-011.e | `companies/_CompanyDeferredPaymentCard.vue` | 120 | P-011 via `_CompanyBillingTab` | carte paiement différé | dialogue 480 px |
| P-011.f | `companies/_CompanyMembersTab.vue` | 167 | P-011 | onglet Membres | — |
| P-011.g | `companies/_CompanyActivityTab.vue` | 157 | P-011 | onglet Activité | pas d'état vide |
| P-012.a | `companies/_CreateStepActivity.vue` | 113 | P-012 | étape Activité | — |
| P-012.b | `companies/_CreateConventionBlock.vue` | 125 | P-012 | bloc convention | — |
| P-012.c | `companies/_CreateStepSubscription.vue` | 143 | P-012 | étape Abonnement | — |
| P-012.d | `companies/_CreateStepModules.vue` | 184 | P-012 | étape Modules | — |
| P-012.e | `companies/_CreateStepAdministrator.vue` | 102 | P-012 | étape Administrateur | — |
| P-012.f | `companies/_CreateStepInitialization.vue` | 136 | P-012 | étape Initialisation | — |
| P-012.g | `companies/_CreateStepSummary.vue` | 151 | P-012 | étape Récapitulatif | — |
| P-014.a | `dashboard/_DashboardOverview.vue` | 409 | P-014 | onglet Vue d'ensemble | 1 dialogue + 1 tiroir |
| P-014.b | `dashboard/_DashboardActivity.vue` | 475 | P-014 | onglet Activité (audit) | 4ᵉ vue d'audit |
| P-014.c | `dashboard/_DashboardFunnel.vue` | 261 | P-014 | onglet Parcours d'inscription | — |
| P-014.d | `billing/_LastInvoicesWidget.vue` | 25 | P-014 via `components/dashboard/widgetComponentMap.js` | widget dernières factures | rangé dans `billing/` mais servi au cockpit |
| P-014.e | `billing/_LastPaymentsWidget.vue` | 25 | P-014 via `widgetComponentMap.js` | widget derniers paiements | idem |
| P-014.f | `billing/_LastRefundsWidget.vue` | 25 | P-014 via `widgetComponentMap.js` | widget derniers remboursements | idem |
| P-014.g | `billing/_RecentListWidgetShell.vue` | 89 | P-014 via `_Last*Widget` | coque de liste | — |
| P-023.a | `jobdomains/_JobdomainConfigurator.vue` | 359 | P-023 | configurateur (tiroir 720 px) | ouvre `_MarketRuleReviewDialog` |
| P-023.b | `jobdomains/_JobdomainActivities.vue` | 541 | P-023 via `_JobdomainConfigurator` | activités / justification | dialogue 560 px |
| P-023.c | `jobdomains/_MarketRuleReviewDialog.vue` | 210 | P-023 via `_JobdomainConfigurator` | dialogue revue juridique (820 px) | **dialogue dans un tiroir** |
| P-023.d | `jobdomains/_ConventionLegal.vue` | 521 | P-023 (+ via configurateur) | conventions / référentiel légal | 2 dialogues 520 px |
| P-023.e | `jobdomains/_JobdomainConventions.vue` | 296 | P-023 | section conventions | « Presets selon la convention » |
| P-023.f | `jobdomains/_JobdomainClassifications.vue` | 105 | P-023 | classifications | — |
| P-023.g | `jobdomains/_JobdomainFunctions.vue` | 519 | P-023 | fonctions métier | dialogue 760 px |
| P-023.h | `jobdomains/_JobdomainContractDialog.vue` | 421 | P-023 via `_JobdomainFunctions` / `_JobdomainContracts` | dialogue contrat type (fullscreen) | — |
| P-023.i | `jobdomains/_JobdomainContracts.vue` | 141 | P-023 | espace Contrats | doublon de P-013 |
| P-023.j | `jobdomains/_JobdomainCompanyFields.vue` | 356 | P-023 | espace Dossier (champs) | — |
| P-023.k | `jobdomains/_JobdomainPresetTab.vue` | 292 | P-023 | presets du métier | ouvre P-008.e |
| P-023.l | `jobdomains/_JobdomainExceptions.vue` | 75 | P-023 | exceptions (dans un dialogue) | — |
| P-023.m | `jobdomains/_JobdomainCompanyPreview.vue` | 211 | P-023 | aperçu Company (panneau) | — |
| P-023.n | `jobdomains/_JobdomainAdvanced.vue` | 380 | P-023 | avancé (configuration historique vs presets) | jargon « parité », « historique » ; largeur 760 px |
| P-023.o | `markets/_RuleAnomalies.vue` | 41 | P-023 via `_ConventionLegal` | badge anomalies de règle | **partagé** avec P-025 (`_MarketRules`) |
| P-023.p | `markets/_RuleAutoEvidence.vue` | 22 | P-023 via `_ConventionLegal` | preuve de vérification automatique | **partagé** avec P-025 |
| P-023.q | `markets/_RuleConsumers.vue` | 24 | P-023 via `_ConventionLegal` | consommateurs d'une règle | **partagé** avec P-025 |
| P-025.a | `markets/_MarketGeography.vue` | 203 | P-025 | géographie | — |
| P-025.b | `markets/_MarketRules.vue` | 688 | P-025 | règles datées du pays | 2 dialogues |
| P-025.c | `markets/_MarketLawImport.vue` | 103 | P-025 via `_MarketRules` | import de texte légal | — |
| P-025.d | `markets/_MarketWorkforceDefaults.vue` | 70 | P-025 | défauts Workforce du pays | `VTable` sans état vide |
| P-026.a | `email/_EmailInboxTab.vue` | 851 | P-026 | Boîte de réception (app Vuexy e-mail) | responsive (media queries) |
| P-026.b | `email/_EmailLeftSidebar.vue` | 144 | P-026 via `_EmailInboxTab` | barre latérale | — |
| P-026.c | `email/_EmailView.vue` | 649 | P-026 via `_EmailInboxTab` | lecture d'un e-mail | — |
| P-026.d | `email/_EmailCompose.vue` | 605 | P-026 via `_EmailInboxTab` | rédaction | — |
| P-026.e | `email/_EmailTemplatesTab.vue` | 682 | P-026 | Templates | tiroir 700 px, pas d'état vide |
| P-026.f | `email/_EmailOrchestrationTab.vue` | 434 | P-026 | Orchestration | pas d'état vide |
| P-026.g | `messaging/_MessagingNotifications.vue` | 324 | P-026 | Notifications | doublon (cf. §5) |
| P-026.h | `email/_EmailLogsTab.vue` | 466 | P-026 | Logs | — |
| P-026.i | `email/_EmailHealthTab.vue` | 358 | P-026 | Santé (délivrabilité) | — |
| P-026.j | `email/_EmailSettingsTab.vue` | 688 | P-026 | Paramètres SMTP/IMAP | — |
| P-028.a | `operations/_OperationsHealth.vue` | 249 | P-028 | Santé système | — |
| P-028.b | `operations/_OperationsRealtime.vue` | 394 | P-028 | Temps réel | clé i18n brute `realtime.topics` |
| P-028.c | `operations/_OperationsOutbox.vue` | 62 | P-028 via `_OperationsRealtime` | outbox | — |
| P-028.d | `operations/_OperationsAlerts.vue` | 737 | P-028 | Alertes | 2 dialogues |
| P-028.e | `operations/_AlertTimeline.vue` | 85 | P-028 via `_OperationsAlerts` | chronologie d'alerte | — |
| P-028.f | `operations/_OperationsSecurity.vue` | 230 | P-028 | Sécurité | — |
| P-028.g | `operations/_OperationsUsageConsumption.vue` | 328 | P-028 | Utilisation & Consommation | 4 tableaux |
| P-028.h | `operations/_OperationsAi.vue` | 90 | P-028 | IA (hub à 4 sous-onglets) | 3ᵉ niveau d'onglets |
| P-028.i | `ai/_AiProvidersTab.vue` | 274 | P-028 via `_OperationsAi` | Providers | anglicisme |
| P-028.j | `ai/_AiProviderConfigDrawer.vue` | 123 | P-028 via `_AiProvidersTab` | tiroir config provider | 400 px |
| P-028.k | `ai/_AiOperationsTab.vue` | 297 | P-028 via `_OperationsAi` | Opérations IA | — |
| P-028.l | `ai/_AiRoutingTab.vue` | 157 | P-028 via `_OperationsAi` | Routing | anglicisme |
| P-028.m | `ai/_AiSettingsTab.vue` | 120 | P-028 via `_OperationsAi` | Paramètres IA | annonce « feature gating… prochaine version » (coquille) |
| P-028.n | `operations/_OperationsAutomations.vue` | 722 | P-028 | Automatisations | jargon scheduler/queue |
| P-028.o | `operations/_OperationsIntegrations.vue` | 135 | P-028 | Intégrations | `VTable` sans état vide |
| P-031.a | `plans/_PlanModules.vue` | 114 | P-031 | modules du plan | — |
| P-031.b | `plans/_TariffMigrationWizard.vue` | 204 | P-031 | assistant de migration tarifaire | dialogue 780 px |
| P-034.a | `settings/_SettingsGeneral.vue` | 192 | P-034 | Général (build, commit, environnement) | « Build », « Commit » |
| P-034.b | `settings/_SettingsTheme.vue` | 404 | P-034 | Thème | — |
| P-034.c | `settings/_SettingsTypography.vue` | 569 | P-034 via `_SettingsTheme` | Typographie | dialogue 500 px |
| P-034.d | `settings/_SettingsSession.vue` | 218 | P-034 | Sessions | — |
| P-034.e | `settings/_SettingsMaintenance.vue` | 273 | P-034 | Maintenance | « Slug de la liste de diffusion », pas d'état vide |
| P-034.f | `settings/_SettingsBilling.vue` | 905 | P-034 | Facturation (politiques) | 905 l. |
| P-034.g | `modules/_PaymentModulesSection.vue` | 397 | P-034 via `_SettingsBilling` | prestataires de paiement | rangé dans `modules/` |
| P-034.h | `modules/_PaymentRulesSection.vue` | 436 | P-034 via `_SettingsBilling` | règles de paiement | 3 dialogues ; rangé dans `modules/` |
| P-034.i | `settings/_SettingsNotifications.vue` | 270 | P-034 | Notifications | pas d'état vide ; doublon (cf. §5) |
| P-034.j | `settings/_SettingsInternational.vue` | 88 | P-034 | International (hub à 4 sous-onglets) | 3ᵉ niveau d'onglets |
| P-034.k | `international/_TabMarkets.vue` | 475 | P-034 via `_SettingsInternational` | Marchés | seule porte vers P-025 |
| P-034.l | `international/_TabLanguages.vue` | 290 | P-034 via `_SettingsInternational` | Langues | doublon de P-025 › Langues ; pas d'état vide |
| P-034.m | `international/_TabTranslations.vue` | 868 | P-034 via `_SettingsInternational` | Traductions (3 sous-onglets) | **4ᵉ niveau d'onglets** |
| P-034.n | `international/_TabFxRates.vue` | 112 | P-034 via `_SettingsInternational` | Taux de change | — |
| P-034.o | `settings/_SettingsFeatureFlags.vue` | 221 | P-034 | Feature Flags | anglicisme |
| P-000.a | `ai/_AiAutoActionsWidget.vue` | 59 | **orphelin** | ancien widget KPI IA | remplacé par `views/platform-dashboard/cockpit/BillingKpis` (ADR-856) |
| P-000.b | `ai/_AiConfidenceWidget.vue` | 59 | **orphelin** | ancien widget KPI IA | idem |
| P-000.c | `ai/_AiDetectionsWidget.vue` | 61 | **orphelin** | ancien widget KPI IA | idem |
| P-000.d | `ai/_AiDocsAnalyzedWidget.vue` | 59 | **orphelin** | ancien widget KPI IA | idem |
| P-000.e | `ai/_AiUsageTab.vue` | 160 | **orphelin** | ancien onglet Usage IA | retiré (ADR-601) → P-028.g |
| P-000.f | `billing/_ArOutstandingWidget.vue` | 155 | **orphelin** | ancien widget encours | remplacé (ADR-856) |
| P-000.g | `billing/_BillingMetricsWidget.vue` | 111 | **orphelin** | ancien widget métriques | — |
| P-000.h | `billing/_CashflowTrendWidget.vue` | 315 | **orphelin** | ancien widget trésorerie | remplacé (ADR-856) |
| P-000.i | `billing/_FailedPayments7dWidget.vue` | 116 | **orphelin** | ancien widget échecs 7 j | remplacé par `CockpitFailedPayments.vue` |
| P-000.j | `billing/_MrrWidget.vue` | 115 | **orphelin** | ancien widget MRR | remplacé (ADR-856) |
| P-000.k | `billing/_PendingDunningWidget.vue` | 116 | **orphelin** | ancien widget relances | remplacé (ADR-856) |
| P-000.l | `billing/_RefundRatioWidget.vue` | 177 | **orphelin** | ancien widget ratio remboursement | remplacé (ADR-856) |
| P-000.m | `billing/_RevenueMtdWidget.vue` | 309 | **orphelin** | ancien widget CA du mois | remplacé par `CockpitCollected.vue` |
| P-000.n | `billing/_RevenueTrendWidget.vue` | 375 | **orphelin** | ancien widget tendance CA | remplacé (ADR-856) |
| P-000.o | `billing/_TopFailureReasonsWidget.vue` | 129 | **orphelin** | ancien widget motifs d'échec | remplacé par `FailureReasons.vue` |
| P-000.p | `jobdomains/_MarketOverlaySelector.vue` | 89 | **orphelin** | sélecteur « Overlay » marché | libellés « Overlay » / « Global » |
| P-000.q | `operations/_OperationsUsage.vue` | 254 | **orphelin** | ancien onglet Usage | remplacé par P-028.g |

17 orphelins = **2 659 lignes mortes** (code non routé, non importé).

## 3. Pages hors menu

| Page | Accès réel | Jugement |
|---|---|---|
| P-001, P-002, P-021, P-024, P-033 | techniques / auth | normal |
| P-004 Mon compte | menu avatar | normal |
| P-006, P-007 (facturation), P-011, P-012 (entreprises), P-019, P-035 (communications), P-020, P-027, P-031, P-023 (catalogue), P-036 (accès) | fiches de détail ouvertes depuis leur hub, `navActiveLink`/`navActiveKey` corrects | normal |
| **P-025 Fiche pays (Market)** | uniquement Paramètres › International › Marchés (3 clics + 2 niveaux d'onglets), ou lien depuis un métier | **problème** : le référentiel réglementaire pays (règles datées, SMIC/PASS automatiques ADR-960) — cœur du « socle légal commercialisable » — n'a aucune entrée propre et est rangé dans « Paramètres ». |
| **P-029 / P-030 Presets d'organisation** | lien « éditeur dédié → » dans Catalogue › Presets, et depuis le métier | **à trancher** : retiré du menu (ADR-802) mais toujours une page autonome → 3 lieux de gestion des presets. |
| **P-037 Référentiels Workforce** | aucune entrée ; redirection vers Catalogue › Métiers | **page morte** ; encore cible du bouton retour de P-025 (rebond). |
| P-022 `/jobdomains/:id` | redirection | stub de compatibilité |
| P-015→P-018, P-032 (labos) | URL directe, `devOnly` | normal (P-032 sans permission). |

## 4. Entrées de menu sans page

- **Aucune** : les 9 entrées latérales, l'entrée avatar et le lien support de pied de page résolvent vers une route existante.
- Pied de page « Centre d'aide » : `href: '/help-center'` (lien brut vers une page **hors espace Platform**, `pages/help-center`).
- **11 `routeNames` périmés** dans les manifestes (déclarent des routes qui n'existent plus) : `platform-feature-flags` (PlatformSettingsModule), `platform-documentation` (PlatformDocumentationModule), `platform-plans` (PlansModule), `platform-activity` (ActivityModule), `platform-alerts` (AlertsModule), `platform-realtime` (RealtimeModule), `platform-support` (PlatformSupportModule), `platform-international-tab` (MarketsModule), `platform-ai-tab` (AiModule), `platform-automations` (AutomationsModule), `platform-email-tab` (EmailModule). Sans effet visible, mais la cartographie module→route est fausse.
- `fr.json › nav.platform` contient ~45 libellés dont ~35 ne correspondent plus à aucune entrée (`plans`, `fields`, `jobdomains`, `organization-presets`, `security`, `realtime`, `ai`, `feature-flags`, `workforceReferentials`…).
- **Écart menu / page** : Communications — menu `any(manage_support, assign_support)`, page `+ manage_documentation` → un rédacteur de documentation seul n'a pas d'entrée.

## 5. Doublons fonctionnels

| Fonction | Où elle apparaît | Commentaire |
|---|---|---|
| **Journal d'audit / activité** | Gestion des accès › Logs plateforme (P-003.d) · Entreprises › Logs entreprises (P-010.d) · Tableau de bord › Activité (P-014.b) · Fiche entreprise › Activité (P-011.g) | 4 vues, 2 composants quasi identiques (`_PlatformLogsTab` / `_CompanyLogsTab`, 202/203 l.). |
| **Notifications** | Mon compte › Notifications (P-004.c) · Paramètres › Notifications (P-034.i) · Messagerie › Notifications (P-026.g) | 3 écrans, même vocabulaire, périmètres différents non expliqués par les libellés. |
| **Utilisateurs d'entreprise** | Entreprises › Utilisateurs d'entreprise (P-010.c) · Fiche entreprise › Membres (P-011.f) | listes parallèles. |
| **Presets** | Catalogue › Presets (P-008.d) · Presets d'organisation (P-029/030) · Métier › Règles › presets (P-023.k) · `_JobdomainAdvanced` (parité historique/presets) | 4 points d'entrée, même dialogue `_PresetEditorDialog`. |
| **Modèles de contrat** | Gouvernance › Modèles de contrat (P-013) · Métier › Contrats (P-023.i + dialogue P-023.h) | même source de vérité, 2 écrans. |
| **Langues** | Paramètres › International › Langues (P-034.l) · Fiche pays › Langues (P-025) | — |
| **Facturation** | Facturation (P-005, 15 pages) · Paramètres › Facturation (P-034.f + modules/règles de paiement) · Fiche entreprise › Facturation (P-011.d, 1 155 l.) · Catalogue › Plans + P-031 · Facturation › Abonnements à vérifier | la configuration de facturation est hors du hub Facturation ; la fiche entreprise réimplémente factures/paiements/portefeuille au lieu de renvoyer vers P-007. |
| **Indicateurs financiers** | Cockpit (P-014, widgets `views/platform-dashboard/cockpit`) · Facturation › Tableau de bord (P-005.a) · 11 anciens widgets orphelins | 3 générations de KPI (dont une morte). |
| **Consommation / usage** | Opérations › Utilisation & Consommation (P-028.g) · Opérations › IA › Opérations (P-028.k) · Tableau de bord › Parcours d'inscription · orphelins `_AiUsageTab`, `_OperationsUsage` | — |
| **Communication sortante** | Cockpit › Messagerie (e-mail) · Clients › Communications (support + documentation) | deux hubs « communication » dans deux groupes de menu. |
| **Référentiel légal** | Fiche pays › Règles (P-025.b) · Métier › Règles de travail › conventions (P-023.d) | partage voulu (`_Rule*`), mais deux portes et une page morte (P-037) entre les deux. |

## 6. Écrans les plus lourds (top 15, lignes par fichier)

| # | Fichier | Lignes | Type |
|---|---|---|---|
| 1 | `modules/[key]/[[tab]].vue` | 1 683 | page (P-027), aucun sous-composant |
| 2 | `companies/[id]/[[tab]].vue` | 1 407 | page (P-011) |
| 3 | `jobdomains/[id]/[tab].vue` | 1 286 | page (P-023) |
| 4 | `companies/_CompanyBillingTab.vue` | 1 155 | onglet (P-011.d) |
| 5 | `billing/_BillingInvoicesTab.vue` | 1 071 | onglet (P-005.d) |
| 6 | `settings/_SettingsBilling.vue` | 905 | onglet (P-034.f) |
| 7 | `international/_TabTranslations.vue` | 868 | onglet (P-034.m) |
| 8 | `email/_EmailInboxTab.vue` | 851 | onglet (P-026.a) |
| 9 | `billing/invoices/[id].vue` | 825 | page (P-007) |
| 10 | `plans/[key].vue` | 765 | page (P-031) |
| 11 | `communications/_CommunicationsDocumentation.vue` | 738 | onglet (P-009.c) |
| 12 | `operations/_OperationsAlerts.vue` | 737 | onglet (P-028.d) |
| 13 | `markets/[key].vue` | 734 | page (P-025) |
| 14 | `operations/_OperationsAutomations.vue` | 722 | onglet (P-028.n) |
| 15 | `billing/_BillingRecovery.vue` | 707 | onglet (P-005.l) |

Poids cumulé (page + sous-composants) : Facturation 6 750 · Métier 6 495 · Paramètres 5 880 · Messagerie 5 295 · Opérations 4 119 · Fiche entreprise 3 817 · Catalogue 3 449. Trois pages dépassent 1 000 lignes, aucune 1 500 sauf la fiche module (1 683).

Profondeur d'onglets : Paramètres **4** (groupe › International › Traductions › sous-onglet) ; Opérations 3 (groupe › IA › sous-onglet) ; Catalogue 3 (groupe › Champs/Modules/Documents › sous-onglet) ; Facturation 2 ; Communications 2 (+4 sous-onglets Documentation).

## 7. Libellés jargon (`fr.json`, clés réellement utilisées par les pages Platform)

3 299 clés utilisées ; ~230 candidates relevées automatiquement, ci-dessous celles qui exposent réellement du vocabulaire interne/technique ou anglais.

| Catégorie | Clés (valeur fr) | Écran |
|---|---|---|
| **Numéro d'ADR affiché** | `platform.widgets.signupsDesc` = « Parcours d'inscription mesuré sur 30 jours (ADR-849). » | Cockpit |
| **Clé i18n affichée brute** | `t('realtime.topics')` → `realtime.topics` est un objet dans fr.json | Opérations › Temps réel |
| Noms de champs techniques | `platformModules.addonPricingJson` « addon_pricing (JSON) », `platformModules.settingsSchemaJson` « settings_schema (JSON) », `platformModules.sourceGateInfo` « …default_modules du domaine… », `platformFields.noActivations` « …portée platform_user… », `email.templateKeyHint` « catégorie.nom_action (ex: support.ticket_created) », `platformJobdomains.codePlaceholder` « mon_domaine », `c21.platform.keyHint` « …personnel_roulant » | Fiche module, Catalogue, Messagerie, Métier |
| Concepts internes (Leezr) | `platformCatalog.tabs.presets` « Presets », `presetAdmin.*`, `orgPresetAdmin.*` (« Preset publié », « Secteur (JobDomain) »), `platformContract.subtitle` « …par Market et JobDomain », `platformModules.addonPricingDisabled` « …inclusion jobdomain », `platformModules.compatibleJobdomainsHint` « Remplace le manifest… », `platformModules.manifestPrefix`, `jobdomainProfile.legacyHint` / `compatHint` / `parityRecs`, `jobdomainExperience.historicalHint`, `platformJobdomains.overlay` « Overlay » | Catalogue, Métier, Modules, Contrats |
| Anglais / anglicismes | `platformSettings.tabs.featureFlags` & `featureFlags.*` « Feature Flags », `platformMessaging.tabs.templates` « Templates », `.orchestration`, `.logs` « Logs », `audit.platformTab` / `audit.companyTab` « Logs plateforme / entreprises », `platformAi.tabs.providers` « Providers », `platformAi.tabs.routing` « Routing », `platformAi.provider*`, `platformAi.operations.tokens` « Tokens », `realtime.metricTopic` « Topic », `common.slug` / `platformModules.slug` « Slug », `companies.searchPlaceholder` « …nom ou slug », `platformSettings.maintenance.mailingListSlug`, `platformCompanyDetail.addonChip` « Addon », `platformDocumentTypes.tags` « Tags », `platformSettings.general.build` / `commit` | Paramètres, Messagerie, Accès, Opérations, Entreprises |
| Jargon technique d'exploitation | `platformBilling.tabs.forensics` « Forensique », `.governance` « Gouvernance », `.ledger` « Grand livre », `.recovery` « Récupération », `platformBilling.recovery.*` (webhook, payload, « tâches cron… billing:renew »), `platformBilling.forensics.snapshotData` « Données du snapshot », `platformBilling.toasts.escalateSuccess` « Escalade dunning appliquée », `automations.subtitle` « …scheduler et des queues », `automations.kpi.queuePending`, `platformAi.settings.featureGatingHint` « Le feature gating par plan sera disponible… », `billingActions.adminCancelWallet` / `platformCompanyDetail.planPreview.walletDeductionAlert` « wallet » | Facturation, Opérations, Fiche entreprise |
| Terminologie incohérente | « Domaines d'activité » (`platformCatalog.tabs.jobdomains`) vs « Métiers » (`l7.catalog.group.trades`, `l7.jobdomain.eyebrow`) pour le même objet ; « Marchés » / « Market » ; « Plans » vs « Forfait » (`realtime.topics.plan.changed`) | Catalogue, Métier, Pays |
| Clés absentes (préfixes dynamiques à vérifier) | `contractTpl.status.*`, `contractVars.*`, `orgPresetAdmin.statuses.*`, `conventionSupervision.family.*` / `.basis.*`, `jobdomainConventions.legalStatus.*` | valeurs dépendant des données — risque de clé brute si une valeur manque |

## 8. Mobile

- **1 seul** écran Platform route-niveau gère explicitement le mobile (`companies/create.vue`, `useDisplay`) ; 7 sous-composants seulement utilisent `useDisplay`/`smAndDown` (`_JobdomainFunctions`, `_JobdomainCompanyFields`, `_SettingsTheme`, `_SettingsGeneral`, `_EmailInboxTab`, `_EmailCompose` + media queries de `_EmailView`).
- **76 fichiers** contiennent un `VDataTable`/`VDataTableServer`/`VTable` ; aucun n'utilise `:mobile` / `mobile-breakpoint` → tableaux larges à défilement horizontal sur téléphone. Les en-têtes déclarent des largeurs fixes cumulées importantes (ex. `_CompaniesTab` 130+130+120+160+140+100 px, `_BillingCouponsTab`, `_BillingForensicsTab`, `_PlatformLogsTab`, `_CommunicationsSupport`).
- Largeurs inline fixes : `account/_AccountNotifications.vue` `<th style="width: 400px">`, `companies/[id]/[[tab]].vue` 5 × `<td style="width: 100/130px">`, `catalog/_CatalogFields.vue`, `modules/[key]/[[tab]].vue`.
- Dialogues/tiroirs larges (en `max-width`, donc tolérés, mais denses) : `_PresetEditorDialog` 980 px, `_MarketRuleReviewDialog` 820 px, `_TariffMigrationWizard` 780 px, `_JobdomainFunctions`/`_JobdomainAdvanced` 760 px, `_JobdomainConfigurator` 720 px, `_BillingRecovery` 720 px, `_EmailTemplatesTab` 700 px. Seul `_JobdomainContractDialog` passe en plein écran.
- Hubs à onglets : `AppTabFamily` et `VTabs show-arrows` → défilement horizontal ; avec 3-4 niveaux (Paramètres, Opérations, Catalogue) l'empilement vertical de barres d'onglets consomme l'écran mobile.
- Fiche métier (P-023) : tiroir + dialogue empilés, inutilisable en dessous de ~820 px.

## 9. États vides

Composants avec tableau mais **aucun état vide** explicite (pas de slot `no-data`, ni `EmptyState`, ni branche `v-if` sur la longueur) — `VTable` n'a pas de message par défaut, `VDataTable` affiche seulement le texte générique Vuetify :

| Composant | Table | Écran |
|---|---|---|
| `companies/_CompaniesTab.vue` | `VDataTableServer` | Entreprises (liste principale, recherche sans résultat) |
| `companies/_CompanyBillingTab.vue` | 2 × `VDataTable` | Fiche entreprise › Facturation |
| `billing/_BillingLedgerTab.vue` | 2 × `VDataTable` | Facturation › Grand livre |
| `billing/_BillingReconciliationTab.vue` | 3 × `VTable` | Facturation › Anomalies & rapprochement |
| `billing/consolidated-preview.vue` | `VTable` | P-006 |
| `communications/_CommunicationsDocumentation.vue` | 4 × `VDataTable` | Communications › Documentation |
| `documentation/[slug].vue` | `VDataTable` | P-019 |
| `email/_EmailTemplatesTab.vue`, `email/_EmailOrchestrationTab.vue` | `VTable` | Messagerie |
| `international/_TabLanguages.vue` | `VDataTable` | Paramètres › International |
| `markets/_MarketWorkforceDefaults.vue` | `VTable` | Fiche pays |
| `settings/_SettingsMaintenance.vue`, `settings/_SettingsNotifications.vue` | `VTable` / `VDataTable` | Paramètres |
| `account/_AccountNotifications.vue` | `VTable` | Mon compte |
| `operations/_OperationsIntegrations.vue` | `VTable` | Opérations › Intégrations |

Sans tableau mais sans état vide : `_CompanyActivityTab` (timeline), `_CompanyOnboardingTab`. Le composant partagé d'état vide est peu utilisé : `<EmptyState>` 9 occurrences, `<AppEmptyState>` 3 occurrences sur 137 sous-composants (deux composants concurrents pour le même rôle).

## 10. Constats majeurs (classés par impact)

1. **Référentiel légal pays (P-025) caché dans Paramètres** (Paramètres › International › Marchés › fiche, 4 niveaux) alors qu'il porte les règles réglementaires datées (ADR-960) — et sa sortie « retour » des profils lecture seule rebondit via une page morte (P-037).
2. **Facturation éclatée et surdimensionnée** : hub de 15 pages sur 2 niveaux d'onglets (Σ 6 750 l.), configuration dans Paramètres (905 l. + modules/règles de paiement), réimplémentation dans la fiche entreprise (1 155 l.) qui renvoie vers le prestataire externe au lieu de la fiche facture interne P-007.
3. **Profondeur d'onglets excessive** : 4 niveaux dans Paramètres (Traductions), 3 dans Opérations (IA) et Catalogue — navigation non mémorisable, hostile au mobile.
4. **Fiche métier P-023 = configuration la plus complexe de la plateforme** (Σ 6 495 l., 18 composants, 5 espaces / 7 sections, ~17 alias d'anciennes adresses, tiroir › dialogue empilés).
5. **Trois monolithes > 1 000 lignes** : fiche module (1 683 l., zéro sous-composant, éditeurs JSON bruts), fiche entreprise (1 407 l.), fiche métier (1 286 l.).
6. **Jargon interne et anglais exposé** : « Presets », « Feature Flags », « Templates », « Logs », « Providers », « Routing », « Slug », « addon_pricing (JSON) », « Forensique », « Grand livre », un numéro d'ADR affiché (cockpit) et une **clé i18n brute** (`realtime.topics`) à l'écran.
7. **Doublons fonctionnels** : 4 vues d'audit, 3 écrans « Notifications », 4 points d'entrée « presets », 2 écrans modèles de contrat, 2 écrans langues, 3 générations de KPI financiers.
8. **17 sous-composants orphelins (2 659 lignes mortes)** : anciens widgets billing/IA (ADR-856), `_AiUsageTab`, `_OperationsUsage`, `_MarketOverlaySelector`.
9. **Mobile non traité** : 76 fichiers à tableaux, aucun mode mobile de `VDataTable` ; une seule page gère `useDisplay`.
10. **États vides manquants** sur 15 composants à tableau (+2 timelines) dont la liste principale des entreprises et toute la documentation ; deux composants d'état vide concurrents (`EmptyState` / `AppEmptyState`).
11. **Hubs de communication dispersés** : Messagerie (e-mail) dans « Cockpit », Support + Documentation dans « Clients » ; l'entrée Communications masque l'onglet documentation aux rédacteurs sans droit support.
12. **Terminologie incohérente** pour un même objet : « Domaines d'activité » / « Métiers » / « JobDomain » ; « Marchés » / « Market » ; « Plans » / « Forfait ».
13. **Dette de cartographie** : 11 `routeNames` périmés dans les manifestes, ~35 libellés `nav.platform.*` sans entrée, 2 pages-stub de redirection (P-022, P-037).
14. **En-têtes de page hétérogènes** : `AppTabFamily` (Accès, Catalogue, Messagerie, Opérations) vs `AppPageHeader` + `VTabs` maison (Facturation, Paramètres) vs rien (P-025, P-030, P-007, P-020, P-004).
15. **Labo `presentation-lab` sans permission** (DEV uniquement) et doublonné par `design-lab/widgets`.

---

**Contrôle d'exhaustivité** — pages routées trouvées : **37** (`find resources/js/pages/platform -name '*.vue' ! -name '_*'`) / listées : **37** (P-001→P-037). Sous-composants `_*.vue` trouvés : **137** / listés : **137** (120 rattachés à 15 pages + 17 orphelins P-000.a→q). Aucun fichier listé deux fois.
