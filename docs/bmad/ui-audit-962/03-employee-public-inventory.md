# Audit UI 962 — 03 · Inventaire Salarié (A) & Public / compte (B)

> Audit **en lecture seule du code** (2026-12-09, branche `dev`). Aucune recette navigateur : chaque constat est tiré du code source cité.
> Périmètre A : `resources/js/pages/company/{my-space,my-deliveries,my-referrals,profile}/**` + accueil (`home.vue`, `dashboard.vue`) + menu calculé par `app/Core/Navigation/NavBuilder.php`.
> Périmètre B : `resources/js/pages/*.vue` (niveau racine) + `pages/{account-settings,audience,help-center,onboarding,referral,register,shared,sign}/**`.
> Note de classement : `home.vue` et `dashboard.vue` sont des fichiers racine (donc B), mais ils sont classés en A (E-006/E-007) parce qu'ils forment l'accueil du salarié. `account-settings` reste en B (X-011), comme le demande le périmètre.

---

## 1. Pages routées

### 1.A — Expérience salarié (E-xxx)

| Id | Route | Fichier | Rôle | Accès (guard) | Menu | Sous-composants composés | Liens sortants | Problèmes ergonomiques visibles dans le code |
|---|---|---|---|---|---|---|---|---|
| E-001 | `/company/my-space/:tab` (`today`, `absences`, `documents`, `received`, `payslips`, `signatures`, `exit-documents`, `overview`). Redirections : `/company/my-space` → `/today`, `/company/workforce/me` → section (additional-routes.js) | `pages/company/my-space/[tab].vue` | Self-service « Mon espace » (ADR-769/947) : 4 sections, avec en plus 5 sous-onglets dans Documents | Authentifié + société. Aucune permission : chaque section dépend des capacités `/profile/space` (`employment`, `documents`, `hr_documents`, `payslips`, `signatures`, `exit_documents`, `profile`) | **Oui** : « Mon espace » (groupe `personal`) dans le menu latéral si la personne n'a aucune entrée de gestion. Sinon il passe dans le menu avatar | `views/pages/my-space/MyWork.vue` (1 116 l., qui compose `_MyToday`, `_MyTimeMode`, `_MyShiftSwaps`, `_MyActs`, `_MyAbsences`, `_MyExpensesAndNews`, `_MyPresenceIncidents` : voir 2.A), `MyPayslips`, `MySignatures`, `MyExitDocuments`, `AccountSettingsDocuments`, `AppSectionNavigation` | `account-settings-tab` (account, security) | (1) **Salarié sans fiche (cas d'un chauffeur logistique)** : seule la section « Mon profil » est servie. Elle ne contient que 2 liens vers « Mon compte » et le message `mySpace.noEmployee` (« Aucune fiche salarié… planning, pointage et congés ne sont pas proposés »). C'est une **page relais quasi vide**, en doublon de l'entrée avatar « Mon compte ». (2) Deux niveaux de navigation empilés (sections, puis `VTabs` show-arrows avec jusqu'à 5 sous-onglets) : sur téléphone, la flèche cache des onglets. (3) La section « Aujourd'hui » (MyWork, 1 116 l.) empile pointage, périodes, pause, heures, planning, échanges, actes, frais, actualités et incidents : **défilement très long sur mobile**. (4) Le pointage existe **à 3 endroits** : accueil (PersonalHome), Mon espace › Aujourd'hui, widget d'en-tête `WorkforceClockWidget` (PP5). (5) Libellés incohérents : la carte d'accueil dit « Documents à régulariser », l'onglet dit « À fournir ». (6) Jargon affiché : « Recommencer une période », « Période de paie », bulletins marqués « Brouillon / Officiel » (`workforceMe.payslipDraft`). (7) États vides présents (À fournir, Bulletins, Signatures, Fin de contrat). |
| E-002 | `/company/my-deliveries` | `pages/company/my-deliveries/index.vue` | Liste des livraisons du chauffeur (ADR-822/843) | `module: logistics_shipments`, `permission: shipments.view_own`, surface `operations` | **Oui** : « Mes livraisons » (espace `activity`). Masquée si l'utilisateur a `shipments.view` (`excludePermission`) | — | `company-my-deliveries-id` | Conçue pour le mobile (puces de filtre, une carte par livraison, action suivante sur la carte, `cols=12`). (1) **« Marquer comme livrée » en un geste, sans confirmation ni annulation** : un tap accidentel clôt la livraison. (2) L'adresse n'est **pas cliquable** (pas de lien vers une carte ou un GPS) et le destinataire n'a pas de lien d'appel. (3) Jargon : surtitre « Logistique » (`l7.family.logistics`), bouton « Démarrer le transit ». (4) État vide présent et propre à chaque filtre, état d'erreur avec « Réessayer ». |
| E-003 | `/company/my-deliveries/:id` | `pages/company/my-deliveries/[id].vue` | Détail d'une livraison + transition de statut | idem E-002 | Hors menu (atteinte depuis E-002 ou depuis l'accueil) | — | retour vers E-002 | (1) **Erreur de chargement = redirection silencieuse** vers la liste (`catch → router.push`), sans aucun message. (2) Pas d'`AppPageHeader` (en-tête maison avec `h4`), contrairement à E-002. (3) Pas de confirmation sur « Marquer comme livrée ». (4) Origine et destination en texte brut : pas de lien carte ni téléphone, pas de preuve de livraison (photo ou signature). (5) « Aucune action disponible. » est un cul-de-sac, sans explication. |
| E-004 | `/company/my-referrals` | `pages/company/my-referrals/index.vue` | Parrainage salarié (ADR-819) | `module: workforce_referral`, `permission: workforce_referral.refer` | **Oui si** permission + fait `employment` (`requires`) : « Parrainage », groupe `personal`. **Aucun preset de rôle** ne donne `workforce_referral.refer` (bundle `workforce_referral.employee` à attribuer à la main) | 2 `VDialog` (recommander, partager) | — | (1) **Aucun état d'erreur** : si `/workforce/referrals/mine` échoue, `data` reste `null` et la page est **blanche** (seul `finally` est géré). (2) « Retirer » un parrainage se fait en un clic, sans confirmation. (3) Dialogues `max-width=520` non `fullscreen` sur mobile, avec un formulaire de 5 champs. (4) « Partager » crée un nouveau lien serveur (POST) à chaque clic. (5) Mode non configuré : l'alerte s'affiche, mais la grille « Postes ouverts » reste visible, sans boutons. (6) État vide présent pour les postes et pour « Mes parrainages ». |
| E-005 | `/company/profile/:tab` (`overview`) | `pages/company/profile/[tab].vue` | Fiche société (identité, adresses, informations légales) | `module: core.settings`, `surface: structure`, `permission: settings.view`. Un rôle **opérationnel est renvoyé vers `company403`** (guard surface) | Accessible depuis le hub Réglages (gestion). **Jamais visible pour un salarié** | `_CompanyProfileOverview` | `SettingsReturnLink`, fil d'Ariane vers `dashboard` | Inaccessible au salarié : c'est conforme. Remarque : les anciens rôles `driver` (sociétés 1-34) ont encore `settings.view` et `members.view`, mais le filtre `roleLevel` masque ces entrées. Les droits restent donc **dormants** (rapport `rbac:least-privilege-report`). Une seule tab, donc les `VTabs` sont masquées (bien). |
| E-006 | `/home` | `pages/home.vue` (racine) | **L'accueil unique** (ADR-818) : `PersonalHome` pour un salarié, `CompanyHome` (avec le bloc « Moi ») pour un gestionnaire | Authentifié + société (pas de `definePage`, donc layout company par défaut ✔) | **Oui** : « Accueil » (`dashboard`, groupe `home`) | `components/home/PersonalHome.vue` (hero, pointage, cartes d'action, soldes de congés, grille de widgets), `WorkspaceHero`, `DashboardGrid` | `/company/my-deliveries`, `/company/workforce/me` (**adresse historique** redirigée), `company-my-space-tab` | (1) Liens codés en dur vers `/company/workforce/me` (alias ADR-947) au lieu de `company-my-space-tab`. (2) Doublon du pointage avec E-001 et le widget d'en-tête. (3) Les widgets du preset `driver` incluent `compliance.rate` (permission `documents.view` que le preset ne donne plus) : widget déclaré mais invisible, configuration incohérente. (4) État vide présent (`employeeHome.empty` : « Rien d'urgent pour l'instant » + bouton « Mon espace »). |
| E-007 | `/dashboard` → `/home` | `pages/dashboard.vue` (racine) | Alias historique | redirection (`definePage({ redirect })`) + guard : un workspace `home` est renvoyé vers `/home` | — | — | — | Le landing public et l'inscription envoient encore vers `/dashboard` (double saut, sans conséquence). |

### 1.B — Public / compte (X-xxx)

| Id | Route | Fichier | Rôle | Accès | Menu | Sous-composants | Liens | Problèmes ergonomiques visibles dans le code |
|---|---|---|---|---|---|---|---|---|
| X-001 | `/` | `pages/index.vue` | Landing marketing | `public`, `layout: blank` ✔ | — | `NavbarThemeSwitcher`, `BrandLogo` | `/login`, `/register`, `/dashboard` | (1) **Promesse non tenue** : « Gérez vos clients » (CRM) et les secteurs « Beauté & bien-être, Commerce, Associations, Entreprises de services ». Or seul le jobdomain `logistique` a des rôles (`beta-services` est vide) et le CRM ou la facturation n'existent pas encore (ADR-563/566 : pas de coquille vendable). (2) « Confidentialité » est un `<span>` et **pas un lien** ; il n'y a ni CGU ni mentions légales. (3) Bouton connecté libellé par la clé brute `t('Dashboard')`. |
| X-002 | `/login` | `pages/login.vue` | Connexion + 2FA (OTP 6 chiffres) | `public`, `unauthenticatedOnly`, `blank` ✔ | — | `VOtpInput` | `/forgot-password`, `/register` | (1) Champ e-mail sans `autocomplete="username"` (le gestionnaire de mots de passe mobile peut mal remplir). (2) Placeholder Vuexy « johndoe@email.com ». (3) « Retour » de l'étape 2FA en `href="#"`. (4) L'illustration est masquée en dessous de md, donc mobile correct. |
| X-003 | `/forgot-password` | `pages/forgot-password.vue` | Demande de lien | `public`, `unauthenticatedOnly`, `blank` ✔ | — | — | `/login` | Message identique dans tous les cas (anti-énumération, correct). Aucun autre problème visible. |
| X-004 | `/reset-password?token&email` | `pages/reset-password.vue` | Définir un mot de passe (sert aussi après une invitation : « setPasswordTitle ») | `public`, `unauthenticatedOnly`, `blank` ✔ | — | jauge `usePasswordStrength` | `/login` | (1) **Lien sans `token` ni `email` non détecté** : le formulaire s'affiche et échoue seulement à l'envoi. (2) Redirection automatique vers `/login` après 2 s : la personne doit ensuite **retaper l'e-mail et le mot de passe** qu'elle vient de saisir (pas de connexion automatique). |
| X-005 | `/invitations` | `pages/invitations.vue` | Accepter l'invitation d'une société | `public` + `blank` ✔. Le guard y renvoie tout connecté sans société | — | `PendingInvitationsCard` | `/` | Rechargement complet après acceptation (correct). Le lien « Retour à l'application » mène vers `/`, qui est le landing marketing quand la personne n'a pas de société : boucle possible. |
| X-006 | `/maintenance` | `pages/maintenance.vue` | Page de maintenance + inscription à une liste | `public`, `blank` ✔ | — | lottie-player | — | Textes par défaut **en anglais codés en dur** (« We'll be back soon! », « Notify Me »), affichés tant que le serveur n'a pas répondu ou s'il échoue. |
| X-007 | `/:error(.*)` (alias `/pages/misc/not-found/…`) | `pages/[...error].vue` | 404 | `public`, `blank` ✔ | — | `ErrorHeader` | `/` | Le retour se fait vers `/` (landing marketing), même pour un salarié connecté, au lieu de `/home`. |
| X-008 | `/ui-lab` | `pages/ui-lab.vue` | Laboratoire UI | `devOnly` (guard : jamais en build) | — | — | — | Sans `layout`, donc layout company. Acceptable (dev seulement). |
| X-009 | `/home` | — | voir E-006 | | | | | |
| X-010 | `/dashboard` | — | voir E-007 | | | | | |
| X-011 | `/account-settings/:tab` (`account`, `security`). Redirections : `documents` → my-space, `preferences` → account, `/profile` → account | `pages/account-settings/[tab].vue` | « Mon compte » : identité, photo, sécurité (mot de passe, 2FA, sessions) | Authentifié + société. Pas de `layout`, donc layout company ✔ | **Oui, menu avatar** (« Mon compte », tag `avatar`) | `AccountSettingsAccount` (345 l.), `AccountSettingsSecurity` (586 l.) | — | (1) **Pas d'en-tête de page** (`AppPageHeader` absent), seulement des pilules, alors que toutes les autres pages en ont un. (2) Les champs verrouillés par le contrat affichent l'indice « Figure à votre contrat — à demander à votre entreprise », sans bouton pour faire la demande (cul-de-sac). (3) Doublon avec « Mon espace › Mon profil » (E-001), qui ne fait que relayer ici. |
| X-012 | `/audience/confirm?token` | `pages/audience/confirm.vue` | Double opt-in d'une liste de diffusion | `public`, `blank` ✔ | — | — | `/` | Aucun problème visible ; état invalide géré. |
| X-013 | `/audience/unsubscribe?token` | `pages/audience/unsubscribe.vue` | Désinscription | `public`, `blank` ✔ | — | — | `/` | La **désinscription part dès le chargement** (`onMounted`, POST), sans clic de confirmation : les scanners de liens des messageries peuvent désinscrire à tort. Aucune option « annuler ». |
| X-014 | `/help-center` | `pages/help-center/index.vue` | Centre d'aide : recherche, actions rapides par audience, problèmes fréquents, base de connaissances | `public`, `blank` ✔. Atteint depuis l'icône d'aide de l'en-tête (`NavBarSupport`) | Hors menu (icône d'en-tête) | `_HelpCenterHeader`, `_HelpCenterSearchResults`, `_HelpCenterKnowledgeBase`, `_HelpCenterFooter` | articles, `login`, support | (1) Template `v-if="data"` / `v-else-if="loading"` : **si le chargement échoue, la page est blanche** (aucune branche d'erreur). (2) Layout `blank` : le salarié **quitte le shell de l'app** et revient par le lien d'espace de `_HelpCenterHeader`. (3) Les actions rapides « company » mêlent des actions de gestionnaire (« Ajouter un membre », « Activer un module ») et des actions de salarié. Le filtrage se fait par article visible, pas par rôle. Le salarié voit donc les actions de gestion si les articles sont publics pour la société. |
| X-015 | `/help-center/:topicSlug` | `pages/help-center/[topicSlug]/index.vue` | Liste des articles d'un sujet | `public`, `blank` ✔ | — | `_HelpCenterHeader`, `_HelpCenterFooter` | fil d'Ariane, articles | État vide présent (`documentation.noArticles`) ; un sujet inexistant donne une page vide (`v-if="topic"`, puis loading). |
| X-016 | `/help-center/:topicSlug/:articleSlug` | `pages/help-center/[topicSlug]/[articleSlug].vue` | Article + avis | `public`, `blank` ✔ | — | `_ArticleFeedback`, `_HelpCenterHeader`, `_HelpCenterFooter` | — | Aucun problème bloquant visible. |
| X-017 | `/onboarding#t=…` | `pages/onboarding/index.vue` | Dossier d'intégration d'une recrue **sans compte** (ADR-796) : champs, pièces, vérification par code, envoi | `public`, `blank` ✔ ; jeton échangé contre un cookie HttpOnly | — | `DynamicFormRenderer`, `VFileInput` | — | Conçu pour le mobile (carte centrée, progression, état « réservé » pour un membre connecté). (1) **Jargon RGPD affiché à la recrue** : « Base juridique déclarée par l'entreprise : intérêt légitime / obligation légale… ». (2) Champs « disponible après vérification » : le verrouillage n'est compris qu'après lecture de l'encadré de code. (3) `VFileInput` sans `capture` : pas d'ouverture directe de l'appareil photo pour photographier une pièce. (4) « Enregistrer le brouillon » et « Envoyer » sont deux actions distinctes (l'envoi sauvegarde aussi : redondance). |
| X-018 | `/referral#t=…` | `pages/referral/index.vue` | Candidature publique par parrainage (ADR-819) | `public`, `blank` ✔ | — | — | — | (1) Le jeton est retiré de l'URL au chargement et **n'est pas échangé contre un cookie** : **recharger la page = « lien invalide »**, une impasse (contrairement à X-017). (2) Le pré-remplissage évite de redemander l'identité donnée par le parrain (correct). |
| X-019 | `/register` | `pages/register/index.vue` (1 118 l.) | Inscription : assistant de 5 à 7 étapes + paiement Stripe | `public`, `unauthenticatedOnly`, `blank` ✔ | — | 9 `_RegisterStep*` (voir 2.B), `AppStepper`, Stripe Elements | `/login` | Voir § « Parcours d'inscription ». En résumé : 5 à 7 étapes, jusqu'à ~20 champs, **aucune acceptation des CGU ni de la politique de confidentialité**, une étape « Secteur » affichée même quand un seul secteur existe, le titulaire et l'e-mail SEPA redemandés, un stepper vertical de 7 entrées sur mobile avant le formulaire, et `pa-10` (40 px) de marge sur mobile. |
| X-020 | `/sign/:token` | `pages/sign/[token].vue` | Signature électronique publique (ADR-651) | `public`, `blank` ✔ | — | — | ouverture du document (`href`, nouvel onglet) | (1) **Une erreur pendant la signature (OTP faux, erreur WebCrypto) remplace toute la carte** (`v-else-if="error"` passe avant `data`) : le document, l'OTP et les boutons disparaissent. **Impasse, il faut recharger.** (2) Le signataire salarié peut lire « **Ceci est une signature de démonstration non certifiée juridiquement** » (`uncertifiedNotice`), un message anxiogène sur un contrat réel. (3) Le panneau avancé montre l'algorithme et le niveau d'assurance eIDAS (jargon, replié par défaut). (4) Le consentement exige d'avoir ouvert le document (`documentViewed`) dans un autre onglet. Sur mobile, le PDF s'ouvre hors de la page et le retour n'est pas guidé. |

> X-009/X-010 ne sont que des renvois vers E-006/E-007 : ce ne sont pas des pages distinctes. Pages distinctes listées : 7 (A) + 18 (B) = **25**.

---

## 2. Sous-composants `_*.vue`

### 2.A — Périmètre salarié

| Id | Fichier | Parent | Rôle / remarques |
|---|---|---|---|
| E-005.a | `pages/company/profile/_CompanyProfileOverview.vue` (538 l.) | E-005 | Formulaire de la fiche société (champs dynamiques, adresse de facturation identique à celle du siège, `?missing=` ADR-785). En lecture seule sans `settings.manage` (champs `disabled`). Jamais vu par un salarié. |
| E-001.a | `pages/company/workforce/_MyToday.vue` (147 l.) | E-001 via `MyWork` | *Hors dossier du périmètre mais consommé par le salarié.* Bloc « Aujourd'hui ». |
| E-001.b | `pages/company/workforce/_MyTimeMode.vue` (319 l.) | E-001 via `MyWork` | Mode de suivi du temps. |
| E-001.c | `pages/company/workforce/_MyShiftSwaps.vue` (230 l.) | E-001 via `MyWork` | Échanges de créneaux. |
| E-001.d | `pages/company/workforce/_MyActs.vue` (202 l.) | E-001 via `MyWork` | Déclaration d'actes (`AppDialog`). |
| E-001.e | `pages/company/workforce/_MyAbsences.vue` (71 l.) | E-001 via `MyWork` | Absences (`AbsenceFileDrawer`). |
| E-001.f | `pages/company/workforce/_MyExpensesAndNews.vue` (250 l.) | E-001 via `MyWork` | Frais et actualités (`AppDrawer`). |
| E-001.g | `pages/company/workforce/_MyPresenceIncidents.vue` (196 l.) | E-001 via `MyWork` | Incidents de présence (`AppDrawer`). |

> E-001.a–g sont physiquement dans `pages/company/workforce/` : ce sont des sous-composants de **page** qui servent une **vue** (`views/pages/my-space/MyWork.vue`). Ce couplage croisé (`views` importe `pages/_*`) est fragile : il faudrait les déplacer dans `views/pages/my-space/`.

### 2.B — Périmètre public / compte

| Id | Fichier | Parent | Rôle / remarques |
|---|---|---|---|
| X-019.a | `register/_RegisterStepIndustry.vue` (63 l.) | X-019 | Choix du secteur (cartes). Affiché même avec un seul secteur, présélectionné (ADR-950.2). |
| X-019.b | `register/_RegisterStepCompany.vue` (161 l.) | X-019 **+ réutilisé** par `platform/companies/create.vue` | Nom, pays, forme juridique, champs dynamiques (général, adresse, facturation, e-mail de facturation). |
| X-019.c | `register/_RegisterStepConvention.vue` (79 l.) | X-019 | Choix de la convention collective (conditionnel `needs_choice`). |
| X-019.d | `register/_RegisterStepScope.vue` (26 l.) | X-019 | Sous-secteur de la convention (conditionnel). |
| X-019.e | `register/_RegisterStepPrepared.vue` (222 l.) | X-019 | « Ce que Leezr a préparé » : convention, modules, fonctions, congés, documents, règles de temps de travail. |
| X-019.f | `register/_RegisterStepPlan.vue` (171 l.) | X-019 (dans l'étape `prepared`) **+** `platform/companies/_CreateStepSubscription.vue` | Choix du plan, mensuel ou annuel. |
| X-019.g | `register/_RegisterStepAddons.vue` (113 l.) | X-019 (dans l'étape `prepared`) | Modules optionnels payants. |
| X-019.h | `register/_RegisterStepAccount.vue` (134 l.) | X-019 | Prénom, nom, e-mail, mot de passe (+ règles). |
| X-019.i | `register/_RegisterStepSummary.vue` (699 l.) | X-019 | Récapitulatif, code promo, taxes, paiement carte ou SEPA. |
| X-014.a | `help-center/_HelpCenterHeader.vue` (57 l.) | X-014, X-015, X-016 | Bandeau, liens d'espaces, connexion. |
| X-014.b | `help-center/_HelpCenterFooter.vue` (43 l.) | X-014, X-015, X-016 | « Besoin d'aide ? », contacter le support. |
| X-014.c | `help-center/_HelpCenterKnowledgeBase.vue` (218 l.) | X-014 | Base de connaissances. |
| X-014.d | `help-center/_HelpCenterSearchResults.vue` (199 l.) | X-014 | Résultats de recherche. |
| X-016.a | `help-center/_ArticleFeedback.vue` (132 l.) | X-016 | Avis « utile / pas utile ». |
| X-0xx.z | `help-center/_HelpCenterQuickActions.vue` (104 l.) | **orphelin** | Importé nulle part : `index.vue` réimplémente les actions rapides en ligne. Code mort. |
| X-0xx.y | `shared/_PermissionMatrix.vue` (872 l.) | **hors périmètre fonctionnel** : `company/roles.vue` + `platform/access/_RolesTab.vue` | Matrice de droits partagée Company/Platform, rangée sous `pages/shared/`. Ce dossier ne contient aucune page routée : ce composant devrait vivre dans `components/`. |

---

## 3. Sections thématiques

### 3.1 Menu réel d'un salarié

Calcul : `NavController::company` → `roleLevel = 'operational'` (rôle `is_administrative = false`), permissions = `effectivePermissionKeys()` du rôle, faits personnels = `PersonalSpaceReadModel::capabilities` → `NavBuilder::forCompany`. Les entrées `surface: structure` sont retirées en opérationnel. Sans entrée « management », l'espace `personal` passe dans le **menu latéral**, sauf les entrées taguées `avatar`.

**Chauffeur-livreur, preset actuel** (`JobdomainRegistry`, bundles `theme.full` + `shipments.delivery` → `theme.view`, `theme.manage`, `shipments.view_own`, `shipments.manage_status`) :

- Menu latéral :
  1. **Accueil** → `/home` (`dashboard`, groupe `home`)
  2. **Mes livraisons** → `/company/my-deliveries` (`my-deliveries`, surface `operations`, donc espace `activity`, seule entrée)
  3. **Mon espace** → `/company/my-space/today` (`my-space`, groupe `personal`). Sans fiche salarié, la page retombe sur « Mon profil ».
- Menu avatar : **Mon compte** → `/account-settings/account` ; Déconnexion.
- En-tête : recherche globale (`CompanySearchBar`), notifications, aide (`/help-center`), widgets globaux (horloge si fiche salarié).

**Variantes observées en base** :

- Anciens rôles `driver` (sociétés 1-3, 31-34) : ont en plus `settings.view` et `members.view`. Les entrées liées (Profil société, Collaborateurs) sont `surface: structure`, donc **masquées**. Le menu ne change pas, mais les droits restent dormants.
- `driver` de la société 101 : a en plus `documents.view` (masqué, structure) et `workforce.timesheet_view`. Il voit donc l'entrée **« Temps & pointages »** (`workforce-time`, groupe `time`, qui n'est pas un espace de gestion), c'est-à-dire la page de gestion du temps, en plus de son pointage dans Mon espace.
- Rôle « Salarié » de recette (`leave_request`, `timesheet_view`, `timesheet_submit`) : Accueil · **Temps & pointages** · Mon espace (+ Mon compte en avatar). « Congés » n'apparaît pas : il demande `leave_view_all`, `approve` ou `manage`. Les congés se demandent depuis Mon espace › Mes absences.
- **Parrainage** (`my-referrals`) n'apparaît que si le rôle porte `workforce_referral.refer` **et** si la personne a une fiche salarié. Aucun preset ne l'attribue.

### 3.2 Parcours d'inscription pas à pas (`/register`)

Étapes : `stepKeys = industry, company, [convention], [scope], prepared, account, summary`, soit **5 étapes au minimum et 7 au maximum**. Le paiement Stripe est une sous-phase du récapitulatif.

| # | Étape | Champs / choix | Remarques |
|---|---|---|---|
| 1 | Secteur d'activité | 1 carte (jobdomain) | Un seul secteur aujourd'hui (`logistique`) : il est présélectionné mais **l'étape reste affichée**. C'est un clic inutile (PP4). |
| 2 | Entreprise | Encadré « Retrouvez votre entreprise » : **SIRET** + bouton Rechercher (facultatif). Puis Nom de l'entreprise*, Pays*, Forme juridique ; champs dynamiques FR : **SIRET***, N° TVA, Code APE (NAF) ; adresse du siège (rue, complément, ville, CP, région), téléphone ; interrupteur « facturation = siège » ; si désactivé : Raison sociale, adresse de facturation (5 champs) ; **E-mail de facturation** (toujours visible) | Jusqu'à **16 champs dynamiques** + 3 fixes. Le SIRET de la recherche est recopié dans le champ dynamique (pas de double saisie, ADR-950.2). La recherche est relancée au clic sur « Suivant ». **« Raison sociale » n'est demandée que si l'adresse de facturation diffère**, et en double du « Nom de l'entreprise » quand l'annuaire n'a rien trouvé. |
| 3 | Convention (si plusieurs candidates) | Choix radio ou « Je ne sais pas encore » | Libellés juridiques (« Règles en vérification », « En partie vérifiée ») affichés à un prospect. |
| 4 | Activité (si la convention l'exige) | Sous-secteur ou « Une autre activité » | Le titre « Activité » **reprend le nom de l'étape 1** (« Secteur d'activité ») : confusion. |
| 5 | Votre configuration | Case « C'est bien ma convention » ; aperçu (modules, « N fonctions de votre convention », congés familiaux, « N informations collaborateur », règles de temps de travail « non encore vérifiée juridiquement ») ; **plan** (mensuel/annuel) ; **modules optionnels** | Écran le plus dense : la préparation, l'offre et les options sont réunies sur un seul écran. Jargon : « fonctions », « informations collaborateur », « vérification juridique ». |
| 6 | Compte | Prénom*, Nom*, E-mail* (**pré-rempli depuis l'e-mail de facturation** tant qu'il n'a pas été modifié), Mot de passe* (5 règles) | Pas de confirmation du mot de passe (correct). |
| 7 | Récapitulatif (+ paiement) | Code promo ; si payant : carte, ou SEPA avec **Titulaire du compte + E-mail** | **Le titulaire et l'e-mail SEPA sont redemandés** alors que le prénom, le nom et l'e-mail sont connus (ils ne sont pas pré-remplis, `sepaName`/`sepaEmail` vides) : contraire à PP2. **Aucune case CGU / confidentialité** dans tout le parcours. Les liens « Modifier » utilisent une table d'index codée en dur (`['industry','prepared','prepared','company','account'][$event]`), qui est fragile. |

**Ce qui est demandé deux fois** : (a) titulaire et e-mail SEPA (déjà connus) ; (b) « Raison sociale » en plus du « Nom de l'entreprise » ; (c) l'e-mail du compte, recopié de l'e-mail de facturation, ce qui pousse à confondre l'e-mail personnel et l'adresse de facturation ; (d) après une **reprise de session** (`persistence`), on revient au plus loin à l'étape 2 et la recherche officielle est rejouée (choix de convention et de sous-secteur à refaire). Après inscription : redirection vers `/dashboard`, puis `/home`.

### 3.3 Mobile

- **Bons points** : Mes livraisons (cartes plein écran, action suivante sur la carte, puces de filtre) ; `/onboarding`, `/referral` et `/sign` sont des cartes centrées de largeur maximale 520-560 px ; Mon espace a des libellés de sections courts (`sectionsShort`) ; illustrations des pages d'authentification masquées en dessous de md.
- **Problèmes** :
  - Inscription : `AppStepper` en **vertical sur xs**, donc 5 à 7 entrées empilées **avant** le formulaire. Marge `pa-10` (40 px) sur la colonne du formulaire. L'étape 5 très dense.
  - Mon espace : double niveau sections + onglets (`show-arrows`, onglets masqués) et section « Aujourd'hui » très longue (MyWork 1 116 l.).
  - Mes parrainages : dialogues non `fullscreen` en dessous de sm.
  - Livraisons : adresse non cliquable (ni carte ni GPS), aucun bouton d'appel, aucune confirmation avant une action irréversible faite au pouce.
  - Signature : le document s'ouvre dans un autre onglet ; le consentement exige ce passage.
  - Onboarding : `VFileInput` sans `capture="environment"` (pas de prise de photo directe d'une pièce).
  - Aide : layout `blank`, le salarié sort du shell (plus de menu ni de bouton retour natif de l'app).

### 3.4 Pages hors menu

| Page | Comment on y arrive |
|---|---|
| E-003 Détail livraison | Carte de E-002 / accueil |
| E-005 Profil société | Hub Réglages (gestion uniquement, 403 pour un opérationnel) |
| E-007 `/dashboard` | Alias, liens historiques |
| X-001 à X-008, X-012, X-013, X-015 à X-020 | Liens d'e-mail (invitation, reset, signature, onboarding, parrainage, audience), landing, 404 |
| X-014 Aide | Icône d'aide dans l'en-tête (`NavBarSupport`), pas une entrée de menu |
| X-011 Mon compte | Menu avatar uniquement, plus les deux liens relais de « Mon espace › Mon profil » |
| `/company/workforce/me` | Redirection : encore utilisée en dur par `PersonalHome` |

### 3.5 Libellés jargon (montrés à un salarié ou à un prospect)

| Où | Libellé affiché | Public | Pourquoi c'est un problème |
|---|---|---|---|
| E-002 | « Logistique » (surtitre), « Démarrer le transit » | Chauffeur | Vocabulaire de module et d'exploitant. « Partir en livraison » serait plus naturel. |
| E-001 / E-006 | « Recommencer une période », « Période de paie » | Salarié | Concept interne du pointage multi-périodes. |
| E-001 | Bulletins « Brouillon » / « Officiel » | Salarié | Un salarié ne devrait jamais voir un bulletin « brouillon ». |
| E-006 vs E-001 | « Documents à régulariser » vs « À fournir » | Salarié | Deux noms pour la même chose. |
| X-020 | « Ceci est une signature de démonstration non certifiée juridiquement », « eIDAS », algorithme | Signataire | Anxiogène sur un vrai contrat, et technique. |
| X-017 | « Base juridique déclarée… : intérêt légitime / obligation légale » | Recrue | Vocabulaire RGPD brut. |
| X-019 (ét. 3-5) | « Règles en vérification », « non encore vérifiée juridiquement », « N fonctions de votre convention », « N informations collaborateur », « Durée hebdomadaire maximale… selon votre convention » | Prospect | Vocabulaire juridique et interne au moment où il faut rassurer. |
| X-019 | « Choisissez des modules optionnels » | Prospect | « Module » est un terme d'architecture. |
| X-001 | « Gérez vos clients », secteurs non livrés | Prospect | Promesse non tenue (ADR-566). |
| X-006 | Textes anglais codés en dur | Tous | Non traduits. |
| X-002 | « johndoe@email.com » | Tous | Résidu de la démo Vuexy. |

### 3.6 États vides

| Page | État vide | État d'erreur |
|---|---|---|
| E-001 À fournir / Bulletins / Signatures / Fin de contrat | ✔ | ✔ (alerte + Réessayer au niveau de la page) |
| E-001 « Mon profil » sans fiche | message `noEmployee`. La page reste presque vide | — |
| E-002 Mes livraisons | ✔ par filtre | ✔ Réessayer |
| E-003 Détail | « Aucune action disponible. » (sec) | ✘ redirection silencieuse |
| E-004 Parrainage | ✔ postes et parrainages | ✘ **page blanche** |
| E-006 Accueil | ✔ « Rien d'urgent pour l'instant » | messages toast |
| X-014 Aide | — | ✘ **page blanche** |
| X-015 Sujet | ✔ `noArticles` | ✘ page vide si sujet introuvable |
| X-018 Parrainage public | — | ✔ « lien invalide », mais aussi au simple rechargement |
| X-020 Signature | — | ✘ l'erreur **efface** le formulaire |

---

## 4. Constats majeurs (classés par impact)

1. **Inscription sans acceptation des CGU ni de la politique de confidentialité** (X-019, X-019.h/i). La landing n'a pas de lien CGU, et « Confidentialité » y est un texte inerte (X-001). C'est un risque juridique et commercial direct, sur le socle « commercialisable ».
2. **Signature publique : toute erreur (OTP faux, échec WebCrypto) efface le document et les boutons** (`v-else-if="error"` avant `data`, X-020). Le signataire est bloqué et doit recharger. Le message « signature de démonstration non certifiée » s'affiche en plus quand la signature n'est pas certifiée.
3. **Landing qui promet ce qui n'existe pas** : un CRM (« Gérez vos clients ») et 6 secteurs, alors qu'il n'y a qu'un jobdomain avec des rôles (X-001). C'est une violation d'ADR-566 (pas de coquille vendable) et d'ADR-563 (contacts ≠ CRM).
4. **« Mon espace » quasi vide pour un chauffeur sans fiche salarié** (E-001) : une entrée de menu principale qui ne mène qu'à 2 liens vers « Mon compte », déjà présent dans l'avatar. Doublon et impasse pour le profil d'utilisateur le plus nombreux du vertical logistique.
5. **« Marquer comme livrée » en un geste, sans confirmation ni annulation**, sur liste et détail, en usage au pouce (E-002/E-003). En plus, l'adresse n'est pas cliquable (ni GPS ni appel) : l'outil terrain n'est pas encore utilisable de bout en bout.
6. **Données redemandées à l'inscription** : titulaire et e-mail SEPA non pré-remplis, « Raison sociale » doublant le « Nom de l'entreprise », e-mail du compte copié de l'e-mail de facturation, et choix de convention perdus à la reprise (X-019). Contraire à PP2.
7. **Parcours d'inscription long et dense** : 5 à 7 étapes, une étape « Secteur » inutile quand il n'y a qu'un secteur, une étape 5 qui mêle préparation, offre et options, et un stepper vertical de 7 entrées sur mobile avant le premier champ (X-019).
8. **Pages blanches en cas d'échec réseau** : Mes parrainages (E-004) et Centre d'aide (X-014) n'ont aucune branche d'erreur. Le détail d'une livraison redirige sans message (E-003).
9. **Pointage triplé** (accueil, Mon espace › Aujourd'hui, widget d'en-tête) et section « Aujourd'hui » de 1 116 lignes qui empile 10 blocs (E-001/E-006). C'est une juxtaposition (PP5) et un très long défilement sur téléphone.
10. **Parrainage public : recharger la page rend le lien « invalide »** (le jeton est retiré de l'URL sans cookie, X-018). Une impasse pour un candidat sur mobile.
11. **Jargon interne visible par le salarié et la recrue** : « Démarrer le transit », « Recommencer une période », bulletins « Brouillon », base juridique RGPD, « fonctions / informations collaborateur / vérification juridique » à l'inscription (voir 3.5).
12. **Désinscription d'audience automatique au chargement** (X-013) : les scanners de liens des messageries peuvent désinscrire des contacts à leur insu.
13. **Entrée « Temps & pointages » (page de gestion) servie à un rôle salarié** qui ne détient que `workforce.timesheet_view` (rôles « Salarié » de recette et `driver` de la société 101), en plus de son propre pointage dans Mon espace. C'est une ambiguïté de menu ; le périmètre réel des données de cette page reste à vérifier.
14. **Incohérences de présentation** : « Mon compte » sans en-tête de page (X-011), détail de livraison sans `AppPageHeader` (E-003), libellés « À régulariser » et « À fournir » pour le même objet, textes anglais codés en dur sur la maintenance (X-006), 404 qui renvoie vers la landing même quand on est connecté (X-007).
15. **Dette de structure** : `_HelpCenterQuickActions.vue` orphelin ; `shared/_PermissionMatrix.vue` rangé sous `pages/` sans page routée ; sous-composants `_My*.vue` de `pages/company/workforce/` importés par une **vue** (`views/pages/my-space/MyWork.vue`) ; liens en dur vers l'alias `/company/workforce/me` (E-006) ; droits dormants (`settings.view`, `members.view`) sur les anciens rôles `driver`.

**Conformité BMAD-UI-001** : ✔ sur tout le périmètre. Les pages company n'ont pas de `layout:`. Les pages d'authentification et les pages publiques ont `layout: 'blank'`. Seule `ui-lab.vue` (devOnly) n'a pas de layout, ce qui est acceptable.

---

**Vérification** : fichiers `.vue` trouvés dans le périmètre = **25 pages routées** (5 sous `company/{my-space,my-deliveries,my-referrals,profile}`, 10 à la racine de `pages/`, 10 sous `account-settings`, `audience`, `help-center`, `onboarding`, `referral`, `register` et `sign`) + **17 sous-composants `_*.vue`** (1 sous `company/profile`, 6 sous `help-center`, 9 sous `register`, 1 sous `shared`), soit **42 fichiers**. Listés : 25 pages (E-001…E-007 = 7, X-001…X-020 = 18 pages distinctes ; X-009 et X-010 sont des renvois) + 17 sous-composants dans le périmètre (dont 1 orphelin) + 7 sous-composants `_My*.vue` en annexe (hors dossier du périmètre, consommés par le salarié) → **42/42 couverts**.
