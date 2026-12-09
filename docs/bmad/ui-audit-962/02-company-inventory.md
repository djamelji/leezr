# Audit UI 962 — 02 · Inventaire de l'espace Company (vue gestionnaire / administrateur)

> Audit **en lecture seule du code** (2026-12-09, branche `dev`). Périmètre : toutes les pages routées sous `resources/js/pages/company/**` **sauf** l'espace salarié (`my-space/**`, `my-deliveries/**`, `my-referrals/**`, `profile/**`), plus l'accueil `home.vue` et l'alias `dashboard.vue`.
> Sources : routage `unplugin-vue-router` (`definePage`), `plugins/1.router/guards.js` + `additional-routes.js`, `app/Core/Navigation/NavBuilder.php` + `NavGroupRegistry.php`, `navItems` / `searchEntries` / `actions` des manifestes `app/Modules/**/*Module.php`, `resources/js/plugins/i18n/locales/fr.json`.
> Libellés de menu = `nav.groups.*` (espace) › `nav.company.*` (entrée). Le groupe **« Réglages »** est un *hub* (`company-settings`) : ses entrées n'apparaissent pas dans la barre latérale mais dans la page hub, par rubrique (`settings.section`) et niveau (`essential` / `regular` / `advanced`).
> Les nombres de lignes sont des `wc -l`. Les compteurs « ADR » sont les mentions `ADR-nnn` dans le fichier (commentaires) — indicateur de sédimentation, pas un défaut visible.

**Rappel des règles de filtrage du menu Company** (`NavBuilder::build`, `composeSpaces`) : module actif → plan de l'item → jobdomain de l'item → permissions (`permission` / `anyPermission` / `allPermissions`) → `excludePermission` → `surface: 'structure'` réservé au `roleLevel = management` et `operationalOnly` masqué au management → regroupement en **espaces d'intention** (`home`, `decide`, `team`, `time`, `documents`, `payroll`, `activity`, `modules`, `settings`, `personal`). Un espace à 1 entrée affiche l'entrée seule ; à plusieurs entrées, un parent repliable.

**Menu Company effectif (owner, tous modules actifs, jobdomain logistique)** :
- **Accueil** (`home`)
- **Équipe** › Personnes · Embauches · Communication & reporting · Parrainages · Contrats
- **Planning & temps** › Aujourd'hui · Planning · Temps & pointages · Absences
- **Documents** (entrée unique)
- **Paie** (entrée unique « Préparation de la paie »)
- **Activité** › Expéditions (jobdomain logistique uniquement)
- **Réglages** (hub) → rubriques Entreprise · Organisation & RH · Dossiers & documents · Accès & sécurité · Fonctionnalités · Abonnement · Avancé
- Avatar : Mon espace · Mon compte · Parrainage · (Notifications, Support via recherche / cloche / pied de page)
- Espaces déclarés mais **toujours vides** : `decide` (« À décider », retiré par ADR-914 A) et `modules` (« Modules », l'entrée est passée dans Réglages).

---

## 1. Pages routées (66)

Ordre = ordre des chemins de fichiers. « Redir. » = page-souche qui ne fait que rediriger. Aucune page du périmètre ne déclare `layout:` → **conforme BMAD-UI-001** partout (le seul `layout:` trouvé est une propriété interne de `_WeekGrid.vue`, hors `definePage`).

| ID | Route | Fichier (lignes) | Rôle | Permission(s) / module / plan | Entrée de menu | Compose (`_*.vue`) | Liens sortants | Problèmes ergonomiques visibles dans le code |
|---|---|---|---|---|---|---|---|---|
| C-001 | `/company/403` | `company/403.vue` (78) | Accès refusé (dont variante « droit en attente de confirmation ») | aucune (garde) | hors menu | — | retour accueil | — |
| C-002 | `/company/audit` | `company/audit/index.vue` (201) | Journal d'audit de l'entreprise | `audit.view` · `core.audit` · surface structure | Réglages › Accès & sécurité › *Avancé* › « Journal d'audit » | — | — | Table sans adaptation mobile ; libellé manifeste « Audit Log » (anglais, fallback). |
| C-003 | `/company/billing/:tab` | `company/billing/[tab].vue` (109) | Abonnement & factures (6 onglets : Abonnement, Vue d'ensemble, Factures, Moyens de paiement, Activité, Données et fin de contrat) | `billing.manage` · `core.billing` · structure | Réglages › Abonnement › « Abonnement & factures » | C-003.a→j | `pay`, `invoices/:id`, `consolidated-preview`, support | 6 onglets ; onglet « Abonnement » (`_BillingPlan`, 1 346 l.) contient la carte **« Profil sectoriel »** (jobdomain verrouillé) — notion Platform dans la facturation ; texte « (ADR-575) » affiché (`companyBilling.renewalReview.desc`) ; « politique de la plateforme ». Doublon d'accès avec `/company/plan` et `/company/billing`. |
| C-004 | `/company/billing/consolidated-preview` | `billing/consolidated-preview.vue` (319) | Aperçu de la prochaine facture consolidée | `billing.manage` · `core.billing` | hors menu (depuis l'onglet Factures) | — | factures | Écran isolé pour une information qui existe déjà dans `_BillingNextInvoice` (vue d'ensemble). |
| C-005 | `/company/billing` | `billing/index.vue` (18) | Redir. → `billing/:tab` (honore `?tab=`) | `billing.manage` | hors menu | — | — | Souche legacy. |
| C-006 | `/company/billing/invoices/:id` | `billing/invoices/[id].vue` (886) | Détail d'une facture (lignes, paiement, avoirs) | `billing.manage` · `core.billing` | hors menu | — | `pay`, billing | 886 l. pour un détail ; affiche « Pays » via `snap.market_name` (OK) ; aucune gestion mobile. |
| C-007 | `/company/billing/pay` | `billing/pay.vue` (1 014) | Paiement d'une facture / régularisation | `billing.manage` · `core.billing` | hors menu | — | billing, support | > 1 000 l. ; aucune adaptation mobile pour un parcours de paiement. |
| C-008 | `/company/catalogs/:tab` | `company/catalogs/[tab].vue` (785) | Catalogues « Champs » / « Documents » (activation, champs perso, types custom) | anyPermission `settings.manage`, `documents.configure`, `workforce.manage` | Réglages › Dossiers & documents › « Catalogues » (*essentiel*) | — (9 dialogues inline) | postes, rôles | Bloc pédagogique d'héritage **Leezr › Votre métier › Votre société › Le poste** (modèle interne Platform/JobDomain exposé) ; 4ᵉ endroit où l'on règle « ce qui est exigé » (cf. Doublons) ; table sans mobile. |
| C-009 | `/company/design-lab/cockpit` | `design-lab/cockpit.vue` (741) | Maquette DEV (données factices) | `devOnly` | hors menu | — | `/company/home` | Code de laboratoire dans l'arbre des pages Company (bloqué hors DEV par la garde). |
| C-010 | `/company/design-lab/integrations` | `design-lab/integrations.vue` (744) | Maquette DEV | `devOnly` | hors menu | — | settings | idem |
| C-011 | `/company/design-lab/people` | `design-lab/people.vue` (486) | Maquette DEV | `devOnly` | hors menu | — | people | idem |
| C-012 | `/company/design-lab/planning` | `design-lab/planning.vue` (993) | Maquette DEV | `devOnly` | hors menu | — | planning | idem |
| C-013 | `/company/design-lab/widgets` | `design-lab/widgets.vue` (15) | Matrice des widgets (DEV) | `devOnly` | hors menu | — | — | idem |
| C-014 | `/company/design-lab/workspace` | `design-lab/workspace.vue` (638) | Maquette DEV | `devOnly` | hors menu | — | — | Texte « module horizontal scheduling (ADR-563) » dans le gabarit (DEV seulement). |
| C-015 | `/company/dev-lab` | `company/dev-lab.vue` (276) | Banc d'essai SmartActionBar (DEV) | `workforce.view` · `workforce` · `devOnly` | hors menu | — | — | idem |
| C-016 | `/company/documents/:tab` | `company/documents/[tab].vue` (421) | Documents par intention : 4 vues (À traiter, Entreprise, Collaborateurs, Signatures) + 5 « outils » (Campagnes, Bulletins, Conformité, Modèles de contrat, Types & réglages) | anyPermission `documents.view`, `workforce_documents.view`, `workforce_signature.view` · `core.documents` · structure | « Documents » + Réglages › Dossiers & documents › « Relances & renouvellements » (tab settings) et « Modèles de documents » (tab templates) | C-016.a→p | modules, fiche personne | **9 vues** dans un même écran ; configuration (Types & réglages, Modèles) mêlée au quotidien (À traiter) ; composite ≈ 6 170 l. sur 16 fichiers ; `_DocumentsRequests` 1 217 l. |
| C-017 | `/company/integrations` | `company/integrations/index.vue` (561) | API & intégrations (6 onglets : Aperçu, Comptes de service, Webhooks, Connexions, Assistant IA, Journal) | `integrations.manage` · `core.workflows` · structure | **hors menu** (DP-16) ; seul lien : widget « À surveiller » du cockpit | C-017.a, b | — | Vocabulaire technique brut (« Comptes de service (API v1) », « jeton », « webhook », « MCP », `assistant:read`) ; 14 dialogues/tiroirs ; aucune version mobile. |
| C-018 | `/company/members/:id` | `company/members/[id].vue` (463) | Redir. → `/company/people/:personRef` ; **ancienne fiche membre conservée** via `?legacy=1` | `members.view` · `core.members` | hors menu | — (composants hors `_`) | people | Interface historique complète toujours livrée (3ᵉ fiche personne). |
| C-019 | `/company/members` | `members/index.vue` (15) | Redir. → `/company/people` | `members.view` | hors menu | — | people | Souche legacy. |
| C-020 | `/company/module-unavailable` | `company/module-unavailable.vue` (93) | Explique module inactif / hors offre / indisponible | aucune | hors menu (garde module) | — | modules, billing plan | Dit « Le module … », « Activer dans Modules » alors que le menu dit « Fonctionnalités ». |
| C-021 | `/company/modules/:key` | `company/modules/[key].vue` (255) | Page d'un module : description, assistant de configuration, panneau de réglages | `modules.manage` · `core.modules` · structure | hors menu (depuis Fonctionnalités) | C-021.a→e | modules | Le panneau de réglages d'un module (registre) duplique des écrans de Réglages (temps de travail, types d'absence, signature, modèles). |
| C-022 | `/company/modules` | `company/modules/index.vue` (1 805) | Catalogue « Fonctionnalités » : activer, acheter, désactiver, prérequis | `modules.manage` · `core.modules` · structure | Réglages › Fonctionnalités › « Fonctionnalités » (*essentiel*) | — (18 dialogues/tiroirs inline) | `modules/:key`, plan, profil | **1 805 l., 43 mentions ADR**, 18 dialogues ; catégories « **Core** » / « Extension » / « Premium » / « Métier » ; « ce module dépend de règles légales que Leezr n'a pas encore validées pour votre pays » (état `market_not_ready`) ; aucune adaptation mobile. |
| C-023 | `/company/notifications` | `company/notifications/index.vue` (372) | Boîte de notifications + préférences | `core.notifications` | hors menu (cloche navbar, recherche) | C-023.a | — | Préférences (configuration) en onglet de la boîte de réception. |
| C-024 | `/company/people/:personRef/:tab?` | `people/[personRef]/[[tab]].vue` (10) | **Fiche personne unifiée** (5 groupes : Vue d'ensemble, Profil, Documents, Temps, Accès ; ≈ 11 sections + assistant de départ) | anyPermission `members.view`, `workforce.view` · `core.members` | hors menu (depuis Personnes) | C-024.a→z | contrats, planning, documents, paie | Composite **≈ 10 200 l. sur 27 fichiers** ; `_PersonFile` 1 412 l. / 50 mentions ADR ; imbrication profonde (PersonFile › EmployeeContract › RegulatoryContextCard › ConventionPopulationPanel ; PersonFile › DepartureAssistant › ExitSettlementTable) ; accès/RBAC (config) dans la fiche ; jargon juridique (« règles … validées juridiquement », « le marché n'autorise pas … »). |
| C-025 | `/company/people/hr` | `people/hr.vue` (18) | Redir. → `/company/people` (filtres conservés) | anyPermission members/workforce/roles.view | hors menu | — | people | Souche legacy. |
| C-026 | `/company/people` | `company/people/index.vue` (23) | Annuaire « Personnes » (+ onglet Rôles & autorisations) | anyPermission `members.view`, `workforce.view`, `roles.view` · `core.members` | Équipe › « Personnes » | C-026.a→i (+ `roles.vue` embarqué) | fiche, embauche, import | Onglet RBAC (configuration) à côté de l'annuaire quotidien ; composite ≈ 3 390 l. |
| C-027 | `/company/people/roles` | `company/people/roles.vue` (10) | Même espace, section « Rôles & autorisations » | idem C-026 | Réglages › Accès & sécurité › « Rôles & permissions » | C-026.a (partagé) | — | Libellé menu « Rôles & **permissions** » ≠ onglet « Rôles & **autorisations** ». |
| C-028 | `/company/plan` | `company/plan.vue` (14) | Redir. → `billing/plan` | `billing.manage` · `core.billing` | hors menu (lien widget accueil, modules) | — | billing | Souche legacy encore ciblée par des liens (`_PlanBadgeWidget`, `modules/index`). |
| C-029 | `/company/roles` | `company/roles.vue` (648) | Gestion des rôles (matrice `shared/_PermissionMatrix.vue`) | `roles.view` · `core.roles` · structure | hors menu (route autonome ; embarquée dans C-026/C-027) | `shared/_PermissionMatrix.vue` (hors périmètre) | catalogues | Page routée **et** importée comme composant → 2 adresses pour le même écran ; table sans mobile. |
| C-030 | `/company/settings` | `company/settings/index.vue` (319) | Hub « Réglages » (rubriques + recherche + « Avancé ») | **aucune** (`meta: {}`) | « Réglages » | — | toutes les entrées du hub | Pas de garde : un profil opérationnel atteint la page par URL (elle s'affiche vide). |
| C-031 | `/company/shipments/:id` | `shipments/[id].vue` (519) | Détail d'une expédition (statut, affectation) | `shipments.view` · `logistics_shipments` · surface operations | hors menu | — | liste | Aucune adaptation mobile alors que la liste en a une. |
| C-032 | `/company/shipments/create` | `shipments/create.vue` (135) | Création d'expédition | `shipments.create` · `logistics_shipments` | hors menu (bouton liste + recherche « Nouvelle expédition ») | — | détail | — |
| C-033 | `/company/shipments` | `shipments/index.vue` (387) | Liste des expéditions | `shipments.view` · `logistics_shipments` (jobdomain `logistique`) | Activité › « Expéditions » | — | create, détail, mes livraisons | — (seul vertical métier livré). |
| C-034 | `/company/support/:id` | `support/[id].vue` (258) | Ticket de support | `support.view` · `core.support` | hors menu | — | support | — |
| C-035 | `/company/support` | `support/index.vue` (245) | Liste des tickets | `support.view` · `core.support` | hors menu (pied de page + recherche) | — | ticket | Table sans mobile. |
| C-036 | `/company/workflows/:id` | `workflows/[id].vue` (523) | Édition d'une règle d'automatisation | `automations.view` · `core.workflows` | hors menu | — | liste | **Atteignable uniquement par URL** (aucun lien entrant hors de ses propres pages). |
| C-037 | `/company/workflows` | `workflows/index.vue` (216) | Liste des automatisations | `automations.view` · `core.workflows` | hors menu | — | détail | Idem : fonctionnalité orpheline (DP-16 l'a retirée des Réglages, sans retirer la route). |
| C-038 | `/company/workforce/cockpit` | `workforce/cockpit/index.vue` (263) | « Aujourd'hui » : journée opérationnelle (KPI, planning du jour, centre de travail, à surveiller) | `workforce.view` · `workforce` · surface hr | Planning & temps › « Aujourd'hui » | C-038.a→d | planning, requests, intégrations, contrats | Doublon avec l'onglet « Aujourd'hui » de Temps & pointages (C-063) et le bloc « À traiter » de l'accueil ; en-tête `{day} · {scope} · …`. |
| C-039 | `/company/workforce/communications` | `workforce/communications/index.vue` (290) | Annonces + Reporting RH | `workforce.view` + anyPermission `announcements_manage`, `view_all` · `workforce` | Équipe › « Communication & reporting » | — | — | Deux fonctions sans lien dans un écran ; « eIDAS … vérification juridique par marché » ; état vide minimal (ligne texte). |
| C-040 | `/company/workforce/configuration` | `workforce/configuration.vue` (20) | Redir. → `settings/worktime` | `workforce.view` · structure | hors menu | — | — | Souche legacy. |
| C-041 | `/company/workforce/contract/templates` | `workforce/contract/templates.vue` (13) | Redir. → `documents/templates` | `workforce_contract.view` · `workforce_contract` | hors menu | — | — | Souche legacy. |
| C-042 | `/company/workforce/contracts` | `workforce/contracts/index.vue` (329) | Registre des contrats de travail | `workforce.contracts` · `workforce` | Équipe › « Contrats » | C-042.a | documents, fiche | Le contrat se gère aussi dans la fiche (C-024) et les modèles dans Documents (C-016). |
| C-043 | `/company/workforce/documents` | `workforce/documents/index.vue` (19) | Redir. → `documents/people|templates|signatures` | `workforce_documents.view` · `workforce_documents` | hors menu | — | — | Souche legacy. |
| C-044 | `/company/workforce/dsn/:id` | `workforce/dsn/[id].vue` (361) | Détail d'une déclaration DSN | `workforce.payroll_prepare` · `workforce_payroll` | hors menu | — | DSN | « Détails techniques » repliables (bon) ; pas de mobile. |
| C-045 | `/company/workforce/dsn` | `workforce/dsn/index.vue` (456) | Liste/génération DSN (aussi embarquée comme onglet de C-055) | `workforce.payroll_prepare` · `workforce_payroll` | hors menu (recherche « DSN ») + onglet « Déclarations (DSN) » de Paie | — | détail | 2 adresses pour le même écran (prop `embedded`). |
| C-046 | `/company/workforce/employees/:id` | `workforce/employees/[id].vue` (429) | Redir. → `/company/people/employee-:id` ; **ancienne fiche RH conservée** via `?legacy=1` | `workforce.view` · `workforce` | hors menu | C-046.a (+ sections partagées de C-024) | people | 3ᵉ fiche personne encore livrée (composite ≈ 3 440 l.). |
| C-047 | `/company/workforce/employees` | `workforce/employees/index.vue` (20) | Redir. → `/company/people` | `workforce.view` | hors menu | — | — | Souche legacy. |
| C-048 | `/company/workforce/hiring/:id` | `workforce/hiring/[id].vue` (453) | Dossier d'embauche (pièces, revue, finalisation) | `workforce.manage` · `workforce` | hors menu | C-049.c, C-049.d (partagés) | fiche, liste | — |
| C-049 | `/company/workforce/hiring` | `workforce/hiring/index.vue` (226) | Liste des embauches + assistant « Embaucher » | `workforce.manage` · `workforce` | Équipe › « Embauches » | C-049.a→d | dossier | Deux points d'entrée pour « ajouter une personne » (Embaucher ici, Ajouter dans Personnes). |
| C-050 | `/company/workforce` | `workforce/index.vue` (16) | Redir. → `/dashboard` (→ `/home`) | `workforce.view` · `workforce` | hors menu | — | — | Double redirection (workforce → dashboard → home). |
| C-051 | `/company/workforce/leave/:tab?` | `workforce/leave/[[tab]].vue` (1 963) | Absences : Demandes, Justificatifs & dossiers, Calendrier, Soldes, **Types d'absence** | `workforce_leave` · anyPermission `leave_view_all`, `leave_approve`, `leave_manage` | Planning & temps › « Absences » + Réglages › Organisation & RH › « Types d'absence » | C-051.a→f | paie | **1 963 l., 42 mentions ADR, 14 dialogues** ; configuration (types, politique d'acquisition, clôture) dans l'écran quotidien. |
| C-052 | `/company/workforce/onboarding` | `workforce/onboarding.vue` (347) | « Assistant de configuration RH » (entreprise, organisation, accès, congés, temps, 1er collaborateur) | `workforce.manage` · `workforce` · structure | **hors menu** (recherche « Assistant RH », liens depuis Organisation et Paramètres RH) | C-053.a, C-061.b (partagés) | organisation, people | L'assistant de démarrage n'a **aucune entrée de menu** ni lien depuis l'accueil ; affiche `market_key` brut (« FR ») et `jobdomain_key` en repli. |
| C-053 | `/company/workforce/organization/:tab` | `workforce/organization/[tab].vue` (1 014) | Départements, Postes, Lieux, Établissements + « Organisation proposée » | `workforce.view` + anyPermission (WorkforceSettingsAccess) · `workforce` | Réglages › Organisation & RH › « Sites, services & postes » (*essentiel*) | C-053.a→c | postes, onboarding | Menu « Sites, **services** & postes » vs onglet « **Départements** » ; > 1 000 l. ; « Dernier modèle appliqué : {key} (v{n}) » (clé + version de preset). |
| C-054 | `/company/workforce/organization/positions/:id/:tab?` | `positions/[id]/[[tab]].vue` (787) | Fiche poste : Informations, Champs, Documents, Personnes, Historique et reprise | `workforce.view` · `workforce` | hors menu (depuis Organisation) | C-060.a (partagé) | fiches, embauches | 5 onglets ; règles « champs/documents exigés » dupliquées avec C-008/C-060 ; pas de mobile. |
| C-055 | `/company/workforce/payroll/:tab?` | `workforce/payroll/[[tab]].vue` (613) | Paie : Périodes, Régularisations, Déclarations (DSN embarquée) | `workforce.payroll_prepare` · `workforce_payroll` | Paie › « Préparation de la paie » | C-055.a, b (+ C-045 embarqué) | période | Avertissement permanent « estimations indicatives… » ; table sans mobile. |
| C-056 | `/company/workforce/payroll/:id(\d+)` | `workforce/payroll/[id].vue` (658) | Période de paie : flux brouillon → calculée → validée → exportée | `workforce.payroll_prepare` · `workforce_payroll` | hors menu | C-056.a→d, C-055.b | temps, absences, fiche | « nouveau moteur », « ancien calcul avant toute bascule » (`counting.subtitle`), « snapshot interne », « non modélisées dans le moteur actuel » ; 17 mentions ADR. |
| C-057 | `/company/workforce/planning` | `workforce/planning/index.vue` (3 685) | Planning prévisionnel : vues Semaine / Jour / Postes / Mois + modèles, tâches types, couverture, lieux, import | `workforce.planning_view` · `workforce_planning` | Planning & temps › « Planning » | C-057.a→u | fiche/documents | **Plus gros fichier du dépôt Company (3 685 l., 76 mentions ADR)** ; composite **≈ 11 100 l. / 22 fichiers** ; configuration (modèles, tâches types, couverture, lieux) dans l'outil quotidien ; seul écran avec une vraie vue mobile dédiée. |
| C-058 | `/company/workforce/referrals/:tab?` | `workforce/referrals/[[tab]].vue` (442) | Parrainages : Candidatures + Réglages | `workforce_referral.review` · `workforce_referral` | Équipe › « Parrainages » + Réglages › Organisation & RH › « Parrainage » | — | embauches | Réglages en onglet de l'écran quotidien ; table sans mobile. |
| C-059 | `/company/workforce/requests` | `workforce/requests/index.vue` (105) | « À décider » : boîte unique des décisions (congés, feuilles, avenants…) | `workforce` · anyPermission (10 droits de décision) | **hors menu** (retiré ADR-914 A ; widget accueil, cockpit, recherche) | (via `components/workforce/DecisionList`) C-038.d | — | L'espace `decide` existe toujours dans le registre mais reste vide ; boîte accessible seulement par rebond. |
| C-060 | `/company/workforce/requirements` | `workforce/requirements/index.vue` (22) | Informations & documents demandés (par poste / défaut / recommandations) | anyPermission `settings.manage`, `documents.configure` · `workforce` · structure | Réglages › Dossiers & documents › « Informations & documents demandés » (*essentiel*) | C-060.a→d | — | Recouvre Catalogues (C-008), fiche poste (C-054) et Types & réglages documents (C-016). |
| C-061 | `/company/workforce/settings/:tab` | `workforce/settings/[tab].vue` (366) | Paramètres RH : Général, Temps de travail & pauses, Convention, Suivi du temps, Contrats, Signature | `workforce.view` + anyPermission · `workforce` · structure | Réglages › Organisation & RH › « Paramètres RH » + Dossiers & documents › « Signature électronique » (tab signature) | C-061.a→h | onboarding, organisation, documents, planning, absences | 6 onglets ; puces de contexte « Pays / Secteur / Profil » ; table des règles : « Articulation : Ordre public / Supplétif / Plancher… », « Portée », « Origine : Loi (pays) / Secteur / Défaut », statut « Brouillon / À revoir / Validée » (workflow de revue Platform), clé de règle brute en repli (`t('hrSettings.rules.'+r.key, r.key)`). |
| C-062 | `/company/workforce/signature` | `workforce/signature/index.vue` (14) | Redir. → `documents/signatures` | `workforce_signature.view` · `workforce_signature` | hors menu | — | — | Souche legacy. |
| C-063 | `/company/workforce/time/:tab?` | `workforce/time/[[tab]].vue` (1 588) | Temps & pointages : Aujourd'hui, Présences, Feuilles de temps | `workforce` · anyPermission `timesheet_view`, `planning_view` | Planning & temps › « Temps & pointages » | C-063.a→c | planning, détail | 1 588 l. (> 1 500), 24 mentions ADR ; onglet « Aujourd'hui » homonyme de l'entrée de menu C-038. |
| C-064 | `/company/workforce/time/:id(\d+)` | `workforce/time/[id].vue` (566) | Détail d'une feuille de temps | `workforce.timesheet_view` · `workforce` | hors menu | — | liste | — |
| C-065 | `/dashboard` | `pages/dashboard.vue` (8) | Alias → `/home` | aucune | hors menu | — | — | Souche legacy encore ciblée (C-050). |
| C-066 | `/home` | `pages/home.vue` (34) | **Accueil unique Company** (blocs Moi / À traiter / Entreprise selon droits) — `components/home/CompanyHome.vue` (510 l.) | aucune (toujours accessible, ADR-149) | « Accueil » | C-066.a→c (via CompanyHome) | people, modules, plan, documents, requests, organisation, convention | Point d'entrée des parcours de démarrage, mais l'assistant RH (C-052) n'y est pas lié. |

---

## 2. Sous-composants `_*.vue` (141)

Rattachement = page routée qui les affiche (directement ou via un autre sous-composant, indiqué « via »). « Aussi » = autres consommateurs.

| ID | Fichier | Lignes | Rôle | Importé par |
|---|---|---|---|---|
| C-000.a | `workforce/_MyAbsences.vue` | 71 | Mes absences (salarié) | **hors périmètre** : `views/my-space/MyWork.vue` (Mon espace) |
| C-000.b | `workforce/_MyActs.vue` | 202 | Mes prestations | hors périmètre : `views/my-space/MyWork.vue` |
| C-000.c | `workforce/_MyExpensesAndNews.vue` | 250 | Mes frais & annonces | hors périmètre : `views/my-space/MyWork.vue` |
| C-000.d | `workforce/_MyPresenceIncidents.vue` | 196 | Mes incidents de présence | hors périmètre : `views/my-space/MyWork.vue` |
| C-000.e | `workforce/_MyShiftSwaps.vue` | 230 | Mes échanges de créneaux | hors périmètre : `views/my-space/MyWork.vue` |
| C-000.f | `workforce/_MyTimeMode.vue` | 319 | Mon mode de pointage | hors périmètre : `views/my-space/MyWork.vue` |
| C-000.g | `workforce/_MyToday.vue` | 147 | Ma journée | hors périmètre : `views/my-space/MyWork.vue` |
| C-000.h | `documents/_DocumentsActivityTimeline.vue` | 91 | Timeline d'activité documentaire | **orphelin** (aucun import) |
| C-003.a | `billing/_BillingOverview.vue` | 332 | Onglet Vue d'ensemble | C-003 |
| C-003.b | `billing/_BillingAlerts.vue` | 223 | Alertes de facturation | C-003 via `_BillingOverview` |
| C-003.c | `billing/_BillingCards.vue` | 239 | Cartes synthèse | C-003 via `_BillingOverview` |
| C-003.d | `billing/_BillingNextInvoice.vue` | 218 | Prochaine facture | C-003 via `_BillingOverview` |
| C-003.e | `billing/_BillingCancelDialog.vue` | 91 | Dialogue de résiliation | C-003 via `_BillingOverview`, `_BillingClosure` |
| C-003.f | `billing/_BillingPlan.vue` | 1 346 | Onglet Abonnement (offres, changement, profil sectoriel) | C-003 |
| C-003.g | `billing/_BillingInvoices.vue` | 244 | Onglet Factures | C-003 |
| C-003.h | `billing/_BillingPaymentMethods.vue` | 920 | Onglet Moyens de paiement | C-003 |
| C-003.i | `billing/_BillingTimeline.vue` | 191 | Onglet Activité | C-003 |
| C-003.j | `billing/_BillingClosure.vue` | 454 | Onglet Données et fin de contrat (export ZIP) | C-003 |
| C-016.a | `documents/_DocumentsTodo.vue` | 126 | Vue À traiter | C-016 |
| C-016.b | `documents/_DocumentsRequests.vue` | 1 217 | Demandes de pièces (vue Collaborateurs) | C-016 ; aussi via `_DocumentsTodo` |
| C-016.c | `documents/_DocumentsSearch.vue` | 227 | Recherche documentaire | C-016 |
| C-016.d | `documents/_DocumentsCampaigns.vue` | 363 | Outil Campagnes | C-016 |
| C-016.e | `documents/_DocumentsPayslipImport.vue` | 301 | Outil Bulletins (import) | C-016 |
| C-016.f | `documents/_DocumentsCompliance.vue` | 245 | Outil Conformité | C-016 |
| C-016.g | `documents/_DocumentsVault.vue` | 226 | Vue Entreprise (coffre) | C-016 |
| C-016.h | `documents/_DocumentsSettings.vue` | 569 | Outil Types & réglages | C-016 |
| C-016.i | `workforce/documents/_HrDocumentsView.vue` | 617 | Documents RH générés | C-016 |
| C-016.j | `workforce/documents/_DocumentDetailDrawer.vue` | 116 | Tiroir détail document | C-016 via `_HrDocumentsView` |
| C-016.k | `workforce/documents/_GenerateDocumentDrawer.vue` | 200 | Tiroir génération | C-016 via `_HrDocumentsView` |
| C-016.l | `workforce/contract/_ContractTemplatesView.vue` | 403 | Modèles de contrat | C-016 via `_HrDocumentsView` |
| C-016.m | `workforce/contract/_ContractEditor.vue` | 112 | Éditeur de modèle | C-016 via `_ContractTemplatesView` ; aussi C-049 via `_HireContract`, Platform (`contract-templates`, `_JobdomainContractDialog`) |
| C-016.n | `workforce/signature/_SignaturesView.vue` | 317 | Vue Signatures | C-016 ; aussi via `_HrDocumentsView` |
| C-016.o | `workforce/signature/_SignatureWizard.vue` | 302 | Assistant d'envoi en signature | C-016 ; aussi `_SignaturesView`, `_HrDocumentsView`, C-024 `_PersonFile` |
| C-016.p | `workforce/signature/_SignatureDetailDrawer.vue` | 406 | Tiroir détail signature | C-016 via `_SignaturesView` |
| C-017.a | `integrations/_Connections.vue` | 252 | Onglet Connexions | C-017 |
| C-017.b | `integrations/_AssistantSettings.vue` | 116 | Onglet Assistant IA | C-017 |
| C-021.a | `modules/_ModuleSetupWizard.vue` | 347 | Assistant de configuration d'un module | C-021 |
| C-021.b | `modules/_ThemeRoleVisibility.vue` | 100 | Panneau de réglage (thème × rôles) | C-021 via `core/registries/settingsPanelRegistry.js` |
| C-021.c | `documents/_ContractTemplatesSetupStep.vue` | 85 | Étape « modèles de contrat » | C-021 via `core/registries/moduleSetupSteps.js` |
| C-021.d | `workforce/leave/_LeaveTypesSetupStep.vue` | 65 | Étape « types d'absence » | C-021 via `moduleSetupSteps.js` |
| C-021.e | `workforce/signature/_SignatureSettingsSetupStep.vue` | 89 | Étape « signature » | C-021 via `moduleSetupSteps.js` |
| C-023.a | `notifications/_NotificationPreferences.vue` | 164 | Onglet Préférences | C-023 |
| C-024.a | `people/_PersonFile.vue` | 1 412 | Fiche personne (orchestrateur) | C-024 |
| C-024.b | `people/_PersonOverview.vue` | 412 | Section Vue d'ensemble | C-024 via `_PersonFile` |
| C-024.c | `people/_PersonIdentity.vue` | 221 | Identité | C-024 via `_PersonFile` |
| C-024.d | `people/_PersonAccess.vue` | 515 | Accès & autorisations | C-024 via `_PersonFile` |
| C-024.e | `people/_PersonPayslips.vue` | 109 | Bulletins | C-024 via `_PersonFile` |
| C-024.f | `people/_PersonHrLinkDialog.vue` | 128 | Liaison membre ↔ dossier RH | C-024 via `_PersonFile` |
| C-024.g | `people/_EmploymentAtAGlance.vue` | 167 | Emploi en un coup d'œil | C-024 via `_PersonFile` |
| C-024.h | `people/_DepartureAssistant.vue` | 604 | Assistant de départ | C-024 via `_PersonFile` |
| C-024.i | `people/_ExitSettlementTable.vue` | 667 | Solde de tout compte | C-024 via `_DepartureAssistant` |
| C-024.j | `people/_ExitDocumentsPanel.vue` | 619 | Documents de sortie | C-024 via `_DepartureAssistant` |
| C-024.k | `workforce/employees/_EmployeeActsPanel.vue` | 364 | Prestations | C-024 via `_PersonFile` |
| C-024.l | `workforce/employees/_EmployeeAmendments.vue` | 734 | Avenants | C-024 via `_PersonFile` ; aussi C-042 via `_ContractSheet` |
| C-024.m | `workforce/employees/_EmployeeFields.vue` | 201 | Champs dynamiques | C-024 via `_PersonFile` |
| C-024.n | `workforce/employees/_EmployeeFunctionsPanel.vue` | 266 | Fonctions | C-024 via `_PersonFile` |
| C-024.o | `workforce/employees/_EmployeeTrackingPanel.vue` | 561 | Suivi (échéances, visites…) | C-024 via `_PersonFile` |
| C-024.p | `workforce/employees/_EmployeeAccessDialog.vue` | 271 | Dialogue accès salarié | C-024 ; aussi C-046 |
| C-024.q | `workforce/employees/_EmployeeContract.vue` | 822 | Contrat | C-024 ; aussi C-046, C-042 via `_ContractSheet` |
| C-024.r | `workforce/employees/_RegulatoryContextCard.vue` | 468 | Cadre de travail (convention, règles) | C-024 via `_EmployeeContract` |
| C-024.s | `workforce/employees/_ConventionPopulationPanel.vue` | 87 | Population conventionnelle | C-024 via `_RegulatoryContextCard` (4ᵉ niveau) |
| C-024.t | `workforce/employees/_EmployeeDocumentsSection.vue` | 159 | Documents | C-024 ; aussi C-046 |
| C-024.u | `workforce/employees/_EmployeeLeaveSection.vue` | 77 | Absences | C-024 ; aussi C-046 |
| C-024.v | `workforce/employees/_EmployeePlanningSection.vue` | 149 | Planning | C-024 ; aussi C-046 |
| C-024.w | `workforce/employees/_EmployeeProfile.vue` | 429 | Profil RH | C-024 ; aussi C-046 |
| C-024.x | `workforce/employees/_EmployeeSignaturesSection.vue` | 99 | Signatures | C-024 ; aussi C-046 |
| C-024.y | `workforce/employees/_EmployeeTimeSection.vue` | 43 | Pointage | C-024 ; aussi C-046 |
| C-024.z | `workforce/employees/_GenerateContractDialog.vue` | 305 | Générer un contrat | C-024 ; aussi C-046 |
| C-026.a | `people/_PeopleSpace.vue` | 284 | Espace Personnes (onglets Personnes / Rôles) | C-026, C-027 |
| C-026.b | `people/_PeopleDirectory.vue` | 783 | Annuaire | C-026 via `_PeopleSpace` |
| C-026.c | `people/_PersonPreview.vue` | 382 | Aperçu latéral d'une personne | C-026 via `_PeopleDirectory` |
| C-026.d | `people/_PersonAddDrawer.vue` | 414 | Ajouter une personne | C-026 via `_PeopleSpace` |
| C-026.e | `people/_MemberHealth.vue` | 71 | Santé des comptes | C-026 via `_PeopleSpace` |
| C-026.f | `people/_PendingAccessReview.vue` | 118 | Droits en attente de confirmation | C-026 via `_PeopleSpace` |
| C-026.g | `people/_RoleCapabilities.vue` | 135 | Capacités par rôle | C-026 via `_PeopleSpace` |
| C-026.h | `workforce/employees/_EmployeeBulkActionDialog.vue` | 165 | Actions groupées | C-026 via `_PeopleDirectory` |
| C-026.i | `workforce/employees/_EmployeeImportDrawer.vue` | 365 | Import CSV | C-026 via `_PeopleDirectory` |
| C-038.a | `workforce/cockpit/_DayBoard.vue` | 284 | Planning du jour | C-038 |
| C-038.b | `workforce/cockpit/_WorkCenter.vue` | 219 | Centre de travail (décisions) | C-038 |
| C-038.c | `workforce/cockpit/_Watch.vue` | 221 | À surveiller | C-038 |
| C-038.d | `workforce/requests/_RejectReasonDialog.vue` | 71 | Motif de refus | C-038 via `_WorkCenter` ; aussi C-059 via `components/workforce/DecisionList.vue` |
| C-042.a | `workforce/contracts/_ContractSheet.vue` | 77 | Fiche contrat (tiroir) | C-042 |
| C-046.a | `workforce/employees/_EmployeeAccessCard.vue` | 98 | Carte accès (fiche legacy) | C-046 seulement (`?legacy=1`) |
| C-049.a | `people/_HireWizard.vue` | 467 | Assistant d'embauche | C-049 |
| C-049.b | `people/_HireContract.vue` | 355 | Contrat à l'embauche | C-049 via `_HireWizard` |
| C-049.c | `people/_OnboardingReviewDialog.vue` | 562 | Revue du dossier d'arrivée | C-049, C-048 |
| C-049.d | `workforce/hiring/_HireFinalizeDialog.vue` | 163 | Finaliser l'embauche | C-049, C-048 |
| C-051.a | `workforce/leave/_AbsenceFilesQueue.vue` | 138 | Justificatifs & dossiers | C-051 |
| C-051.b | `workforce/leave/_AbsencePolicyFields.vue` | 113 | Champs de politique d'absence | C-051 |
| C-051.c | `workforce/leave/_PaidLeaveBasis.vue` | 153 | Base de calcul CP | C-051 |
| C-051.d | `workforce/leave/_LeaveClosingPreview.vue` | 130 | Aperçu de clôture | C-051 |
| C-051.e | `workforce/leave/_LeaveCalendar.vue` | 117 | Calendrier | C-051 |
| C-051.f | `workforce/leave/_LeaveRequestDetailDialog.vue` | 240 | Détail d'une demande | C-051 |
| C-053.a | `workforce/organization/_OrganizationPresetCard.vue` | 248 | Organisation proposée (modèle) | C-053 ; aussi C-052 |
| C-053.b | `workforce/organization/_OrganizationLocations.vue` | 195 | Lieux | C-053 |
| C-053.c | `workforce/organization/_OrganizationEstablishments.vue` | 247 | Établissements | C-053 |
| C-055.a | `workforce/payroll/_PayrollRegularizations.vue` | 229 | Régularisations | C-055 |
| C-055.b | `workforce/payroll/_PayrollDisclaimer.vue` | 31 | Avertissement paie | C-055, C-056 |
| C-056.a | `workforce/payroll/_CountingPanel.vue` | 181 | Décompte du temps (nouveau moteur) | C-056 |
| C-056.b | `workforce/payroll/_EmployeePreparationPanel.vue` | 188 | Préparation par salarié | C-056 |
| C-056.c | `workforce/payroll/_PayrollDecisions.vue` | 89 | Décisions en attente | C-056 |
| C-056.d | `workforce/payroll/_PayrollPopulation.vue` | 424 | Population de la période | C-056 |
| C-057.a | `workforce/planning/_PlanningCalendar.vue` | 204 | Calendrier (vue Jour) | C-057 |
| C-057.b | `workforce/planning/_ActivityDay.vue` | 392 | Journée par activité | C-057 |
| C-057.c | `workforce/planning/_PostsView.vue` | 515 | Vue Postes | C-057 |
| C-057.d | `workforce/planning/_MonthView.vue` | 441 | Vue Mois | C-057 |
| C-057.e | `workforce/planning/_MobileDay.vue` | 417 | Vue mobile | C-057 |
| C-057.f | `workforce/planning/_WeekToolbar.vue` | 421 | Barre d'outils semaine | C-057 |
| C-057.g | `workforce/planning/_WeekPalette.vue` | 178 | Palette (glisser-déposer) | C-057 |
| C-057.h | `workforce/planning/_WeekGrid.vue` | 616 | Grille semaine | C-057 |
| C-057.i | `workforce/planning/_DayTimeline.vue` | 251 | Frise du jour | C-057 |
| C-057.j | `workforce/planning/_ConfirmDialogs.vue` | 146 | Confirmations | C-057 |
| C-057.k | `workforce/planning/_CoverageDrawer.vue` | 276 | Besoins de couverture | C-057 |
| C-057.l | `workforce/planning/_DayAgenda.vue` | 302 | Agenda du jour | C-057 |
| C-057.m | `workforce/planning/_LocationDrawer.vue` | 158 | Lieux (édition) | C-057 |
| C-057.n | `workforce/planning/_PlanningDialogs.vue` | 784 | Dialogues (publication, conformité…) | C-057 |
| C-057.o | `workforce/planning/_PlanningComplianceReport.vue` | 188 | Rapport de conformité | C-057 via `_PlanningDialogs` |
| C-057.p | `workforce/planning/_PreparePickers.vue` | 305 | Préparer la semaine / import | C-057 |
| C-057.q | `workforce/planning/_ShiftDrawers.vue` | 269 | Tiroirs créneau | C-057 |
| C-057.r | `workforce/planning/_ShiftMenu.vue` | 87 | Menu contextuel créneau | C-057 |
| C-057.s | `workforce/planning/_TemplateLibrary.vue` | 1 185 | Bibliothèque de modèles + tâches types | C-057 |
| C-057.t | `workforce/planning/_TemplatesTab.vue` | 175 | Onglet modèles | C-057 |
| C-057.u | `workforce/planning/_TouchMoves.vue` | 114 | Déplacements tactiles | C-057 |
| C-060.a | `workforce/requirements/_RequirementsEditor.vue` | 517 | Éditeur d'exigences | C-060 ; aussi C-054 |
| C-060.b | `workforce/requirements/_ModuleProposals.vue` | 260 | Propositions des modules | C-060 via `_RequirementsEditor` |
| C-060.c | `workforce/requirements/_RecommendedRequirements.vue` | 120 | Recommandations | C-060 |
| C-060.d | `workforce/requirements/_RequirementAuthority.vue` | 149 | Qui décide des exigences | C-060 |
| C-061.a | `workforce/settings/_WorkforceRulesSection.vue` | 181 | Table des règles (onglet Général) | C-061 |
| C-061.b | `workforce/_WorkingTimeSetup.vue` | 481 | Temps de travail & convention | C-061 ; aussi C-052, C-021 via `moduleSetupSteps.js` |
| C-061.c | `workforce/settings/_ContractSettingsSection.vue` | 221 | Onglet Contrats | C-061 |
| C-061.d | `workforce/settings/_SignatureSettingsSection.vue` | 174 | Onglet Signature | C-061 |
| C-061.e | `workforce/settings/_TimeTrackingSection.vue` | 728 | Onglet Suivi du temps | C-061 |
| C-061.f | `workforce/settings/_ActsSection.vue` | 331 | Prestations (actes) | C-061 |
| C-061.g | `workforce/settings/_ConventionChangesSection.vue` | 310 | Changements de convention | C-061 |
| C-061.h | `workforce/settings/_ConventionCompliance.vue` | 131 | Conformité conventionnelle | C-061 |
| C-063.a | `workforce/time/_TimeCockpit.vue` | 491 | Onglet Aujourd'hui (pointage) | C-063 |
| C-063.b | `workforce/time/_DayDetailPanel.vue` | 279 | Détail d'une journée | C-063 via `_TimeCockpit` |
| C-063.c | `workforce/time/_TimesheetBatchApprove.vue` | 156 | Validation groupée | C-063 |
| C-066.a | `dashboard/_OnboardingWidget.vue` | 247 | Widget « Bien démarrer » | C-066 via `components/home/CompanyHome.vue` |
| C-066.b | `dashboard/_QuickActionsBar.vue` | 87 | Actions rapides | C-066 via `CompanyHome.vue` |
| C-066.c | `dashboard/_PlanBadgeWidget.vue` | 67 | Badge d'offre | C-066 via `components/dashboard/widgetComponentMap.js` |

---

## 3. Pages hors menu

**Atteignables seulement par URL (aucun lien entrant hors d'elles-mêmes)** : C-036 `/company/workflows/:id`, C-037 `/company/workflows` (automatisations — retirées des Réglages par DP-16, route et module `core.workflows` toujours actifs). Pages DEV : C-009→C-015 (`devOnly`, bloquées hors DEV par la garde).

**Hors menu mais reliées par un rebond ou la recherche** :
- C-017 API & intégrations — un seul lien, depuis le widget « À surveiller » du cockpit (C-038.c).
- C-052 Assistant de configuration RH — recherche « Assistant RH » + boutons dans Organisation (C-053) et Paramètres RH (C-061). **Aucun lien depuis l'accueil** alors que c'est le parcours de démarrage.
- C-059 « À décider » — widget de l'accueil, cockpit, recherche ; l'entrée de menu a été retirée (ADR-914 A).
- C-045 DSN — recherche + onglet de Paie (double adresse).
- C-023 Notifications (cloche), C-034/C-035 Support (pied de page), C-029 Rôles (route autonome doublée par l'onglet Personnes).
- Détails / sous-écrans normaux : C-004, C-006, C-007, C-021, C-024, C-031, C-032, C-044, C-048, C-054, C-056, C-064.
- Gardes : C-001, C-020.

**Souches de redirection (13)** encore routées : C-005, C-018 (+ UI legacy `?legacy=1`), C-019, C-025, C-028, C-040, C-041, C-043, C-046 (+ UI legacy `?legacy=1`), C-047, C-050, C-062, C-065. Plus les redirections déclarées dans `additional-routes.js` (`/company/workforce/me`, `/company/documents`, `/company/my-space`).

## 4. Entrées de menu sans page

- **Aucune entrée cassée** : tous les `to.name` des `navItems` / `searchEntries` / `actions` Company résolvent vers une route existante (`company-profile-tab`, `company-my-space-tab`, `company-my-referrals`, `company-my-deliveries`, `account-settings-tab` sont hors périmètre mais existent).
- **Espaces enregistrés jamais alimentés** : `decide` (« À décider ») et `modules` (« Modules ») dans `NavGroupRegistry::COMPANY_SPACES` ; groupes historiques `identity`, `contact`, `dispatch`, `driving`, `workforce`, `hr_*`, `account`, `operations` déclarés « compat, élagués si vides ».
- **Libellés de menu orphelins** dans `fr.json › nav.company` : `workforce-requests` (« À décider »), `workforce-me`, `workforce-employees`, `workforce-documents`, `workforce-configuration`, `workforce-contract-templates`, `workforce-signature`, `workforce-home`, `personal-home`, `members`, `company-roles`, `plan`, `workflows`, `integrations` — plus aucun item ne les utilise.
- Libellés de secours en anglais dans les manifestes (`'title' => 'Audit Log'`, `'Billing'`, `'HR Settings'`…) : affichés si la clé `nav.company.*` manque.

## 5. Doublons fonctionnels

1. **Trois fiches personne** : C-024 (fiche unifiée), C-046 `employees/:id?legacy=1`, C-018 `members/:id?legacy=1`. Les sections `_Employee*` sont partagées entre C-024 et C-046 ; l'ancienne UI membre reste entière.
2. **Rôles & autorisations à trois adresses** : C-029 `/company/roles`, onglet de C-026, C-027 (Réglages). Deux libellés : « Rôles & permissions » (menu) / « Rôles & autorisations » (onglet).
3. **« Aujourd'hui » deux fois dans le même groupe de menu** : C-038 (cockpit RH) et l'onglet « Aujourd'hui » de C-063 (`_TimeCockpit`), plus le bloc « À traiter » de l'accueil.
4. **Boîtes de décision multiples** : C-059 À décider, C-038.b Centre de travail, accueil (HomeDecisions), Documents › À traiter (C-016.a), Absences › Demandes (C-051), Temps › Feuilles (C-063.c), Paie › Décisions (C-056.c).
5. **Démarrage / configuration guidée en 4 endroits** : widget « Bien démarrer » (C-066.a), assistant RH (C-052), assistant par module (C-021.a + étapes du registre), carte « Organisation proposée » (C-053.a). `_WorkingTimeSetup` est monté dans 3 écrans.
6. **« Ce qui est exigé d'une personne » en 4 endroits** : Catalogues (C-008), Informations & documents demandés (C-060), fiche poste › Champs/Documents (C-054), Documents › Types & réglages (C-016.h).
7. **Contrats** : registre (C-042), section Contrat de la fiche (C-024.q), modèles dans Documents (C-016.l), réglages contrats dans Paramètres RH (C-061.c), contrat à l'embauche (C-049.b).
8. **DSN** à deux adresses (C-045 et onglet de C-055).
9. **Offre / achat** : Abonnement (C-003 onglet plan, + C-028 `/plan`) et Fonctionnalités (C-022) vendent tous deux ; `module-unavailable` renvoie vers l'un ou l'autre.
10. **Signature** : réglage dans Paramètres RH (C-061.d), étape d'assistant (C-021.e), vue Documents (C-016.n), assistant d'envoi dans la fiche (C-024 → C-016.o).
11. **Modèles de planning** : `_TemplateLibrary` (modèles + « Tâches types ») et `_TemplatesTab` dans C-057, plus import de « presets » (`_PreparePickers`).
12. **Facture à venir** : `_BillingNextInvoice` (C-003.d) et la page C-004 consolidated-preview.

## 6. Configuration vs travail quotidien (écrans mêlant les deux)

| Écran | Travail quotidien | Configuration embarquée |
|---|---|---|
| C-051 Absences | Demandes, justificatifs, calendrier, soldes | Types d'absence, politique d'acquisition, clôture (onglet « Types d'absence », aussi entrée Réglages) |
| C-016 Documents | À traiter, Entreprise, Collaborateurs, Signatures | Types & réglages, Modèles de contrat, Campagnes |
| C-057 Planning | Semaine/Jour/Postes/Mois, publication | Modèles, tâches types, couverture, lieux, import de presets |
| C-026 Personnes | Annuaire, ajout, import | Onglet Rôles & autorisations (RBAC complet), santé des comptes, droits en attente |
| C-024 Fiche personne | Profil, contrat, temps, documents, départ | Accès & autorisations (rôle, droits), cadre réglementaire |
| C-058 Parrainages | Candidatures | Réglages (onglet) |
| C-023 Notifications | Boîte | Préférences (onglet) |
| C-055 Paie | Périodes | DSN (déclaratif), régularisations |
| C-039 Communication | Annonces | Reporting RH (lecture) — deux fonctions distinctes |
| C-038 Aujourd'hui | Journée | « À surveiller » mélange échéances et santé des intégrations |

À l'inverse, des écrans purement de réglage sont présentés comme espaces métier : C-053 Organisation (5 notions : départements, postes, lieux, établissements, modèle) et C-061 Paramètres RH (lecture de moteur juridique + réglages).

## 7. Écrans les plus lourds (top 20 par lignes, fichiers du périmètre)

| # | Fichier | Lignes | Remarque |
|---|---|---|---|
| 1 | `workforce/planning/index.vue` (C-057) | 3 685 | composite ≈ 11 100 l. / 22 fichiers ; 76 mentions ADR |
| 2 | `workforce/leave/[[tab]].vue` (C-051) | 1 963 | 14 dialogues, 42 mentions ADR |
| 3 | `modules/index.vue` (C-022) | 1 805 | 18 dialogues/tiroirs, 43 mentions ADR |
| 4 | `workforce/time/[[tab]].vue` (C-063) | 1 588 | 9 dialogues |
| 5 | `people/_PersonFile.vue` (C-024.a) | 1 412 | composite C-024 ≈ 10 200 l. / 27 fichiers |
| 6 | `billing/_BillingPlan.vue` (C-003.f) | 1 346 | |
| 7 | `documents/_DocumentsRequests.vue` (C-016.b) | 1 217 | 22 mentions ADR |
| 8 | `workforce/planning/_TemplateLibrary.vue` (C-057.s) | 1 185 | |
| 9 | `billing/pay.vue` (C-007) | 1 014 | |
| 10 | `workforce/organization/[tab].vue` (C-053) | 1 014 | |
| 11 | `design-lab/planning.vue` (C-012) | 993 | DEV |
| 12 | `billing/_BillingPaymentMethods.vue` (C-003.h) | 920 | |
| 13 | `billing/invoices/[id].vue` (C-006) | 886 | |
| 14 | `workforce/employees/_EmployeeContract.vue` (C-024.q) | 822 | |
| 15 | `workforce/organization/positions/[id]/[[tab]].vue` (C-054) | 787 | |
| 16 | `catalogs/[tab].vue` (C-008) | 785 | |
| 17 | `workforce/planning/_PlanningDialogs.vue` (C-057.n) | 784 | |
| 18 | `people/_PeopleDirectory.vue` (C-026.b) | 783 | |
| 19 | `design-lab/integrations.vue` (C-010) | 744 | DEV |
| 20 | `design-lab/cockpit.vue` (C-009) | 741 | DEV |

Juste après : `_EmployeeAmendments` 734, `_TimeTrackingSection` 728. **4 fichiers dépassent 1 500 lignes** (C-057, C-051, C-022, C-063). Poids composite (page + sous-composants) : Planning ≈ 11 100, Fiche personne ≈ 10 200, Documents ≈ 6 170, fiche RH legacy ≈ 3 440, Personnes ≈ 3 390, Abonnement ≈ 3 020, Paramètres RH ≈ 2 920, Absences ≈ 2 850.

## 8. Libellés jargon (clés `fr.json` utilisées par ces pages)

| Clé | Texte affiché (extrait) | Où | Problème |
|---|---|---|---|
| `companyBilling.renewalReview.desc` | « … Aucun prélèvement rétroactif automatique n'est déclenché **(ADR-575)** » | C-003.a | Numéro d'ADR visible par le client |
| `companyBilling.overview.cancelDialogDesc` | « Selon la politique de la **plateforme** … » | C-003.e | Vocabulaire Platform |
| `companyClosure.export.partialHint` | « Le détail figure aussi dans **manifest.json** » | C-003.j | Nom de fichier technique |
| `jobdomain.title` / `jobdomain.currentProfile` / `jobdomain.immutableNotice` | « **Profil sectoriel** … verrouillé … créez une nouvelle entreprise » | C-003.f | Concept JobDomain exposé, et dans l'écran Abonnement |
| `companyModules.categoryCore` / `categoryAddon` | « **Core** », « Extension » | C-022 | Catégories techniques du catalogue de modules |
| `companyModules.marketNotReadyHint` | « dépend de règles légales que Leezr n'a pas encore validées pour votre pays … publiées » | C-022 | Expose le workflow de publication Platform/Market |
| `moduleUnavailable.inactive.*` | « Le **module** … », « Activer dans **Modules** » | C-020 | Le menu dit « Fonctionnalités » |
| `moduleSetup.byCapability`, `moduleSetup.relatedHint` | « Par **capacité** », « Ces capacités décident … » | C-026.a, C-021.a | Vocabulaire RBAC interne |
| `glance.policyToReview` | « le **marché** n'autorise pas la configuration choisie » | C-024.g | « Market » |
| `timePolicy.noSubstitute` | « Votre **marché** n'accepte aucun mécanisme » | C-061.e | « Market » |
| `workingTime.legalAvailable` / `legalUnavailable` / `noConvention` | « Règles légales du pays {market} … ({n} règles référencées) », « pour ce **marché** » | C-061.b | « Market » + comptage de règles |
| `planning.compliance.referential(Title)` | « le **référentiel** essentiel du temps de travail du pays « {market} » est incomplet » | C-057.n, C-057.o | Vocabulaire moteur |
| `c2.coverage.marketIndicative` / `marketValidated` | « règles nationales … pas encore validées juridiquement » | C-024.r | Statut de revue Platform |
| `hrSettingsC1.*`, `ruleModes.*` | « **Articulation** : Ordre public / Supplétif / Plancher / Plafond / Primauté… », « **Portée** » | C-061.a | Doctrine du moteur de règles |
| `hrSettings.sources.*`, `ruleReview.*` | « Origine : Loi (pays) / **Secteur** / Défaut », « Brouillon / À revoir / Validée » | C-061.a | Statut de revue interne ; + clé de règle brute en repli (`r.key`) et `r.scope` brut |
| `orgPreset.lastApplied` | « Dernier modèle appliqué : **{key} (v{v})** » | C-053.a | Clé et version de preset |
| `workforceOnboarding.market` + valeur `ctx.company.market_key` | « Pays : **FR** » (clé brute) ; repli `jobdomain_key` | C-052 | Clé technique affichée |
| `counting.subtitle` | « … calculées par le **nouveau moteur** … Comparez avec l'**ancien calcul** avant toute **bascule** » | C-056.a | Langage de migration interne |
| `payroll.actions.exportHint` | « (**snapshot interne**) » | C-056 | Technique |
| `payroll.prep.variablesAbsent` | « non modélisées dans le **moteur actuel** » | C-056.b | Technique |
| `hrCockpitV2.header` | « {day} · **{scope}** · situation à {at} » | C-038 | Libellé de périmètre technique |
| `integrations.*`, `assistant.mcpHint` | « Comptes de service (API v1) », « jeton », « webhook », « **MCP** », `assistant:read`, « /api/v… » | C-017 | Écran destiné à un développeur, présenté à l'administrateur |
| `communications.qualifiedUnavailable` | « Recommandé électronique qualifié (**eIDAS**) … vérification juridique par **marché** » | C-039 | Juridico-technique |
| `credentials.confirmResetMessage` | « jetons de réinitialisation » | C-024.d | Technique |
| `l5.catalog.inherit.*` | « Leezr › Votre métier › Votre société › Le poste » | C-008 | Modèle d'héritage Platform → JobDomain → Company exposé |
| `planning.presets.*` (code `preset*`) | « Tâches types » (libellé correct) | C-057.s | Seul le code dit « preset » — **pas** de fuite visible |

Seul numéro d'ADR **affiché** à un client hors DEV : `companyBilling.renewalReview.desc`. Les ~860 mentions d'ADR des fichiers sont en commentaires (non visibles).

## 9. Mobile

- **Bien traités** (logique `useDisplay` / vue dédiée) : C-057 Planning (`_MobileDay`, `_TouchMoves`, 84 occurrences), C-063 Temps (`_TimeCockpit`), C-038 cockpit, C-016 Documents (sélecteur mobile), C-026 annuaire, C-024 fiche (18 occurrences), C-033 expéditions (liste au lieu du tableau), C-042 contrats, C-030 hub Réglages (onglets défilants), `_DepartureAssistant`, `_TimeTrackingSection`, `_SignaturesView`.
- **Tableaux sans aucune adaptation mobile** : C-002 audit, C-003.g factures, C-008 catalogues, C-029 rôles (+ matrice de permissions), C-035 support, C-037 automatisations, C-045 DSN, C-049 embauches, C-055 paie, C-058 parrainages, C-053.c établissements, C-051.a justificatifs, C-055.a régularisations, C-057.t modèles, C-061.a table des règles (`<table>` brute).
- **Écrans lourds sans aucune logique responsive** : C-022 Fonctionnalités (1 805 l., 18 dialogues), C-017 Intégrations (6 onglets, 14 dialogues), C-007 Paiement, C-006 Détail facture, C-031 Détail expédition, C-054 Fiche poste (5 onglets), C-056 Période de paie, C-061 Paramètres RH (6 onglets).
- 25 fichiers utilisent `VDataTable` ; **aucun** n'utilise `TablePagination` (convention CLAUDE.md « VDataTableServer + TablePagination » non suivie dans le périmètre).

## 10. États vides

- Trois composants d'état vide coexistent : `core/components/EmptyState.vue` (7 fichiers), `components/app/AppEmptyState.vue` (9 fichiers), `LzrEmptyState.vue` (0) → rendu hétérogène.
- 22 fichiers gèrent `#no-data` de `VDataTable` ; les autres tables retombent sur le texte Vuetify générique « Aucune donnée disponible » (ex. `_BillingInvoices` utilise `EmptyState` à la place, `_PayrollPopulation`, `_DocumentsVault`, `_EmployeeTrackingPanel`, `_TimesheetBatchApprove`, `_LeaveCalendar`, `cockpit/_Watch` n'ont **aucun** marqueur d'état vide détecté).
- États vides minimaux (une ligne de texte, sans action) : C-039 annonces, C-023 notifications, `_DocumentsTodo`.
- Bons exemples à généraliser : C-059 À décider, C-037 automatisations, `_DayBoard`, `_WorkCenter`, `_SignaturesView`, `_ContractTemplatesView` (état vide avec message + action).
- *Méthode* : détection par motifs (`EmptyState`, `#no-data`, clés `empty`/`none`/`noData`) — indicatif, à confirmer en recette.

## 11. Fonctionnalités premium / modules

Garde : `meta.module` → `company-module-unavailable` si le module n'est pas actif (raisons : inactif, hors offre, indisponible). Prix et inclusion par offre : `ModuleCatalogReadModel` (`pricing_mode`, `is_included`), affichés dans C-022.

| Module (type) | Prérequis | Plan minimal (manifeste) | Écrans gardés |
|---|---|---|---|
| `core.*` (core) — billing, documents, members, roles, modules, notifications, support, audit, workflows, settings, dashboard | — | — | C-002→C-008, C-016, C-017, C-018/19, C-021/22, C-023, C-024→C-029, C-034→C-037, C-066 |
| `workforce` (addon) | — | — | C-015, C-038, C-039, C-040, C-042, C-046→C-050, C-052→C-054, C-059→C-061, C-063, C-064 |
| `workforce_leave` (addon) | workforce | — | C-051 |
| `workforce_planning` (addon) | workforce | — | C-057 |
| `workforce_payroll` (addon) | workforce, workforce_leave | — | C-044, C-045, C-055, C-056 |
| `workforce_documents` (addon) | workforce | — | C-043 ; vue Collaborateurs/RH de C-016 |
| `workforce_contract` (addon) | workforce, workforce_documents | — | C-041 ; outil « Modèles de contrat » de C-016 |
| `workforce_signature` (addon) | workforce, workforce_documents | — | C-062 ; vue Signatures de C-016, onglet signature de C-061 |
| `workforce_referral` (addon) | workforce | — | C-058 |
| `logistics_shipments` (addon, jobdomain `logistique`) | — | — | C-031→C-033 |
| `logistics_tracking` / `logistics_fleet` (pro) / `logistics_analytics` (business) | logistics_shipments | `pro` / `business` | **aucun écran Company** — modules vendables sans page (cf. ADR-566 « pas de coquille vendable ») |

- Les seuls `minPlan` déclarés portent sur des modules **sans écran**.
- Tout le métier RH est en addon : une entreprise sans `workforce` n'a que Personnes, Documents, Réglages et Accueil.
- Les écrans structurants (C-052 assistant RH, C-053 organisation, C-061 paramètres RH, C-060 exigences) sont aussi `surface: structure` → invisibles pour un rôle opérationnel, même avec les droits.

---

## 12. Constats majeurs (classés par impact pour une entreprise qui vient de s'inscrire)

1. **Pas de parcours de démarrage unique** : 4 mécanismes concurrents (widget « Bien démarrer » de l'accueil, assistant RH C-052 **hors menu et non relié à l'accueil**, assistants par module C-021, carte « Organisation proposée »). Un nouvel administrateur ne sait pas par où commencer.
2. **Réglages éclatés et redondants** : ce qui est exigé d'une personne se règle à 4 endroits (C-008, C-060, C-054, C-016.h) ; les contrats à 5 ; la signature à 4. Le hub Réglages compte 14 entrées réparties en 6 rubriques + « Avancé ».
3. **Configuration mêlée au travail quotidien** dans les écrans les plus utilisés (Absences, Documents, Planning, Personnes, Parrainages) : le gestionnaire voit les types, modèles et rôles RBAC au milieu de ses tâches.
4. **Vocabulaire Platform / moteur exposé** : « marché », « profil sectoriel », « Core / Extension », « capacité », « nouveau moteur / ancien calcul / bascule », « Articulation : Ordre public / Supplétif », statuts de revue « Brouillon / À revoir / Validée », clé de preset et version, `market_key` brut, « (ADR-575) », « manifest.json ».
5. **Écrans monolithiques** : Planning 3 685 l. (≈ 11 100 en composite), Absences 1 963, Fonctionnalités 1 805, Temps 1 588 ; fiche personne ≈ 10 200 l. sur 27 fichiers, imbriqués sur 4 niveaux. Risque de lenteur, d'incohérences et de régressions à chaque lot.
6. **Plusieurs boîtes « à décider »** (C-059, Centre de travail, accueil, Documents › À traiter, Demandes d'absence, Feuilles de temps, Décisions de paie) et l'entrée « À décider » retirée du menu : le gestionnaire n'a pas une file unique visible.
7. **« Aujourd'hui » en double** dans le même groupe Planning & temps (C-038 et onglet de C-063) : même mot, deux écrans différents.
8. **Trois fiches personne livrées** (C-024 + `?legacy=1` de C-046 et C-018) et **Rôles à trois adresses** avec deux libellés (« permissions » / « autorisations »).
9. **Acheter une fonctionnalité se fait à deux endroits** (Abonnement et Fonctionnalités), avec un vocabulaire flottant « Module / Fonctionnalité / Extension / Option ».
10. **Modules vendables sans écran** (`logistics_tracking`, `logistics_fleet` pro, `logistics_analytics` business) visibles au catalogue : contraire à ADR-566 (pas de coquille vendable).
11. **Automatisations (C-036/C-037) atteignables seulement par URL** ; API & intégrations (C-017) par un seul rebond, avec un jargon de développeur (jeton, webhook, MCP).
12. **Mobile inégal** : Planning, Temps et Fiche sont soignés, mais 15 tableaux (Factures, Paie, DSN, Embauches, Rôles, Catalogues, Support…) et les écrans Fonctionnalités, Paiement et Paramètres RH n'ont aucune adaptation mobile.
13. **Paie présentée comme expérimentale** : avertissement permanent, « nouveau moteur », « snapshot interne », « variables non modélisées » — la confiance baisse dès le premier écran Paie.
14. **Vocabulaire incohérent entre menu et écrans** : « Sites, services & postes » vs onglet « Départements » ; « Personnes » vs « Collaborateurs » (titres des manifestes) ; « Fonctionnalités » vs « Modules ».
15. **13 souches de redirection + 2 UI legacy** encore routées (`/plan`, `/billing`, `/members`, `/workforce`, `/dashboard`…) : double redirection `/workforce` → `/dashboard` → `/home`, et des liens internes ciblent encore ces souches.
16. **États vides hétérogènes** : 2 composants actifs + 1 inutilisé ; plusieurs panneaux sans état vide (population de paie, coffre documentaire, suivi salarié, validation groupée).
17. **Hub Réglages sans garde** (`meta: {}`) et pages structurantes `surface: structure` : un manager opérationnel détenant les droits RH ne voit ni l'assistant, ni l'organisation, ni les paramètres RH.
18. **Profil sectoriel (jobdomain) affiché dans l'onglet Abonnement** avec « créez une nouvelle entreprise » : message anxiogène, au mauvais endroit, sur un concept interne.
19. **Code DEV dans l'arbre Company** (7 pages design-lab/dev-lab, ≈ 3 900 l.) et 1 sous-composant orphelin (`_DocumentsActivityTimeline`) ; 7 sous-composants `_My*` vivent sous `company/workforce/` alors qu'ils servent Mon espace.
20. **Convention de listes non appliquée** : 25 `VDataTable`, aucun `TablePagination` (CLAUDE.md « CRUD lists : VDataTableServer + TablePagination + drawer »).

---

**Contrôle d'exhaustivité** — pages routées trouvées : **66** (64 sous `company/**` hors espace salarié + `home.vue` + `dashboard.vue`) / listées : **66** (C-001 → C-066, chacune une fois). Sous-composants `_*.vue` trouvés dans le périmètre de chemins : **141** / listés : **141** (C-000.a→h : 8 ; C-003 : 10 ; C-016 : 16 ; C-017 : 2 ; C-021 : 5 ; C-023 : 1 ; C-024 : 26 ; C-026 : 9 ; C-038 : 4 ; C-042 : 1 ; C-046 : 1 ; C-049 : 4 ; C-051 : 6 ; C-053 : 3 ; C-055 : 2 ; C-056 : 4 ; C-057 : 21 ; C-060 : 4 ; C-061 : 8 ; C-063 : 3 ; C-066 : 3), chacun une fois (multi-parents indiqués en colonne « Importé par »). Hors périmètre mais consommés : `pages/shared/_PermissionMatrix.vue` (C-029), `components/home/CompanyHome.vue` (C-066).
