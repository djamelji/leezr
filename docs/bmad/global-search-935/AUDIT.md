# ADR-935 — Recherche globale Company : audit, architecture, recette

## 1. Audit de l'existant (avant ADR-935)

| Élément | Constat |
|---|---|
| Composant Vuexy `@core/components/AppBarSearch.vue` | Dialogue prêt à l'emploi : `Ctrl/⌘ K`, plein écran < 600 px, flèches ↑↓ vers la liste, slots `suggestions` / `searchResult` / `noData`. Pas d'« Entrée = premier résultat ». Texte « No Result For » codé en anglais (slot `noData` remplaçable). |
| `NavSearchBar.vue` | Branché **uniquement côté Platform** (`/platform/search`, suggestions codées en dur filtrées par permission). |
| Company | **Aucune recherche.** Les layouts `DefaultLayoutWith{Vertical,Horizontal}Nav` n'avaient aucun déclencheur. |
| Navigation Company | Serveur : `NavBuilder::forCompany` (module actif, offre, métier, permissions `permission`/`anyPermission`/`allPermissions`/`excludePermission`, faits personnels `requires`, niveau de rôle `surface`), 33 entrées déclarées par 16 modules ; hub Réglages = un lien, ses entrées en `children`. |
| Actions | `ActionBuilder` (ADR-775) : 6 actions déclarées (manifests `capabilities.actions`), filtrées module + RBAC. |
| Routes | 71 pages Company ; `definePage.meta` `module` / `permission` / `anyPermission` / `surface` ; garde routeur (module indisponible, 403, droits en attente). |
| Données | Endpoints de liste déjà autorisés : annuaire `PeopleListReadModel` (facettes accès/RH, périmètre RH ADR-767, détails de compte ADR-816), documents `DocumentSearch` (ADR-778, sources par module + `DocumentAccessPolicy` ligne à ligne), registre des contrats (périmètre salarié `WorkforceAccess`), fonctions (`workforce.view`), expéditions (portées collective / propre ADR-806/807), factures (`billing.manage`). |

**Introuvables avant :** toutes les pages (aucune recherche Company), en particulier les écrans hors menu : Demandes à traiter (`/workforce/requests`), Assistant RH (`/workforce/onboarding`), DSN, Embauche (formulaire), Créer une expédition, Factures, Support (lien de pied de page), Notifications, Déclarer une absence (bouton enfoui dans « Mon travail ») ; aucune donnée métier.

**Risques de sécurité identifiés :** filtrer seulement côté navigateur (les droits du store peuvent être périmés) ; indexer des titres confidentiels ; compter des éléments inaccessibles ; proposer une page menant à un 403.

## 2. Architecture (aucun second système de navigation ni de permissions, aucune infrastructure)

```
Ctrl/⌘K ─▶ CompanySearchBar (AppBarSearch Vuexy)
   ouverture ─▶ GET /api/company/search/entries   (à CHAQUE ouverture : droits relus)
                 = NavBuilder (même pipeline que le menu) sur navItems + searchEntries des modules
                 + ActionBuilder (actions « space » qui ouvrent un écran)
   saisie ────▶ classement LOCAL des entrées (accents, synonymes, fautes, verbes d'action)
   saisie ≥2 ─▶ GET /api/company/search?q=  (débounce 220 ms, requête précédente annulée, throttle 120/min)
                 = sources `globalSearchSources` des modules ACTIFS ; chaque source applique la règle
                   de SON endpoint ; ligne refusée = absente (ni titre, ni nombre)
   clic/Entrée ▶ route connue du routeur seulement ; la page cible revérifie ses droits (garde + API)
```

- **Contrat partagé** : `App\Core\Search\GlobalSearchSource` (`key()`, `search(HomeContext, SearchTerm, limit)`), déclaré dans le manifest (`Capabilities::$globalSearchSources`). Un nouveau module = une classe + une ligne de manifest.
- **Entrées hors menu** : `Capabilities::$searchEntries` (forme NavItem + `kind` page/action), filtrées par **le même pipeline** que le menu (`NavBuilder::searchEntriesForCompany`). Elles reprennent les gardes de la page (`definePage.meta`).
- **Pas de cache serveur** : entrées et données calculées par requête → changement de droits, de module ou de société pris en compte immédiatement. Le navigateur ne garde que la liste de l'ouverture courante.
- **Libellés** : i18n existants (`nav.company.*`, `actions.*`) + `globalSearch.entry.*` ; mots-clés `globalSearch.keywords.*` ; synonymes métier `globalSearch.synonyms` ; verbes `globalSearch.verbs` (FR/EN).

## 3. Couverture par module

| Module | Pages / actions trouvables | Données (si droit) | Règle appliquée |
|---|---|---|---|
| core.members | Personnes, Rôles…, Ajouter une personne | Personnes | entrée `members.view` ou `workforce.view`, facettes et périmètre de l'annuaire |
| core.documents | Documents, réglages, Demander / Déposer un document | Documents | `documents.view` ou `workforce_documents.view`, `DocumentAccessPolicy` par ligne |
| workforce | Collaborateurs, Embauches, Contrats, Cockpit, Pointage, Organisation, Réglages RH, Mon travail, **Demandes à traiter, Assistant RH, Embaucher** | Fonctions, Contrats | `workforce.view` ; contrats = `workforce.view` + `workforce.contracts` + périmètre salarié |
| workforce_planning | Planning, Préparer le planning | — | menu |
| workforce_leave | Congés, types d'absence, **Déclarer une absence** (ouvre le formulaire, fiche salarié requise) | — | menu / `requires: employment` |
| workforce_payroll | Préparation de la paie, **DSN** | — | `workforce.payroll_prepare` |
| workforce_contract / signature / referral | Modèles de contrat, signature, parrainage | — | menu |
| logistics_shipments | Expéditions, Mes livraisons, **Créer une expédition** | Expéditions | collective `shipments.view` (fiche gestion) ou propre `shipments.view_own` (assignées, « Mes livraisons ») |
| core.billing | Abonnement, **Factures** | Factures | `billing.manage`, factures émises seulement |
| core.settings / roles / audit / modules | Profil, Catalogues, Rôles, Journal, Modules, Mon compte | — | menu |
| core.support / notifications | **Support, Notifications** | — | `support.view` / module |

Non couvert (limite) : recherche de données dans le planning, les absences et la paie (ces écrans sont trouvables ; leurs lignes ne le sont pas) ; texte intégral des documents.

## 4. Recette

**PHPUnit `Adr935GlobalSearchTest` (8)** : propriétaire, RH, chauffeur (uniquement ses livraisons, rien de confidentiel), Finance sans RH, deux sociétés (403 hors appartenance, aucune donnée croisée), module désactivé (ni entrée ni donnée), permission retirée en cours de session (disparaît à la requête suivante), bornes (422, jokers LIKE littéraux, throttle, 401).

**Node `global-search-match` (7)** : accents, synonymes, fautes, ET logique des mots, verbes d'action, label > mots-clés, « salarié » ne tire pas « salaire ».

**Playwright `adr935-global-search.spec.js` (6, clone marqué `leezr_recipe935`, écrans réels)** :
1. propriétaire — ⌘K, suggestions, synonyme « salarie » → Personnes ouvert par **Entrée**, « lea garnier » → fiche réelle, faute « expediton », expéditions → fiche, factures → facture, action « Ajouter », état vide ;
2. deux sociétés — aucune donnée de l'autre société ; toutes les entrées appartiennent à un module actif ;
3. RH sans paie — ni paie ni facturation ; personnes **identiques à son annuaire** (périmètre ADR-767) ; contrats ; chaque page trouvée s'ouvre sans 403 ;
4. permission retirée pendant la session (clone) → absente à l'ouverture suivante, puis restaurée ;
5. chauffeur sur mobile (390 px) — uniquement ses 2 livraisons, ouverture dans « Mes livraisons », aucune personne ;
6. Finance sans RH — factures, aucune donnée salarié.

Performances (clone, 59 personnes) : entrées ≈ 60 ms, données ≈ 80 ms par requête.

Captures : `desktop-suggestions`, `desktop-synonym-salarie`, `desktop-person`, `desktop-invoices`, `desktop-actions`, `desktop-empty`, `desktop-rh-contrat`, `desktop-finance`, `mobile-suggestions`, `mobile-driver-deliveries`, `mobile-driver-no-hr`.

## 5. Limites

- La source Personnes réutilise l'annuaire complet (correct par construction, mais elle calcule la liste entière avant de filtrer) : à surveiller au-delà de quelques centaines de personnes.
- Les droits du navigateur (garde du routeur) peuvent être périmés ; la liste des entrées, elle, est relue à chaque ouverture, et la page cible revérifie toujours côté serveur.
- Pas de recherche de lignes planning / absences / paie, ni plein texte des documents.
- Les mots-clés et synonymes sont maintenus dans l'i18n (FR/EN).
