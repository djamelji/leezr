# ADR-986 — « Modules » redevient une entrée principale Company : « Votre Leezr » (exploiter) et « Catalogue » (choisir), un seul endroit canonique

**Statut** : ACCEPTÉ avec compléments (ChatGPT, 2026-12-16 ; section « Compléments ») — conception seule, aucune implémentation
**Décision propriétaire** : « Modules » en entrée principale Company, **validée par le propriétaire** (arbitrage n° 4 de `docs/bmad/ROADMAP-LEEZR-PRODUCT-COMPLETION.md`). Cet ADR remplace **ADR-914 A, clause DP-2 = a appliquée aux modules** (ADR-914.3, décision 1 : « « Modules » devient la section « Fonctionnalités » de Réglages »). Le reste d'ADR-914.3 est inchangé.
**Lot** : R2 (identité 2027 : ADR « Modules en entrée principale », suppression de « Réglages › Fonctionnalités »), surface signature « catalogue ».
**Relectures appliquées** : leezr-architect (ADR-562, ADR-802, ADR-775/782, aucun second moteur de navigation) et leezr-tenant-guardian (ADR-786 visibilité = autorisation, profil Billing). Hiérarchie : décision propriétaire > gouvernance/invariants > ADR > mission.

## 1. Contexte (faits vérifiés dans le code)

| Fait | Chemin | Constat |
|---|---|---|
| Entrée actuelle | `app/Modules/Core/Modules/CoreModulesModule.php:21` | `'group' => 'settings'`, `'settings' => ['section' => 'features', 'level' => 'essential']`, `permission: modules.manage`, commentaire « ADR-914 A (DP-2 = a) ». |
| L'espace d'intention existe déjà | `app/Core/Navigation/NavGroupRegistry.php` (`GROUPS.company.modules = 8`, `COMPANY_SPACES.modules` : `management`, `single => 'space'`, commentaire ADR-782 « never a setting ») | Revenir en entrée principale = changer le `group` du navItem ; **aucun moteur ni groupe à créer**. |
| Hub Réglages | `resources/js/pages/company/settings/index.vue:28` (`SECTIONS = [company, organization, documents, access, features, billing]`) | La section `features` n'a qu'un seul contributeur : le navItem `modules` (grep `'section' => 'features'` = 1 résultat). Le commentaire ligne 24 annonce cinq sections, le code en a six. |
| Page | `resources/js/pages/company/modules/index.vue` (2 287 lignes), `[key].vue`, `_ModuleSetupWizard.vue` | Garde `permission: modules.manage` (l. 5) ; sections par état (MF-3B, l. 791) ; devis, dépendances, désactivation, assistant (ADR-803) et vente sur **une seule page** ; « Contacter les ventes » = `mailto:` (l. 173). |
| Lien profond | `index.vue:21` (`?module=`, ADR-839) ; consommateurs : `module-unavailable.vue:46,62`, `_OnboardingWidget.vue:42`, `_BillingAtAGlance.vue:91`, `ModuleHistoryBanner.vue:23` | Tous visent `/company/modules` ou `company-modules` : la route reste stable. |
| Routes serveur | `routes/company.php:569-612` | `GET /modules` ouvert à l'application ; écritures sous `modules.manage` ; `POST /modules/{key}/settle` exige `modules.manage` **et** `billing.manage`. |
| Achat payant | `app/Modules/Core/Modules/Http/CompanyModuleController.php:104` | Activation payante (TTC > 0) refusée sans `billing.manage` (ADR-964.5, `billing_permission_required`) ; consentement au devis (`quote_hash`, l. 113). |
| Prix masqués | `CompanyModuleController.php:41-45` | Montants servis seulement à `modules.manage` ou `billing.manage`. |
| Autorité commerciale | `app/Core/Modules/ModuleCommercialPolicy.php` (`isPurchasable`, `presentable($key, $jobdomainKey)`) ; `ModuleCatalogReadModel.php:119-147` | Seule source de « achetable / présentable » (ADR-732). |
| Profil de navigation JobDomain | `app/Core/Jobdomains/JobdomainRegistry.php:42` (`nav_profile => 'logistique'`), `JobdomainGate::navProfileFor()` | **Aucun consommateur** côté serveur ; côté front, seul le getter `jobdomain.store.js:29`. Donnée morte à ce jour. |
| Test qui fige l'état actuel | `tests/Feature/Adr914PhaseANavigationTest.php:96` | Asserte `section === 'features'` pour `modules`. |

Le pilote catalogue a été rejeté parce qu'il traitait une intention commerciale (Persuade) avec un écran de réglages (Operate) (`PRODUCT-COMPLETION-CC1` §C.3, §E).

## 2. Décision

### 2.1 Une entrée, deux vues, une seule page canonique

- Le navItem `modules` passe de `group: settings` à `group: modules` et perd sa clé `settings`. L'espace `modules` existant (ordre 8, `single: space`) l'affiche comme **une entrée principale unique** « Modules ». Aucun changement de `NavBuilder` ni de `NavGroupRegistry`.
- La page `/company/modules` porte **deux vues**, sur la même route, sélectionnées par `?view=` (`?view=catalogue` ; défaut = « Votre Leezr »). Pas de nouvelle route sœur : `/company/modules/{key}` est déjà pris par la fiche module (`[key].vue`), un segment `catalogue` entrerait en collision avec une clé.
  - **« Votre Leezr »** (mode Operate) : ce que la société fait tourner. Carte de chaque module actif ou inclus, liens « Alimente → » vers les espaces métier, état de configuration (`setup_status`, ADR-803), dépendances, désactivation avec aperçu d'impact (`deactivation-preview`, `deactivation-impact`), échéances programmées (`ModuleLifecycleController`, `routes/company.php:576-579`). Aucune offre, aucun prix d'appel.
  - **« Catalogue »** (mode Persuade) : ce que la société peut ajouter. Une recommandation motivée au plus, puis les offres en liste, chacune avec un fragment réel du produit, son prix tabulaire issu du devis serveur et **une** action principale. Les états `locked_plan`, `contact_sales`, `market_not_ready`, `preview` y sont expliqués honnêtement (jamais cachés, jamais achetables). Les emplacements et offres relèvent d'ADR-987.
- `?module=<key>` (ADR-839) reste le lien profond unique : un module actif ou inclus s'ouvre dans « Votre Leezr », un module non actif dans la fiche du « Catalogue ». La fiche détaillée `/company/modules/{key}` reste la page de configuration (assistant ADR-803).

### 2.2 Un seul endroit canonique par configuration (ADR-802)

- La section `features` est **retirée** de `SECTIONS` dans le hub Réglages ; plus aucune entrée de Réglages ne mène aux modules.
- Toute adresse héritée qui désignait cette section (ancre ou paramètre `features` du hub, raccourcis de la recherche globale ADR-935 portant `settings.section = features`) **redirige** vers `/company/modules`. La redirection est déclarée dans `resources/js/plugins/1.router/additional-routes.js`, comme les redirections d'ADR-802.
- Les réglages **propres à un module** restent dans le module (fiche `/company/modules/{key}` ou réglages du domaine métier), jamais en double dans Réglages. Le hub Réglages ne garde que : Entreprise, Organisation, Documents, Accès, Abonnement.
- « Abonnement » (facturation) reste dans Réglages : c'est le contrat avec Leezr. « Modules » est le produit. Un lien croisé suffit (le récapitulatif de facturation pointe déjà vers `company-modules`).

### 2.3 Permissions (visibilité = autorisation, ADR-786)

| Capacité | Permission exigée | Garde serveur |
|---|---|---|
| Voir l'entrée « Modules » et « Votre Leezr » | `modules.manage` **ou** `billing.manage` | `anyPermission` sur le navItem ; `GET /modules` (prix filtrés l. 41-45) |
| Activer / désactiver un module **gratuit ou inclus**, configurer | `modules.manage` | routes `routes/company.php:571-605` |
| Activer un module **payant**, régler | `modules.manage` **et** `billing.manage` | `CompanyModuleController.php:104` ; `/settle` l. 582 |
| Acheter une capacité (ADR-987, futur) | `billing.manage` | à créer, même groupe que le plan (§12) |
| Changer de plan | `billing.manage` | groupe `routes/company.php:120` |
| Voir un prix | `modules.manage` ou `billing.manage` | déjà en place |

- Un lecteur qui n'a qu'une des deux permissions voit l'offre et la raison pour laquelle il ne peut pas conclure (« Seul un responsable de la facturation peut valider cet achat »), sans bouton actif trompeur. Aucune permission n'est créée ni élargie.
- Le titre « administrateur » ne donne rien (ADR-914.3 §7) : seules les permissions comptent.
- Les trois permissions distinctes (voir, configurer, engager une dépense) sont précisées en §12.

### 2.4 L'Employee ne voit jamais d'achat

- Un salarié sans `modules.manage` ni `billing.manage` n'a pas l'entrée (espace `management`), ne reçoit aucun prix (`GET /modules`) et, sur `module-unavailable.vue`, ne lit que « demandez à votre responsable » (`askAdmin`), sans prix ni bouton d'achat. C'est déjà le comportement : il devient un invariant.
- Aucun emplacement commercial n'est servi à l'espace personnel (ADR-987).

### 2.5 Profil de navigation par JobDomain et marché

- L'entrée « Modules » occupe la **même place pour tous les JobDomains** (ordre de `NavGroupRegistry`). Le JobDomain décide du **contenu**, jamais de l'emplacement : le Catalogue ne présente que ce que `ModuleCommercialPolicy::presentable($key, $company->jobdomain_key)` autorise, et un module non disponible sur le marché reste en `market_not_ready`.
- `nav_profile` n'est pas réactivé par cet ADR (donnée sans consommateur). Aucun `if (jobdomain === …)` (ADR-562 §5).
- Les libellés « métier » viennent de la donnée JobDomain (i18n), pas du code.

### 2.6 Demande commerciale

Le `mailto:` (`index.vue:173`) est remplacé par une demande en ligne qui crée un ticket Support (`app/Core/Support/SupportTicket.php`), conformément à R3 ; le détail appartient à ADR-987.

## 3. Modèle de données (esquisse)

**Aucune migration.** Changements déclaratifs :

```php
// CoreModulesModule::manifest() — esquisse
navItems: [[
  'key' => 'modules', 'title' => 'Modules', 'to' => ['name' => 'company-modules'],
  'icon' => 'tabler-puzzle', 'anyPermission' => ['modules.manage', 'billing.manage'],
  'surface' => 'structure', 'group' => 'modules', 'sort' => 10,
]],
```

```js
// definePage de modules/index.vue — esquisse
definePage({ meta: { surface: 'structure', module: 'core.modules', anyPermission: ['modules.manage', 'billing.manage'] } })
// vue : route.query.view ∈ { undefined (votre-leezr), 'catalogue' }
```

`ModuleCatalogReadModel` expose déjà `display_state`, `commercial_status`, `purchasable`, `presentable` : la séparation des vues est une **projection** de ces champs (actif/inclus → Votre Leezr ; le reste → Catalogue), sans nouveau calcul d'état.

## 4. Flux

1. **Exploiter** : Modules → Votre Leezr → carte du module → « Configurer » (fiche, assistant) ou « Désactiver » (aperçu des dépendants et de l'impact, puis confirmation).
2. **Choisir** : Modules → Catalogue → fiche → devis serveur (`/modules/quote`, dépendances incluses) → consentement (`quote_hash`) → activation ; si payant, `billing.manage` requis, règlement par `SpendIntentService` si immédiat.
3. **Depuis un blocage** : `module-unavailable.vue` → `?module=<key>` → bonne vue selon l'état.
4. **Ancien chemin** : hub Réglages (`features`) → redirection vers `/company/modules`.

## 5. Lentilles appliquées

**leezr-architect**
- Frontière Core (ADR-562) : seule une déclaration de manifeste et une page changent ; rien de métier n'entre dans `app/Core`.
- Un chemin (ADR-802) : un seul endroit pour activer et configurer un module ; la section Réglages disparaît au lieu de coexister.
- Moteur unique : `NavBuilder` et `NavGroupRegistry` inchangés ; l'espace `modules` existe depuis ADR-782.
- Dette relevée : `index.vue` fait 2 287 lignes ; la séparation en deux vues doit extraire des composants (Votre Leezr, Catalogue, dialogues devis/désactivation) plutôt qu'ajouter des branches. Commentaire « five sections » faux dans `settings/index.vue:24`.

**leezr-tenant-guardian** (profils core + billing)
- Aucune donnée tenant nouvelle ; toutes les lectures restent scopées par la société active.
- Visibilité = autorisation : l'entrée suit exactement les gardes serveur ; un bouton masqué n'est jamais la seule garde (achat payant protégé l. 104 et `/settle`).
- Billing : aucun tarif ni abonnement modifié ; les prix viennent du devis serveur ; OD-01 (« Inclus » vs « Souscrit ») reste en attente et conditionne l'affichage d'un module historique.
- Employee : aucun prix, aucun CTA d'achat, invariant ajouté.

## 6. Reste décision propriétaire

- Validation visuelle de l'écran signature « catalogue » (R2), sur l'iPhone réel.
- OD-01 : libellé d'un module historique payé devenu inclus.
- Libellés définitifs (« Votre Leezr », « Catalogue »).

## 7. Invariants et tests à ajouter (plus tard)

- `Adr986ModulesMainEntryTest` : le navItem `modules` est dans le groupe `modules`, sans clé `settings` ; il apparaît comme entrée principale pour `modules.manage` et pour `billing.manage`.
- `SettingsHubHasNoFeaturesSection` : aucun navItem ne déclare `settings.section = features` ; `SECTIONS` ne contient plus `features`. Mise à jour de `Adr914PhaseANavigationTest:96` avec la décision qu'il prouve désormais.
- `EmployeeNeverSeesPurchase` : persona sans `modules.manage`/`billing.manage` → pas d'entrée, `GET /modules` sans montant, `module-unavailable` sans action d'achat, aucun emplacement commercial servi.
- `PaidActivationNeedsBillingPermission` (existant à consolider) : `modules.manage` seul → 403 `billing_permission_required` sur un module payant.
- `ModulesViewsAreProjections` : les deux vues partitionnent exactement la liste du read model (aucun module dans les deux, aucun absent).
- E2E : redirection de l'ancien chemin Réglages ; `?module=` ouvre la bonne vue ; captures 1440/1024/390, clair/sombre.
- `CompanyNavInvariantTest` étendu : ordre des espaces inchangé hors déplacement de `modules`.

## 8. Alternatives rejetées

- **Garder « Réglages › Fonctionnalités »** : décision propriétaire contraire ; c'est précisément le défaut de mode (Operate pour une intention Persuade).
- **Deux entrées (Modules + Réglages › Fonctionnalités)** : deux chemins pour la même configuration (ADR-802).
- **Deux entrées de menu « Votre Leezr » et « Catalogue »** : alourdit le menu ; une entrée avec deux vues suffit.
- **Route `/company/modules/catalogue`** : collision avec `/company/modules/{key}`.
- **Placement par `nav_profile` JobDomain** : réintroduit une logique de navigation par métier ; le métier filtre le contenu, pas l'emplacement.
- **Catalogue ouvert à tous les membres** : contraire à ADR-786 et au refus de l'upsell vers l'Employee.

## 9. Risques

- Liens externes ou favoris vers l'ancienne section → redirection et test E2E.
- Confusion « Modules » / « Abonnement » → lien croisé et libellés validés ; la facture reste dans Abonnement.
- Régression de la page (2 287 lignes) pendant la séparation → découpage en composants, E2E existants (`commercial-catalog-p0a.spec.js`) rejoués.
- Persona `billing.manage` seul qui voit des offres sans pouvoir activer → raison affichée ; à valider en recette.

## 10. Critères de réception

1. Menu Company : « Modules » en entrée principale pour les personas autorisés ; absent pour l'Employee et les rôles terrain.
2. Hub Réglages sans section Fonctionnalités ; ancien chemin redirigé.
3. Deux vues distinctes ; aucun prix ni offre dans « Votre Leezr » ; une action principale par offre dans « Catalogue ».
4. Achat payant impossible sans `billing.manage` (serveur prouvé, interface alignée).
5. Liens profonds `?module=` et ceux des quatre consommateurs fonctionnels.
6. Critères mesurables de `PRODUCT-COMPLETION-CC1` §E (axe, 390 px, 0 chaîne anglaise, iPhone réel).
7. Suite verte, invariants ci-dessus verts, recette navigateur sur clone.

## 11. Questions ouvertes

1. Un détenteur de `modules.manage` sans `billing.manage` peut-il **demander** un achat (décision transmise aux détenteurs de `billing.manage` via un `DecisionProvider`), ou seulement lire la raison ?
2. Le plafond de 7 entrées de `PRODUCT-COMPLETION-CC1` §E s'applique-t-il, alors qu'ADR-914.1 a retiré la cible « ≤ 7 » ?
3. Le badge de l'entrée Modules signale-t-il un module à configurer (`setup_status` incomplet) ? Proposition : non en 1.0 (simplicité).
4. `nav_profile` : à supprimer (donnée morte) ou à garder pour R4 ?

## 12. Compléments — réception ChatGPT 2026-12-16

### 12.1 Trois permissions distinctes

| Permission fonctionnelle | Clé existante | Ce qu'elle couvre | Garde serveur vérifiée |
|---|---|---|---|
| **Voir les modules** (lire « Votre Leezr » et « Catalogue », prix compris) | aucune clé dédiée : audience `modules.manage` **ou** `billing.manage` | Entrée de menu, montants contractés, offres (ADR-987) | `GET /modules` reste ouvert à tout membre (états d'activation lus par l'application, `routes/company.php:570`, commentaire ADR-784 `CompanyModuleController.php:40`) mais les montants sont masqués hors de ces deux clés (l. 43-47) |
| **Configurer les modules** (activer/désactiver gratuit ou inclus, programmer, assistant, aperçus) | `modules.manage` | Périmètre fonctionnel de la société | `routes/company.php:571-612` ; écrire les accès dans l’assistant exige **en plus** `roles.manage` (l. 595) ; les réglages internes d'un module gardent leurs propres clés (ex. `documents.configure`, `workforce_discipline.settings`) |
| **Engager une dépense** (activation payante, règlement, changement de plan, capacité, demain toute vente d'ADR-987) | `billing.manage` (+ `modules.manage` quand l'objet est une activation de module) | Argent de la société | `CompanyModuleController.php:104-105` (`billing_permission_required`) ; `/settle` l. 582-583 ; groupe Billing `routes/company.php:120` |

**Ce qui est nouveau** : aucune clé de permission. Sont nouveaux (a) le contrat écrit de ces trois niveaux, que toute surface commerciale (ADR-987) doit respecter ; (b) l'audience « voir » comme **union** des deux clés, appliquée à l'entrée de menu et aux emplacements d'offres ; (c) l'achat de capacité, rattaché à `billing.manage` seul (ce n'est pas un module).

**Écart constaté** : le devis module `GET /modules/quote` exige `modules.manage` (`routes/company.php:609-610`) ; un détenteur de `billing.manage` seul voit les montants mais ne peut pas obtenir de devis, donc ne peut pas conclure seul une activation. Cohérent avec la règle « activation = les deux clés », mais l'interface doit le dire (§2.3) ; la question ouverte n° 1 (demande d'achat transmise) reste à trancher.
