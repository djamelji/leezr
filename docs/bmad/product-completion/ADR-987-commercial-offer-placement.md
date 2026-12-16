# ADR-987 — R3 Architecture commerciale : capacités, CommercialOffer, PlacementRegistry, OfferEvent, sur le Billing existant

**Statut** : PROPOSÉ (conception seule, aucune implémentation) — 2026-12-16
**Directive** : ChatGPT, R3 de `docs/bmad/ROADMAP-LEEZR-PRODUCT-COMPLETION.md` (« l'ADR Offer/Placement passe avant R3 ») ; arbitrage n° 9 : registre transverse **sans limite architecturale**, pression commerciale **limitée opérationnellement** ; emplacements activés : catalogue, contexte, ligne « À traiter » de l'Accueil adossée à un fait réel, limite atteinte.
**Relectures appliquées** : leezr-architect (ADR-562, ADR-802, ADR-324 « tout prix converge vers PricingEngine ») et leezr-tenant-guardian (profils core + **billing** : aucun tarif inventé, aucun abonnement existant modifié). Lien : ADR-985 (rétention), ADR-986 (entrée Modules).

## 1. Contexte (faits)

| Brique | Chemin | Constat |
|---|---|---|
| Limites de plan | `app/Core/Billing/CompanyEntitlements.php` (`memberLimit`, `storageQuotaGb`, repli `?? 1`) ; `app/Core/Plans/PlanRegistry.php:52,69,86` | Limites = plan seul (starter 5 membres / 1 Go ; pro illimité / 20 Go ; 100 Go). **Aucune extension de capacité** n'existe (grep négatif). |
| Stockage | `app/Core/Storage/StorageQuotaService.php` (`state()` : `near` ≥ 80 %, `full`, `over`) ; `TenantStorage::limitBytes()` → `CompanyEntitlements` ; `StorageQuotaExceeded` (422 `storage.quota_exceeded`) | Fait réel et unique de « limite atteinte » ; documents obligatoires acceptés même en `over` (commentaire ADR-963). |
| Sièges | `app/Company/Security/MemberQuota.php` | Autorité unique du quota de membres. |
| Éligibilité | `app/Core/Modules/ModuleCommercialPolicy.php` (`isPurchasable`, `blockReason`, `presentable`) ; `SignupOffer.php:30` | Seule autorité de commercialisation (ADR-732). |
| Prix | `app/Core/Billing/PricingEngine.php` (ADR-324) ; `app/Core/Modules/Pricing/ModuleQuoteCalculator.php` | Le devis module **n'applique aucun coupon** ; le coupon n'agit que sur l'abonnement (`PricingEngine.php:75-90`). Prix par salarié = 0 (OD-02). |
| Achat | `app/Core/Billing/SpendIntents/SpendIntentService.php` (kinds `module_activation`, `subscription_period`, `plan_change`) ; `BillingSpendIntent` | Verrou de dépense, devis recalculé, idempotence. |
| Coupons | `app/Core/Billing/BillingCoupon.php` (`applicable_addon_keys`, `addon_mode`, `first_purchase_only`, `max_uses_per_company`, `expires_at`) ; `CouponService::validate($code, $company, $planKey, …)` | Aucun usage commercial à ce jour. |
| Accueil | `app/Core/Home/HomePriorityProvider.php` (ADR-776 : REAL, AUTHORISED, ACTIONABLE, TENANT-SAFE) | Patron de la ligne « À traiter ». |
| Contribution déclarée | `app/Core/Decisions/DecisionProvider.php`, `Capabilities::$decisionProviders` (ADR-912) | Patron de déclaration par manifeste. |
| Emplacement contextuel existant | `resources/js/pages/company/module-unavailable.vue:46-62` | État vide qui nomme le module ; masque l'action aux non-habilités. |
| Mesure | `app/Core/Billing/ReadModels/LifecycleMetricsReadService.php` (ADR-968.2 : churn, conversion d'essai depuis le journal) ; `RegistrationFunnelEvent` (ADR-849 : `funnel_id` aléatoire, jamais personnel) | Pas de mesure d'offre. |
| Demande commerciale | `resources/js/pages/company/modules/index.vue:173` (`mailto:`) | Hors produit. |

## 2. Décision

### 2.1 Principe

Une **couche Offre/Emplacement** au-dessus du Billing. Elle **décide quoi montrer, où, à qui et combien de fois** ; elle ne calcule **jamais** une éligibilité, un prix ni un achat. Éligibilité = `ModuleCommercialPolicy` ; prix = `PricingEngine` / `ModuleQuoteCalculator` ; achat = `SpendIntentService` ; remise = `BillingCoupon` / `CouponService`. Aucun moteur de facturation parallèle, aucun moteur de promotions distinct des coupons.

Ordre de construction : (1) capacités, (2) `CommercialOffer`, (3) `PlacementRegistry`, (4) `OfferEvent`, (5) mesure.

### 2.2 Étape 1 — Extensions de capacité (sièges, stockage)

- `CompanyEntitlements::memberLimit()` et `storageQuotaGb()` deviennent **limite du plan + Σ extensions actives**. Ce sont les seuls points modifiés : `MemberQuota`, `TenantStorage::limitBytes()`, `StorageQuotaService` et les read models en héritent sans changement.
- **`CapacityProduct`** (Platform, administré comme les plans, ADR-832) : `key` (`seats`, `storage_gb`), `unit_size`, `prices` par intervalle et devise, `allowed_plan_keys`, `is_sellable`. **Prix = décision propriétaire** (R3) ; tant qu'il manque, le produit n'est pas vendable.
- **`CompanyCapacityAddon`** (`BelongsToCompany`) : `company_id`, `capacity_key`, `quantity`, `interval`, `amount_cents`, `currency`, `spend_intent_id`, `starts_at`, `ends_at`.
- Devis : une méthode `PricingEngine::forCapacityChange()` (ADR-324). Achat : nouveau kind `capacity_change` dans `SpendIntentService`. Dépense intermédiaire facturée immédiatement, consolidation au renouvellement seulement (ADR-964.1).
- Réduction : à l'échéance, refusée si l'usage dépasse la nouvelle limite.

### 2.3 Étape 2 — `CommercialOffer`

Une offre décrit **un objet** et **une cible**, jamais un prix :

- `object_type` (`module` | `plan` | `capacity`), `object_key` ;
- `kind` (`editorial` | `campaign` | `recommendation` | `upsell` | `cross_sell` | `limit_relief`) ;
- `targeting` : conditions JSON évaluées par le **`ConditionEvaluator` existant** (`app/Core/Automation/ConditionEvaluator.php`) sur des **agrégats de la société courante** uniquement (plan, modules actifs, JobDomain, marché, état de quota, ancienneté), jamais sur une donnée personnelle ;
- `jobdomain_keys`, `market_keys` (vides = tous, puis filtrés par `presentable()` et le marché) ;
- `coupon_id` facultatif (`BillingCoupon` ; validité contrôlée par `CouponService`) ;
- `starts_at`, `ends_at` (expiration réelle, jamais un compte à rebours) ;
- `priority`, `pressure` (plafonds, §2.6) ; `copy_key` (i18n), `status` (`draft` | `active` | `paused` | `expired`), `created_by`.

Données Platform, administrées sous permission dédiée. Une recommandation contextuelle cible un fait de la société (ex. module requis par une fonction utilisée).

### 2.4 Étape 3 — `PlacementRegistry`

Déclaré par les modules dans leur manifeste (`Capabilities::$placements`), comme `decisionProviders` (ADR-912) et `priorityProviders` (ADR-776). **Aucune limite du nombre d'emplacements dans le registre.**

```php
interface Placement {
    public function key(): string;            // 'modules.catalogue', 'storage.limit_reached', …
    public function kind(): string;           // catalogue | context | home_todo | limit_reached | (futur)
    public function audience(): array;        // permissions requises pour VOIR (jamais l'Employee)
    public function fact(PlacementContext $c): ?PlacementFact; // fait réel exigé pour home_todo / limit_reached
    public function maxOffers(): int;         // par affichage
}
```

**Activation opérationnelle (1.0)** : `catalogue`, `context`, `home_todo`, `limit_reached`. Tout autre emplacement déclaré reste **inactif** jusqu'à décision. Règles par type :

- `catalogue` : vue « Catalogue » (ADR-986), une recommandation motivée au plus.
- `context` : état vide nommant le module (`module-unavailable.vue`), au point d'usage.
- `home_todo` : une **ligne** dans « À traiter » via un `HomePriorityProvider`, seulement si `fact()` renvoie un fait réel (quota ≥ `near`, sièges épuisés, module requis manquant). Un fait opérationnel passe toujours avant une vente ; au plus une ligne commerciale sur les éléments visibles ; bouton « Ignorer ».
- `limit_reached` : à l'endroit du blocage (`StorageQuotaExceeded`, refus `MemberQuota`), propose l'extension ou le plan adapté **sans interrompre la tâche** (pas de modale bloquante).

### 2.5 Résolution d'une offre (une seule chaîne)

`OfferResolver::for(placement, context)` : (1) audience du lecteur (permissions réelles, ADR-786) ; (2) fait du placement ; (3) offres `active` dans leur fenêtre ; (4) `targeting` par `ConditionEvaluator` ; (5) JobDomain et marché ; (6) **`ModuleCommercialPolicy::isPurchasable`** (module) ou `CapacityProduct.is_sellable` + plan ; (7) coupon valide ; (8) plafonds de pression ; (9) priorité. Le prix affiché vient **du devis serveur** au moment de l'affichage, jamais de l'offre.

### 2.6 Plafonnement de la pression commerciale

`OfferPressurePolicy`, lu depuis `OfferEvent` :

- **par emplacement** : `maxOffers()` par affichage ;
- **par utilisateur** : N affichages d'une même offre par période ; après « Ignorer », silence pendant une période ;
- **par période** : plafond global d'offres distinctes vues par utilisateur et par société.

Valeurs = configuration Platform, pas des constantes du registre. Un plafond masque l'offre, jamais le fait.

### 2.7 Étape 4 — `OfferEvent`

`BelongsToCompany` : `company_id`, `offer_id`, `placement_key`, `type` (`shown` | `clicked` | `dismissed` | `quoted` | `converted` | `expired`), `viewer_ref`, `occurred_at`, `billing_ref` (identifiant du fait de facturation pour `converted`).

- `viewer_ref` = empreinte HMAC de l'utilisateur, clé propre à la société et renouvelée par période : sert **uniquement** au plafonnement ; jamais exposée, jamais jointe à un profil.
- **Conversion** = fait de facturation vérifiable (`BillingSpendIntent` `fulfilled`, `CompanyAddonSubscription` ou `CompanyCapacityAddon` créé, changement de plan exécuté par `PlanChangeExecutor`) portant l'`offer_id` transmis avec le devis. Un clic n'est jamais une conversion.
- Rétention : catégorie « Événements commerciaux » du registre ADR-985 (durée à qualifier) ; purge par le flux A d'ADR-985 ; aucune donnée personnelle dans `payload`.

### 2.8 Étape 5 — Mesure

`OfferFunnelReadService`, même famille et même discipline que `LifecycleMetricsReadService` (calcul depuis le journal, jamais depuis un état courant) : affichages → clics → devis → conversions par offre et par emplacement, revenu par devise. Le tableau de pilotage Platform ne montre que des **agrégats anonymisés** : une cellule n'est publiée que si elle couvre au moins **k sociétés** (k = décision propriétaire/DPO) ; aucune liste de sociétés, aucun `viewer_ref`, aucune agrégation de données personnelles entre sociétés.

### 2.9 Permissions d'achat

- Voir une offre : audience du placement (`modules.manage` ou `billing.manage`, ADR-986).
- Acheter : `billing.manage` (+ `modules.manage` pour une activation), contrôlé par le serveur (`CompanyModuleController.php:104`, `/settle`).
- L'Employee ne reçoit **aucune** offre : `audience()` vide pour l'espace personnel, invariant.

### 2.10 Demande commerciale en ligne

« Contacter le commercial » crée un `SupportTicket` catégorisé (offre, objet, contexte de la société, sans donnée salarié), à la place du `mailto:`.

### 2.11 Interdits (dark patterns)

Fausse urgence ; modale d'upsell qui interrompt une tâche ; essai basculant en payant sans récapitulatif ; prix barré sans coupon réel ; upsell vers l'Employee ; **paywall sur une obligation légale** (document obligatoire, déclaration, registre légal jamais bloqués par une limite commerciale, comme le stockage en `over`) ; offre d'un module non qualifié.

## 3. Modèle de données (esquisse)

| Entité | Portée | Notes |
|---|---|---|
| `capacity_products` | Platform | administré, prix par intervalle/devise |
| `company_capacity_addons` | Company (`BelongsToCompany`) | lié à `billing_spend_intents` |
| `commercial_offers` | Platform | aucune colonne de prix |
| `offer_events` | Company (`BelongsToCompany`) | index (`company_id`, `offer_id`, `type`, `occurred_at`), (`viewer_ref`, `offer_id`) |
| `Capabilities::$placements` | code | déclaration par manifeste |

Migrations additives et réversibles (expand/contract).

## 4. Flux

1. **Limite atteinte** : 422 → `limit_reached` → offre `limit_relief` → devis `forCapacityChange` → `quote_hash` → `SpendIntentService` (`capacity_change`) → `CompanyCapacityAddon` → limite relue → `OfferEvent converted`.
2. **Catalogue** : `OfferResolver` → fiche → devis module → activation (ADR-986).
3. **Accueil** : fait réel (quota `near`) → ligne « À traiter » → traitement ; « Ignorer » → `dismissed`.
4. **Expiration** : `ends_at` dépassé → offre masquée ; coupon expiré refusé au devis.

## 5. Lentilles appliquées

**leezr-architect** : nouveau dossier `app/Core/Commerce/` (transverse, sans métier vertical, à créer) ; `PricingEngine` seule source des prix (ADR-324) ; registre par manifeste ; `ConditionEvaluator` réutilisé ; aucune branche pays. Coût : résolution bornée par emplacement, plafonds lus par agrégat indexé.

**leezr-tenant-guardian** (core + billing) : `CompanyCapacityAddon` et `OfferEvent` scopés par `company_id` du contexte ; ciblage limité aux agrégats de la société courante ; permission vérifiée à l'achat côté serveur ; **aucun tarif inventé** (capacité vendable seulement avec un prix propriétaire) ; **aucun abonnement existant modifié** (pas de backfill, pas de changement de période ou de prix) ; montants en centimes entiers ; idempotence héritée de `SpendIntentService`.

## 6. Prérequis

- **OD-01** (droit historique « Inclus » vs « Souscrit », `docs/bmad/M-F/owner-decisions-commercial-OD01-02-05.md`) : aucune offre ne vise un module dont l'affichage est incohérent avec la facture.
- **OD-02** (prix par salarié affichés, jamais facturés, `ModuleQuoteCalculator`) : aucune offre sur un module au prix par salarié tant que non tranché.
- **CM-02** (catalogue d'inscription hors autorité commerciale) : le code montre `SignupOffer` + `PublicAddonController.php:43` (MF-3A) ; clôture à confirmer par recette avant R3.
- **CM-07** (modules `preview` listés et vendables en base) : neutralisés par `ModuleCommercialPolicy` (`commercialStatus: 'preview'`), drapeaux base inchangés ; l'invariant §8 interdit toute offre dessus.

## 7. Reste décision propriétaire

Prix des capacités (sièges, stockage) et pas de vente ; OD-01, OD-02 ; seuil k ; durée de rétention des `OfferEvent` ; valeurs de plafonnement ; libellés commerciaux ; autorisation de vendre (R5).

## 8. Invariants et tests à ajouter (plus tard)

- `OfferHasNoPrice` : aucune colonne ni champ de prix dans `CommercialOffer` ; le prix affiché = devis serveur.
- `OfferRespectsCommercialPolicy` : aucune offre résolue pour un module non `isPurchasable` (`preview`, `beta`, `internal`).
- `NoOfferToEmployee` : persona sans `modules.manage`/`billing.manage` → 0 offre, tous emplacements.
- `PurchaseRequiresBillingPermission` : capacité et module payant refusés sans `billing.manage`.
- `CapacityExtendsEntitlementsOnly` : `memberLimit`/`storageQuotaGb` = plan + extensions ; aucun autre calcul de limite.
- `NoPaywallOnLegalObligation` : un dépôt obligatoire reste accepté en `over`.
- `HomeTodoBackedByFact` : aucune ligne commerciale sans `PlacementFact`.
- `PressureCapEnforced` (par emplacement, utilisateur, période).
- `NoCrossTenantAggregationInGrowth` : les read models Growth ne joignent jamais deux sociétés hors agrégats ≥ k ; `OfferEvent` sans `withoutGlobalScopes` non compensé.
- `OfferEventHasNoPersonalData`, `ConversionIsBillingFact`.
- `CouponOnlyThroughCouponService`.

## 9. Alternatives rejetées

- **Moteur Growth séparé** (promotions, A/B, ML, e-mailing, CRM) : inutile, deux entités et un registre suffisent.
- **Prix porté par l'offre** : second chemin de prix (ADR-324).
- **Limite codée du nombre d'emplacements** : contraire à l'arbitrage n° 9.
- **Capacité comme faux module** : détourne `ModuleCommercialPolicy`.
- **Suivi nominatif des affichages** : contraire à la minimisation.

## 10. Risques

- Facture ≠ affichage → prix issu du devis, test d'égalité devis/facture.
- Pression excessive → plafonds, « Ignorer », fait opérationnel prioritaire.
- Ré-identification → seuil k.
- Coupon détourné → `max_uses_per_company`, validation serveur.

## 11. Critères de réception

1. Achat d'une extension de stockage de bout en bout sur clone MySQL, facture = affichage, limite relevée.
2. Les quatre emplacements actifs, chacun avec sa règle ; aucun autre servi.
3. Aucune offre pour l'Employee ni pour un module non qualifié.
4. Plafonds démontrés sur plusieurs sessions.
5. Conversion mesurée depuis un fait de facturation ; tableau Platform anonymisé (k).
6. Demande commerciale = ticket Support.
7. Aucun tarif inventé, aucun abonnement existant modifié (instantané des tables billing identique hors nouveaux achats).

## 12. Questions ouvertes

1. Une offre peut-elle cibler un **plan** depuis « À traiter », ou seulement depuis Abonnement ?
2. Les coupons doivent-ils s'appliquer au devis module (`applicable_addon_keys`) dès 1.0, ce qui étend `ModuleQuoteCalculator` ?
3. Extension de sièges sur un plan à membres illimités : interdite (proposition) ?
4. Valeur de k et période de renouvellement de la clé `viewer_ref` ?
