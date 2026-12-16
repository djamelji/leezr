# Espace collaborateur — préparation de la refonte (entrées)

Audit en lecture seule, 2026-12-16, sur `/Users/djamel/Sites/leezr` (branche `dev`, `7bfd2d2e`). Aucun code modifié.
Objectif : **aucun 403 prévisible** et **aucun message demandant à un collaborateur une action qu'il ne peut pas faire**.
Audits existants réutilisés (pas de nouvel audit global) : `docs/bmad/ADR-786-RBAC-AUDIT.md` (matrice des refus par profil),
`docs/bmad/COMPANY-CONSOLIDATION-AUDIT.md:25` (garde de routes `meta.module` / `meta.permission`). Ils couvrent les **routes** ;
le présent document couvre les **appels API émis depuis des écrans déjà autorisés**, que ces audits ne traitent pas.

---

## 1. La chaîne qui produit le message « activez-la dans Réglages › Fonctionnalités »

1. Middleware de route `company.access:use-module,<clé>` refuse → `app/Company/Http/Middleware/EnsureCompanyAccess.php:60-77` : `403` avec `message = __('modules.inactive_for_company')` (`:65`). Même texte dans `app/Http/Middleware/EnsureModuleActive.php:53-57` (qui renvoie aussi `module`).
2. Texte : `lang/fr/modules.php:11` — « Cette fonctionnalité n'est pas activée pour votre entreprise : activez-la dans Réglages › Fonctionnalités. » — **identique pour tous les lecteurs**, administrateur ou non.
3. Client : `resources/js/utils/api.js:123-156` — tout 403 (hors suspension) affiche `toast(response._data?.message, 'error')` (`:152-153`), sauf option `_silent403` (8 usages dans le code).
4. Le `.catch()` d'un composant **n'empêche pas** le toast : `onResponseError` s'exécute avant le rejet de la promesse.

Contre-exemple déjà correct à généraliser : la page `pages/company/module-unavailable.vue:28-47` choisit l'indication selon le droit
(`canManageModules` → « Vous pouvez l'activer depuis Réglages › Fonctionnalités », sinon `moduleUnavailable.askAdmin`
« Pour en bénéficier, demandez à un administrateur de votre entreprise »). Les messages `access.permission_required`
(`lang/fr/access.php:7`) sont déjà neutres (« demandez l'accès à un administrateur »).

Contrôle statique complémentaire : aucune clé i18n contenant « Réglages », « Paramètres › », « activez » ou « administrateur »
n'est utilisée dans les écrans collaborateur (`views/pages/my-space/*`, `pages/company/workforce/_My*.vue`,
`components/home/PersonalHome.vue`, `pages/company/my-space/[tab].vue`, `AssistantPanel.vue`, `WorkDayDrawer.vue`) — vérifié par script
sur `fr.json`. Le message administrateur n'arrive donc **que** par la réponse serveur 403.

---

## 2. Inventaire des appels depuis les écrans collaborateur

Périmètre balayé : tous les `$api(` de `views/pages/my-space/*.vue`, `pages/company/workforce/_My*.vue`, `pages/company/my-space/[tab].vue`,
`components/home/PersonalHome.vue`, `modules/company/home/*.store.js`, `modules/company/me/personal-space.store.js`,
`core/stores/workforce-clock.js`, `components/app/AssistantPanel.vue`, `components/workforce/WorkDayDrawer.vue`, `pages/company/my-referrals`,
`pages/company/my-deliveries`, `layouts/components/*` ; puis chaque endpoint rapproché de son middleware dans `routes/company.php`.

Source canonique des capacités personnelles : `GET /profile/space` → `app/Modules/Core/Members/ReadModels/PersonalSpaceReadModel.php:27-49`
(`documents`, `payslips`, `signatures`, `employment`, `time_clock`, `planning`, `leave`, `hr_documents`, `exit_documents`), consommée par
`usePersonalSpaceStore().can()` (ADR-769). Côté client, `useCompanyPermissionContext().moduleActive()` (`composables/useCompanyPermissionContext.js:11`).

### 2.1 Cas fautifs (403 prévisible ou message inadapté)

| # | Fichier:ligne | Endpoint | Garde serveur | Garde client actuelle | Effet | Correction proposée |
|---|---|---|---|---|---|---|
| **E1** | `pages/company/workforce/_MyWorkIncidents.vue:33` (monté par `views/pages/my-space/MyWork.vue:451`, onglet « Aujourd'hui ») | `GET /workforce/me/work-incidents` | `company.access:use-module,workforce_incidents` (`routes/company.php:744`) ; pas de `module.history` | `v-if="employee"` seulement | **À chaque ouverture d'« Aujourd'hui »**, tout salarié d'une société sans `workforce_incidents` (ou module archivé) reçoit un toast rouge « … activez-la dans Réglages › Fonctionnalités ». Le `catch` (`:40`) ne l'empêche pas | Ajouter la capacité `work_incidents` = `$activeEmployee && ModuleGate::isActive($company,'workforce_incidents')` dans `PersonalSpaceReadModel.php:38-49`, et `v-if="employee && space.can('work_incidents')"` à `MyWork.vue:451` (même schéma que `planning`/`leave`). Repli minimal : `moduleActive('workforce_incidents')` comme `MyWork.vue:749` |
| **E2** | message serveur global | tout `use-module` refusé | `EnsureCompanyAccess.php:65`, `EnsureModuleActive.php:55` | — | Le texte « activez-la dans Réglages › Fonctionnalités » est servi à des personnes sans `modules.manage` | Message selon le lecteur : si `modules.manage` (clé `MODULE_STATE_ACTION.inactive`, `core/modules/moduleAvailability.js:20`) → texte actuel ; sinon « Cette fonctionnalité n'est pas disponible dans votre entreprise. » (+ « demandez à un administrateur » seulement si utile). Ajouter `code: 'module_inactive'` à la réponse (aujourd'hui seule `EnsureModuleActive` renvoie `module`) pour que le client puisse aussi **ne pas** toaster un GET de lecture |
| **E3** | `pages/company/module-unavailable.vue:56-63` (cas `option`) | — (page) | — | `hint` dépend du droit, **mais pas `message`** | Pour un module « sur demande », un non-administrateur lit `moduleUnavailable.option.contactSales` (`fr.json:15902`) : « … contactez notre équipe commerciale depuis Réglages › Fonctionnalités » | Message conditionné à `canManageModules` comme `hint` (`:62`) ; sinon `askAdmin` |

### 2.2 Appels vérifiés conformes (pas d'action)

| Fichier:ligne | Endpoint | Garde serveur | Garde client |
|---|---|---|---|
| `pages/company/workforce/_MyShiftSwaps.vue:28,60-61` | `/workforce/me/shift-swaps`, `…/swap-candidates`, `…/swap-targets` | `workforce_planning` (`routes/company.php:784-789`) | `v-if="moduleActive('workforce_planning')"` (`MyWork.vue:749`) |
| `_MyWorkIncidents.vue:63` (contestation) | `/workforce/me/discipline-facts/{id}/contest` | `workforce_discipline` (`:749`) | `facts` vides si module inactif (serveur `MyWorkIncidentController` index, `DisciplineAccess::disciplineActive`) |
| `MyWork.vue:854`, `workforce-clock.js:326,330` | `/workforce/me/leaves*` | `workforce_leave` (`:776-779`) | `hasLeaveModule` (`MyWork.vue:145`) |
| `employee-home.store.js:42,50` | `/workforce/me/shifts`, `/workforce/me/leaves` | `workforce` / `workforce_leave` | `space.can('planning')`, `space.can('leave')` (`PersonalHome.vue:170`) |
| `employee-home.store.js:73` | `/my-deliveries` | module + `shipments.view_own` (`:644`) | `canDeliveries` (`PersonalHome.vue:39`, `:163`) |
| `workforce-clock.js:210` | `/workforce/me` | `workforce` (`:733`) | `space.can('time_clock')` (`workforce-clock.js:201`) |
| `MySignatures.vue:32` | `/workforce/signature/me` | `workforce_signature` (`:1409`) | onglet `cap: 'signatures'` (`[tab].vue:35`) |
| `MyPayslips.vue:19`, `[tab].vue:85` | `/profile/payslips`, `/profile/documents` | `core.documents` (`:370`) | `cap: 'payslips'` / `space.can('documents')` |
| `MyExitDocuments.vue:15` | `/workforce/me/documents` | `workforce` | `cap: 'exit_documents'` |
| `MyHours.vue:125` | `POST /workforce/timesheets/{id}/submit` | `workforce.timesheet_submit` (`:1121`) | `v-if="p.submittable && can('workforce.timesheet_submit')"` (`MyHours.vue:380`) |
| `_MyActs`, `_MyAbsences`, `_MyTimeMode`, `_MyExpensesAndNews`, `_MyPresenceIncidents`, `MyHours.vue:61,67` | `/workforce/me/{acts,absences,time-policy,tracking,expenses,announcements,presence-incidents,hours*}` | `workforce` seul (`:733`) ; contrôleurs sans autre garde de module (`ExtensionsController.php:24,92,120`) | `v-if="employee"` (implique `workforce`) |
| `AssistantPanel.vue:12` | `/assistant/status` | aucun module (`:1467-1469`) | — |
| `pages/company/my-referrals/index.vue:24` | `/workforce/referrals/mine` | `workforce_referral` (`:688`) | `definePage meta.module` + `permission` (`:13`) |

### 2.3 Défauts secondaires (même famille, hors module)
- **Double toast** : `MyHours.vue:129` affiche son propre toast après le toast global de `api.js` (même cas pour `components/workforce/AbsenceFileDrawer.vue:20`, écran gestionnaire). À aligner sur un seul message.
- **Gestionnaire salarié** : `CompanyHome.vue:85,93` et `WorkforceTodayBand` (`CompanyHome.vue:110`) sont déjà gardés (module + permission). Rien d'autre trouvé sur `/home`.

**Compte** : 3 cas à corriger (E1 appel prévisible, E2 message serveur global, E3 message de page), 2 défauts secondaires (double toast), 13 familles d'appels vérifiées conformes.

**Ordre proposé** : E1 (impact quotidien, correctif local + capacité serveur) → E2 (supprime toute la classe de messages administrateur pour les non-administrateurs, filet de sécurité pour les cas futurs) → E3 → double toast.
Garde-fou de non-régression : un test e2e « collaborateur sans modules optionnels » qui ouvre chaque onglet de « Mon espace » et l'accueil, et échoue sur toute réponse 403 ou tout toast d'erreur.

---

## 3. Navigation mobile de « Mon espace » : libellés tronqués

Composant : `resources/js/core/components/AppSectionNavigation.vue` (monté par `pages/company/my-space/[tab].vue:140`), branche mobile `:68-133` (`smAndDown`).

Libellés courts (`mySpace.sectionsShort`) :

| Section | FR (`fr.json:13432-13438`) | EN (`en.json:13428-13434`) |
|---|---|---|
| today | Aujourd'hui (11) | Today (5) |
| hours | Heures (6) | Hours (5) |
| absences | Absences (8) | Absences (8) |
| documents | Documents (9) | Documents (9) |
| overview | Profil (6) | Profile (7) |

**Cause (lue dans le CSS, à confirmer au navigateur)** :
- Chaque onglet est un `VBtn` `flex: 1 1 0`, `padding-inline: 1px`, libellé à `0.6875rem` (11 px) avec `text-overflow: ellipsis; white-space: nowrap` (`AppSectionNavigation.vue:141-175`).
- Mais les onglets **inactifs** sont en `variant="text"` (`:80`), et la règle Vuexy `body .v-btn:not(.v-btn--icon, .v-tab).v-btn--variant-text.v-btn--size-default { padding-inline: 0.75rem }` (`resources/styles/@core/template/libs/vuetify/components/_button.scss:23`, `:129-132`) a une spécificité (0,4,1) supérieure à `.app-section-nav--mobile .asn-mtab` (0,2,0). Les onglets inactifs perdent donc **24 px** de largeur utile ; l'onglet actif (`tonal`) n'est pas touché.
- Largeur : à 390 px, contenu = 390 − 2×16 (`resources/styles/styles.scss:84-88`) = 358 px ; 5 onglets, 4 écarts de 2 px → ~70 px par onglet ; libellé inactif ≈ **46 px**, actif ≈ 68 px. À 11 px, « Absences », « Documents », « Aujourd'hui » dépassent 46 px (estimation, police non mesurée) → « Absenc… », « Docum… », « Aujourd… » ; « Heures » et « Profil » passent. Cela correspond exactement aux troncatures rapportées (qui ne touchent que les onglets non sélectionnés).
- Le calcul de débordement `maxVisible = floor(width / 64)` (`:35`) donne 5 à 358 px : pas de « Plus », les 5 onglets restent serrés.

**Options**
1. **Correctif immédiat** : neutraliser le padding Vuexy pour ce composant (sélecteur de même spécificité ou plus, ex. `.app-section-nav--mobile .v-btn.asn-mtab.v-btn--variant-text { padding-inline: 1px }`), sans toucher `@core`. Gain : +24 px par onglet inactif.
2. **Seuil de débordement mesuré** : remplacer 64 px par une largeur minimale dérivée du libellé le plus long (ou 72 px), pour basculer en « Plus » plutôt que tronquer.
3. **Libellé sur deux lignes** (`white-space: normal`, 2 lignes max, hauteur 56 px conservée) si 1 ne suffit pas pour « Aujourd'hui ».
4. **Cible R2.2** : la barre basse à 5 entrées de la maquette (`accueil-light-espace-collaborateur.html` : « Ma journée · Planning · Heures · Documents · Plus », avec `env(safe-area-inset-*)`) remplace cette barre d'onglets en haut de page ; les sections deviennent des entrées de navigation. Les libellés de la maquette diffèrent (« Ma journée » vs « Aujourd'hui ») : vocabulaire à fixer avec ChatGPT.
- Recommandation : 1 tout de suite (petit, isolé) + test e2e à 375 et 390 px qui vérifie `scrollWidth <= clientWidth` sur chaque `.asn-mtab__label` ; 4 dans R2.2.
- Les sous-onglets documents (`[tab].vue:165`, `VTabs show-arrows`) défilent au lieu de tronquer : non concernés.

---

## 4. Sources de la maquette `accueil-light-espace-collaborateur.html` (toutes existantes)

| Élément | Source | Garde |
|---|---|---|
| Prise de poste 06:00 · pointée à 05:56 ; temps de travail 5 h 46 · fin prévue 13:30 | `GET /workforce/me` → `today_clock`, `day`, `open_entry` (`core/stores/workforce-clock.js:210-216`) ; créneau via `/workforce/me/shifts` | `space.can('time_clock')` |
| Congés restants 12 j · au 31 mai | `leave_balances` du même appel (`workforce-clock.js:216`) | `space.can('leave')` |
| À faire 2 · dont 1 signature | `GET /profile/space` → `counts.signatures_to_sign`, `counts.document_requests`, `counts.timesheets_to_send` (`PersonalSpaceReadModel.php:75-80`) | capacités `signatures`, `documents` |
| Liste « À faire » (signer le contrat, fournir le permis) | `/workforce/signature/me` (`MySignatures.vue:32`), `/profile/documents` (`[tab].vue:85`) | idem |
| Frise « Votre service » (prise de poste, maintenant, fin, demain repos) | `/workforce/me/shifts?days=14` (`employee-home.store.js:42`) + pointage du jour | `space.can('planning')` |
| « En direct · mis à jour à 11:42 » | `LiveIndicator.vue` (statut honnête ; en polling : « Actualisé à HH:MM ») | — |

Aucun bloc de cette maquette n'exige un endpoint nouveau. Le seul nouvel élément de contrat est la capacité `work_incidents` (E1).
