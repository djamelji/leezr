# ADR-987 — R3 Architecture commerciale : capacités, CommercialOffer, PlacementRegistry, OfferEvent, sur le Billing existant

**Statut** : ACCEPTÉ avec compléments (ChatGPT, 2026-12-16 ; section « Compléments ») — conception seule, aucune implémentation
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
| Intégrations | `app/Modules/Integrations/Models/ApiClient.php`, `routes/integration_v1.php` (API v1, ADR-871), permission `integrations.manage` (`WorkflowsModule.php:31`) | Comptes de service et webhooks, **non vendus** ; aucun connecteur tiers (grep « geotab » négatif), aucune application partenaire. |

## 2. Décision

### 2.1 Principe

Une **couche Offre/Emplacement** au-dessus du Billing. Elle **décide quoi montrer, où, à qui et combien de fois** ; elle ne calcule **jamais** une éligibilité, un prix ni un achat. Éligibilité = `ModuleCommercialPolicy` ; prix = `PricingEngine` / `ModuleQuoteCalculator` ; achat = `SpendIntentService` ; remise = `BillingCoupon` / `CouponService`. Aucun moteur de facturation parallèle, aucun moteur de promotions distinct des coupons.

Ordre de construction : (1) capacités, (2) `CommercialOffer`, (3) `PlacementRegistry`, (4) `OfferEvent`, (5) mesure.

### 2.2 Étape 1 — Extensions de capacité (stockage d'abord, puis utilisateurs)

*(Amendé le 2026-12-16 : l'extension de stockage est la première vente automatique de capacité, §13.2.)*

- `CompanyEntitlements::memberLimit()` et `storageQuotaGb()` deviennent **limite du plan + Σ extensions actives**. Ce sont les seuls points modifiés : `MemberQuota`, `TenantStorage::limitBytes()`, `StorageQuotaService` et les read models en héritent sans changement.
- **`CapacityProduct`** (Platform, administré comme les plans, ADR-832) : `key` (`seats`, `storage_gb`), `unit_size`, `prices` par intervalle et devise, `allowed_plan_keys`, `is_sellable`. **Prix = décision propriétaire** (R3) ; tant qu'il manque, le produit n'est pas vendable.
- **`CompanyCapacityAddon`** (`BelongsToCompany`) : `company_id`, `capacity_key`, `quantity`, `interval`, `amount_cents`, `currency`, `spend_intent_id`, `starts_at`, `ends_at`.
- Devis : une méthode `PricingEngine::forCapacityChange()` (ADR-324). Achat : nouveau kind `capacity_change` dans `SpendIntentService`. Dépense intermédiaire facturée immédiatement, consolidation au renouvellement seulement (ADR-964.1).
- Réduction : à l'échéance, refusée si l'usage dépasse la nouvelle limite.

### 2.3 Étape 2 — `CommercialOffer`

Une offre décrit **un objet** et **une cible**, jamais un prix :

- `object_type` : typologie complète du §13.1 (`module` | `integration` | `capacity` | `extension` | `plan_change` | `bundle` | `promotion` | `partner_service`), `object_key`. Le contrat accepte tous les types ; seuls ceux dont l'objet de facturation existe sont résolus (§13.1), les autres sont refusés par le résolveur ;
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

`OfferResolver::for(placement, context)` : (1) audience du lecteur (permissions réelles, ADR-786) ; (2) fait du placement ; (3) offres `active` dans leur fenêtre ; (4) `targeting` par `ConditionEvaluator` ; (5) JobDomain et marché ; (6) **`ModuleCommercialPolicy::isPurchasable`** (module) ou `CapacityProduct.is_sellable` + plan ; (7) coupon valide ; (8) plafonds de pression ; (9) priorité ; (10) meilleure solution pour le client (§13.3). Le prix affiché vient **du devis serveur** au moment de l'affichage, jamais de l'offre ; l'offre est **réévaluée avant l'achat** (§13.4).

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
- Acheter : `billing.manage` (+ `modules.manage` pour une activation de module ; `billing.manage` seul pour une capacité ou un plan), contrôlé par le serveur (`CompanyModuleController.php:104`, `/settle`). Trois niveaux voir / configurer / engager une dépense : ADR-986 §12.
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
- `BestOptionFromServerQuotes` : la recommandation extension / plan n'utilise que des devis serveur ; option sans prix absente (§13.3).
- `OfferReevaluatedBeforePurchase` : une offre expirée entre affichage et achat n'applique ni son coupon ni son prix (§13.4).
- `UnimplementedObjectTypeNeverResolved` : `bundle`, `partner_service`, `integration` sans module ne produisent aucune offre (§13.1).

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
2. Les coupons doivent-ils s'appliquer au devis module dès 1.0 ? Réponse de conception : anticipé dans le contrat (§13.5), implémentation non décidée.
3. ~~Extension de sièges sur un plan à membres illimités ?~~ Sans objet : `extension` n'est éligible que si la limite du plan est finie (§13.1).
4. Valeur de k et période de renouvellement de la clé `viewer_ref` ?
5. Prix unitaires des extensions de stockage et d'utilisateurs (décision propriétaire, prérequis de §13.2).

## 13. Compléments — réception ChatGPT 2026-12-16

Rien n'est implémenté ici : le contrat anticipe, la mission R3 livre par étapes avec GO.

### 13.1 Typologie des objets vendables

| Type | Exemple | Objet de facturation | Éligibilité / prix | État |
|---|---|---|---|---|
| `module` | Signature, Parrainage | `CompanyAddonSubscription` existant | `ModuleCommercialPolicy` / `ModuleQuoteCalculator` | Existe |
| `integration` | Connecteur télématique (ex. Geotab) | Livré comme module (manifeste), sauf décision contraire | Idem module | Aucun connecteur dans le code |
| `capacity` | +N Go de stockage | `CompanyCapacityAddon` (`storage_gb`) | `CapacityProduct` / `PricingEngine::forCapacityChange()` | À construire en premier (§13.2) |
| `extension` | Utilisateurs supplémentaires | `CompanyCapacityAddon` (`seats`) | Idem ; éligible **seulement si la limite du plan est finie** (seul `starter` en a une : `app/Core/Plans/PlanRegistry.php:52` ; `pro` et `business` illimités, l. 69, 86) | Anticipé |
| `plan_change` | Starter → Business | `PlanChangeExecutor`, kind `plan_change` de `SpendIntentService` | `planChangePreview` (`CompanyBillingController.php:104`) | Existe |
| `bundle` | Pack de modules | Somme d'objets existants ; prix de pack = décision propriétaire | Chaque composant éligible | Anticipé |
| `promotion` | Remise temporaire | `BillingCoupon` via `CouponService` (`app/Modules/Core/Billing/Services/CouponService.php:18`) | Jamais un moteur de promotions distinct | Abonnement seulement (§13.5) |
| `partner_service` | Application d'un développeur externe | À définir (contrat partenaire, reversement, portées API v1, qualification sous-traitant ADR-985) | Décision propriétaire | Anticipé, rien n'existe |

### 13.2 Stockage : première vente automatique de capacité

Parcours de bout en bout sans intervention commerciale : `StorageQuotaService` (`near`/`full`) ou `StorageQuotaExceeded` → emplacement `limit_reached` ou `home_todo` → devis serveur → consentement `quote_hash` → `SpendIntentService` kind `capacity_change` → `CompanyCapacityAddon` → `CompanyEntitlements::storageQuotaGb()` relu. Bloqué tant que le prix unitaire n'est pas fixé par le propriétaire.

### 13.3 Meilleure solution pour le client

Pour un besoin exprimé en capacité (Go, utilisateurs), le serveur compare les options **éligibles et chiffrables** : extensions sur le plan actuel, et chaque plan supérieur qui couvre le besoin. Règle : même base de comparaison (montant TTC, même devise, de maintenant jusqu'au renouvellement puis sur une période pleine de l'intervalle courant), **uniquement à partir des devis serveur** (`PricingEngine`, `planChangePreview`). On recommande la moins chère ; à égalité, celle qui change le moins (extension). Une option sans prix propriétaire est absente, jamais estimée. Un changement de plan qui retirerait un module actif n'est jamais recommandé. L'alternative écartée reste visible avec son devis.

### 13.4 Réévaluation avant achat

Entre affichage et achat, l'offre est résolue à nouveau (statut, fenêtre, éligibilité, coupon, permission) et le devis recalculé sous verrou de dépense (patron existant : `ModuleSpendQuote::consentRefusal`, `CompanyModuleController.php:113`). Offre devenue invalide : achat au prix courant sans l'offre, avec explication, ou refus ; jamais un prix affiché périmé appliqué en silence.

### 13.5 Coupons sur devis module

Fait : `ModuleQuoteCalculator` n'applique aucun coupon (aucune occurrence) ; seul `PricingEngine` l'applique, à l'abonnement (`PricingEngine.php:74-90`) ; `CouponService::validate()` raisonne par plan. Tant que le devis module ne le gère pas, une offre portant un `coupon_id` ne vise qu'un `plan_change` ou l'abonnement. L'extension au devis module (champs `applicable_addon_keys`, `addon_mode` existants) est une décision R3 avec son propre test devis = facture.

### 13.6 Sollicitations répétées

En plus de §2.6 : l'objet acquis éteint toutes ses offres ; un refus explicite (« Ignorer » répété) éteint l'offre pour la société jusqu'à un nouveau fait ; aucune sollicitation pendant une tâche bloquante ni pendant le parcours d'achat d'un autre objet ; plafonds identiques sur tous les emplacements. Valeurs en configuration Platform.

### 13.7 Attribution des conversions

L'`offer_id` voyage avec le devis jusqu'au `BillingSpendIntent` (champ `payload` existant, `app/Core/Billing/SpendIntents/BillingSpendIntent.php:27`) puis au fait de facturation. Une conversion = un fait de facturation, une seule offre (celle du devis accepté). Aucune attribution par proximité temporelle ; un achat sans `offer_id` est organique.

### 13.8 Recommandations obsolètes

Chaque recommandation porte l'empreinte de sa base (fait, plan, modules actifs, état de quota) et une échéance. Elle est invalidée dès que le fait disparaît (quota libéré), que l'objet est acquis, que le plan change, que l'offre est suspendue ou expirée, ou que l'éligibilité change ; recalculée à l'affichage, jamais servie depuis un cache plus ancien que sa base.

### 13.9 Éligibilité

Cumulative : **JobDomain** (`ModuleCommercialPolicy::presentable`), **marché** (`market_not_ready` exclu), **abonnement** (aucune offre si le statut est `past_due`, `suspended`, `cancelled` ou `expired` — `app/Core/Billing/Subscription.php:18-21` — ni pendant la fenêtre de clôture ADR-984), **permissions** (audience « voir » pour afficher, « engager une dépense » pour l'action, ADR-986 §12).
