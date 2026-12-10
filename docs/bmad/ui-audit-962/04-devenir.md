# Audit UI 962 — 04 · Devenir de chaque page routée (traçabilité vers l'architecture cible corrigée)

> Livrable demandé après la relecture produit de `00-synthese.md` §3 : l'architecture cible y est **corrigée** sur trois points
> (Platform sans entrée « Réglementaire », salarié fidèle à ADR-947, menu gestionnaire **dynamique**). Ce fichier trace **chacun des 130 identifiants**
> des inventaires 01 / 02 / 03 vers son devenir. Audit **en lecture seule** (2026-12-09, branche `dev`) : aucune page n'est modifiée, rien n'est décidé à la place du propriétaire.
> Décisions respectées (lues dans `docs/bmad/04-decisions.md`) : **ADR-802** (une fonction, un parcours ; presets : Catalogue = bibliothèque partagée, JobDomain = associations ; redirections gardées), **ADR-914 / 914.1 / 914.3** (DP-1 : le détail des décisions s'ouvre depuis le widget d'accueil, sans entrée de menu ; DP-2 = a : un seul espace Réglages ; DP-4 ; DP-16 = a : automatisations et intégrations masquées tant qu'elles ne sont pas prouvées), **ADR-919** (une seule source légale, pas de page référentielle autonome, modèles de contrat dans Platform › Modèles de contrat), **ADR-920 / 949** (conventions dans Catalogue › Métiers › [métier] › Conventions, règles pays dans Marchés › [pays] › Règles, liens croisés et recherche), **ADR-947** (« Mon espace » unique), **ADR-948** (sections du hub Réglages).

## 0. Légende

- **Devenir** : `Conservé` (rien ne change hors corrections mineures du lot) · `Simplifié` (même écran, configuration sortie, vocabulaire, états vides, onglets réduits) · `Fusionné → X` (l'écran rejoint X ; l'ancienne adresse **redirige**) · `Déplacé → lieu` (même écran, autre place dans la navigation) · `Recomposé` (l'écran change de composition : il absorbe ou redistribue des fonctions) · `Supprimé (motif)` (souche, legacy, orphelin ou page DEV retirée de la surface produit).
- **Aucune fonction n'est supprimée.** « Supprimé » ne vise que : une **souche de redirection** dont l'alias est repris dans `resources/js/plugins/1.router/additional-routes.js` (l'ancienne adresse continue de fonctionner, comme ADR-802 / 947 le promettent) ; une **UI legacy** dont la fonction existe déjà dans l'écran unifié ; une **page DEV** (`devOnly`) exclue du build de production (fichier gardé en DEV ou regroupé dans le labo).
- **Lots du plan hybride** : **H0** bloquants B1-B6 · **H1** fondations (navigation, vocabulaire, états vides, permissions) · **H2** activation Company (inscription, démarrage, premier salarié, première opération) · **H3** simplification Workforce & salarié · **H4** Documents / Paie / métier · **H5** Platform · **H6** responsive, accessibilité, industrialisation. Une page touchée par deux lots porte son **lot principal** (compté dans les totaux) et le second entre parenthèses.

## 1. Réconciliation

- **130 identifiants** : Platform P-001→P-037 (37), Company C-001→C-066 (66), Salarié E-001→E-007 (7), Public / compte X-001→X-020 (20).
- **X-009 et X-010 sont de simples renvois d'inventaire** vers E-006 (`/home`) et E-007 (`/dashboard`) : ils n'ont pas de page propre. Il reste donc **128 pages réelles**.
- **Ces 128 pages correspondent à 126 fichiers distincts** : `find resources/js/pages -name '*.vue' ! -name '_*'` en trouve 126 (37 sous `platform/`, 69 sous `company/` et 20 à la racine ou dans les dossiers publics). L'écart de 2 vient de `home.vue` et `dashboard.vue`, inventoriés **deux fois** : une fois côté gestionnaire (C-066, C-065) et une fois côté salarié (E-006, E-007). `home.vue` affiche deux vues (`CompanyHome` / `PersonalHome`) : chaque vue a son propre devenir, et les deux restent cohérents. `/dashboard` est une souche, supprimée des deux côtés.
- **Les alias sans fichier ne sont pas comptés.** Ils sont déjà déclarés dans `additional-routes.js` : `/platform/users`, `/platform/roles`, `/platform/supervision/*`, `/platform/company/users`, `/platform/audit`, `/company/my-space`, `/company/workforce/me`, `/company/documents`, `/account-settings`, `/profile`. Ils sont conservés et recevront aussi les alias des souches supprimées plus bas.
- **Pages DEV et alias** : 13 pages `devOnly` (P-015→P-018, P-032, C-009→C-015, X-008) et 18 fichiers qui ne font que rediriger (détail ci-dessous). C-018 et C-046 redirigent eux aussi, mais livrent encore une UI legacy (`?legacy=1`). C-027 ouvre seulement la section Rôles de C-026.

| Catégorie | Platform | Company | Salarié | Public / compte | **Total** |
|---|---|---|---|---|---|
| Métier (écran de travail ou de configuration) | 25 | 43 | 6 | 1 | **75** |
| Redirection / souche / alias | 3 | 14 | 1 | 0 | **18** |
| Garde / erreur technique | 1 | 2 | 0 | 1 | **4** |
| Dev-only | 5 | 7 | 0 | 1 | **13** |
| Auth / public | 3 | 0 | 0 | 15 | **18** |
| Renvoi d'inventaire (pas une page) | 0 | 0 | 0 | 2 | **2** |
| **Total** | **37** | **66** | **7** | **20** | **130** |

- Platform : métier = P-003→P-014, P-019, P-020, P-023, P-025→P-031, P-034→P-036 (25) ; redirection = P-001 (répartiteur), P-022, P-037 ; garde = P-002 ; dev-only = P-015→P-018, P-032 ; auth = P-021, P-024, P-033.
- Company : redirection = C-005, C-018, C-019, C-025, C-027, C-028, C-040, C-041, C-043, C-046, C-047, C-050, C-062, C-065 (14) ; garde = C-001, C-020 ; dev-only = C-009→C-015 ; métier = les 43 autres.
- Salarié : métier = E-001→E-006 (E-005, la fiche société, est en réalité un écran de gestion) ; souche = E-007, même fichier que C-065.
- Public / compte : métier = X-011 (Mon compte) ; erreur = X-007 ; dev-only = X-008 ; renvois = X-009, X-010 ; auth / public = X-001→X-006 et X-012→X-020 (15).

## 2. Architecture cible corrigée (rappel synthétique)

- **Platform** : Cockpit · Clients · Offre · Facturation · Communication · Système (+ Mon compte en avatar). Aucune entrée « Réglementaire » (§ 3.1).
- **Company — gestionnaire**, menu **dynamique** : Accueil · Équipe · Planning & temps · *[groupe d'activité nommé par le manifeste]* · Documents · Paie · Réglages. Un groupe n'apparaît que s'il garde au moins une entrée après les filtres module → plan → jobdomain → permissions effectives (`NavBuilder::build`, inchangé dans son principe) ; aucun groupe vide, aucun libellé générique « Activité » : le groupe d'activité prend le libellé déclaré par le module vertical du jobdomain (logistique → « Expéditions ») et disparaît si la société n'a aucun module vertical. Accueil porte la **file unique « À traiter »** (détail = C-059, ouvert depuis le widget, sans entrée de menu : DP-1 respecté) et le **parcours de démarrage unique** (C-052). Réglages = configuration seulement, sections ADR-948 conservées : Entreprise · Organisation & RH · Dossiers & documents · Accès & sécurité · Fonctionnalités · Abonnement · Avancé.
- **Salarié** : « Mon espace » unique (ADR-947) + entrées de module (« Mes livraisons », « Parrainage ») + Accueil ; Mon compte en avatar (§ 3.2).

## 3. Tables de traçabilité

### 3.0 Platform (37)

| Id | Route | Devenir | Emplacement cible | Raison | Lot |
|---|---|---|---|---|---|
| P-001 | `/platform` | Conservé | hors menu (racine) | Répartiteur technique vers la 1ʳᵉ entrée autorisée ; suit le nouveau menu sans changement de code métier | H5 |
| P-002 | `/platform/403` | Conservé | hors menu (garde) | Page d'accès refusé ; seul ajout : déclarer son `module` | H5 |
| P-003 | `/platform/access/:tab` | Recomposé | Système › Accès (Utilisateurs · Rôles · Journal d'audit) | Quitte « Gouvernance » ; l'onglet journal devient le **journal d'audit unique** (absorbe P-010.d et l'onglet Activité de P-014, filtres entreprise / plateforme) | H5 |
| P-004 | `/platform/account/:tab` | Simplifié | Avatar › Mon compte | Préférences de notification **personnelles** seulement, libellé distinct des notifications système ; état vide, mobile | H5 |
| P-005 | `/platform/billing/:tab` | Recomposé | Facturation (hub unique) | Absorbe la configuration (Paramètres › Facturation, prestataires et règles de paiement) ; 15 pages ramenées à ≤ 2 niveaux ; tableau de bord facturation dédoublonné du cockpit | H5 |
| P-006 | `/platform/billing/consolidated-preview` | Conservé | Facturation (détail, lié aussi depuis la fiche entreprise) | Fonction propre (simulation) ; gagne un lien depuis P-011 et un état vide | H5 |
| P-007 | `/platform/billing/invoices/:id` | Conservé | Facturation (détail) | Devient la cible des factures de la fiche entreprise (au lieu de l'URL du prestataire) | H5 |
| P-008 | `/platform/catalog/:tab` | Recomposé | Offre › Catalogue (Modules · Plans · Métiers · Pays · Presets · Champs · Documents) | Gagne l'onglet **Pays** (liste des marchés sortie de Paramètres › International, 4 → 2 niveaux) et la liste des presets d'organisation (P-029) ; Presets = définitions partagées (ADR-802) ; visibilité = droits des onglets (ADR-919) | H5 |
| P-009 | `/platform/communications/:tab` | Recomposé | Support → Clients › Support ; Documentation → Communication › Documentation | Deux fonctions sans lien dans un hub ; corrige l'écart menu/page (un rédacteur de documentation seul obtient son entrée) | H5 |
| P-010 | `/platform/companies` | Simplifié | Clients › Entreprises | Onglet « Logs entreprises » versé au journal unique (P-003) ; liste transverse des utilisateurs d'entreprise conservée ; état vide de la liste | H5 |
| P-011 | `/platform/companies/:id/:tab?` | Recomposé | Clients › Entreprises (fiche) | Onglet Facturation sans réimplémentation (liens vers P-007 / P-006) ; onglet Activité = vue filtrée du journal unique ; découpage du monolithe (1 407 l.) | H5 |
| P-012 | `/platform/companies/create` | Conservé | Clients › Entreprises (assistant) | Même moteur que l'inscription ; rien à déplacer | H5 |
| P-013 | `/platform/contract-templates` | Déplacé → Offre › Modèles de contrat | Offre › Modèles de contrat | Demeure **le** lieu canonique (décision du propriétaire, ADR-919 2ᵉ passe) ; quitte « Gouvernance » ; Métier › Contrats y renvoie ; sous-titre sans « Market / JobDomain » | H5 |
| P-014 | `/platform/dashboard/:tab` | Simplifié | Cockpit › Tableau de bord (Vue d'ensemble · Parcours d'inscription) | L'onglet Activité (4ᵉ vue d'audit) rejoint le journal unique ; plus de numéro d'ADR affiché | H5 |
| P-015 | `/platform/design-lab` | Supprimé (dev-only gardé hors prod) | — (DEV) | Labo interne `devOnly`, exclu du build de production | H6 |
| P-016 | `/platform/design-lab/components` | Supprimé (dev-only gardé hors prod) | — (DEV) | Idem | H6 |
| P-017 | `/platform/design-lab/matrix` | Supprimé (dev-only gardé hors prod) | — (DEV) | Idem | H6 |
| P-018 | `/platform/design-lab/widgets` | Supprimé (dev-only gardé hors prod) | — (DEV) | Idem ; reçoit le contenu de P-032 | H6 |
| P-019 | `/platform/documentation/:slug` | Déplacé → Communication › Documentation | Communication › Documentation (détail) | Suit la documentation sortie de P-009 (`navActiveLink`) ; état vide | H5 |
| P-020 | `/platform/documents/:id` | Simplifié | Offre › Catalogue › Documents (fiche) | Vocabulaire (« Formats », « Tags ») ; formulaire découpé en sections | H5 |
| P-021 | `/platform/forgot-password` | Conservé | auth | RAS | H6 |
| P-022 | `/platform/jobdomains/:id` | Supprimé (legacy stub) | alias repris dans `additional-routes.js` | Souche `<div />` de compatibilité `?tab=` ; l'ancienne adresse continue de rediriger | H5 |
| P-023 | `/platform/jobdomains/:id/:tab` | Recomposé | Offre › Catalogue › Métiers (fiche) | Centre de configuration du métier (ADR-920/921) découpé (Σ 6 495 l.) ; **conventions et revue juridique restent ici** (ADR-919/920/949), associations de presets ici (ADR-802) ; plus de dialogue dans un tiroir | H5 |
| P-024 | `/platform/login` | Conservé | auth | RAS | H6 |
| P-025 | `/platform/markets/:key` | Déplacé → Offre › Catalogue › Pays | Offre › Catalogue › Pays (fiche) | Les règles du pays restent dans **Marchés › [pays] › Règles** (ADR-919), atteintes en 2 niveaux au lieu de 4 ; liens croisés ADR-949 conservés ; bouton retour vers Catalogue › Pays (plus via P-037) | H5 |
| P-026 | `/platform/messaging/:tab` | Recomposé | Communication › Messagerie · Notifications | Quitte « Cockpit » ; l'onglet Notifications devient **l'écran unique** des notifications système (absorbe Paramètres › Notifications) ; libellés français (Modèles, Journaux) | H5 |
| P-027 | `/platform/modules/:key/:tab?` | Recomposé | Offre › Catalogue › Modules (fiche) | Monolithe 1 683 l. sans sous-composant : sections découpées, éditeurs JSON bruts remplacés par des formulaires | H5 |
| P-028 | `/platform/operations/:tab` | Simplifié | Système › Opérations | IA ramenée à 2 niveaux (sous-onglets → sections) ; clé i18n brute corrigée ; « Providers / Routing » traduits | H5 |
| P-029 | `/platform/organization-presets` | Fusionné → P-008 (Catalogue › Presets, filtre « Organisation ») | Offre › Catalogue › Presets | 3ᵉ liste de presets (ADR-802 a retiré l'entrée de menu) ; la liste devient un filtre de la bibliothèque ; l'adresse redirige | H5 |
| P-030 | `/platform/organization-presets/:id` | Simplifié | Offre › Catalogue › Presets (éditeur dédié) | L'éditeur visuel reste accessible (ADR-802) depuis Catalogue › Presets et la fiche métier ; gagne l'en-tête standard | H5 |
| P-031 | `/platform/plans/:key` | Conservé | Offre › Catalogue › Plans (fiche) | Fiche plan et migration tarifaire inchangées ; lien vers Facturation › Abonnements à vérifier | H5 |
| P-032 | `/platform/presentation-lab` | Supprimé (dev-only gardé hors prod) | — (DEV) | Doublon de P-018, sans permission ; contenu reversé au labo widgets | H6 |
| P-033 | `/platform/reset-password` | Simplifié | auth | Ajout de `unauthenticatedOnly` comme login / forgot | H6 |
| P-034 | `/platform/settings/:tab` | Recomposé | Système › Paramètres (Général · Thème · Sessions · Maintenance · Langues · Traductions · Taux de change · Options d'activation) | Facturation → P-005, Notifications → P-026, Marchés → P-008 › Pays ; International aplati : 4 niveaux → 2 ; « Feature Flags » traduit | H5 |
| P-035 | `/platform/support/:id` | Déplacé → Clients › Support | Clients › Support (détail) | Suit le support sorti de P-009 ; permission de page alignée sur l'entrée (`assign_support` à confirmer) | H5 |
| P-036 | `/platform/users/:id` | Déplacé → Système › Accès | Système › Accès (fiche utilisateur) | Suit P-003 (de « Gouvernance » à « Système ») | H5 |
| P-037 | `/platform/workforce/referentials` | Supprimé (dead stub) | alias repris dans `additional-routes.js` → Catalogue › Métiers | Page morte (ADR-920) ; le retour de P-025 pointe désormais Catalogue › Pays ; libellé `nav.platform.workforceReferentials` retiré | H5 |

### 3.1 Company — gestionnaire (66)

| Id | Route | Devenir | Emplacement cible | Raison | Lot |
|---|---|---|---|---|---|
| C-001 | `/company/403` | Conservé | hors menu (garde) | Variante « droit en attente » utile | H1 |
| C-002 | `/company/audit` | Simplifié | Réglages › Accès & sécurité (avancé) › Journal d'audit | Libellé français (plus de repli « Audit Log ») ; table mobile | H1 |
| C-003 | `/company/billing/:tab` | Simplifié | Réglages › Abonnement › Abonnement & factures | La carte « Profil sectoriel » quitte l'onglet Abonnement (information en lecture dans Réglages › Entreprise, sans « créez une nouvelle entreprise ») ; l'achat de fonctionnalités renvoie à un seul lieu (C-022) | H2 |
| C-004 | `/company/billing/consolidated-preview` | Fusionné → C-003 (Vue d'ensemble, détail de la prochaine facture) | Réglages › Abonnement | Information déjà portée par `_BillingNextInvoice` ; le détail se déplie au même endroit ; l'adresse redirige | H2 |
| C-005 | `/company/billing` | Supprimé (legacy stub) | alias `additional-routes.js` | Souche de redirection (honore `?tab=`) | H1 |
| C-006 | `/company/billing/invoices/:id` | Conservé | Réglages › Abonnement (détail facture) | Fonction propre ; adaptation mobile | H6 |
| C-007 | `/company/billing/pay` | Conservé | Réglages › Abonnement (paiement) | Parcours de paiement ; adaptation mobile | H6 |
| C-008 | `/company/catalogs/:tab` | Simplifié | Réglages › Dossiers & documents › Catalogues | Reste le lieu unique des **définitions** de champs et types de documents (ADR-920 D-1) ; bloc pédagogique « Leezr › Votre métier » retiré ; ce qui est **exigé** renvoie à C-060 | H4 |
| C-009 | `/company/design-lab/cockpit` | Supprimé (dev-only gardé hors prod) | — (DEV) | Maquette hors de l'arbre produit Company | H6 |
| C-010 | `/company/design-lab/integrations` | Supprimé (dev-only gardé hors prod) | — (DEV) | Idem | H6 |
| C-011 | `/company/design-lab/people` | Supprimé (dev-only gardé hors prod) | — (DEV) | Idem | H6 |
| C-012 | `/company/design-lab/planning` | Supprimé (dev-only gardé hors prod) | — (DEV) | Idem | H6 |
| C-013 | `/company/design-lab/widgets` | Supprimé (dev-only gardé hors prod) | — (DEV) | Idem | H6 |
| C-014 | `/company/design-lab/workspace` | Supprimé (dev-only gardé hors prod) | — (DEV) | Idem | H6 |
| C-015 | `/company/dev-lab` | Supprimé (dev-only gardé hors prod) | — (DEV) | Banc SmartActionBar, DEV | H6 |
| C-016 | `/company/documents/:tab` | Simplifié | Documents (À traiter · Entreprise · Collaborateurs · Signatures · Campagnes · Bulletins · Conformité) | Outils de configuration sortis vers Réglages › Dossiers & documents (Modèles de documents, Relances & renouvellements : entrées ADR-948 existantes) ; « À traiter » alimente aussi la file de l'Accueil | H4 |
| C-017 | `/company/integrations` | Conservé | hors menu (DP-16) ; cible quand DP-16 sera levé : Réglages › Avancé | Décision propriétaire DP-16 = a (masqué tant que non prouvé) ; le rebond depuis « À surveiller » de C-038 est retiré avec la santé des intégrations ; **décision à demander** pour garder une porte | H1 |
| C-018 | `/company/members/:id` | Fusionné → C-024 | Équipe › Personnes (fiche) | 3ᵉ fiche personne ; l'UI `?legacy=1` disparaît après vérification qu'aucune fonction n'y est seule ; la redirection reste | H3 |
| C-019 | `/company/members` | Supprimé (legacy stub) | alias `additional-routes.js` → `/company/people` | Souche (ADR-802) | H1 |
| C-020 | `/company/module-unavailable` | Simplifié | hors menu (garde module) | Vocabulaire « Fonctionnalités », une seule cible d'achat (C-022) | H1 |
| C-021 | `/company/modules/:key` | Simplifié | Réglages › Fonctionnalités (fiche) | Garde l'assistant de mise en service du module (ADR-803) ; le panneau de réglages ne duplique plus les écrans de Réglages : il y renvoie | H2 |
| C-022 | `/company/modules` | Simplifié | Réglages › Fonctionnalités | **Seul lieu d'achat** ; modules sans écran masqués à la vente (B3, ADR-566) ; « Core / Extension » remplacés ; découpage des 18 dialogues | H0 (+H2) |
| C-023 | `/company/notifications` | Simplifié | hors menu (cloche) | La boîte reste ; l'onglet Préférences part dans Mon compte (X-011) | H1 |
| C-024 | `/company/people/:personRef/:tab?` | Recomposé | Équipe › Personnes (fiche unique) | Fiche unique découpée (≈ 10 200 l.) ; l'onglet Accès renvoie aux rôles (C-029) pour la configuration ; jargon juridique retiré | H3 |
| C-025 | `/company/people/hr` | Supprimé (legacy stub) | alias `additional-routes.js` → `/company/people` (filtres conservés) | Souche (ADR-802) | H1 |
| C-026 | `/company/people` | Simplifié | Équipe › Personnes | Annuaire quotidien ; l'onglet Rôles & autorisations (RBAC) quitte l'écran → C-029 | H3 |
| C-027 | `/company/people/roles` | Fusionné → C-029 | Réglages › Accès & sécurité | 2ᵉ adresse des rôles ; redirige | H1 |
| C-028 | `/company/plan` | Supprimé (legacy stub) | alias `additional-routes.js` → `billing/plan` | Souche ; les liens internes (`_PlanBadgeWidget`, `modules/index`) ciblent la route canonique | H1 |
| C-029 | `/company/roles` | Déplacé → Réglages › Accès & sécurité | Réglages › Accès & sécurité › Rôles & autorisations | **Une adresse, un libellé** (« autorisations ») ; configuration sortie de l'annuaire | H1 |
| C-030 | `/company/settings` | Simplifié | Réglages (hub, sections ADR-948) | Garde de permission ajoutée (B6) ; sections inchangées ; aucune section vide | H0 |
| C-031 | `/company/shipments/:id` | Conservé | *Expéditions* (détail) | Détail métier ; adaptation mobile en H6 | H4 (+H6) |
| C-032 | `/company/shipments/create` | Conservé | *Expéditions* (création) | RAS | H4 |
| C-033 | `/company/shipments` | Simplifié | **Expéditions** (groupe nommé par le manifeste du module, jobdomain logistique) | Le libellé de groupe vient du manifeste, plus « Activité » ; absent sans module vertical | H4 |
| C-034 | `/company/support/:id` | Conservé | hors menu (pied de page, recherche) | RAS | H6 |
| C-035 | `/company/support` | Conservé | hors menu (pied de page, recherche) | Table mobile | H6 |
| C-036 | `/company/workflows/:id` | Conservé | hors menu (DP-16) | Fonction conservée, masquée par décision DP-16 ; **orpheline par URL** : décision à demander (porte dans Réglages › Avancé une fois prouvée) | H1 |
| C-037 | `/company/workflows` | Conservé | hors menu (DP-16) | Idem C-036 | H1 |
| C-038 | `/company/workforce/cockpit` | Recomposé | Planning & temps › **Aujourd'hui** (seul « Aujourd'hui ») | Absorbe l'onglet Aujourd'hui de C-063 ; « À surveiller » sans santé des intégrations ; le centre de travail alimente la file unique de l'Accueil | H3 |
| C-039 | `/company/workforce/communications` | Recomposé | Équipe › Annonces (+ vue « Indicateurs RH ») | Deux fonctions sans lien : deux vues nommées dans le même écran ; jargon eIDAS retiré ; état vide | H3 |
| C-040 | `/company/workforce/configuration` | Supprimé (legacy stub) | alias → `settings/worktime` | Souche | H1 |
| C-041 | `/company/workforce/contract/templates` | Supprimé (legacy stub) | alias → `documents/templates` | Souche (ADR-802) | H1 |
| C-042 | `/company/workforce/contracts` | Conservé | Équipe › Contrats (droit `workforce.contracts`) | Registre gardé (ADR-914.1, FA-06) ; liens vers fiche et modèles | H3 |
| C-043 | `/company/workforce/documents` | Supprimé (legacy stub) | alias → `documents/people…` | Souche (ADR-802) | H1 |
| C-044 | `/company/workforce/dsn/:id` | Conservé | Paie (détail déclaration) | RAS ; mobile en H6 | H4 |
| C-045 | `/company/workforce/dsn` | Fusionné → C-055 (onglet Déclarations) | Paie › Déclarations | Deux adresses pour un écran (`embedded`) ; l'adresse redirige | H4 |
| C-046 | `/company/workforce/employees/:id` | Fusionné → C-024 | Équipe › Personnes (fiche) | 3ᵉ fiche ; UI `?legacy=1` retirée après vérification ; redirection gardée | H3 |
| C-047 | `/company/workforce/employees` | Supprimé (legacy stub) | alias → `/company/people` | Souche (ADR-802) | H1 |
| C-048 | `/company/workforce/hiring/:id` | Conservé | Équipe › Embauches (dossier) | Parcours du premier salarié | H2 |
| C-049 | `/company/workforce/hiring` | Simplifié | Équipe › Embauches | Un seul point « ajouter une personne » (Embaucher / Ajouter réunis, un seul tiroir) | H2 |
| C-050 | `/company/workforce` | Supprimé (legacy stub) | alias → `/home` (un saut) | Double redirection supprimée | H1 |
| C-051 | `/company/workforce/leave/:tab?` | Simplifié | Planning & temps › Absences (Demandes · Justificatifs · Calendrier · Soldes) | Types d'absence, politique d'acquisition, clôture : uniquement par Réglages › Organisation & RH › Types d'absence (entrée existante) | H3 |
| C-052 | `/company/workforce/onboarding` | Recomposé | Accueil › **Démarrage** (parcours unique) | Devient la mise en service unique (ordre imposé) ; le widget « Bien démarrer », la carte « Organisation proposée » et les assistants de module y renvoient ; plus de `market_key` brut | H2 |
| C-053 | `/company/workforce/organization/:tab` | Simplifié | Réglages › Organisation & RH › Sites, services & postes | Libellés alignés menu / onglets ; clé + version de preset masquées ; « Organisation proposée » renvoie au Démarrage | H2 |
| C-054 | `/company/workforce/organization/positions/:id/:tab?` | Simplifié | Réglages › Organisation & RH (fiche poste) | Champs / documents exigés : lecture + lien vers C-060 (un seul lieu d'édition) | H4 |
| C-055 | `/company/workforce/payroll/:tab?` | Simplifié | Paie (Périodes · Régularisations · Déclarations) | Avertissement réduit à une ligne ; DSN absorbée (C-045) | H4 |
| C-056 | `/company/workforce/payroll/:id(\d+)` | Simplifié | Paie (période) | Vocabulaire de moteur retiré (« nouveau moteur », « snapshot », « bascule ») ; décisions de paie versées à la file unique | H4 |
| C-057 | `/company/workforce/planning` | Simplifié | Planning & temps › Planning | Bibliothèque (modèles, tâches types, couverture, lieux) gérée dans Réglages › Organisation & RH ; l'application d'un modèle reste dans le planning ; découpage du monolithe | H3 |
| C-058 | `/company/workforce/referrals/:tab?` | Simplifié | Équipe › Parrainages (Candidatures) ; réglages par Réglages › Organisation & RH › Parrainage | L'onglet Réglages n'est plus voisin des candidatures (entrée ADR-948 existante) | H3 |
| C-059 | `/company/workforce/requests` | Recomposé | Accueil › **À traiter** (liste détaillée ouverte depuis le widget, sans entrée de menu : DP-1) | Devient la file **unique** : congés, feuilles, avenants, documents à vérifier, décisions de paie, politiques d'absence (DecisionProviders) | H3 |
| C-060 | `/company/workforce/requirements` | Recomposé | Réglages › Dossiers & documents › Informations & documents demandés | **Seul lieu** de « ce qui est exigé » (absorbe l'édition depuis C-054, C-016 Types & réglages, C-008) | H4 |
| C-061 | `/company/workforce/settings/:tab` | Simplifié | Réglages › Organisation & RH › Paramètres RH (+ onglet Signature = Dossiers & documents › Signature électronique, ADR-948) | Puces « Pays / Secteur / Profil » et colonnes de revue juridique retirées (valeurs et origine en langage simple) ; Convention reste le lieu unique du choix (ADR-919) | H3 |
| C-062 | `/company/workforce/signature` | Supprimé (legacy stub) | alias → `documents/signatures` | Souche (ADR-802) | H1 |
| C-063 | `/company/workforce/time/:tab?` | Simplifié | Planning & temps › Pointages & feuilles (Présences · Feuilles de temps) | Son onglet « Aujourd'hui » rejoint C-038 (un seul « Aujourd'hui ») | H3 |
| C-064 | `/company/workforce/time/:id(\d+)` | Conservé | Planning & temps (détail feuille) | RAS | H3 |
| C-065 | `/dashboard` | Supprimé (legacy stub) | alias `additional-routes.js` → `/home` | Même fichier que E-007 ; landing et inscription ciblent `/home` | H1 |
| C-066 | `/home` (vue gestionnaire `CompanyHome`) | Recomposé | **Accueil** | Indicateurs + widget « À traiter » unique (→ C-059) + entrée « Démarrage » (→ C-052) tant que la mise en service n'est pas terminée | H2 |

### 3.2 Salarié (7)

| Id | Route | Devenir | Emplacement cible | Raison | Lot |
|---|---|---|---|---|---|
| E-001 | `/company/my-space/:tab` | Simplifié | **Mon espace** (Aujourd'hui · Mes absences · Mes documents · Mon profil) | Structure ADR-947 inchangée ; Aujourd'hui raccourci (pointage une seule fois, blocs repliés), bulletins jamais « Brouillon », « À fournir » = un seul nom | H3 |
| E-002 | `/company/my-deliveries` | Simplifié | **Mes livraisons** (entrée de module) | « Marquer comme livrée » avec confirmation + annulation (B5) ; adresse cliquable ; « Partir en livraison » | H0 (+H3) |
| E-003 | `/company/my-deliveries/:id` | Simplifié | Mes livraisons (détail) | Confirmation (B5), message d'erreur au lieu de la redirection silencieuse, en-tête standard | H0 |
| E-004 | `/company/my-referrals` | Simplifié | **Parrainage** (entrée de module, groupe personnel) | État d'erreur (page blanche), confirmation du retrait | H3 |
| E-005 | `/company/profile/:tab` | Conservé | Réglages › Entreprise (gestion ; jamais salarié) | Conforme ; accueille la lecture du métier de l'entreprise (ex-carte « Profil sectoriel ») | H1 |
| E-006 | `/home` (vue salarié `PersonalHome`) | Simplifié | **Accueil** | Une seule action de pointage (même composant que Aujourd'hui, pas une 2ᵉ implémentation) ; liens vers les sections canoniques au lieu de `/company/workforce/me` | H3 |
| E-007 | `/dashboard` | Supprimé (legacy stub) | alias → `/home` | Même fichier que C-065 | H1 |

### 3.3 Public / compte (20)

| Id | Route | Devenir | Emplacement cible | Raison | Lot |
|---|---|---|---|---|---|
| X-001 | `/` | Simplifié | public | Promesses alignées sur l'existant (B3) ; lien « Confidentialité » réel, CGU / mentions (B1) ; libellé brut `Dashboard` | H0 |
| X-002 | `/login` | Simplifié | public | `autocomplete`, placeholder Vuexy retiré, « Retour » 2FA en bouton | H6 |
| X-003 | `/forgot-password` | Conservé | public | RAS | H6 |
| X-004 | `/reset-password` | Simplifié | public | Lien incomplet détecté à l'ouverture ; connexion directe après définition du mot de passe (premier salarié invité) | H2 |
| X-005 | `/invitations` | Simplifié | public | « Retour à l'application » sans boucle vers la landing | H2 |
| X-006 | `/maintenance` | Simplifié | public | Textes par défaut traduits | H1 |
| X-007 | `/:error(.*)` | Simplifié | public | Retour vers `/home` pour une personne connectée | H1 |
| X-008 | `/ui-lab` | Supprimé (dev-only gardé hors prod) | — (DEV) | Labo `devOnly` | H6 |
| X-009 | `/home` | Fusionné → E-006 (renvoi d'inventaire, pas une page) | — | Identifiant doublon de E-006 | — |
| X-010 | `/dashboard` | Fusionné → E-007 (renvoi d'inventaire, pas une page) | — | Identifiant doublon de E-007 | — |
| X-011 | `/account-settings/:tab` | Simplifié | Avatar › **Mon compte** (Compte · Sécurité · Notifications) | En-tête de page ; reçoit les préférences de notification de C-023 ; relais depuis Mon espace › Mon profil | H1 |
| X-012 | `/audience/confirm` | Conservé | public | RAS | H6 |
| X-013 | `/audience/unsubscribe` | Simplifié | public | Désinscription sur clic explicite, plus au chargement (B4) | H0 |
| X-014 | `/help-center` | Simplifié | public (icône d'aide) | État d'erreur (page blanche) | H1 |
| X-015 | `/help-center/:topicSlug` | Simplifié | public | Sujet introuvable : message au lieu d'une page vide | H1 |
| X-016 | `/help-center/:topicSlug/:articleSlug` | Conservé | public | RAS | H6 |
| X-017 | `/onboarding` | Simplifié | public (dossier de recrue) | Jargon RGPD reformulé ; capture photo mobile ; verrouillage expliqué | H2 |
| X-018 | `/referral` | Simplifié | public | Jeton échangé contre un cookie comme X-017 : le rechargement ne casse plus le lien (B4) | H0 |
| X-019 | `/register` | Recomposé | public | Acceptation CGU / confidentialité (B1, H0) ; puis 3 étapes (entreprise → activité proposée → compte), rien de redemandé, plus de « module » ni de vocabulaire juridique (H2) | H0 (+H2) |
| X-020 | `/sign/:token` | Simplifié | public | Une erreur (OTP faux) n'efface plus le document ni les boutons (B2) ; mention « démonstration » réservée à l'environnement de test | H0 |

## 4. Menus résultants

### 4.1 Platform conforme ADR-919

| Groupe | Entrées (route) | Onglets (≤ 2 niveaux : menu → onglets) |
|---|---|---|
| **Cockpit** | Tableau de bord (P-014) | Vue d'ensemble · Parcours d'inscription |
| **Clients** | Entreprises (P-010 → P-011, P-012) · Support (P-009 support → P-035) | Entreprises : Entreprises · Utilisateurs d'entreprise ; fiche : Synthèse · Démarrage · Configuration · Facturation (liens P-007) · Modules · Membres · Activité |
| **Offre** | Catalogue (P-008 → P-027, P-031, P-023, P-025, P-020, P-030) · Modèles de contrat (P-013) | Catalogue : Modules · Plans · Métiers · Pays · Presets · Champs · Documents |
| **Facturation** | Facturation (P-005 → P-006, P-007) | groupes existants + **Configuration** (politiques, prestataires, règles de paiement, ex-P-034.f/g/h) |
| **Communication** | Messagerie (P-026) · Documentation (P-009 doc → P-019) | Messagerie : Boîte · Modèles · Orchestration · Notifications (écran unique) · Journaux · Santé · Paramètres |
| **Système** | Accès (P-003 → P-036) · Opérations (P-028) · Paramètres (P-034) | Accès : Utilisateurs · Rôles · Journal d'audit (unique) ; Opérations : Santé · Temps réel · Alertes · Sécurité · Consommation · IA · Automatisations · Intégrations ; Paramètres : Général · Thème · Sessions · Maintenance · Langues · Traductions · Taux de change · Options d'activation |
| Avatar | Mon compte (P-004) | Compte · Sécurité · Notifications personnelles |

Les fiches de détail (entreprise, métier, pays, module, plan, facture) ouvrent leurs propres onglets : c'est le 2ᵉ niveau, jamais un 3ᵉ (les sous-onglets IA et International deviennent des sections ; Traductions garde un sélecteur, pas d'onglets).

**Pourquoi c'est conforme à ADR-919 (et 920 / 949)** :
1. **Aucune entrée ni page « Réglementaire »** : aucune route créée ; la page référentielle autonome reste abandonnée (P-037 supprimée en tant que souche, son alias redirige vers Catalogue › Métiers comme ADR-920 l'a fixé).
2. **Une seule source légale, deux portes existantes** : les conventions collectives et leur revue juridique restent dans **Catalogue › Métiers › [métier] › Conventions** (P-023, `_ConventionLegal`) ; les règles pays et les exceptions de l'application automatique (ADR-960) restent dans **Marchés › [pays] › Règles** (P-025). Le seul changement est l'**accès** à la liste des pays : Catalogue › Pays au lieu de Paramètres › International › Marchés (4 niveaux → 2), même route `platform-markets-key`, mêmes droits (`manage_markets | view_markets | publish_market_rules`).
3. **Outils de revue dans leur section** : liens croisés « Sources réglementaires liées » / « Conventions collectives par métier » et recherche globale `RegulatorySearch` d'ADR-949 conservés tels quels.
4. **Presets ADR-802** : Catalogue › Presets = définitions partagées (absorbe la liste P-029, l'éditeur P-030 reste) ; la fiche métier garde les associations, conditions et variantes. **Modèles de contrat** : P-013 reste le lieu canonique (décision du propriétaire, ADR-919 2ᵉ passe), seulement regroupé dans « Offre ».
5. Aucune permission créée ni élargie : chaque groupe est visible selon les droits de ses entrées (règle ADR-919 2ᵉ passe « Catalogue = droits de ses onglets », étendue aux droits marchés pour l'onglet Pays).

### 4.2 Employee conforme ADR-947

Menu d'une personne **sans entrée de gestion** (latéral) :
1. **Accueil** (E-006) — pointage en un geste, « À faire » personnel, raccourcis vers les sections.
2. **Mon espace** (E-001) — **Aujourd'hui** (défaut : pointage, journée, heures, planning publié) · **Mes absences** (soldes, demande) · **Mes documents** (À fournir · Reçus · Bulletins · Signatures · Fin de contrat — deux natures jamais mêlées) · **Mon profil** (faits du contrat, liens vers Mon compte). Chaque section n'existe que si sa capacité existe (`PersonalSpaceReadModel`, inchangé).
3. **Entrées de module** : **Mes livraisons** (E-002, `logistics_shipments` + `shipments.view_own`) · **Parrainage** (E-004, `workforce_referral.refer` + fiche salarié).
4. Avatar : **Mon compte** (X-011 : Compte · Sécurité · Notifications).

| Profil | Ce qu'il voit | Pointage / livraisons |
|---|---|---|
| Salarié actif (chauffeur-livreur) | Accueil · Mes livraisons · Mon espace (4 sections) · Mon compte | Pointage sur l'Accueil et Mon espace › Aujourd'hui (même composant) ; Mes livraisons = 1 tap |
| Salarié aux droits limités (ex. sans fiche salarié, ou rôle sans `employment`) | Accueil · (Mes livraisons si le droit existe) · Mon espace réduit à Mon profil (et Mes documents si `documents`) | Aucun pointage montré sans fiche ; aucune section vide |
| Ancien salarié (accès documentaire seul) | Mon espace › **Mes documents** (Fin de contrat, Bulletins, Reçus selon capacités) · Mon compte | Ni pointage ni livraisons (capacités absentes) |

**Pourquoi c'est conforme à ADR-947** : un seul espace personnel « Mon espace » avec ses quatre sections et ses sous-onglets documentaires ; aucun redécoupage en menus symétriques (« Mes demandes », « Mes documents » séparés de la synthèse de 00-synthese §3 sont **abandonnés**) ; le pointage reste à un geste (Aujourd'hui = section par défaut) ; `/company/workforce/me` et les anciennes URL d'onglets continuent de rediriger ; l'ancien salarié garde son accès documentaire limité. Les seuls changements sont internes aux écrans (B5, longueur d'Aujourd'hui, libellés).

### 4.3 Company gestionnaire — menu dynamique (rappel)

Accueil · Équipe (Personnes · Embauches · Contrats · Parrainages · Annonces) · Planning & temps (Aujourd'hui · Planning · Pointages & feuilles · Absences) · *Expéditions* (si logistique) · Documents · Paie · Réglages (hub ADR-948). Entrées filtrées par module, plan, jobdomain et droits effectifs ; une entreprise sans `workforce` voit Accueil · Équipe (Personnes) · Documents · Réglages ; sans module vertical, aucun groupe d'activité.

## 5. Totaux

Recompte automatique sur les quatre tables du § 3 : 130 lignes et aucun identifiant en double.

### 5.1 Par devenir (130 identifiants)

| Devenir | Platform | Company | Salarié | Public | **Total** |
|---|---|---|---|---|---|
| Conservé | 8 | 14 | 1 | 3 | **26** |
| Simplifié | 7 | 21 | 5 | 13 | **46** |
| Fusionné | 1 | 5 | 0 | 2 | **8** (dont 2 renvois d'inventaire) |
| Déplacé | 5 | 1 | 0 | 0 | **6** |
| Recomposé | 9 | 7 | 0 | 1 | **17** |
| Supprimé | 7 | 18 | 1 | 1 | **27** |
| **Total** | **37** | **66** | **7** | **20** | **130** |

- **Conservé** : P-001, P-002, P-006, P-007, P-012, P-021, P-024, P-031 · C-001, C-006, C-007, C-017, C-031, C-032, C-034, C-035, C-036, C-037, C-042, C-044, C-048, C-064 · E-005 · X-003, X-012, X-016.
- **Simplifié** : P-004, P-010, P-014, P-020, P-028, P-030, P-033 · C-002, C-003, C-008, C-016, C-020, C-021, C-022, C-023, C-026, C-030, C-033, C-049, C-051, C-053, C-054, C-055, C-056, C-057, C-058, C-061, C-063 · E-001, E-002, E-003, E-004, E-006 · X-001, X-002, X-004, X-005, X-006, X-007, X-011, X-013, X-014, X-015, X-017, X-018, X-020.
- **Fusionné** : P-029 → P-008 · C-004 → C-003 · C-018 → C-024 · C-027 → C-029 · C-045 → C-055 · C-046 → C-024 · X-009 → E-006, X-010 → E-007 (renvois).
- **Déplacé** : P-013, P-019, P-025, P-035, P-036 · C-029.
- **Recomposé** : P-003, P-005, P-008, P-009, P-011, P-023, P-026, P-027, P-034 · C-024, C-038, C-039, C-052, C-059, C-060, C-066 · X-019.
- **Supprimé (27)** : **13 pages dev-only** (P-015→P-018, P-032, C-009→C-015, X-008), retirées du build de production, et **14 souches de redirection** dont l'alias est conservé (P-022, P-037, C-005, C-019, C-025, C-028, C-040, C-041, C-043, C-047, C-050, C-062, C-065, E-007). **Aucune fonction métier n'est supprimée.** Les deux UI legacy (C-018, C-046) sont **fusionnées** dans la fiche unique, pas supprimées.

### 5.2 Par lot (128 pages réelles ; X-009 et X-010 hors lot)

| Lot | Platform | Company | Salarié | Public | **Total** | Identifiants |
|---|---|---|---|---|---|---|
| H0 bloquants | 0 | 2 | 2 | 5 | **9** | C-022, C-030, E-002, E-003, X-001, X-013, X-018, X-019, X-020 |
| H1 fondations | 0 | 20 | 2 | 5 | **27** | C-001, C-002, C-005, C-017, C-019, C-020, C-023, C-025, C-027, C-028, C-029, C-036, C-037, C-040, C-041, C-043, C-047, C-050, C-062, C-065, E-005, E-007, X-006, X-007, X-011, X-014, X-015 |
| H2 activation Company | 0 | 8 | 0 | 3 | **11** | C-003, C-004, C-021, C-048, C-049, C-052, C-053, C-066, X-004, X-005, X-017 |
| H3 Workforce & salarié | 0 | 14 | 3 | 0 | **17** | C-018, C-024, C-026, C-038, C-039, C-042, C-046, C-051, C-057, C-058, C-059, C-061, C-063, C-064, E-001, E-004, E-006 |
| H4 Documents / Paie / métier | 0 | 11 | 0 | 0 | **11** | C-008, C-016, C-031, C-032, C-033, C-044, C-045, C-054, C-055, C-056, C-060 |
| H5 Platform | 29 | 0 | 0 | 0 | **29** | P-001→P-014, P-019, P-020, P-022, P-023, P-025→P-031, P-034→P-037 |
| H6 responsive / industrialisation | 8 | 11 | 0 | 5 | **24** | P-015→P-018, P-021, P-024, P-032, P-033 ; C-006, C-007, C-009→C-015, C-034, C-035 ; X-002, X-003, X-008, X-012, X-016 |
| **Total** | **37** | **66** | **7** | **18** | **128** | |

Le tableau compte uniquement le lot principal. Quatre pages ont aussi un lot secondaire : C-022 (+H2), C-031 (+H6), E-002 (+H3) et X-019 (+H2).

### 5.3 Points ouverts (non tranchés ici, réservés au propriétaire)

1. **C-017, C-036, C-037** (intégrations, automatisations) : conservés **hors menu** par DP-16 = a ; les automatisations ne sont atteignables que par URL. Faut-il une porte dans Réglages › Avancé dès qu'elles sont prouvées ?
2. **Rôle opérationnel avec droits RH** : les entrées `surface: structure` (C-052, C-053, C-061) lui restent invisibles (anomalie déjà listée par ADR-914.3 point 7) ; le menu « dynamique par droits effectifs » demande d'arbitrer ce filet.
3. **Salarié avec `timesheet_view`** : voit aujourd'hui « Temps & pointages » de gestion (C-063) ; à arbitrer en H1 (droit personnel vs droit de gestion).
4. **Platform P-035** : `assign_support` atteint la file mais pas le ticket — alignement à confirmer.

## 6. Contrôle final

Identifiants listés : Platform **37** (P-001→P-037) + Company **66** (C-001→C-066) + Salarié **7** (E-001→E-007) + Public **20** (X-001→X-020) = **130 / 130**, chacun une fois ; 128 pages réelles (X-009, X-010 = renvois), 126 fichiers distincts (`home.vue`, `dashboard.vue` inventoriés deux fois). Aucun identifiant non classé.


## Suivi H3 — clôture DEV (2026-12-09)

Les 17 pages du lot H3, une ligne chacune, après vérification. Nature : **Fusionné** (la page n'existe plus en propre, son adresse mène à sa destination), **Recomposé / Simplifié** (même page, réorganisée), **Conservé** (vérifié à la cible, rien changé).

| Page | Nature | Résultat | ADR | Recette (clone, ordinateur + téléphone) |
|---|---|---|---|---|
| C-018 | Fusionné | fiche salarié historique → fiche personne unique (adresse = résolveur) | 962.14 → 962.26 | `ui962-c024-p1…p6b-*.spec.js` |
| C-024 | Recomposé | fiche personne unique (rubriques, actions, documents, parité prouvée) | 962.14 → 962.26 | `ui962-c024-p1…p6b-proofs.spec.js` |
| C-046 | Fusionné | ancienne fiche membre → fiche personne (adresse conservée) | 962.26 | `ui962-c024-p6b-parity.spec.js` |
| E-001 | Simplifié | espace personnel salarié | 962.8, 962.9, 962.11 | `ui962-h3-baseline`, `ui962-h3-submit` |
| E-006 | Simplifié | demandes salarié (envoi, suivi) | 962.8, 962.9, 962.11 | `ui962-h3-baseline`, `ui962-h3-submit` |
| C-064 | Conservé | vérifié, RAS (envoi depuis le téléphone côté liste) | 962.9 | `ui962-h3-submit` |
| C-059 | Recomposé | une seule file « À traiter », dossiers d'absence inclus | 962.27 | `ui962-h3-3` |
| C-051 | Simplifié | configuration des absences hors des onglets quotidiens (Réglages) | 962.27 | `ui962-h3-3` |
| C-038 | Recomposé | un seul « Aujourd'hui » (cockpit RH), sans santé des intégrations | 962.10, 962.27 | `ui962-h3-journeys`, `ui962-h3-3` |
| C-063 | Simplifié | Écarts du jour · Présences · Feuilles de temps (cible vérifiée) | 962.10, 962.27 | `ui962-h3-journeys` |
| C-057 | Simplifié | planning opérationnel (4 modes) ; bibliothèque dans Réglages, lien contextuel conservé, lecteur sans droit d'écriture servi | 962.28 | `ui962-h3-4` |
| C-061 | Simplifié | réglages RH sans puces de contexte ; signature réglée depuis Réglages › Dossiers | 962.28 | `ui962-h3-4` |
| C-026 | Simplifié | « Rôles & autorisations » : une adresse `/company/roles` (Réglages › Accès), anciennes adresses redirigées | 962.28 | `ui962-h3-4` |
| C-042 | Conservé | registre des contrats vérifié à la cible (statuts, fiche contrat, lien vers la bonne fiche) | 962.30 | `ui962-h3-5` |
| C-039 | Recomposé | « Annonces » : deux vues nommées (Annonces · Indicateurs RH), sans jargon, état vide | 962.30 | `ui962-h3-5` |
| C-058 | Simplifié | candidatures de parrainage sans onglet Réglages ; programme réglé depuis Réglages, lien contextuel | 962.31 | `ui962-h3-6` |
| E-004 | Simplifié | « Mes parrainages » : état d'erreur, retrait confirmé avec ses conséquences, dialogues plein écran sur téléphone | 962.31 | `ui962-h3-6` |

**H3 : 17/17 terminés sur DEV.** Aucun GO PROD : la promotion relève du propriétaire.

## Suivi H4 — en cours (2026-12-09)

Correspondance des 11 pages H4 (C-008, C-016, C-031, C-032, C-033, C-044, C-045, C-054, C-055, C-056, C-060) faite sur le code ; ordre de travail : H4.1 Documents → H4.2 Opérations métier → H4.3 Paie → H4.4 recette transversale.

| Page | Nature | Ce qui a changé | ADR | Recette |
|---|---|---|---|---|
| C-060 | Recomposé | lieu unique d'édition de ce qui est demandé ; ouverture sur un poste (`?scope=job_role:<id>`) | 962.32 | `ui962-h4-1` |
| C-054 | Simplifié | fiche poste : lecture des exigences + lien vers C-060 (onglets d'édition retirés, anciennes adresses servies) | 962.32 | `ui962-h4-1` |
| C-008 | Simplifié | catalogue sans bloc pédagogique ; « Exiger pour un poste… » mène à C-060 ; « exigé pour toute l'entreprise » conservé (règle de définition) | 962.32 | `ui962-h4-1` |
| C-016 | Simplifié | « Outils » = outils quotidiens ; modèles et relances ouverts depuis Réglages (retour Réglages) ; assistants de modules retirés | 962.32 | `ui962-h4-1` |
| C-031 | Simplifié | parcours réel vérifié ; libellés « Date et trajet », « Aucune date fixée », retour « Expéditions » | 962.34 | `ui962-h4-2` |
| C-032 | Simplifié | en-tête et retour, chauffeur facultatif dès la création (même droit), boutons dans l'écran sur téléphone | 962.34 | `ui962-h4-2` |
| C-033 | Simplifié | nom d'espace déclaré par le module (`spaceLabel`) ; liste vérifiée sur téléphone | 962.34 | `ui962-h4-2`, `NavSpaceLabelTest` |
| E (Mes livraisons) | Simplifié | « À faire » garde la livraison en cours en tête ; « Annuler la confirmation » | 962.34 | `ui962-h4-2` |
| C-055 | Simplifié | paie en mots simples, avertissement sur une ligne ; DSN = onglet Déclarations, seule adresse | 962.33, 962.35 | `ui962-h4-3`, `payroll-c1-prep` |
| C-056 | Simplifié | vocabulaire moteur retiré ; changement de méthode déplacé dans Réglages (la période lit et simule) | 962.33, 962.35 | `ui962-h4-3` |
| C-045 | Fusionné | `/company/workforce/dsn` → Paie › Déclarations (export) ou Paie (préparation) — aucun droit modifié | 962.35 | `ui962-h4-3` |
| C-044 | Conservé | détail DSN : retour vers Paie › Déclarations | 962.35 | `ui962-h4-3` |
| C-060, C-054, C-008, C-016 | voir plus haut | | 962.32, 962.33 | `ui962-h4-1` |

Réserves H4.1 (relecteur) : confirmation de portée pour « exigé pour toute l'entreprise » — faite (962.33) ; outils Documents utilisables sur téléphone — fait (962.33) ; `audit842-people858`, `audit842-files859`, `ui962-h0`, `audit842-m6` à rejouer avec leurs fixtures / comptes avant la clôture H4.


**H4 : 11/11 pages traitées sur DEV** (C-008, C-016, C-031, C-032, C-033, C-044, C-045, C-054, C-055, C-056, C-060). Critère de clôture restant : rejouer `audit842-people858`, `audit842-files859`, `ui962-h0`, `audit842-m6` avec leurs fixtures / comptes. Hors lot, documentés pour arbitrage ultérieur du propriétaire (ADR-962.34) : état « livraison échouée », historique des expéditions (droits).

## Suivi H5 — en cours (2026-12-09)

### H5.1 — accès, entreprises, journal unique (ADR-962.36 → 962.39)

| Page | Nature | Ce qui a changé | ADR | Recette |
|---|---|---|---|---|
| P-003 | Recomposé | journal d'audit unique (périmètres Équipe Leezr / Entreprises, filtre `?company=`) | 962.36 | `ui962-h5-1` |
| P-010 | Simplifié | onglet journal retiré ; taille, page et tri honorés ; filtre santé avant pagination ; pieds de liste traduits | 962.36 → 962.38 | `ui962-h5-1`, `Adr962H51CompaniesListTest` |
| P-011 | Recomposé (synthèse) | « À surveiller » + abonnement (lecture, même droit que la facturation) ; lien vers le journal filtré | 962.36, 962.38 | `ui962-h5-1` |
| P-012 | Conservé | libellé « Création par l'équipe Leezr uniquement » | 962.39 | `ui962-h5-1-users` |
| P-036 | Déplacé | fiche membre ouverte aux profils limités ; rôles en lecture sans `manage_roles` ; **correctif d'escalade de privilèges** (dossier `hotfix-962-39-platform-roles.md`, PROD = décision du propriétaire) | 962.39 | `ui962-h5-1-users`, `Adr962H51PlatformRoleEscalationTest`, `tests/concurrency/last-super-admin-race.sh` |
| Menu | Recomposé | Accès sous Système | 962.36 | `ui962-h5-1` |

### H5.2 — catalogue, modules, offres (ADR-962.40 → 962.43)

| Page | Nature | Ce qui a changé | ADR | Recette |
|---|---|---|---|---|
| P-011 (Modules) | Recomposé | un tableau unique « en service / vu par l'entreprise / pourquoi / alertes », lu du serveur (`CompanyModuleExplanation`) ; activité lue de `jobdomain_key` | 962.40, 962.42 | `ui962-h5-2`, `Adr962H52CompanyModuleExplanationTest` |
| P-027 | Recomposé (partiel) | statut de livraison et état de vente réel ; vocabulaire ; clé discrète ; mode expert expliqué ; alerte « modèle de prix non facturé » | 962.41, 962.43 | `ui962-h5-2` |
| P-008 (Modules) | Simplifié | colonne Offre lue du résolveur ; « Pas en vente » ; vocabulaire ; sans clé technique | 962.43 | `ui962-h5-2` |
| P-031 | Conservé (+) | filtre et statut « Pas en vente » | 962.42 | `ui962-h5-2` |
| P-023 (Modules) | Conservé (+) | statut « Pas en vente » dans la composition du métier | 962.42 | `Adr962H52…` (résolveur) |

**Couverture H5.2** : les 6 situations de correspondance Platform / Company sont visibles depuis un seul écran (fiche entreprise › Modules) :
- module natif ;
- inclus et en service ;
- inclus jamais décidé ;
- option souscrite ou non ;
- en préparation ;
- déclaré dans le métier sans être inclus (droit historique).

« Inclus » n'est plus calculé dans le front. Les 4 calculs antérieurs sont remplacés par le résolveur serveur. La preuve de non-régression du résolveur est une photo avant / après de tous ses consommateurs : seul le libellé des 3 modules en préparation change.

**Reste pour H5.3** :
- découpage des monolithes P-027, P-011 et P-023 (refactorisation pure) ;
- onglets Pays / Presets du catalogue (P-008, P-029) ;
- facturation (P-005), communications (P-009, P-026), paramètres (P-034), opérations (P-028).

**Dossiers séparés, décisions du propriétaire** (`decision-commerciale-962-h52.md`) :
- tarifs par salarié jamais facturés (**P1**) ;
- n°5, affiché « Inclus » et facturé ;
- lecture du droit historique d'ADR-821 ;
- jeu de test n°6.

Le hotfix sécurité ADR-962.39 est **P0**.


## Bilan H5 Platform (2026-12-10, sans nouvel audit — registre ADR-962.36 → 962.65 et code réel)

Légende : **Traité** = changé et recetté ; **Conservé vérifié** = inchangé, vérifié en H5 (code + recette) ; **Ouvert** = cible du registre non atteinte ; **Abandonné** = cible retirée par décision.

| Page | État réel | Preuve (ADR / recette) | Écart restant |
|---|---|---|---|
| P-001 `/platform` | Conservé vérifié | toutes les recettes H5 y entrent | — |
| P-002 `/platform/403` | Conservé vérifié | recettes « jamais de 403 » (h5-3a, 3c, 3d) | déclaration `module` non faite (sans effet) |
| P-003 Accès | Traité | 962.36, 962.39 · `ui962-h5-1`, `h5-1-users` | hotfix escalade : PROD = propriétaire |
| P-004 Mon compte | Traité | 962.61 (Mes notifications) · `ui962-h5-3b` | — |
| P-005 Facturation | Traité | 962.44 → 962.47, 962.57 ; F1–F3, 962.48 → 962.60 · `ui962-h5-3a`, `ui962-59` | — |
| P-006 Aperçu consolidé | Conservé, non revérifié | — | lien depuis P-011 non contrôlé |
| P-007 Facture | Traité | 962.36, 962.45 · `ui962-h5-3a` | — |
| P-008 Catalogue | Traité (Modules) / Abandonné (onglet Pays) | 962.43 ; 962.63 (Marchés restent dans Paramètres) | — |
| P-009 Communications | Traité | 962.64 · `ui962-h5-3d` | — |
| P-010 Entreprises | Traité | 962.36 → 962.38 · `ui962-h5-1` | — |
| P-011 Fiche entreprise | Traité | 962.36, 962.38, 962.40, 962.42 · `ui962-h5-1`, `h5-2` | découpage du monolithe (refactorisation pure) |
| P-012 Création | Conservé vérifié | 962.39 | — |
| P-013 Modèles de contrat | Conservé | reste sous Gouvernance | renommage du groupe « Offre » non fait |
| P-014 Tableau de bord | **Ouvert** | — | l'onglet Activité reste une 4ᵉ vue d'audit (cible : journal unique) |
| P-015 → P-018, P-032 | Traité (dev-only) | `devOnly` vérifié dans le code | — |
| P-019 Documentation (article) | Ouvert (mineur) | — | lien actif / état vide non vérifiés |
| P-020 Document (fiche) | Ouvert (mineur) | — | vocabulaire / sections |
| P-021, P-024 | Conservé vérifié | connexions des recettes | — |
| P-022, P-037 | Traité | souches → alias (962.6 / ADR-919) | — |
| P-023 Métier | Traité (statut vente) | 962.42 | découpage du monolithe |
| P-025 Fiche marché | Traité | 962.62 (lecteurs, préréglages), 962.63 · `ui962-h5-3c` | — |
| P-026 Messagerie | Conservé vérifié | 962.61 (notifications sorties), 962.64 S4 | regroupement « Communication » abandonné (pas de déplacement de menu) |
| P-027 Module | Traité (partiel) | 962.41, 962.43 · `ui962-h5-2` | éditeurs JSON → formulaires ; découpage |
| P-028 Opérations | **Ouvert** | — | IA à 2 niveaux, clé i18n brute (cible du registre) |
| P-029 Liste presets d'organisation | **Ouvert** | — | encore une page séparée (cible : filtre du catalogue) |
| P-030 Éditeur preset | Ouvert (mineur) | — | en-tête standard |
| P-031 Plan | Traité | 962.42 | — |
| P-033 Réinitialisation | Ouvert (H6) | — | `unauthenticatedOnly` absent |
| P-034 Paramètres | Traité | 962.46, 962.61, 962.63 · `ui962-h5-3b`, `h5-3c` | — |
| P-035 Ticket | Traité | 962.64 (assign_support reste répartition seule, ADR-801.1) · `ui962-h5-3d` | — |
| P-036 Utilisateur | Traité | 962.39 · `h5-1-users` | — |

**Navigation** : Cockpit (Tableau de bord, Messagerie) · Clients (Entreprises, Communications) · Facturation · Gouvernance (Catalogue, Modèles de contrat) · Configuration (Paramètres) · Système (Accès, Opérations) · avatar › Mon compte (Mes notifications). Changements H5 : Accès sous Système (962.36), Paramètres › Facturation → Facturation › Configuration (962.46), notifications personnelles dans Mon compte (962.61), Communications ouvert aux rédacteurs (962.64). Marchés : essai Gouvernance retiré (962.63). Règle : aucune nouvelle entrée de menu sans utilité démontrée ni accord du propriétaire.

**Recettes rejouées le 2026-12-10 (clone 8955)** :
- `ui962-h5-1`, `h5-1-users`, `h5-3b`, `h5-3c`, `h5-3d`, `ui962-59`, `ui962-65` : vertes.
- `h5-3a` : 5/9 ; `h5-2` : #6 échoue. Les deux dépendent des données du clone d'origine : l'horloge simulée a fait passer les factures « open » en retard, et l'entreprise 6 n'a jamais mis les expéditions en service. Le clone 8953 refuse les connexions (419). Elles sont à rejouer sur un clone aux données d'origine.
- Suite PHP complète : 5643 OK.

**Recettes historiques non rejouées** : `audit842-people858`, `audit842-files859`, `audit842-m6` (exigent `AUDIT_PASSWORD_FILE`) et `ui962-h0` (exige `UI962_ACCOUNTS`). Ces fichiers de comptes appartiennent au propriétaire et ne sont ni lus ni demandés.

**Décisions du propriétaire encore ouvertes** :
- hotfix sécurité ADR-962.39 en PROD (P0) ;
- configuration Stripe TEST sur DEV (démo D1) ;
- `decision-commerciale-962-h52.md` : tarifs par salarié jamais facturés (P1), n°5 inclus et facturé, droit historique ADR-821, jeu n°6 ;
- annonces globales et messages à une Company (nouveau module).
