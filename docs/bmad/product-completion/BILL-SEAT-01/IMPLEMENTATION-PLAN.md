# BILL-SEAT-01 — Plan d'implémentation (phases 1 et 2 de la méthode de réception)

- Branche : `fix/bill-seat-01` (worktree `leezr-billseat`), base `5a226d97` (DECISIONS.md).
- Entrées : `FRAMING.md` (`4920e57e`), `DECISIONS.md` (Q1 → Q13, règle de calcul, architecture). Les décisions sont **finales** : ce plan les applique, il ne les rouvre pas.
- Ce document couvre :
  1. la cartographie exacte des chemins de code existants ;
  2. la conception (registre de métriques, prix à trois états, stockage, cycle) ;
  3. les interprétations retenues et les conflits décisions / code ;
  4. la revue par trois lentilles (Architect, Tenant Guardian, spécialiste Billing), objections et réponses ;
  5. les tests de réception écrits **avant** l'implémentation (`tests/Feature/BillSeat01AcceptanceTest.php`).
- Prix : seuls les paramètres semés par `ModuleProductConfigSeeder` sont utilisés. Aucun prix n'est inventé, aucun tarif existant n'est modifié.

---

## 1. Cartographie des chemins existants (vérifiée sur le code de `5a226d97`)

### 1.1 Calcul du prix

| Chemin | Fichier:ligne | Rôle actuel | Effet `per_seat` aujourd'hui |
|---|---|---|---|
| `ModuleQuoteCalculator::computeAmount` | `app/Core/Modules/Pricing/ModuleQuoteCalculator.php:159-169` | Seul calcul de prix mensuel d'un add-on (`flat`, `plan_flat`) | `default => 0` |
| `ModuleQuoteCalculator::quoteForCompany` | idem `:40-151` (l.114) | Devis Company (`ModuleQuoteController` → 422 sur `InvalidArgumentException`) | Ligne à 0 |
| `PricingEngine::forPlanChange` | `app/Core/Billing/PricingEngine.php:123`, l.252-277 | Aperçu « prochaine période » d'un changement d'offre, coupon sur les lignes positives | Nouveau montant 0 |
| `PricingEngine::forRegistration` | idem `:343`, l.371 (`SignupOffer::billed`) | Première facture d'inscription | 0 |
| `SignupOffer::monthlyAmount` / `offered` | `app/Core/Modules/SignupOffer.php:42-70` | Offre d'inscription ; un module du métier à 0 est « démarré avec la société » (l.63) | 0 → considéré gratuit |
| `PlatformCompanyCreationCatalog` | `app/Modules/Platform/Companies/Creation/PlatformCompanyCreationCatalog.php:96` | Création de société par Platform | `price: 0` |
| `ModuleLifecycle::prices` | `app/Core/Modules/ModuleLifecycle.php:291-305` | Instantané de prix d'une activation programmée, revérifié à l'échéance (l.276) | 0 |
| `CompanyModuleExplanation` | `app/Modules/Platform/Companies/ReadModels/CompanyModuleExplanation.php:33-38` | Explication Platform (`unbilled_model`) | « affiché, jamais facturé » |
| `BillingSeatAuditCommand` | `app/Console/Commands/BillingSeatAuditCommand.php:125` | Audit lecture seule | `per_seat_computed_as_zero` |

### 1.2 Consentement, devis de dépense, porte de paiement

| Chemin | Fichier:ligne | Rôle | Effet `per_seat` |
|---|---|---|---|
| `ModuleSpendQuote::terms` | `app/Core/Billing/SpendIntents/ModuleSpendQuote.php:71-113` | Conditions financières + hash de consentement (MF-3A) | `$monthly > 0` faux → `null` = « gratuit, pas de consentement » |
| `ModuleSpendQuote::for` | idem `:23-57` | Devis de la dépense immédiate (Lot 6b) + `SpendSplit` (ADR-964.2) | Aucune ligne → `null` |
| `ModuleSpendQuote::consentRefusal` | idem `:121-130` | Refus 409 si hash absent/différent | Jamais appelé utilement |
| `AddonBillingListener::activationLine` / `pendingActivationCharge` | `app/Core/Billing/Listeners/AddonBillingListener.php:345-379` | LA ligne d'activation (montant aligné sur la période) | `null` / 0 |
| `DeferredPaymentPolicy::moduleActivationExposure` | `app/Core/Billing/DeferredPaymentPolicy.php:57-69` | Exposition TTC → `PaidActivationGate` | 0 → porte jamais appliquée |
| `CompanyModuleController::enableLocked` | `app/Modules/Core/Modules/Http/CompanyModuleController.php:89-134` (249 lignes : **au plafond** de l'invariant 250) | Ordre : autorité commerciale → exposition → permission `billing.manage` → porte → consentement → portefeuille → moteur | Aucune étape financière |
| `ModuleLifecycle::executeActivation` | `app/Core/Modules/ModuleLifecycle.php:270-288` | Activation programmée à l'échéance | Aucune étape financière |

### 1.3 Écriture (Billing V1)

| Chemin | Fichier:ligne | Rôle | Effet `per_seat` |
|---|---|---|---|
| `AddonBillingListener::process` | `AddonBillingListener.php:56-243` | Crée/met à jour `CompanyAddonSubscription`, puis annexe ou facture + prélèvement auto | `return` l.70 **avant** la ligne add-on |
| Garde période de grâce (ADR-341) | idem l.83-91, `inGracePeriod` l.391 | Réactivation sans nouvelle facture | — |
| Garde essai (ADR-328 S5) / sans abonnement (ADR-962.89) / prépayé (Lot 6b) / déjà facturé (ADR-340) | idem l.116-159 | Ligne suivie, pas de facture | — |
| `alignedPeriod` / `periodPrice` | idem l.413-435 | Prorata jusqu'à la fin de période ; × 12 en annuel | — |
| `InvoiceIssuer::addLine` | `app/Core/Billing/InvoiceIssuer.php:109-131` | `amount = quantity × unit_amount`, `metadata` | Quantité non utilisée |
| `InvoiceIssuer::createAnnexeDraft` / `finalize` | idem `:70`, `:187+` | Annexe, TVA, portefeuille, numérotation | — |
| `InvoiceAutoChargeService::attempt` | `app/Core/Billing/InvoiceAutoChargeService.php` | Prélèvement hors transaction | — |
| `CompanyAddonSubscription` | `app/Core/Billing/CompanyAddonSubscription.php:21-31` | Une ligne par (société, module) — UNIQUE ; `amount_cents` = mensuel | Pas de quantité |

### 1.4 Renouvellement, changement d'offre, désactivation, impayé

| Chemin | Fichier:ligne | Rôle | Effet `per_seat` |
|---|---|---|---|
| `RenewalQuote::lines` | `app/Core/Billing/RenewalQuote.php:185-199` | Composition unique (projection + écriture, ADR-962.94) : plan + add-ons actifs à `periodPrice(amount_cents)` | Rien (pas de ligne add-on) ou 0 |
| `RenewalQuote::breakdown` | idem `:206-228` | Coupon sur les lignes positives, TVA | — |
| `BillingRenewCommand` (écriture) | `app/Console/Commands/BillingRenewCommand.php:303-367` | Verrou abonnement, `renewal_key` UNIQUE, lignes `quantity = 1`, saut d'un add-on déjà facturé sur la période (ADR-964.5), coupon + décompte | — |
| `PlanChangeExecutor::syncAddonSubscriptions` | `app/Core/Billing/PlanChangeExecutor.php:474-510` | Recalcule `amount_cents` sur la nouvelle offre | **Écrase** par 0 (R2, prouvé) |
| `AddonCreditListener` / `AddonDeactivationCredit` / `ModuleLifecycle::paidThrough` | `Listeners/AddonCreditListener.php`, `AddonDeactivationCredit.php`, `ModuleLifecycle.php:37-71` | Avoir de désactivation immédiate, fin de période payée | — |
| `DunningTransitioner::deactivateActiveAddons` / `restoreAfterSuspension` | `app/Core/Billing/Dunning/DunningTransitioner.php:176-182`, l.150-166 | Suspension : lignes add-on désactivées (`deactivation_reason = suspension`) puis restaurées au paiement | Workforce jamais coupé (pas de ligne) |
| `EntitlementResolver::check` porte 5 | `app/Core/Modules/EntitlementResolver.php:79-104` | Pas de ligne = droit préservé ; ligne active = droit ; seulement désactivée = coupé | Droit préservé gratuitement |

### 1.5 Coupons

| Chemin | Fichier:ligne | Constat |
|---|---|---|
| `CouponService::calculateDiscount` | `app/Modules/Core/Billing/Services/CouponService.php:109-124` | Porte sur un sous-total, sans notion de ligne |
| `InvoiceIssuer::applyCoupon` | `InvoiceIssuer.php:145-185` | Sous-total = **toutes** les lignes positives ; un coupon par facture (`coupon_id`) |
| `RenewalQuote::breakdown`, `PricingEngine::forPlanChange` l.280+, `PlanChangeSpendQuote` l.45 | — | Même base « toutes lignes positives » |
| `BillingCoupon.applicable_addon_keys` + `addon_mode` (`include`/`exclude`/null) | `app/Core/Billing/BillingCoupon.php:22-23`, `CouponCrudController.php:31-33,65-67` | Stockés, **jamais appliqués** (R6). Libellés Platform : null = « Abonnement uniquement », `include` = « Abonnement + modules sélectionnés », `exclude` = « Tout sauf certains modules » (`fr.json:1552-1556`) |

### 1.6 Population et accès

| Élément | Fichier:ligne | Constat |
|---|---|---|
| `EmploymentSituation::of` / `countsInWorkforce` | `app/Core/Workforce/EmploymentSituation.php:25-69` | Règle canonique, à date, rupture conventionnelle non homologuée = `departing` |
| `Employee::workerStatus` | `app/Core/Workforce/Employee.php:38-53` | Statut **effectif** : `employee`, `independent`, `contractor`, `to_confirm` (paire incohérente) |
| `EmployeeReadModel::countBySituation` | `app/Modules/Workforce/ReadModels/EmployeeReadModel.php:113-121` | Charge tout, ignore `metadata` (divergence Q4) : **pas** réutilisé |
| `MemberQuota::used` | `app/Company/Security/MemberQuota.php:34-39` | Compte des accès : **interdit** pour la facturation (décision « Architecture ») |
| Suspension société | `app/Company/Http/Middleware/SetCompanyContext.php:33-38`, `:139-173` | `status = suspended` → 403 sur tout sauf facturation, support, cycle de vie, exports |
| Surface personnelle | `app/Modules/Workforce/Departures/DepartureAccess.php:17-22,37-53` | Liste canonique des lectures personnelles (GET) : `api/profile`, `api/workforce/me/documents`, `…/generated-documents/`, `…/signature/me`, `api/workforce/me` |
| Porte module | `app/Company/Http/Middleware/EnsureCompanyAccess.php:56-59`, `app/Core/Modules/ModuleHistoryAccess.php` | Module inactif → 403, sauf lecture d'historique déclarée (`module.history:`) d'un module archivé |
| Bulletins self-service | `routes/company.php:557-565` | Groupe `use-module,core.documents` (module socle) : seule la suspension société les ferme |
| `workforce/me/*` | `routes/company.php:733+` | Groupe `use-module,workforce` : fermé si la ligne add-on Workforce est désactivée |

### 1.7 Protections P1 → P14 (FRAMING §4) : points d'ancrage confirmés

P1 `computeAmount` l.167 ; P2 `quoteForCompany` l.114 ; P3 `ModuleSpendQuote::terms` l.86 ; P4 `activationLine` l.363 / `moduleActivationExposure` l.65 ; P5 `process` l.68-72 ; P6 `ModuleLifecycle::prices` l.299 ; P7 `SignupOffer` l.46 et l.63 ; P8 `PlatformCompanyCreationCatalog` l.96 ; P9 `ModuleCommercialPolicy::blockReason` l.47-71 ; P10 `syncAddonSubscriptions` l.493 ; P11 `PricingEngine` l.258 ; P12 `UpdateModuleConfigUseCase` l.66-90 ; P13 écrans Company/inscription/landing ; P14 exception Platform explicite.

---

## 2. Conception

### 2.1 Registre générique de métriques métier (Core, sans métier)

- `App\Core\Billing\Metrics\BusinessMetric` (interface). Chaque métrique **déclare** :
  - `key()` : la clé de `addon_pricing.pricing_metric` (`employees`) ;
  - `definition()` : la définition lisible (affichée sur la preuve de facture et dans l'audit) ;
  - `source()` : la source canonique (`workforce_employees` + `EmploymentSituation`) ;
  - `tenantScope()` : toujours `company` (le compteur reçoit une `Company` et ne lit que ses lignes) ;
  - `referenceDate()` : la sémantique de la date (`day` : situation au jour donné, bornes incluses) ;
  - `count(Company $company, CarbonImmutable $at): MetricCount` (quantité + ventilation).
- `App\Core\Billing\Metrics\BusinessMetricRegistry` : `register(class-string)`, `for(key)`, `count(company, key, at): ?MetricCount`.
  - Métrique non enregistrée → `null` = **indéterminé**.
  - Compteur en échec (exception) → `null` = indéterminé, journal `billing` critique. Jamais 0.
- Enregistrement par le module, au démarrage (`AppServiceProvider`, même schéma que `DocumentProofRegistry`, ADR-819) :
  `BusinessMetricRegistry::register(\App\Modules\Workforce\Billing\EmployeesMetric::class)`.
- **Aucun compteur `users`** (Q6) : `logistics_fleet` reste indéterminé.

### 2.2 Métrique « salariés » (`employees`) — Q2 à Q5

Population : les fiches `Employee` **de la société** (`company_id` explicite, `withoutGlobalScopes` + filtre, aucun contexte tenant implicite), comptées si, à la date `at` :

1. `EmploymentSituation::countsInWorkforce(EmploymentSituation::of($e, $at)['situation'])` est vrai — `active`, `absent`, `departing` :
   - futur embauché (`hire_date` > `at`) ou fiche préparatoire → `arriving` → **non compté** (Q3) ;
   - rupture conventionnelle non homologuée après sa date → `departing` → **compté** (Q4) ;
   - ancien salarié (fin passée) → `former` → non compté, même s'il garde un accès documentaire ;
2. et le statut **effectif** `Employee::workerStatus()` n'est **pas** `independent` ni `contractor` (Q2).

- Administrateur (Q5) : compté **seulement** s'il a une fiche `Employee` qui remplit 1 et 2. Un compte sans fiche n'est jamais compté. `MemberQuota`, `memberships`, invitations : jamais lus.
- Performance (R5) : pré-filtre SQL sur la société (`preparatory_at IS NULL`, `hire_date IS NULL OR hire_date <= at`, `status <> inactive`), puis la règle PHP **exacte** sur les candidats, `currentContract` chargé d'avance (`with`). Aucune requête par ligne : les `arriving`, seuls à interroger les contrats dans `of()`, sont exclus par le pré-filtre. Test de fidélité : le compteur égale l'application directe de `EmploymentSituation::of` sur un jeu couvrant chaque situation.

### 2.3 Prix à trois états

`App\Core\Modules\Pricing\ModulePrice` (DTO immuable) :

| État | `status` | `monthlyCents` | Usage |
|---|---|---|---|
| Positif déterminé | `priced` | > 0 | Facturé |
| Zéro légitime déterminé | `zero` | 0 | Ligne add-on **créée** (instantané contractuel), rien facturé maintenant |
| Indéterminé | `undetermined` | `null` | **Jamais** 0. Activation, devis, inscription, programmation refusés (`pricing_undetermined`) |

- Champs `per_seat` : `quantity`, `included`, `unitCents`, `metric`, `at`, `reason` (`no_company`, `metric_unregistered`, `metric_failed`, `params_missing_for_plan`, `unsupported_model`).
- `ModuleQuoteCalculator::price(PlatformModule $pm, string $plan, ?Company $company = null, ?CarbonImmutable $at = null): ModulePrice` — **le seul calcul**.
  - `flat`, `plan_flat` : inchangés (même arrondi), `zero` si 0.
  - `per_seat` : `monthly = max(0, quantity − included[plan]) × round(unit[plan] × 100)`. Paramètres absents pour l'offre → indéterminé. Sans société → indéterminé (la quantité n'existe pas).
  - `usage`, `tiered`, modèle inconnu → indéterminé.
- `computeAmount(PlatformModule, plan)` est conservé pour les appelants qui n'ont pas de société, mais **lève** `UndeterminedPriceException` au lieu de renvoyer 0 pour un prix indéterminé (P1). Tous les appelants financiers passent à `price()`.
- Contrat de non-régression : pour `flat`/`plan_flat`, `price()->monthlyCents === computeAmount()` (test).

### 2.4 Stockage (migration additive, aucune réécriture de ligne existante)

`company_addon_subscriptions` + colonnes **nullables** :

| Colonne | Sens |
|---|---|
| `pricing_model` | Modèle contracté (`per_seat`). `null` = ligne historique : **lue et facturée exactement comme avant** |
| `pricing_metric` | Métrique contractée (`employees`) |
| `included_quantity` | Unités incluses contractuelles (instantané) |
| `unit_amount_cents` | Prix unitaire mensuel contractuel (instantané) |
| `billed_quantity` | Plafond haut de la période : effectif déjà facturé pour la période |
| `billed_period_start` | Début de la période à laquelle `billed_quantity` se rapporte |

- `amount_cents` reste **le montant mensuel contracté** = `max(0, billed_quantity − included_quantity) × unit_amount_cents`. Tous les lecteurs existants (prochaine échéance, métriques, avoir de désactivation, `paidThrough`) restent justes.
- Aucune donnée existante n'est modifiée par la migration (pas de rétro-remplissage) : Q12.

### 2.5 Cycle (Billing V1, aucun moteur parallèle)

| Étape | Règle | Mécanisme |
|---|---|---|
| **Activation** | `ModulePrice` à `now`. Indéterminé → refus `pricing_undetermined` (porte `ModuleCommercialPolicy` + garde dans `activationLine` / `terms`). Déterminé → ligne add-on **toujours** créée avec l'instantané (`zero` compris). Positif → facture d'activation au prorata (`alignedPeriod`), prélèvement auto, porte de paiement, consentement | `AddonBillingListener::process` / `activationLine`, `ModuleSpendQuote::terms` (hash incluant `quantity`, `included`, `unit`), `PaidActivationGate` |
| **Recomptage quotidien (Q7)** | Commande `billing:seat-recount` (quotidienne). Pour chaque ligne `per_seat` active d'un abonnement `active` dont la période courante est connue et **égale** à `billed_period_start` : effectif du jour ; si `> billed_quantity`, supplément = `(max(0, q − inc) − max(0, billed − inc))` places × prix unitaire de période, au prorata des jours restants (`ProrationCalculator`, plancher par place) ; annexe de la facture de période (ou facture autonome), ligne `addon` avec `quantity` = places ajoutées, `metadata` = `{metric, counted, previously_billed, included, at, period_start}` ; prélèvement auto hors transaction ; puis `billed_quantity = q`, `amount_cents` recalculé | `ProrationCalculator::compute`, `InvoiceIssuer::createAnnexeDraft`/`createDraft`/`addLine`/`finalize`, `InvoiceAutoChargeService::attempt`, `DeferredPaymentPolicy::spendLock` |
| **Baisse (Q8)** | Aucune écriture en cours de période (ni avoir, ni remboursement). Le plafond reste acquis | — |
| **Renouvellement (Q8)** | `RenewalQuote::lines` recompte à la date du renouvellement pour une ligne **instantanée** `per_seat` : ligne `quantity` = places au-delà des inclus, `unitAmount` = prix unitaire de période ; montant 0 → pas de ligne positive (aucune facture à 0 inventée, la ligne add-on reste). `BillingRenewCommand` écrit `quantity` et pose `billed_quantity`, `billed_period_start`, `amount_cents` sur la nouvelle période **dans sa transaction verrouillée**. Métrique indéterminée au renouvellement → montant contracté conservé (dernier déterminé), journal critique, jamais 0 | `RenewalQuote::lines` (projection = écriture), `BillingRenewCommand` |
| **Annuel** | Même règle, prix de période × 12 (`periodPrice`) ; prorata sur le reste de l'année ; baisse au renouvellement annuel | `periodPrice`, `alignedPeriod` |
| **Essai** | Ligne suivie, aucune facture ni supplément pendant l'essai ; la conversion recompte | Garde « trialing » existante |
| **Changement d'offre (P10, P11)** | Ligne instantanée : `included`/`unit` repris de la nouvelle offre, quantité recomptée. Prix indéterminé → `amount_cents` contractuel **conservé** (jamais 0), journal | `syncAddonSubscriptions`, `PricingEngine::forPlanChange` |
| **Désactivation** | Règles existantes (fin de période par défaut, avoir sur les lignes réellement payées) | `AddonCreditListener`, `ModuleLifecycle` |
| **Réactivation (Q9)** | Droit tarifaire subsistant (période de grâce, ou suspension pour impayé restaurée au paiement) → instantané **conservé**. Sinon → tarif courant du catalogue (nouvel instantané) | `inGracePeriod`, `DunningTransitioner::restoreAfterSuspension`, `AddonBillingListener::process` |
| **Impayé (Q11)** | Suspension inchangée pour les opérations, mais les **lectures personnelles** autorisées (surface `DepartureAccess`) restent ouvertes pour une suspension `billing` : société suspendue et module coupé par la suspension | `SetCompanyContext`, `EnsureCompanyAccess` (même exception que `ModuleHistoryAccess`) |
| **Workforce + Paie (Q10)** | Deux lignes add-on, deux instantanés, deux montants ; aucune mutualisation des inclus | Une ligne par module (UNIQUE existant) |
| **Prérequis payant** | Chaque `ModuleEnabled` facture son module ; la facturation de `workforce` ne dépend pas du succès de l'activation accessoire d'un autre module (événements dispatchés par module, hors transaction) | `ModuleActivationEngine::enable` l.214-217 |

### 2.6 Coupons (Q13)

- Une seule primitive : `CouponScope::eligibleSubtotal(BillingCoupon, iterable $lines)` (Core Billing), lue par `InvoiceIssuer::applyCoupon`, `RenewalQuote::breakdown`, `PricingEngine::forPlanChange` et `PlanChangeSpendQuote`.
  - `addon_mode = include` : plan + lignes non-add-on positives + add-ons dont la clé est dans `applicable_addon_keys`.
  - `addon_mode = exclude` : toutes les lignes positives sauf les add-ons listés.
  - `addon_mode = null` : comportement **actuel** conservé (toutes les lignes positives) — voir conflit C-1.
- Un coupon par facture (garde `coupon_id` existante), décompte des mois inchangé. Les annexes de supplément ne portent **pas** le coupon de l'abonnement (comme les annexes d'activation aujourd'hui) : aucune double remise.

### 2.7 Protections P1 → P14

| # | Réponse du plan |
|---|---|
| P1 | `price()` à trois états ; `computeAmount` lève sur indéterminé |
| P2 | `quoteForCompany` : ligne `per_seat` avec quantité/inclus/PU ; indéterminé → `InvalidArgumentException('pricing_undetermined')` → 422 (contrôleur existant) |
| P3 | `terms` : indéterminé → exception ; zéro déterminé `per_seat` → conditions **non nulles** (le client accepte le prix par salarié, `recurring` = 0 + `seat` = {inclus, PU, compté}) |
| P4 | `activationLine` : indéterminé → exception, `moduleActivationExposure` la propage ; l'autorité commerciale refuse avant |
| P5 | `process` : indéterminé → journal critique + `PlatformAlert`, jamais de `return` muet ni de ligne à 0 |
| P6 | `ModuleLifecycle::prices` : indéterminé → programmation refusée |
| P7 | `SignupOffer` : prix `per_seat` sans société = indéterminé → non offert, jamais « démarré gratuit » |
| P8 | Création Platform : `class = unavailable`, `price = null` |
| P9 | `ModuleCommercialPolicy::blockReason` : `pricing_undetermined` (évalué avec la société) |
| P10 | `syncAddonSubscriptions` : indéterminé → montant conservé ; ligne historique (`pricing_model` null) d'un module `per_seat` → conservée telle quelle |
| P11 | Aperçu : indéterminé → montant actuel, marqué `to_confirm` |
| P12 | `UpdateModuleConfigUseCase` : passage vers un modèle indéterminé refusé s'il existe des lignes add-on actives |
| P13 | Libellés « Sur devis / indisponible à l'achat » (Company, inscription, landing) — étape frontend séparée |
| P14 | Octroi gratuit = geste Platform explicite (pas de ligne add-on, motif tracé) ; jamais par défaut |

---

## 3. Interprétations retenues et conflits

Les décisions sont appliquées telles quelles. Là où le texte laisse un choix d'application, le plan retient la lecture **la plus prudente pour le client** (ne jamais facturer un indu), et le signale.

| # | Décision | Interprétation retenue | Motif |
|---|---|---|---|
| I-1 | Q3 « prise d'effet réelle de l'emploi » | Date d'effet = celle de la règle canonique `EmploymentSituation` (`hire_date` atteinte, fiche non préparatoire). Un `arriving` dont le contrat a déjà commencé (`contract_active_since`, ADR-959) n'est **pas** compté tant que l'embauche n'est pas finalisée | Une seule règle de situation (ADR-939/959) ; jamais d'indu. **À confirmer** par l'architecte au point 4 de la méthode |
| I-2 | Q2 « prestataires et indépendants exclus » | Exclusion sur le statut **effectif** (`workerStatus`) `independent`/`contractor`. Un statut `to_confirm` (paire incohérente) est **compté** : il n'est pas qualifié prestataire | Q2 exclut une qualification positive ; `to_confirm` ne l'est pas. **À confirmer** |
| I-3 | Q9 « droit tarifaire subsistant » | Subsiste : ligne en période de grâce (`deactivated_at` futur) ou désactivée pour impayé (`deactivation_reason = suspension`, restaurée au paiement). Sinon tarif courant | Mécanismes existants ADR-341 et ADR-962.91 |
| I-4 | Q11 « accès personnel autorisé aux documents communicables » | Surface = la liste canonique `DepartureAccess` (GET seulement, ses propres documents, bulletins, actes signés, profil) + `api/profile/payslips`. Uniquement pour une suspension `billing` | Réutiliser la seule définition existante de la surface personnelle |

**Conflits décision / code (arrêt et signalement, pas d'improvisation)**

- **C-1 — Coupons, `addon_mode = null`.** Le libellé Platform dit « Abonnement uniquement » (`fr.json:1553`), mais le code applique la remise à **toutes** les lignes positives depuis ADR-320, et aucun ADR ne fixe la sémantique de `null`. Appliquer « abonnement uniquement » réduirait la remise des coupons déjà attachés à des abonnements existants : c'est une modification d'abonnements existants, interdite. Le plan applique Q13 pour `include`/`exclude` et **conserve** le comportement actuel pour `null`. Arbitrage demandé : (a) `null` = toutes lignes (corriger le libellé), ou (b) `null` = abonnement seul pour les **nouveaux** coupons seulement.
- **C-2 — Q11 vs suspension société.** Aujourd'hui la suspension pour impayé ferme **toute** l'API Company (`SetCompanyContext`), y compris les bulletins des salariés — pour tous les modules, pas seulement `per_seat`. Q11 impose de rouvrir la surface personnelle. Ce n'est pas un conflit de décision mais un changement d'accès transversal (Tenant Guardian) : il est implémenté **en dernier**, isolé, avec ses tests d'isolation.

---

## 4. Revue par trois lentilles

### 4.1 Architect

| # | Objection | Réponse du plan |
|---|---|---|
| A-1 | Frontière Core (ADR-562) : un compteur de salariés dans `app/Core/Billing` serait du métier dans le Core | Le Core ne porte que le **registre** et le contrat. La métrique `employees` vit dans `app/Modules/Workforce/Billing/EmployeesMetric.php`, enregistrée par `AppServiceProvider` (même schéma qu'ADR-819) |
| A-2 | Un chemin, une fonction (ADR-802) : risque d'un 2ᵉ calcul de prix ou d'un 2ᵉ moteur de facturation | `ModuleQuoteCalculator::price` est **le** calcul ; tous les appelants financiers y passent. Écriture exclusivement par Billing V1 (`AddonBillingListener`, `InvoiceIssuer`, `RenewalQuote::lines`, `BillingRenewCommand`). Pas de V2, pas de `BillableEvent` |
| A-3 | `countBySituation` diverge de la règle (Q4) | Il n'est pas utilisé ; le compteur applique `EmploymentSituation::of` exact. L'alignement de l'agrégat d'affichage est hors périmètre (signalé) |
| A-4 | Coût d'un recomptage quotidien sur toutes les sociétés (R5) | Seules les lignes add-on `per_seat` actives sont parcourues ; pré-filtre SQL + règle exacte, eager loading, pas de requête par ligne |
| A-5 | `CompanyModuleController` est à 249/250 lignes | Aucune ligne ajoutée au contrôleur : les refus `pricing_undetermined` sortent de `ModuleActivationEngine::enableRefusal` (autorité commerciale) déjà appelé en tête |
| A-6 | Migration | Additive, colonnes nullables, `down()` réversible, aucune donnée réécrite |
| A-7 | ADR manquant | ADR à rédiger (« BILL-SEAT-01 — facturation par collaborateur ») après la revue mi-parcours, référencé par ce plan |

### 4.2 Tenant Guardian

| # | Objection | Réponse du plan |
|---|---|---|
| T-1 | Comptage inter-sociétés : un compteur sans portée explicite pourrait compter les fiches d'une autre société (job, commande, contexte tenant absent) | Le compteur reçoit une `Company` et filtre `company_id = $company->id` explicitement, `withoutGlobalScopes` assumé ; test : deux sociétés, aucune fuite, et résultat identique avec un contexte tenant d'une **autre** société lié |
| T-2 | Le recomptage quotidien tourne hors requête : contexte tenant résiduel | Chaque ligne est traitée avec sa société chargée par `company_id` de la ligne add-on, requêtes explicitement filtrées ; jamais de lecture via le scope global |
| T-3 | Q11 ouvre des routes pendant une suspension : risque d'ouvrir plus que la surface personnelle | GET seulement, surface canonique `DepartureAccess`, suspension `billing` seulement, les middlewares de permission et de périmètre de chaque route s'appliquent toujours ; tests négatifs : écriture refusée, données d'un collègue refusées, suspension manuelle Platform non ouverte |
| T-4 | Profil Billing : prix inventé | Uniquement `included`/`overage_unit_price` semés ; test qui échoue si un montant ne vient pas des paramètres |
| T-5 | Profil Billing : modification d'abonnements existants | Aucune migration de données ; lignes historiques (`pricing_model` null) jamais touchées par le recomptage, le renouvellement les facture comme avant ; sociétés historiques sans ligne : aucune ligne créée, aucune facture, droit préservé (Q12) |
| T-6 | Données personnelles dans la preuve de facture | `metadata` = compteurs agrégés seulement (aucun nom, aucun identifiant de salarié) |

### 4.3 Spécialiste Billing

| # | Objection | Réponse du plan |
|---|---|---|
| B-1 | Idempotence du supplément : deux exécutions le même jour facturent deux fois | `billed_quantity` est relu et écrit **sous verrou** (`spendLock` société + `lockForUpdate` ligne) dans la même transaction que la facture ; une 2ᵉ exécution voit le plafond à jour → rien. Test de rejeu |
| B-2 | Concurrence recomptage / renouvellement | Le recomptage ne facture que si `billed_period_start` = début de la période courante et que la période n'est pas échue ; le renouvellement pose la nouvelle période dans sa transaction verrouillée. Test : renouvellement puis recomptage le même jour = une seule facturation |
| B-3 | Reprise après interruption | Facture + plafond dans une transaction : interruption avant commit = rien d'écrit, rejouable ; prélèvement hors transaction, un échec laisse la facture ouverte au recouvrement (chemin existant) |
| B-4 | Double remise | Un coupon par facture (garde existante) ; périmètre `include`/`exclude` appliqué par une seule primitive ; les annexes de supplément ne portent pas le coupon. Test |
| B-5 | Facturation rétroactive | Aucun rattrapage : un supplément ne couvre que les jours restants de la période courante ; aucune ligne pour une période passée ; sociétés historiques intouchées. Tests |
| B-6 | Baisse et remboursement | Aucun avoir automatique en cours de période (ADR-964.1 B, Q8) ; baisse prise au renouvellement. Test |
| B-7 | Consentement : l'effectif change entre devis et activation | Le hash intègre `quantity`, `included`, `unit` : un effectif différent → `quote_changed` (409), rien activé. Test |
| B-8 | Zéro légitime vs indéterminé | Tri-état, testé sur chaque chemin ; un zéro légitime crée la ligne add-on, un indéterminé refuse et n'écrit rien |
| B-9 | Arrondis | Centimes entiers ; PU semé × 100 arrondi ; prorata plancher par place (règle existante, favorable au client) |

---

## 5. Tests de réception (écrits avant l'implémentation)

Fichier : `tests/Feature/BillSeat01AcceptanceTest.php`. Commit **rouge**, marqué `[RED]`. Chaque test cite la décision qu'il prouve.

| # | Test | Décision |
|---|---|---|
| 1 | `employees` exclut prestataires et indépendants | Q2 |
| 2 | Futur embauché non compté avant sa date d'entrée, compté à partir d'elle | Q3 |
| 3 | Rupture conventionnelle non homologuée comptée après sa date | Q4 |
| 4 | Administrateur sans fiche non compté ; avec fiche active compté | Q5 |
| 5 | Comptage strictement par société (aucune fuite, contexte tenant étranger) | Tenant |
| 6 | Le compteur reproduit `EmploymentSituation` exactement (fidélité) | Architecture |
| 7 | Registre : métrique déclarant source, définition, périmètre, date | Architecture |
| 8 | Fleet : prix indéterminé, jamais 0, activation refusée, aucune ligne | Q6, P1-P4 |
| 9 | Prix tri-état : positif / zéro légitime / indéterminé (métrique absente, paramètres absents, sans société) | Règle de calcul |
| 10 | Montant = `max(0, n − inclus) × PU` (paramètres semés) | Règle de calcul |
| 11 | Activation positive : ligne add-on avec instantané, facture au prorata, quantité lisible | Q1 |
| 12 | Activation à supplément nul : ligne add-on créée, aucune facture | Règle de calcul |
| 13 | Consentement : les conditions existent même à 0 et changent si l'effectif change | P3, R7 |
| 14 | Recomptage quotidien : supplément au prorata au-delà du déjà facturé seulement, idempotent | Q7 |
| 15 | Baisse : rien en cours de période ; prise en compte au renouvellement, sans avoir | Q8 |
| 16 | Renouvellement : recompte et écrit la quantité | Q8 |
| 17 | Réactivation : instantané conservé en période de grâce, tarif courant après | Q9 |
| 18 | Workforce et Paie facturés indépendamment | Q10 |
| 19 | Suspension pour impayé : bulletins personnels toujours accessibles, rien d'autre | Q11 |
| 20 | Sociétés historiques : recomptage et renouvellement n'écrivent rien, droit préservé | Q12 |
| 21 | Ligne historique `per_seat` non instantanée : jamais réécrite (changement d'offre, recomptage) | Q12, P10 |
| 22 | Coupon `include` / `exclude` : périmètre appliqué une seule fois, annexe de supplément sans coupon | Q13 |
| 23 | Changement d'offre : indéterminé → montant contractuel conservé | P10 |
| 24 | Inscription : un module `per_seat` n'est pas offert gratuitement | P7 |

Les tests de caractérisation (`BillSeat01PerSeatCharacterisationTest`) décrivent l'état d'avant. Ils seront **réécrits explicitement** par le commit d'implémentation qui change le comportement, avec mention dans le message de commit — jamais affaiblis en silence.

---

## 6. Ordre d'implémentation (phase 3)

1. Registre + métrique `employees` (tests 1-7).
2. `ModulePrice` + `price()` + P1/P2/P9 (tests 8-10).
3. Migration + activation (`AddonBillingListener`, `terms`) (tests 11-13, 18).
4. Recomptage quotidien (test 14).
5. Renouvellement + baisse (tests 15-16) ; réactivation (17).
6. P6, P7, P8, P10, P11, P12 (tests 21, 23, 24).
7. Coupons (test 22).
8. Q11 accès personnel en suspension (test 19) — en dernier, isolé.
9. Réécriture délibérée des tests de caractérisation ; audit adapté.
10. P13 (libellés frontend) : lot frontend séparé, après revue mi-parcours.

## 7. Hors périmètre de ce plan

- Régularisation, facturation rétroactive, bascule des sociétés historiques (Q12 : décision propriétaire à venir ; audit lecture seule uniquement).
- Métrique Fleet (Q6).
- Alignement de `EmployeeReadModel::countBySituation` (affichage) sur la règle Q4.
- R3 latent : une liste `default_modules` Platform contenant un module payant est activée par `JobdomainGate::assignToCompany` sans facturation (pré-existant, aucun métier semé ne le fait aujourd'hui).

---

## 8. État de l'implémentation (phase 3)

Implémenté avec les seuls mécanismes existants (Billing V1, `ModuleQuoteCalculator`, `ModuleSpendQuote`, `AddonBillingListener`, `InvoiceIssuer`, `ProrationCalculator`/`alignedPeriod`, `RenewalQuote::lines`, `BillingRenewCommand`, `DeferredPaymentPolicy::spendLock`, `DunningTransitioner`).

| Élément | Fichiers |
|---|---|
| Registre de métriques (Core) | `app/Core/Billing/Metrics/{BusinessMetric,BusinessMetricRegistry,MetricCount}.php` |
| Métrique `employees` (module Workforce) | `app/Modules/Workforce/Billing/EmployeesMetric.php`, enregistrée dans `AppServiceProvider` |
| Prix à trois états | `app/Core/Modules/Pricing/{ModulePrice,UndeterminedPriceException}.php`, `ModuleQuoteCalculator::price/perSeat/determinable` ; `computeAmount` lève sur indéterminé (P1) |
| Instantané contractuel | migration `2027_01_28_000100_…` (additive, sans rétro-remplissage), `CompanyAddonSubscription::isSeatContract` |
| Activation / consentement | `AddonBillingListener` (P4, P5, ligne avec quantité et preuve), `ModuleSpendQuote::terms` (P3, `seats` dans le hash), `SpendIntentService` (quantité lisible) |
| Recomptage quotidien | `app/Core/Billing/SeatBilling.php`, commande `billing:seat-recount` (01:30, après `billing:renew`) |
| Renouvellement | `RenewalQuote::lines` + `BillingRenewCommand` (`quantity`, `metadata`, `SeatBilling::recordRenewal`) |
| P2, P6, P7, P8, P9, P10, P11, P12 | `ModuleQuoteCalculator::quoteForCompany`, `ModuleLifecycle::prices`, `SignupOffer`, `PlatformCompanyCreationCatalog`, `ModuleCommercialPolicy` + `ModuleActivationEngine::enableRefusal`, `PlanChangeExecutor::syncAddonSubscriptions`, `PricingEngine::forPlanChange`, `UpdateModuleConfigUseCase` ; rendu 422 `pricing_undetermined` (`bootstrap/app.php`) |
| Coupons (Q13) | `app/Core/Billing/CouponScope.php`, lu par `InvoiceIssuer::applyCoupon`, `RenewalQuote`, `PricingEngine`, `FirstPeriodSettlement` |
| Accès personnel en suspension (Q11) | `app/Company/Security/BillingSuspensionPersonalAccess.php`, `SetCompanyContext`, `EnsureCompanyAccess` |
| Export des données | `BillingDetailsExtract` : conditions per-seat dans `billing/addons.csv` |
| Audit | `billing:seat-audit` : constats `per_seat_price_{priced,zero,undetermined}`, `historical_per_seat_without_contract` (lecture seule, Q12) |

**Non fait dans ce lot** : P13 (libellés frontend « Sur devis » et affichage des conditions par salarié), P14 (aucun code : l'octroi gratuit reste un geste Platform explicite sans ligne add-on, comme aujourd'hui), ADR, revue contradictoire, recette MySQL/E2E. Les interprétations I-1 à I-4 et les conflits C-1, C-2 restent à confirmer.

**Écart au plan, assumé et tracé (P7/P8)** : le plan prévoyait « `per_seat` sans société = indéterminé → non offert à l'inscription ». La suite complète a montré que cela retirait de l'inscription toute la famille Workforce (`workforce_leave`, `workforce_payroll` exigent `workforce`). Retenu à la place : une société **qui n'existe pas encore** a une population de 0 par construction (`ModuleQuoteCalculator::priceForNewCompany`) → zéro **déterminé**, jamais un octroi gratuit : l'activation enregistre le contrat par salarié (instantané), et un module par défaut du métier `per_seat` n'est plus « démarré gratuit » (`SignupOffer::offered`). Reste indéterminé (donc non offert) : une métrique non comptée (Fleet) ou des paramètres absents. Le test 24 a été réécrit en conséquence (docblock du test). **À confirmer** à la revue mi-parcours, avec P13 : le devis d'inscription ne montre pas encore les conditions par salarié (inclus, prix unitaire) et son empreinte ne les contient pas.

**Tests existants réécrits délibérément** (ancien comportement explicitement remplacé par les décisions) :
- `BillSeat01PerSeatCharacterisationTest` (5 tests, « was : » en commentaire) ;
- `Adr807PermissionRationalizationTest::test_quote_covering_inactive_requirements_equals_what_activation_bills` et `MF3ACommercialAuthorityTest::test_a_paid_activation_without_or_with_another_quote_is_refused_and_bills_nothing` : l'activation de `workforce` crée désormais sa ligne add-on à 0 (« souscription créée même à supplément nul ») ;
- `ModuleAutomationInventoryTest` : `billing:seat-recount` classé (inventaire des tâches planifiées).

**Limites connues** : avoir de désactivation immédiate calculé sur `amount_cents` (montant du plafond de période), pas ligne par ligne ; pas de supplément pour une ligne en période de grâce ; le recomptage ne facture pas une société `past_due` ; la ligne de renouvellement à 0 place au-delà des inclus n'est pas écrite (la ligne add-on reste).

### 8.1 Round 2 — revue mi-parcours (NO-GO) : corrections

Tests : `tests/Feature/BillSeat01Round2Test.php`. Les tests r1–r5 ont été commités rouges avant les corrections ; les tests qui tuent les mutations sont listés en fin de section. Les fins de période portent une heure, comme en réalité.

1. **Dernier jour de période.**
   - Constat : le recomptage acceptait un jour dont la date de fin est aujourd'hui, si la fin portait une heure. Il facturait alors une période entière (repli d'`alignedPeriod`). Le renouvellement sautait ensuite la ligne par place (garde de chevauchement), mais déplaçait quand même la marque.
   - Correction : la période est comparée **par date**. Le dernier jour appartient au renouvellement, jamais au recomptage. Le recomptage refuse explicitement toute fin de période autre que celle de l'abonnement : jamais de « période entière depuis aujourd'hui ».
   - Correction : `recordRenewal` reçoit la liste des modules dont le renouvellement a sauté la ligne, parce que leur facture d'activation couvre déjà la nouvelle période. Pour ces modules, la marque est seulement ré-ancrée et garde sa quantité.
   - Tests : r1, r1b.
2. **Début de période déplacé.**
   - Plusieurs chemins réécrivent `current_period_start` : confirmation du paiement d'inscription, règlement de première période, fin d'essai (`end_trial`), activation par checkout, approbation.
   - Correction : une marque dont le début de période est **antérieur ou égal** au début courant est ré-ancrée sur la période courante. Sa quantité est conservée, car ces places ont été facturées avec ce début.
   - Une marque postérieure au début courant, ou absente, n'est pas recomptée : alerte Platform `seat_unanchored` et log critique.
   - Tests : r2 (sonde de la revue), r2b (fin d'essai, telle qu'`end_trial` l'écrit), r2c (alerte). Les autres chemins aboutissent au même état, un début de période déplacé ; ils ne sont pas testés un par un.
3. **`moduleOpen`.** Il exige désormais que la société soit suspendue **et** que le motif soit `billing`, comme `companyOpen`. Test : r3.
4. **Marque d'activation.**
   - L'instantané écrit à l'activation n'avance plus la marque : il conserve celle de la période en cours, ou 0 pour une nouvelle période.
   - La marque n'avance (`markSettled`, jamais à la baisse) qu'une fois l'activation réglée :
     - facture d'activation, dans **la même transaction** que la marque ;
     - essai, ou première facture d'abonnement ;
     - intention de dépense prépayée ;
     - routage V2 ;
     - supplément nul.
   - Le saut « déjà facturé sur la période » garde la marque précédente.
   - Une facture d'activation en échec n'est donc jamais gratuite : le recomptage suivant facture les places.
   - Tests : r4, r4b.
5. **P12.**
   - Une tarification par place est refusée si, pour un plan qui a des contrats actifs du module, le nombre d'inclus ou le prix unitaire manque.
   - Même refus pour une métrique non comptée ou un modèle inconnu.
   - Les plans sans contrat ne sont pas concernés.
   - Test : r5.
6. **Période de grâce : règle retenue.**
   - Un contrat en grâce (résilié par le client, droit jusqu'à la fin de période, ADR-341) **n'est pas recompté** : les places ajoutées pendant la grâce ne sont pas facturées tant que le contrat reste résilié.
   - S'il est réactivé pendant la grâce (ADR-341 : sans nouvelle facture), la marque n'a pas bougé : le recomptage suivant facture les places au-delà de la marque, au prorata jusqu'à la fin de période.
   - Justification : la grâce est la fin d'un contrat déjà payé jusqu'au terme. Facturer un module résilié créerait une facture sur un contrat que le client a arrêté. La reprise depuis la marque évite qu'un module **gardé** ait des places gratuites.
   - Ce qui reste admis : l'usage des places ajoutées entre la résiliation et la fin de période d'un module résilié n'est pas facturé, et pas davantage entre l'ajout et la réactivation.
   - Test : r6.

**Mutations survivantes de la revue, désormais tuées :**
- b — rb : add-ons différenciés selon le motif de désactivation ;
- c — rc : renouvellement indéterminé : montant contracté facturé, marque et montant inchangés ;
- d — rd : comptage rendu pour une autre société ;
- e — r6 : `recountAll` ne sélectionne pas une ligne en grâce ;
- f — rf : changement de plan vers `pro`, plan dont les paramètres sont semés, à la fois pour l'aperçu et pour l'écriture. Le contrat par place prend l'offre nouvelle, la ligne historique garde son montant.

Chaque mutation a été appliquée à la main puis annulée : le test correspondant échoue.

### 8.2 Recette MySQL (2026-12-17, SHA `dfe5cda6`)

Environnement : clone de référence marqué `leezr_recipe_bs1`, construit à vide par `scripts/recipe/reference-env.sh` (migrations, seed local, `RecipeReferenceSeeder`, `system:sync`), horloge de recette au 2027-01-20, mot de passe des comptes lu dans un fichier de fixture. Application servie sur ce clone, build `pnpm build` du même SHA. Clone supprimé en fin de recette (`scripts/recipe/drop-clone.sh`). Aucun accès au DEV ni à la PROD.

**Spec navigateur** `tests/e2e/bill-seat-01-recipe.spec.js` : 4 tests sur 4 réussis à chaque exécution.
- Deux exécutions consécutives sur le même clone (35 s chacune).
- Une troisième, après mise en forme ESLint, sur un clone reconstruit à vide (39 s). Empreintes identiques au premier : schéma `57a28954…`, données `6e8c427e…`.

La spec peut être rejouée : elle remet à zéro l'add-on `workforce` de la société et les fiches qu'elle a créées. Elle ne peut pas l'être après la sonde ci-dessous sur le même clone : la sonde fait passer l'abonnement en février.

La sonde et l'audit ont été exécutés sur le premier clone, après les deux premières exécutions de la spec.

1. Inscription, offre Pro, métier Logistique : l'option « RH & Effectifs » affiche ses conditions. Le récapitulatif affiche la ligne `register-summary-seat-terms-workforce` : « sans supplément jusqu'à 15 salariés, puis 2,00 € par salarié et par mois ». Aucune ligne facturée pour ce module. L'aperçu public ne démarre gratuitement aucun module par salarié (`workforce`, `workforce_payroll`, `logistics_fleet`). Fleet n'est pas proposé. L'empreinte du devis change avec les conditions.
2. Société semée « Transports Fictifs 59 » (Pro, abonnement mensuel actif) : l'activation de `workforce` avec le devis accepté crée la ligne add-on `per_seat` (inclus 15, PU 200, montant 0). Aucune facture n'est créée.
3. 17 fiches créées par l'API produit, comptées 17 par la métrique. Ensuite, `php artisan billing:seat-recount --company=…` sur le clone produit une seule facture : 2 places × 73 cts (prorata de 11 jours sur 30), preuve `{counted 17, included 15, previously_billed 0, added_seats 2}`. La marque passe à 17 et le montant à 400. Une seconde exécution facture 0 et ne crée aucune facture. La facture est visible du propriétaire (`billing.manage`), en liste comme en détail.
4. Membre simple (`recipient59`, sans permission) : liste et détail des factures refusés (403). `/api/modules` ne renvoie ni abonnement add-on ni montant contracté. `/company/billing` est refusé. Aucun « € » sur l'accueil.

**Sonde de concurrence MySQL** (script de travail hors dépôt, même société, processus lancés au même instant) :

| Phase | Horloge | Course | Résultat |
|---|---|---|---|
| A, milieu de période | 2027-01-20 | 4 × `billing:seat-recount` + 2 × `billing:renew --ids` | Un seul recomptage facture : une annexe de 3 places (17 → 20) au prorata. Les 3 autres recomptages ne facturent rien. Le renouvellement n'est pas dû. Marque 20, montant 1000. |
| B, fin de période | 2027-02-01 00:05 | 3 × recount + 2 × renew | Aucun recomptage ne facture : le dernier jour appartient au renouvellement. Une seule facture de renouvellement (`renewal:4:2027-02-01:2027-03-01`) : forfait + 7 places × 200 (22 − 15), réglée une seule fois par le portefeuille (un seul débit de 5160). Marque 22 sur la nouvelle période, période prolongée. |
| C, nouvelle période | 2027-02-10 | 3 × recount + 2 × renew, puis une seconde course | Une seule annexe d'une place (22 → 23) à 135 cts (prorata de 19 jours sur 28). La seconde course ne crée aucune facture. Marque 23, montant 1600. |

Aucune double facturation et aucune place perdue. Janvier : 2 + 3 places facturées par annexe, soit 20 − 15. Février : 7 au renouvellement et 1 par annexe, soit 23 − 15. Aucune alerte `billing_seat`.

**Audit** `billing:seat-audit` (texte, `--json`, `--company`) : sortie complète, code 0. `CHECKSUM TABLE … EXTENDED` donne des sommes identiques avant et après sur les 302 tables, et les fichiers de log sont inchangés : l'audit n'écrit rien. Constats observés : `per_seat_price_zero`, `per_seat_price_priced`, `historical_per_seat_without_contract` (2), `paid_module_without_addon_subscription`, `no_current_subscription`, notamment.

**Constats de recette (code produit non modifié)** :
- Libellé de l'étape des options à l'inscription : « Sans supplément aujourd'hui — tarif annoncé, pas encore appliqué : gratuit jusqu'à 15 salariés… » (`register.addonNoChargeTodayAnnounced`). Il contredit D1 (le contrat par salarié est enregistré à l'activation) et le récapitulatif (« conditions acceptées »). À reprendre avec P13.
- Phase B : les deux processus `billing:renew` concurrents affichent tous deux « Renewed (wallet) ». Le second retrouve la facture existante par sa clé de renouvellement, sans nouvelle facture ni second débit. Le compte rendu de la commande est donc trompeur, mais aucun argent n'est en jeu. Ce comportement est antérieur au lot.

**Qualification annuel, essai et grâce (2026-12-17, décisions de ChatGPT, DECISIONS.md)** : aucun bug d'argent, aucun code produit modifié.

Tests PHPUnit `tests/Feature/BillSeat01QualificationTest.php`, 3 sur 3 réussis sur SQLite :
- (a) annuel : un recomptage en milieu d'année facture le prorata du prix annuel par place, floor(184/365 × 3600) = 1814. Le renouvellement annuel facture les places : (9 − 5) × 3600.
- (b) essai : aucune facture de places pendant l'essai, ni à l'activation ni au recomptage. La conversion facture les places sur la première période payée, (9 − 5) × 300. Le recomptage reprend ensuite sur cette période.
- (c) résiliation : en période contractuelle, le recomptage facture. Une fois la résiliation enregistrée, pendant la grâce post-contractuelle (fin d'accès = fin de période), rien n'est facturé. Le renouvellement suivant ne contient aucune ligne pour le module.

Rejeu sur MySQL, sur un clone frais `leezr_recipe_bs1` aux mêmes empreintes, avec les vraies commandes `billing:seat-recount` et `billing:renew --ids` à des instants de recette figés. Clone supprimé ensuite.
- (a) société 8 passée en annuel 2026-01-01 → 2027-01-01 : le recomptage du 1er juillet facture une ligne de 4 places × 1814 (période 2026-07-01 → 2027-01-01). L'activation a eu lieu avant les embauches, donc la marque était à 0. La relance ne facture rien. Le renouvellement du 2 janvier 2027 facture 4 places × 3600 et prolonge la période jusqu'en 2028. La marque passe à 9 sur la nouvelle période.
- (b) société 10 en essai du 4 au 18 décembre : les recomptages des 6 et 12 décembre ne facturent rien. Le renouvellement du 19 décembre la convertit en abonnement actif : 4 places × 300, réglées par le portefeuille. Le recomptage du 24 décembre facture 1 place × 241 (25 jours sur 31).
- (c) société 6, offre Pro : le recomptage du 10 janvier facture 1 place × 140 (21 jours sur 30). Après la résiliation du 12 janvier, `deactivated_at` vaut 2027-01-31 23:59:59. Le recomptage du 14 janvier ne sélectionne aucune ligne, alors que l'effectif est de 18. Le renouvellement du 1er février ne contient aucune ligne `workforce`, et la marque reste à 16.

**Jour de la résiliation (arbitrage du 2026-12-17, `SeatBilling::settleBeforeGrace`).** Rejeu sur un clone frais, société 6, offre Pro, puis clone supprimé :
- (c) contractuel : 1 place × 140 facturée le 10 janvier.
- T1, le 12 janvier à 10:00 : une place est ajoutée.
- T2, à 15:00 : la résiliation est enregistrée. Le recomptage final facture la place de T1, 1 × 126 (19 jours sur 30), jusqu'au 2027-01-31.
- T3, à 16:00 : une place est ajoutée, en grâce. Les recomptages du 13 janvier ne sélectionnent aucune ligne. L'effectif est de 18, la marque reste à 17 : la place de T3 n'est pas facturée.
- Le renouvellement du 1er février ne contient aucune ligne `workforce`.

Test PHPUnit `test_c2_…`, rouge avant le correctif.

**Reprise d'un recomptage final en échec (`settlePending`, SHA `ef16aab3`).** Clone frais, schéma `75bb6e48…`, société 6, offre Pro, puis clone supprimé.

La migration `2027_01_28_000200` a été descendue puis remontée proprement sur MySQL :
- les colonnes disparaissent puis reviennent ;
- 464 migrations restent enregistrées, 302 tables, aucune migration en attente.

Rejeu :
- T1, le 12 janvier à 10:00 : une place est ajoutée.
- T2, à 15:00 : la résiliation est enregistrée alors que toute écriture de facture échoue dans ce processus (échec forcé). La résiliation aboutit (`deactivated_at` 2027-01-31). Un marqueur est posé (`due_at` 2027-01-12 15:00, quantité 16, marque 15) et une alerte est active.
- T3, à 16:00 : une place est ajoutée, en grâce.
- Le vrai `billing:seat-recount` du 13 janvier facture une seule fois la place de T1, 1 × 126 (du 12 au 31 janvier). L'effectif est de 17 et la marque de 16 : la place de T3 n'est pas facturée. L'alerte est `resolved`.
- La relance du 14 janvier facture 0.

Suite SQLite complète et tests d'invariants : voir le message de commit.

**Non vérifié ici** : l'appareil réel du propriétaire (iPhone), les largeurs 1280 et 390 et la version anglaise, le prélèvement par un vrai prestataire (règlements faits par le portefeuille, ou facture laissée ouverte), la réactivation pendant la grâce sur MySQL (couverte par le test PHPUnit r6 seulement), la course au passage de minuit entre la lecture du recomptage et le renouvellement.
