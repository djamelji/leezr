# BILL-SEAT-01 — Cadrage de la tarification par collaborateur (`per_seat`)

- Branche : `fix/bill-seat-01`, créée depuis le candidat R0 `7bfd2d2e`.
- Nature : **cadrage seulement**. Aucun code de production ni moteur Billing n'est modifié.
- Livrables :
  - ce document ;
  - un audit en lecture seule : la commande `billing:seat-audit` et la requête `audit-readonly.sql` ;
  - des tests de caractérisation, qui décrivent le comportement **actuel** et ne corrigent rien.
- Prix : seuls les prix semés par `ModuleProductConfigSeeder` sont utilisés. Tout autre chiffre est marqué **fictif**.

---

## 1. État actuel, avec preuves

### 1.1 Le modèle `per_seat` existe dans le catalogue, mais Billing le calcule à 0

**Configuration semée** (`database/seeders/ModuleProductConfigSeeder.php`, exécuté aussi en PROD via SystemSeeder) :

| Module | Lignes | Métrique | Inclus (starter / pro / business) | Prix unitaire au-delà, € HT/mois (starter / pro / business) |
|---|---|---|---|---|
| `workforce` (RH & Effectifs) | 84-96 | `employees` | 5 / 15 / 50 | 3 / 2 / 1 |
| `workforce_payroll` (Paie & Déclarations) | 117-129 | `employees` | 5 / 15 / 50 | 5 / 3 / 2 |
| `logistics_fleet` (Fleet Management) | 59-72 | `users` | 5 / 10 / 25 | 1 / 0,8 / 0,6 |

- Le modèle est « N inclus, puis X € par collaborateur au-delà ». Il n'a **pas de forfait de base**.
- La forme des paramètres est validée par `UpdateModuleConfigUseCase.php:108-117` (`included.<plan>`, `overage_unit_price.<plan>`).
- Ce prix est affiché :
  - au catalogue public (`PublicAddonController.php:58-59`, puis `seatPricing` 74-82 : « gratuit jusqu'à N salariés, puis X € ») ;
  - côté Platform (`resources/js/pages/platform/modules/[key]/[[tab]].vue:1378`).
- L'écran Company l'affiche comme « sans frais aujourd'hui » (`resources/js/pages/company/modules/index.vue:375-377`, OD-02 ouvert).

**Calcul** : `app/Core/Modules/Pricing/ModuleQuoteCalculator.php:159-170`.

```php
return match ($addon['pricing_model'] ?? 'flat') {
    'flat' => …, 'plan_flat' => …,
    default => 0,          // l.167 : per_seat, usage, tiered
};
```

Tous les chemins financiers passent par `computeAmount`. Ils voient donc 0 :

| Chemin | Référence | Effet pour un module `per_seat` |
|---|---|---|
| Devis Company | `ModuleQuoteCalculator::quoteForCompany` l.114 | Ligne présente, `amount: 0`, total 0 |
| Conditions financières et hash de consentement | `SpendIntents/ModuleSpendQuote.php:86-92` | `$monthly > 0` est faux : `terms()` renvoie **null**, aucun consentement financier n'est demandé |
| Exposition « paiement différé » | `DeferredPaymentPolicy.php:57-69`, puis `AddonBillingListener::pendingActivationCharge` | 0 : `PaidActivationGate` n'est jamais appliqué |
| Activation (listener) | `Listeners/AddonBillingListener.php:68-72` | `if ($amount <= 0) return;` **avant** de créer la `CompanyAddonSubscription` : aucun enregistrement commercial |
| Ligne d'activation (Lot 6a/6b) | `AddonBillingListener.php:363-366` | `null` |
| Activation programmée | `ModuleLifecycle.php:291-305` (`prices`) | 0 |
| Offre à l'inscription | `SignupOffer.php:42-47` et `:63` | 0. Un module par défaut du métier à 0 € serait démarré **gratuit** avec la société (l.63) |
| Création de société côté Platform | `PlatformCompanyCreationCatalog.php:96` | `price: 0` |
| Aperçu de changement d'offre | `PricingEngine.php:258` | Nouveau montant 0 |
| Changement d'offre exécuté | `PlanChangeExecutor.php:493-498` (`syncAddonSubscriptions`) | **Écrase** `amount_cents` d'une ligne existante par 0 |
| Explication Platform | `CompanyModuleExplanation.php:33-38` | Base `unbilled_model` (« affiché, jamais facturé ») |

### 1.2 Conséquence en chaîne

1. Une activation de `workforce` sur une société payante ne crée **ni ligne d'abonnement add-on ni facture**.
2. Sans enregistrement commercial, le **droit est conservé** par la porte 5 de `EntitlementResolver.php:89-96` (ADR-734 : « pas d'enregistrement = droit préservé »). Le module reste donc en service, gratuitement.
3. Le renouvellement ne lit que les `CompanyAddonSubscription` actives : `RenewalQuote::lines`, `RenewalQuote.php:185-198`, écrit tel quel par `BillingRenewCommand.php:337`. Workforce n'est donc **jamais facturé**, même au renouvellement.
4. Le recouvrement (`DunningTransitioner::deactivateActiveAddons`, `:176-182`) ne coupe que les lignes add-on. Un module `per_seat` n'est donc **pas** suspendu en cas d'impayé.
5. Aucune notion de quantité n'existe dans l'abonnement add-on. La table `company_addon_subscriptions` (`CompanyAddonSubscription.php:21-31`) porte un seul `amount_cents` mensuel, figé à l'activation.
6. Les factures, elles, savent porter une quantité :
   - `InvoiceIssuer::addLine(…, int $quantity = 1, …)` (`InvoiceIssuer.php:109-131`, `amount = quantity × unit_amount`) ;
   - `PriceLine` (`quantity`).

### 1.3 Preuves exécutables : tests de caractérisation

Fichier : `tests/Feature/BillSeat01PerSeatCharacterisationTest.php`, 5 tests, 42 assertions, verts. Ils figent le comportement **actuel** ; le lot de correction devra les réécrire explicitement.

1. Pour les 3 modules `per_seat` semés et les 3 plans, `computeAmount` vaut 0. Le voisin `workforce_leave`, en `flat`, vaut 1900 : le zéro vient du **modèle**, pas des données.
2. Activer `workforce` sur une société `pro` avec un abonnement mensuel actif donne :
   - `pendingActivationCharge` = 0, `activationLine` = null, `terms` = null ;
   - après `ModuleEnabled`, aucune `CompanyAddonSubscription` et aucune `InvoiceLine` ;
   - `EntitlementResolver::check` → `entitled/addon` (droit conservé) ;
   - aucune ligne `workforce` dans `RenewalQuote::lines`.
3. Le devis renvoie une ligne `workforce` avec `amount: 0` et `pricing_model: per_seat`.
4. Si une ligne add-on existe déjà (module vendu en `flat` puis repassé en `per_seat` par Platform), un changement d'offre la **remet à 0**. Le renouvellement écrit alors une ligne à 0.
5. L'audit `billing:seat-audit` signale le module, compte l'effectif canonique, et **n'écrit rien** : les comptes de lignes de 6 tables sont identiques avant et après.

Exécution : `vendor/bin/phpunit tests/Feature/BillSeat01PerSeatCharacterisationTest.php`. Le garde-fou `--filter 'Invariant|Architecture|Boundary'` passe (114 tests), ainsi que les filtres `Console|Command|Audit|Adr952|BillingLot6` (257 tests).

---

## 2. Source canonique des collaborateurs facturables

### 2.1 Ce qui existe

- **Collaborateur = `App\Core\Workforce\Employee`** (table `workforce_employees`). C'est une entité distincte :
  - du compte de connexion (`users`) ;
  - de l'accès à la société (`memberships`).
  - Le lien `workforce_employees.user_id` est **nullable**.
- **Classement canonique de situation, dérivé et jamais stocké** : `EmploymentSituation::of()` (`app/Core/Workforce/EmploymentSituation.php:25-58`). Il produit `arriving | active | absent | departing | former` à partir des dates (`hire_date`, `termination_date`), du statut et de `preparatory_at`.
- **Règle canonique « compte dans l'effectif aujourd'hui »** : `EmploymentSituation::countsInWorkforce()` (`:66-69`). Elle retient `active`, `absent` et `departing`.
- **Agrégat existant** : `EmployeeReadModel::countBySituation()` (`app/Modules/Workforce/ReadModels/EmployeeReadModel.php:113-121`), qui donne `workforce = active + absent + departing`.
- **Seul compteur branché aujourd'hui sur des limites commerciales** : `MemberQuota::used()` (`app/Company/Security/MemberQuota.php:34-39`). Il compte des **accès** (memberships, invitations en attente non expirées), **pas des collaborateurs**.
- Autres comptages, hétérogènes et **à ne pas réutiliser** pour facturer :
  - widget effectif : statuts bruts ;
  - `HrReportService` : `active` seul ;
  - effectif légal des règles de droit du travail : `active` + `on_leave` ;
  - `UsageSnapshot.active_members` : toutes les memberships ;
  - `Company.average_headcount` : valeur déclarée pour la DSN.

**Recommandation : la source canonique est `EmploymentSituation::countsInWorkforce`**, appliquée à la population `Employee` de la société, à une date donnée.

- On ne crée **pas** de second référentiel. On n'utilise **pas** `MemberQuota`, qui facturerait des comptes et non la population couverte.
- Le lot de correction doit exposer cette règle via un **compteur à date**, `count(company, at)`, au lieu de dupliquer la logique. `countBySituation` charge toute la table en PHP et ne prend pas de date.

**« Population couverte par le module »** : le modèle actuel n'a pas de périmètre par module.

- Le manifeste Workforce est `scope: company` (`app/Modules/Workforce/Employees/WorkforceModule.php:215`).
- Les portées `own`/`team` des rôles ne règlent que la visibilité.
- Toute fiche `Employee` de la société relève donc du module.

Le modèle **sait** tarifer sur la population couverte plutôt que sur les comptes : `Employee` + `EmploymentSituation` suffisent. La seule réserve est que « couvert » veut dire aujourd'hui « toute la société ».

### 2.2 Confrontation avec la table de définition proposée

| Situation | Proposé | Représentation actuelle | Résultat de `countsInWorkforce` | Écart |
|---|---|---|---|---|
| Actif couvert par le module | Oui | `active` (statut `active`, `hire_date` ≤ aujourd'hui, pas de fin) | Oui | Aucun |
| En congé | Oui | Statut `on_leave` → `absent` (`EmploymentSituation.php:42`) | Oui | Aucun. Le statut `on_leave` est posé **à la main**. Une demande de congé (`LeaveRequest`) ne change pas le statut, et le collaborateur reste de toute façon `active`, donc compté |
| Absent temporairement | Oui | Statut `suspended` → `absent`. Les absences à la journée ne changent pas la fiche | Oui | Aucun |
| Futur embauché | Non, jusqu'à la date d'entrée | `hire_date` > aujourd'hui → `arriving`. Une fiche préparatoire (`preparatory_at`) ou `inactive` → `arriving` | Non | **Écart 1** : un `arriving` dont le **contrat a déjà commencé** porte `contract_active_since` (`:49-55`), et la paie l'attend déjà (`PayrollPopulation.php:43-45`). Le facture-t-on ? |
| Ancien salarié, après la fin effective | Non | `termination_date` < aujourd'hui → `former` | Non | **Écart 2** : jusqu'au dernier jour **inclus**, il est `departing` et **compté**, ce qui est conforme à « après la fin effective ». Une rupture conventionnelle non homologuée reste `departing` après sa date (`:31-32`). `countBySituation` ne charge pas `metadata`, donc ne voit pas ce cas et la classe `former` : il y a divergence interne entre l'agrégat et la règle |
| Ancien salarié gardant un accès documentaire | Non | `metadata.departure.access_policy = keep_until` (`DepartureAccess.php:15-35`), situation `former` | Non | Aucun pour l'effectif. Sa membership **garde** en revanche une place `MemberQuota` : facturer sur les comptes serait faux ici |
| Invitation non acceptée, sans collaborateur | Non | Membership `acceptance_pending_at` ou user sans `password_set_at`, **pas** de fiche `Employee` | Non | Aucun. `MemberQuota` la compterait |
| Administrateur sans fiche collaborateur | Non, par défaut | Membership owner ou rôle administratif sans `Employee` | Non | Aucun. « Par défaut » suppose une option. Elle n'existe pas : à trancher |
| Compte technique ou appareil | Non | Les appareils sont une entité à part (`Device`, `DeviceActor`). Il n'y a **aucun** drapeau « compte technique » sur User ou Membership | Non (pas d'`Employee`) | Aucun, tant qu'on compte des `Employee` |

Autres écarts à trancher :

- **Écart 3** : les travailleurs `worker_status = independent | contractor` (`Employee.php:42-55`, `:84`) sont **comptés** par `countsInWorkforce`. La définition proposée ne dit rien d'eux.
- **Écart 4** : `logistics_fleet` a la métrique `users`. Aucune source canonique n'existe pour cette métrique : comptes ? conducteurs ? memberships ? Elle reste donc **indéterminée** (voir §4).
- **Écart 5** : `workforce` et `workforce_payroll` sont tous deux `per_seat` sur la même population. Une société qui a les deux paie deux fois par collaborateur au-delà des inclus. C'est cohérent avec le catalogue semé, mais à confirmer.

---

## 3. Règle de facturation proposée, complète, avant toute implémentation

### 3.1 Principe : une capacité commerciale générique

- **Un registre de compteurs par métrique**, du type `SeatMetricRegistry`, qui associe `pricing_metric` à un compteur.
  - Contrat : `count(Company, CarbonImmutable $at): SeatCount`, avec `quantity` (int), `determined` (bool), `source` et la ventilation par situation.
  - Workforce enregistre `employees` → `EmploymentSituation::countsInWorkforce` sur `Employee` à la date `$at`.
  - Un futur module enregistre sa métrique. Une métrique sans compteur enregistré est **indéterminée**.
- **Un seul calcul de prix**, dans `ModuleQuoteCalculator`, qui renvoie un résultat typé au lieu d'un `int` muet :
  - `ModulePrice { determined, model, monthly_cents, quantity?, included?, unit_cents? }` ;
  - `per_seat` : `monthly = max(0, quantity − included[plan]) × unit[plan]`, arrondi au centime.
  - **Zéro déterminé** (effectif ≤ inclus) et **indéterminé** sont deux états distincts. Seul le premier vaut « 0 € ».
- **Un seul moteur d'écriture : Billing V1** (ADR-964.1). Le chemin est le même que pour le `flat` : `AddonBillingListener`, puis `InvoiceIssuer` annexe ou facture, `InvoiceAutoChargeService`, intention de dépense (Lot 6b), `PaidActivationGate` (Lot 6a), `RenewalQuote::lines`, `BillingRenewCommand`, `DunningTransitioner`. **Pas de V2, pas de moteur parallèle.**
- **Stockage, par une migration additive** sur `company_addon_subscriptions` :
  - colonnes nullables `pricing_model`, `billed_quantity`, `included_quantity`, `unit_amount_cents` ;
  - `amount_cents` reste le **montant mensuel** contracté (= `max(0, billed − included) × unit`). Tous les lecteurs existants (renouvellement, prochaine échéance, métriques, crédit de désactivation) restent donc justes sans modification.
  - `included_quantity` et `unit_amount_cents` sont l'**instantané contractuel** (droit acquis, comme `contractedPlanPriceCents`, ADR-587). Une modification du catalogue ne change pas un contrat en cours.
- **Ligne de facture** : `type addon`, `quantity` = collaborateurs au-delà des inclus, `unit_amount` = prix unitaire de la période, `metadata` = `{counted, included, at}`. C'est la preuve lisible par le client.

### 3.2 Cycle

| Étape | Règle proposée | Mécanisme existant réutilisé |
|---|---|---|
| **Activation** | Devis serveur : effectif compté maintenant → `ModulePrice`. Si le prix est > 0, facture immédiate au prorata jusqu'à la fin de la période courante (ADR-964.1 A, ADR-952), avec prélèvement automatique ; paiement différé seulement si Platform l'autorise. La ligne add-on est **toujours** créée, même à 0 € déterminé, avec l'instantané `included`/`unit` | `ModuleSpendQuote::terms` (hash incluant **quantité, inclus, prix unitaire**), `PaidActivationGate`, `AddonBillingListener::process`/`alignedPeriod` |
| **Collaborateur ajouté** | Supplément au prorata des jours restants, pour les places **au-delà de la quantité déjà facturée sur la période** (plafond haut par période). Recalcul **quotidien et idempotent** (clé : add-on × début de période × nouvelle quantité), pas sur événement : aucun événement d'embauche n'existe, et les imports passent hors des use cases. Annexe de la facture de période, prélèvement automatique | `ProrationCalculator::compute(ancien, nouveau, …)` → `charge`, `InvoiceIssuer::createAnnexeDraft`, `InvoiceAutoChargeService` ; même rythme que `DepartureService::applyFor` (quotidien) |
| **Départ** | La quantité est recalculée au **prochain renouvellement**. Pas d'avoir ni de remboursement automatique en cours de période (ADR-964.1 B), sauf geste commercial Platform tracé (ADR-964.1 E) | Le plafond haut reste acquis pour la période |
| **Renouvellement mensuel** | `RenewalQuote::lines` recompte l'effectif **à la date de renouvellement** et facture `max(0, q − inclus) × prix unitaire`, au prix contractuel | `RenewalQuote::lines` (projection et écriture identiques, ADR-962.94) |
| **Annuel** | Même règle. Le renouvellement facture 12 × le montant mensuel (`periodPrice`). Les ajouts en cours d'année sont facturés au prorata du reste de l'année. Les départs sont pris en compte au renouvellement annuel suivant | `AddonBillingListener::periodPrice`, `alignedPeriod` |
| **Essai** | Règles existantes : la ligne add-on est suivie, aucune facture pendant l'essai (ADR-328 S5). La première facture après l'essai compte l'effectif à cette date. Aucun supplément mid-trial | Garde « trialing » de `AddonBillingListener.php:116-124`, `BillingRenewCommand` (conversion trialing → active) |
| **Remises et coupons** | Le coupon s'applique aux lignes positives, ligne collaborateurs comprise | `CouponService::calculateDiscount`, `InvoiceIssuer::applyCoupon`. Voir le risque R6 : `applicable_addon_keys` n'est pas appliqué |
| **Taxe** | Inchangée : TVA calculée sur la facture à la finalisation | `TaxContextResolver`/`TaxResolver`, `InvoiceIssuer::finalize` |
| **Changement d'offre** | `included`/`unit` sont repris de la **nouvelle** offre, la quantité est recomptée. La politique ADR-964.1 D s'applique au **supplément** | `PlanChangeExecutor::syncAddonSubscriptions`, `PricingEngine` (aperçu) |
| **Désactivation** | Règles contractuelles existantes : fin de période par défaut (`addon_deactivation_timing`). En immédiat, l'avoir est calculé sur les lignes **réellement payées** | `AddonCreditListener`, `AddonDeactivationCredit`, `ModuleLifecycle::paidThrough` |
| **Réactivation** | Pendant la période de grâce : la ligne est restaurée telle quelle, sans nouvelle facture (ADR-341). Après : nouvelle activation, nouveau devis et consentement ; l'instantané contractuel est conservé si l'offre n'a pas changé (à confirmer, Q9) | `AddonBillingListener::inGracePeriod` |
| **Impayé** | Recouvrement Billing existant. À la suspension finale, les lignes add-on sont désactivées (`deactivation_reason = suspension`) et restaurées au paiement. Une fois la ligne créée, Workforce est **coupé comme tout module payant** (porte 5) | `DunningTransitioner` (voir Q11 : accès des salariés à leurs documents) |

**Illustration, chiffres FICTIFS sauf les paramètres semés.** Workforce, offre `pro` (15 inclus, 2 € semés), 18 collaborateurs comptés (fictif) au 1er du mois :

- renouvellement : (18 − 15) × 2 € = 6 € HT/mois ;
- un 19e arrive le 16 d'un mois de 30 jours (fictif) : supplément de 1 × 2 € × 15/30 = 1 € HT en annexe ;
- s'il part le 25 : rien n'est rendu ; au renouvellement suivant, l'effectif recompté (fictif : 18) donne 6 €.

---

## 4. Phase 2 : protection commerciale (conception, NON appliquée)

**Invariant** : un prix `per_seat`, ou plus généralement **non calculé ou indéterminé**, n'est **jamais** interprété comme gratuit.

« Indéterminé » couvre :

- un modèle non pris en charge (`per_seat` tant que le moteur n'existe pas, `usage`, `tiered`) ;
- des paramètres absents pour l'offre de la société ;
- une métrique sans compteur enregistré (cas de `users`) ;
- un compteur en échec.

**Règle des droits acquis** : la protection s'applique aux **nouvelles** activations et offres. Elle ne coupe **rien** de ce qui est déjà en service :

- porte 5 de `EntitlementResolver` inchangée ;
- renouvellements inchangés ;
- un montant contractuel existant n'est jamais écrasé.

### 4.1 Points de code et changements proposés

| # | Point | Changement proposé |
|---|---|---|
| P1 | `ModuleQuoteCalculator::computeAmount`, l.159-170 (`default => 0`, l.167) | Nouvelle méthode `price(PlatformModule, plan, ?Company, ?at): ModulePrice` qui renvoie `determined=false` au lieu de 0. `computeAmount` reste pour les appelants non financiers, mais **lève** `UndeterminedPriceException` pour un modèle indéterminé, au lieu de renvoyer 0 |
| P2 | `ModuleQuoteCalculator::quoteForCompany`, l.114 | Prix indéterminé → `InvalidArgumentException('pricing_undetermined')`. `ModuleQuoteController` renvoie déjà 422 sur cette exception (`ModuleQuoteController.php:31-37`) |
| P3 | `ModuleSpendQuote::terms`, l.86-92 | Indéterminé → exception, et **jamais** `null` (`null` veut dire « gratuit, pas de consentement ») |
| P4 | `AddonBillingListener::activationLine`, l.363-366, et `pendingActivationCharge`, l.345-348 | Indéterminé → exception, propagée par `DeferredPaymentPolicy::moduleActivationExposure` (l.65) : `ModuleLifecycle` termine `FAILED / pricing_undetermined` **avant** `ModuleActivationEngine::enable` (`ModuleLifecycle.php:280-284`) |
| P5 | `AddonBillingListener::process`, l.68-72 | Garde de dernier recours. Le module est déjà activé à ce stade et l'exception serait avalée par `handle()`, l.45-53. Donc : **pas** de `return` muet. Journal `billing` de niveau **critique**, plus une alerte Platform « activation à prix indéterminé ». La règle P4 empêche d'arriver ici |
| P6 | `ModuleLifecycle::prices`, l.291-305 (activation programmée) | Indéterminé → programmation refusée |
| P7 | `SignupOffer::monthlyAmount`, l.42-47, et `offered`, l.63 | Indéterminé → `blockReason = 'pricing_undetermined'` : **non offert**, et surtout **jamais** démarré gratuit comme module par défaut du métier (l.63) |
| P8 | `PlatformCompanyCreationCatalog.php:96` | Indéterminé → `class 'unavailable'`, `price: null`, motif affiché ; pas 0 |
| P9 | `ModuleCommercialPolicy::blockReason` (`ModuleCommercialPolicy.php:61`) | Ajouter `pricing_undetermined`, pour une seule autorité commerciale : catalogue, inscription et activation |
| P10 | `PlanChangeExecutor::syncAddonSubscriptions`, l.493-498 | Indéterminé → **conserver** `amount_cents` contractuel (droit acquis), et journaliser. Ne jamais écrire 0 |
| P11 | `PricingEngine.php:258` (aperçu de changement d'offre) | Indéterminé → montant actuel conservé, avec la mention « à confirmer » |
| P12 | `UpdateModuleConfigUseCase` (Platform), l.66-90 | Passer à un modèle indéterminé un module qui a des lignes add-on actives : refus, ou confirmation explicite avec motif (ADR-964.1 E) |
| P13 | `resources/js/pages/company/modules/index.vue:375-377`, `register/_RegisterStepAddons.vue`, `LandingPricing.vue` | Libellé « Sur devis / indisponible à l'achat » au lieu de « sans frais aujourd'hui » |
| P14 | Exception Platform | Un octroi gratuit reste possible, mais **explicite** : geste commercial Platform, avec motif et trace (ADR-964.1 E), jamais par défaut |

**Effet tant que le moteur `per_seat` n'existe pas** : appliquer P1 à P14 **seuls** rend `workforce`, `workforce_payroll` et `logistics_fleet` **inachetables** en self-service. C'est conforme à OD-02 (« bloqué tant que ce n'est pas tranché »), mais c'est une décision commerciale.

Deux options :

- livrer la protection **avec** le moteur `per_seat`, ou juste avant lui ;
- livrer la protection seule, avec l'exception Platform P14.

C'est la question Q1.

---

## 5. Audit en lecture seule et résultat sur le clone jetable

### 5.1 Outils

- **`php artisan billing:seat-audit [--company=] [--json]`** (`app/Console/Commands/BillingSeatAuditCommand.php`).
  - Aucune option d'écriture.
  - Toute l'exécution se fait dans une transaction **toujours annulée** (même défense que `BillingRun::simulate`).
  - Pour chaque société et chaque module payant **actif** (`ModuleGate::isActive`), il donne :
    - le modèle et le montant calculé ;
    - pour un module `per_seat` : l'effectif canonique, l'effectif de comparaison `MemberQuota`, les paramètres inclus et prix unitaire, et un montant **théorique** (illustration, effectif du jour, pas un montant dû) ;
    - la ligne add-on, avec ces constats : absente, inactive, à 0, différente du catalogue ;
    - l'absence d'abonnement courant ;
    - les lignes de facture ;
    - les **périodes potentiellement concernées** : factures principales depuis l'activation ;
    - les lignes add-on actives d'un module inactif.
- **`audit-readonly.sql`** (même dossier) : `SELECT` seul, avec une approximation SQL de la règle canonique, pour une lecture par le propriétaire là où il l'autorise. Il utilise la date du serveur SQL, pas l'horloge de recette.

### 5.2 Exécution sur le clone `leezr_recipe_bill1`

Le clone a été construit à neuf par `scripts/recipe/reference-env.sh` depuis `7bfd2d2e` :

- schéma `13578f5a…`, données `df9d90e2…` (identiques au clone de COM-FIX-01) ;
- 17 utilisateurs, 11 sociétés, horloge de recette 2027-01-20 ;
- le clone a été supprimé ensuite.

Résultat : 11 sociétés, 12 modules payants actifs, dont 5 `per_seat`, 12 constats.

| Société | Plan | Abo | Module | Modèle | Calculé/mois | Effectif canonique | Accès (MemberQuota) | Inclus | PU € | Théorique/mois | Ligne add-on | Lignes fact. | Périodes | Constats |
|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|
| 1 Leezr Logistics | pro | active/mensuel | workforce | per_seat | 0 | 7 | 9 | 15 | 2 | 0 | absente | 0 | 2 | per_seat_computed_as_zero, no_addon_subscription |
| 1 Leezr Logistics | pro | active/mensuel | workforce_payroll | per_seat | 0 | 7 | 9 | 15 | 3 | 0 | absente | 0 | 2 | idem |
| 4 Sec Recette | pro | aucun | workforce | per_seat | 0 | 1 | 2 | 15 | 2 | 0 | absente | 0 | 0 | idem + no_current_subscription |
| 5 Beta Services | pro | aucun | workforce | per_seat | 0 | 1 | 1 | 15 | 2 | 0 | absente | 0 | 0 | idem + no_current_subscription |
| 5 Beta Services | pro | aucun | workforce_payroll | per_seat | 0 | 1 | 1 | 15 | 3 | 0 | absente | 0 | 0 | idem + no_current_subscription |
| 1 Leezr Logistics | pro | active/mensuel | workforce_leave / _planning / _documents | flat | 1900 / 2900 / 900 | — | — | — | — | — | absente | 2 chacun | 2 | paid_module_without_addon_subscription |
| 1 Leezr Logistics | pro | active/mensuel | workforce_contract / _signature | (aucun modèle) | 0 | — | — | — | — | — | absente | 0 | 2 | no_addon_subscription |
| 5 Beta Services | pro | aucun | workforce_leave / _planning | flat | 1900 / 2900 | — | — | — | — | — | active 1900 / 2900 | 0 | 0 | no_current_subscription |

Lignes add-on actives sans module actif : société 7 (`[RECETTE] Overdue Provisional`), `workforce_leave` 1900, `workforce_documents` 900, `workforce_planning` 2900.

**Lecture :**

- **Structurel (le constat du lot)** : les 5 activations `per_seat` n'ont **aucune** ligne add-on ni facture. Elles tiennent par la porte 5 (droit préservé).
- **Pas de perte théorique sur ces fixtures** : tous les effectifs sont sous les inclus `pro` (7 et 1 pour 15 inclus). Le défaut est réel mais sans montant ici. Sur PROD, seul l'audit dira s'il y a un dépassement.
- **Écart de mesure réel** : société 1, 7 collaborateurs contre 9 accès. Facturer sur les comptes serait faux.
- **Artefacts de fixtures, pas des défauts produit** :
  - lignes `flat` facturées sans ligne add-on (société 1) ;
  - lignes add-on actives d'un module inactif (société 7) ;
  - `workforce_contract`/`_signature` à `{"dev_test": true, "price_monthly": 0}` (DevSeeder l.271) ;
  - ils viennent des seeders de démonstration et de recette.
  - L'audit les signale correctement. À vérifier sur PROD, sans corriger.
- **Lecture seule prouvée** : les comptes de 6 tables (add-on, factures, lignes, abonnements, collaborateurs, modules) et le dernier `updated_at` add-on sont identiques avant et après les deux exécutions (`5,18,158,9,9,123,2027-01-20 06:00:13`).

Aucune facturation rétroactive, régularisation ou désactivation : ces décisions appartiennent au propriétaire.

---

## 6. Questions ouvertes pour l'architecte

1. **Q1 (OD-02)** : l'option (a), facturer réellement par collaborateur, est-elle confirmée ? La protection (§4) part-elle **avec** le moteur, ou seule, rendant Workforce et Paie inachetables en attendant ?
2. **Q2 — Indépendants et sous-traitants** (`worker_status`) : facturables ? `countsInWorkforce` les compte aujourd'hui.
3. **Q3 — Arrivant dont le contrat a déjà commencé** (`contract_active_since`) : facturable avant `hire_date` ?
4. **Q4 — Rupture conventionnelle non homologuée** : facturable tant qu'elle n'est pas homologuée ? La règle dit `departing`, l'agrégat dit `former`. Il faut aligner l'agrégat sur la règle.
5. **Q5 — Administrateur sans fiche** : « non, par défaut ». Faut-il une option Platform par société, ou jamais ?
6. **Q6 — `logistics_fleet`, métrique `users`** : quelle population (conducteurs, comptes, véhicules) ? Sans réponse, il reste indéterminé et donc non vendable.
7. **Q7 — Ajouts en cours de période** : plafond haut recalculé quotidiennement (proposé), ou comptage seulement au renouvellement ? Ce second choix contredirait ADR-964.1 A.
8. **Q8 — Annuel** : aucun ajustement à la baisse avant le renouvellement annuel ? Faut-il un ajustement trimestriel ?
9. **Q9 — Réactivation après la période de grâce** : reprendre l'instantané `inclus`/`prix unitaire` d'origine, ou le catalogue du jour ?
10. **Q10 — Workforce + Paie** : double tarification par collaborateur voulue ? Inclus mutualisés ?
11. **Q11 — Impayé** : une fois la ligne créée, la suspension coupe Workforce. Les obligations légales (accès des salariés à leurs bulletins, conservation) imposent-elles une lecture seule plutôt qu'une coupure ?
12. **Q12 — Transition des sociétés existantes** qui utilisent déjà Workforce ou Paie sans ligne add-on (droit acquis) : maintien gratuit jusqu'à une date, facturation à partir du prochain renouvellement après préavis, ou geste commercial ? Décision propriétaire. Aucune rétroactivité n'est proposée.
13. **Q13 — Coupons** : faut-il faire respecter `applicable_addon_keys` (ADR-964.1 C) dans le même lot ou dans un lot séparé ?

## 7. Risques

- **R1 — Droit acquis rompu** : passer d'« aucune ligne » à « ligne créée » change la porte 5. Une ligne désactivée **coupe** le droit, alors que l'absence de ligne le préservait. La reprise des sociétés existantes (Q12) doit donc être explicite, sinon un impayé coupe un module jusque-là gratuit.
- **R2 — Écrasement silencieux par un changement d'offre** (prouvé, test 4) : `syncAddonSubscriptions` met 0 sur toute ligne d'un modèle indéterminé. C'est à corriger (P10) avant toute bascule de modèle de prix côté Platform.
- **R3 — Gratuité implicite à l'inscription** : `SignupOffer.php:63` démarre gratuit un module par défaut du métier dont le montant vaut 0. Si un métier inclut un jour `workforce` par défaut, il serait offert sans décision.
- **R4 — Mauvaise population** : `MemberQuota` ou `UsageSnapshot` comme source factureraient les invitations, les administrateurs et les anciens salariés qui gardent un accès. Écart de +2 sur la société 1 du clone.
- **R5 — Performance** : `countBySituation` charge toutes les fiches en PHP. Un recalcul quotidien sur toutes les sociétés exige un compteur à date en SQL, fidèle à `EmploymentSituation` et testé contre lui.
- **R6 — Coupons** : `applicable_addon_keys` est stocké (`CouponCrudController.php:31,65`) mais jamais appliqué. `calculateDiscount` porte sur toutes les lignes positives. Un coupon « hors Workforce » réduirait la ligne collaborateurs.
- **R7 — Consentement** : le hash de `ModuleSpendQuote::terms` doit intégrer la quantité, les inclus et le prix unitaire. Sinon, un effectif qui change entre le devis et l'activation facture autre chose que ce qui a été accepté.
- **R8 — Supplément sans événement** : aucun événement d'embauche n'existe. Un recalcul par événement manquerait les imports (`EmployeeImportService`). D'où la proposition d'un recalcul quotidien idempotent.
- **R9 — Fixtures** : les seeders de démonstration créent des factures et des lignes add-on incohérentes (§5.2). Les recettes du futur lot doivent repartir d'un clone de référence et ne pas conclure sur ces artefacts.
- **R10 — Affichage** : le catalogue public promet « gratuit jusqu'à N, puis X € » alors que rien n'est facturé. C'est un risque de promesse commerciale (OD-02) tant que le lot n'est pas livré.
