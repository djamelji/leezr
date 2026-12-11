# Billing Lot 6 — Paiement différé automatisé : audit et conception (2026-12-11, AUDIT — aucun code métier)

Inventaire en lecture seule du cœur Billing (références `fichier:ligne` vérifiées ; trois constats majeurs contrôlés à la
main : `admin_approval_required` absent de la validation, `markPaidOffline` qui enregistre un paiement de 0, actions
d'échec `downgrade_to_starter` / `read_only` sans effet).

## 1. Ce qui s'exécute vraiment aujourd'hui

**Constat central : le paiement différé est déjà la règle de fait, et le drapeau ne garde qu'une seule porte.**

- Toute facture reçoit `due_at = émission + invoice_due_days` (30 par défaut, `InvoiceIssuer.php:60,100`).
- Sans moyen de paiement, le prélèvement automatique est simplement « sauté » (`InvoiceAutoChargeService.php:70-71`) : la
  facture reste `open` jusqu'à `due_at + grace_period_days`, le service reste ouvert (`active` / `past_due`).
- `companies.deferred_payment_allowed` (ADR-952) n'est lu **que** par `PaidActivationGate` (`PaidActivationGate.php:26`),
  appelé **uniquement** par l'activation d'un module payant par la Company elle-même et par son devis
  (`CompanyModuleController.php:84`, `ModuleQuoteController.php:89`).
- Une Company non autorisée qui a une **carte** ne peut pas acheter d'option : la porte exige « différé autorisé OU wallet
  suffisant » ; la carte ne compte pas (`PaidActivationGate.php:9-14`). Elle doit écrire au support → c'est exactement
  l'intervention manuelle systématique à supprimer.

| # | Parcours | Règle exécutée | Moyen de paiement exigé | Facture / échéance | Service ouvert | Lit le drapeau |
|---|---|---|---|---|---|---|
| 1 | Souscription initiale | Stripe payant sans essai : SetupIntent, paiement à la confirmation puis `active` (`ConfirmRegistrationPaymentController.php:128-219`) ; drivers internes : `active` sans facture | Stripe : oui ; interne : non | à la confirmation, +`invoice_due_days` | après paiement (Stripe) | non |
| 2 | Conversion d'essai | renouvellement de fin d'essai ; passe `active` **une fois payée** (`BillingRenewCommand.php:399-413`) | seulement si `trial_requires_payment_method` | au terme de l'essai | restreint tant que l'essai n'est pas converti (ADR-962.89) | non |
| 3 | Renouvellement | verrou + clé d'idempotence (`BillingRenewCommand.php:305-326`) ; période prolongée si payée ou SEPA planifié | non | au terme, +`invoice_due_days` | oui jusqu'à suspension | non |
| 4 | Upgrade immédiat | `PlanChangeExecutor::execute` (prorata positif → facture, négatif → avoir + wallet) | non | à l'exécution | **immédiatement, avant paiement** | non |
| 5 | Changement programmé | appliqué par le renouvellement | non | renouvellement | au terme | non |
| 6 | Module payant (+ dépendances) | `PaidActivationGate` sous verrou cache par Company (`CompanyModuleController.php:76`) puis `AddonBillingListener` | **non** (identité + différé OU wallet) | à l'activation, prorata aligné | immédiatement | **oui (seul lecteur)** |
| 7 | Facture ponctuelle | **inexistante** | — | — | — | — |
| 8 | Wallet | imputé à la finalisation (FIFO, verrou ligne) | — | — | — | via la porte |
| 9 | Règlement automatique | carte : tentative à l'émission ; refus → `overdue` **immédiat** (`InvoiceAutoChargeService.php:169-171`) ; SEPA planifié | — | — | — | non |
| 10 | Relances | `overdue` à `due_at` + grâce (3 j), relances +1/+3/+7 j, puis `uncollectible` + suspension (≈ `due_at` + 14 j) ; **aucun rappel avant échéance** | — | — | — | non |
| 11 | Suspension | `applyFailureAction` : `suspend` seul effectif | — | — | coupé | non |
| 12 | Réactivation | `checkReactivation` quand plus rien d'échu | — | — | rétabli | non |

Autres portes d'activation **sans contrôle** : activation par Platform (`Platform/Companies/Http/CompanyModuleController.php:19`),
options choisies à l'inscription (`RegisterCompanyUseCase.php:93`), création par Platform
(`CreatePlatformCompanyUseCase.php:92`) — décisions humaines ou initiales, à garder hors porte mais tracées.

## 2. Lacunes démontrées

**Lot 6 (paiement différé)**
1. Politique = une case par Company ; aucune politique générale, aucun critère, intervention manuelle obligatoire.
2. Une Company **non éligible mais équipée d'une carte** ne peut pas payer tout de suite : refus sec.
3. Montant contrôlé par la porte ≠ montant facturé : les **dépendances payantes** ne sont pas chiffrées
   (`ModuleQuoteCalculator.php:86-146`) mais sont facturées ; prix **mensuel** contrôlé alors qu'un abonnement annuel est
   facturé ×12 au prorata (`AddonBillingListener.php:319-341`) ; taxe toujours ajoutée même en mode TTC ; la porte
   s'applique aussi à une réactivation gratuite pendant la grâce.
4. Aucun **encours** ni plafond : une Company autorisée peut cumuler sans limite.
5. Upgrade de formule : jamais contrôlé, service ouvert avant paiement.
6. Concurrence : verrou **cache** propre au seul contrôleur Company des modules ; rien sur le changement de formule ;
   aucun verrou de ligne sur la Company.

**Défauts préexistants trouvés en route (hors conception, petits correctifs)**
- D1 `markPaidOffline` enregistre un `Payment` de **0** (montant lu après mise à zéro, `AdminInvoiceMutationService.php:52-61`) et ne réactive pas.
- D2 le succès du prélèvement à l'émission ne déclenche pas `checkReactivation` (le webhook, si).
- D3 `admin_approval_required` envoyé par l'écran Paramètres mais **absent de la validation** : silencieusement ignoré.
- D4 `failure_action` accepte `downgrade_to_starter` et `read_only`, que la transition **n'exécute pas** (seuls `suspend` / `cancel`).
- D5 textes « facturées à 30 jours » figés alors que le délai est configurable.
- D6 après un changement de formule, `amount_cents` d'une option annuelle semble stocké ×12 puis re-multiplié par 12 (lecture du code, **non vérifié à l'exécution** — à prouver par un test avant correction).
- D7 aucun rappel avant échéance (seulement échec de paiement et suspension).

## 3. Politique cible

**Ce que « différé » veut dire** : pour une **nouvelle dépense** décidée par la Company (option payante, upgrade), être
autorisée à commencer à l'utiliser **avant** le règlement, la facture étant payable à son échéance. Les engagements
contractuels déjà en cours (renouvellements) ne sont jamais rejugés : leurs factures gardent leur échéance.

**Un seul service canonique** `DeferredPaymentPolicy` (Core Billing, réutilise `OutstandingSettlement`,
`PaymentInFlight`, `CompanyEntitlements`, `WalletLedger`) :
- `evaluate(Company, nouveauMontant)` — lecture seule, pour les écrans et les devis : `{decision, motifs[], encours,
  plafond, échéance}` ;
- `authorize(Company, nouveauMontant)` — **revalidé au moment de l'exécution**, sous verrou de ligne Company, dans la même
  transaction que la création de la facture.

**Ordre de priorité (le premier qui tranche gagne)**
1. **Blocages absolus** (jamais levés par une dérogation) : Company suspendue ou gelée (`financial_freeze`), identité de
   facturation incomplète, facture **échue** impayée (`overdue` / `uncollectible`).
2. **Dérogation individuelle** : `interdit` → non éligible ; `autorisé` → éligible sans critères (mais sous le plafond s'il
   en a un propre).
3. **Mode général** : `désactivé` → non ; `automatique` → oui ; `manuel` → non (sauf dérogation `autorisé`) ;
   `conditionnel` → critères.
4. **Critères (conditionnel)**, peu nombreux et fondés sur des données fiables : ancienneté minimale (jours depuis le
   premier paiement réussi, pas depuis l'inscription) ; **encours après opération ≤ plafond** ; formules éligibles
   (optionnel).

**Encours** = factures `open` (non échues) + `overdue` à régler (`amount_due`, avoirs déjà imputés au wallet), paiements
en cours **comptés tant qu'ils ne sont pas confirmés**, factures annulées exclues, wallet disponible déduit, **plus le
montant de la nouvelle opération chiffré par le même calcul que la facture** (dépendances, annuel, TTC/HT).

**Non éligible ≠ refus** : la dépense reste possible en **règlement immédiat** — wallet suffisant, ou prélèvement du
moyen de paiement par défaut **avant** l'activation (activation seulement si le paiement aboutit ; échec → rien n'est
activé, rien n'est facturé). Le motif communicable est affiché à la Company (« un règlement est en retard », « plafond
d'encours atteint », …), jamais un détail interne.

**Perte d'éligibilité** : aucun effet rétroactif ; les factures émises gardent leur échéance ; seules les nouvelles
dépenses passent en règlement immédiat. Un changement de politique n'altère aucune facture existante.

## 4. Modèle de données minimal (migrations additives)

- `platform_billing_policies` : `deferred_payment_mode` (`disabled|automatic|conditional|manual`),
  `deferred_min_age_days` (nullable), `deferred_max_outstanding_cents` (nullable), `deferred_eligible_plans` (json,
  nullable). `invoice_due_days` reste le délai.
- `companies` : `deferred_payment_override` (`inherit|allow|deny`, défaut `inherit`) + `deferred_max_outstanding_cents`
  (nullable, plafond propre). Reprise : `deferred_payment_allowed = true` → `allow` ; la colonne booléenne reste lue en
  repli pendant une version (retour arrière).
- Audit : chaque décision `authorize` refusée ou accordée par dérogation, chaque changement de politique et de dérogation.

## 5. Services réutilisés / modifiés

`PaidActivationGate` devient un appelant de `DeferredPaymentPolicy::authorize` ; le montant vient du calcul de la facture
(`AddonBillingListener` / `PricingEngine`), plus du devis isolé. Même porte pour l'upgrade (`PlanChangeExecutor` avant
d'émettre le prorata). Verrou : ligne `companies` (`lockForUpdate`) partagée par activation de module et changement de
formule, en remplacement du verrou cache. Aucun deuxième moteur Billing.

## 6. Interfaces

- **Platform › Facturation › bouton Paramètres** (arbitrage propriétaire ; l'onglet Configuration reste aux coupons) :
  section « Paiement différé » — mode, ancienneté, plafond, formules.
- **Platform › fiche Company › Abonnement et facturation** : la carte actuelle devient « Paiement différé » à trois états
  (hériter / autoriser / interdire, motif obligatoire, audité) + **décision du moment avec ses motifs**, encours / plafond.
- **Company** : dans la confirmation d'activation et de changement de formule, « payable le JJ/MM » ou « règlement
  immédiat requis — motif » avec l'alternative (moyen de paiement, wallet) ; conditions de règlement dans Abonnement.
- Presets Vuexy existants (carte, switch, select, alert, dialog) ; Modern Web Guidance avant tout frontend.

## 7. Découpage proposé

- **6a — service canonique + politique + dérogation** (backend, migrations additives, reprise du booléen) ; porte
  réécrite pour modules **et** upgrade ; montant = montant facturé ; verrou de ligne. Tests + recette MySQL.
- **6b — règlement immédiat** pour le non-éligible (wallet ou prélèvement avant activation).
- **6c — écrans** Platform (paramètres, fiche) et Company (confirmations, conditions).
- **6d — défauts D1-D5, D7** (petits, indépendants ; D6 d'abord prouvé par un test).

## 8. Matrice de recette MySQL (clone marqué)

Modes × dérogations × blocages (16 cas de décision) ; encours avec facture non échue / échue / paiement en cours /
annulée / wallet ; plafond : deux activations concurrentes qui ne passent que séparément → une seule acceptée ;
activation + upgrade concurrents ; montant contrôlé = montant facturé (dépendance payante, annuel, TTC) ; perte
d'éligibilité sans effet sur les échéances émises ; non éligible avec carte → activation après paiement, échec → rien ;
audit complet.

## 9. Décisions possibles dans le cadre existant / arbitrages commerciaux

**Dans le cadre** : service unique, ordre de priorité, blocages absolus, montant = facture, verrou, pas de rétroactivité,
défauts D1-D5.

**Arbitrages du propriétaire** :
- mode par défaut à la mise en service (proposé : **manuel** = comportement actuel inchangé, puis bascule décidée) ;
- valeurs du plafond d'encours et de l'ancienneté en mode conditionnel ;
- règlement immédiat par carte pour le non-éligible (proposé : **oui**, c'est ce qui supprime le recours au support) ;
- portée : upgrade de formule soumis à la même politique (proposé : oui).

## 10. Livraison 6a (2026-12-11, DEV) — arbitrages ChatGPT appliqués

**Correctifs préalables** (commits séparés, chaque test échoue sans le correctif) : D1 `883a6fc6`, D2 `7226ccd2`,
D3 `bad4225f`, D4 `e9aee938` (actions non exécutées retirées, valeur héritée → suspend, journalisée), D6 `13cc0e78`
(prouvé : 29 €/mois → 4 176 € au renouvellement annuel ; aucune donnée DEV/PROD concernée), `bootstrap/cache`
`afb2f340` (u=rwX,go=rX). Actions de fin de relance (downgrade / lecture seule / annulation) : reportées à l'audit global.

**Service** `App\Core\Billing\DeferredPaymentPolicy` :
- `evaluate(company, montant TTC)` / `authorize()` (relecture de la Company) → `allowed`, `settlement`
  (`deferred` | `wallet` | null), `reason`, `mode`, `override`, `limit_cents`, `unlimited`, `outstanding`,
  `projected_cents`, `due_days`.
- Ordre : blocages absolus sans aucune dépense (identité, suspendue, gel financier) → facture échue (pas de différé,
  règlement immédiat possible) → `disabled` (l'emporte sur `allow`) → `deny` → `allow` (saute les critères, jamais le
  plafond) → `manual` / `automatic` / `conditional` (ancienneté depuis le 1er paiement réussi ; critère absent = « non
  configuré ») → plafond (propre, sinon général ; NULL = non configuré, 0 = aucune exposition, illimité = drapeau
  explicite).
- Encours par devise (celle du wallet, portée par toutes les factures) : `amount_due` des factures open + overdue
  (paiements en cours inclus tant que non confirmés, annulées exclues), moins le wallet que la facturation appliquera
  (part positive, une fois, seulement si Platform l'applique) ; wallet négatif ajouté.
- `moduleActivationExposure()` : montant TTC **calculé par le code de facturation lui-même**
  (`AddonBillingListener::pendingActivationCharge`, gardes et période partagées avec `process()`), module + dépendances
  non actives ; preuve : montant contrôlé = montant facturé (dépendance payante, prorata, TVA).
- `spendLock()` : verrou unique des nouvelles dépenses d'une Company (activation de module **et** changement de formule),
  verrou cache — jamais un verrou SQL pendant un appel prestataire. Ordre : ce verrou → verrous de ligne des moteurs
  (abonnement, facture, wallet). Décision relue à l'exécution sous ce verrou.

**Données** (migration `2026_12_31_000700`, additive) : politique `deferred_payment_mode` (= `manual` à la migration),
`deferred_min_age_days`, `deferred_max_outstanding_cents`, `deferred_outstanding_unlimited` ; Company
`deferred_payment_override` (`inherit|allow|deny`), `deferred_max_outstanding_cents`. Reprise : `true` → `allow` ; les
autorisations existantes n'avaient pas de plafond : la migration l'inscrit **explicitement**
(`deferred_outstanding_unlimited = true`, visible et modifiable) au lieu de plafonner ou déplafonner en silence. Le booléen
reste lu en repli et tenu à jour une version.

**Parcours** : activation de module (Company) = décision appliquée (porte ADR-952 conservée comme adaptateur, mêmes codes
+ `reason`) ; devis = décision + montant réel + échéance ; **upgrade immédiat = décision calculée et auditée
(`billing.deferred_payment_observed`, `enforced: false`), non bloquante** jusqu'au règlement immédiat 6b (arbitrage G :
pas de nouvelle restriction sans alternative de paiement). Platform : réglages généraux validés, dérogation
`override` + plafond propre + motif obligatoire, audit avant/après ; l'ancien `allowed` reste accepté.

**Tests** : `BillingLot6aDeferredPaymentPolicyTest` (matrice 4 modes × 3 dérogations, conditionnel, blocages absolus,
plafond à trois états, encours canonique — devise, annulée, wallet, wallet négatif —, montant contrôlé = facturé avec
dépendance payante, re-décision après facturation, API Platform + audit), upgrade observé (`SubscriptionMutationTest`).
Suite Billing : 1 599 tests verts.

## 11. Constat PROD — moteur de souscription `internal` (lecture seule, 2026-12-11)

- Moteur résolu en PROD : **`internal`** (aucun réglage `billing.driver` ; seul module de paiement installé : `internal` —
  **Stripe n'est pas installé en PROD**). DEV : `internal` résolu aussi (Stripe installé mais derrière par `sort_order`).
- `admin_approval_required = false` en PROD.
- Formules payantes PROD : pro / business avec **14 jours d'essai** → une première inscription passe par l'essai puis la
  facture de conversion (accès restreint tant qu'elle n'est pas réglée, ADR-962.89).
- **Contournement possible** : l'essai est unique par société ; une société sans abonnement courant (expiré, annulé) qui
  repasse par le checkout reçoit du moteur `internal` une période payante **`active` immédiatement, sans facture ni moyen
  de paiement** (`InternalPaymentAdapter::createCheckout`). PROD : la société 2 est `expired`.
- Conséquence 6b : le règlement immédiat par carte suppose Stripe installé et actif en PROD (décision propriétaire).

## 12. Recette MySQL de concurrence 6a (2026-12-11, clone marqué `leezr_recipe_storage5bis`)

`tests/e2e/lot6a-deferred-concurrency-recipe.spec.js` — serveur de recette 6 workers PHP, cache `database` (verrou
réellement inter-processus), pilote refusant toute base non marquée, société de recette seule, prix réels du clone
(`workforce_leave` 15,44 € TTC au prorata, `workforce_planning` 23,56 €), mode `automatic`, plafond = une seule des deux.
- **Deux activations simultanées** : une acceptée, l'autre `422 outstanding_limit` ; une seule facture ; encours ≤
  plafond. 3 passages sur 3, le gagnant variant (vraie course).
- **Activation + upgrade simultanés** : sérialisés par le même verrou, aucun interblocage ; l'option est refusée
  (`outstanding_limit`), l'upgrade s'exécute et est **observé** (`billing.deferred_payment_observed`, non bloquant
  avant 6b) — l'encours dépasse alors le plafond par l'upgrade, exactement ce que l'application en 6b fermera.

## 13. 6a-bis (P1) — aucune période payante sans fondement financier, quel que soit le moteur

`App\Core\Billing\FirstPeriodSettlement` (+ `FirstPeriodRefused`), appelé par les moteurs `internal` (PROD) et `null`
pour une formule payante **sans essai valide** (1re souscription sans essai, retour après expiration ou annulation), et
par l'**approbation Platform** :
- prix de la période par `PricingEngine::forCurrentPeriod` (prix contracté, options, coupon, taxe — le calcul du
  renouvellement) → décision `DeferredPaymentPolicy` (différé autorisé, sinon wallet couvrant) → facture comme
  `CheckoutSessionActivator` (wallet imputé à la finalisation) ; **une seule transaction sous le verrou de dépense** :
  refus = rien d'activé, rien de facturé, formule de la Company inchangée ;
- sans solution de paiement : abonnement courant `pending_payment` (accès métier restreint, facturation accessible —
  l'état du moteur Stripe), **motif explicite** traduit (`billing.first_period_refused.*`, FR/EN) ; le même checkout
  reprend sur le même abonnement quand les conditions sont réunies ;
- **une approbation n'est pas un paiement** : `ApproveSubscriptionUseCase` exécute la même étape, refus → 422 et
  rien d'approuvé (transaction annulée) ;
- idempotence : une seule facture de première période par abonnement et période ; sous le verrou, un second checkout
  identique trouve l'abonnement du premier (« déjà en place ») — ni annulation, ni seconde facture ;
- inchangés : premier essai éligible, formule gratuite, renouvellements, remplacement d'un abonnement en cours par le
  moteur (contrat ADR-962.89, refusé par le point d'entrée Company).
Tests : `BillingLot6bisFirstPeriodTest` (refus puis reprise, rejeu, wallet, moteur null, approbation, essai) ; les 9
tests qui figeaient l'activation sans fondement reçoivent un fondement explicite (`Tests\Support\GivesFinancialBasis`).

## 14. Verrou de dépense — garantie démontrée (réserve H)

`DeferredPaymentPolicy::spendLock` : sous MySQL, **verrou nommé** `GET_LOCK('leezr:spend:{company}')` — tenu par la
session pour toute l'opération **sans expiration**, libéré explicitement (`finally`) ou **par MySQL à la mort du
processus**, commun à tous les workers et instances partageant la base ; ce n'est pas un verrou de ligne (aucune
transaction ouverte pendant un appel prestataire). Autres pilotes (tests SQLite) : verrou cache. Attente max 15 s →
**409 `spend_in_progress`** (message traduit) au lieu d'une erreur 500. Parcours couverts : activation de module
(Company), changement de formule, souscription payante (`internal`/`null`), approbation Platform. Ordre : ce verrou →
verrous de ligne des moteurs (abonnement, facture, wallet). Le scheduler (renouvellements, relances) ne crée pas de
nouvelle dépense : il garde ses propres verrous (clé de renouvellement, verrou par facture).

Preuves MySQL réelles (clone marqué) : un détenteur gardant le verrou 120 s → à **t = 33 s** (au-delà des 30 s de
l'ancien verrou cache) une autre tentative attend 15 s puis est refusée proprement ; détenteur tué (`kill -9`) →
verrou repris **immédiatement**. Recette Playwright (`lot6a-deferred-concurrency-recipe.spec.js`) : deux activations
simultanées sous un plafond d'une seule → 1 acceptée / 1 `outstanding_limit` ; activation + upgrade simultanés →
sérialisés ; **deux réabonnements simultanés après expiration (moteur `internal`)** → un seul abonnement actif, une
seule facture, le second reçoit « déjà en place » (3 passages, gagnant variable).

Réserve constatée hors périmètre (moteur Stripe, absent de PROD) : deux checkouts Stripe simultanés → la contrainte
d'unicité `subscriptions(company_id, is_current)` empêche le doublon mais l'un des appels répond 500 ; à traiter en 6b
(le même verrou de dépense autour du checkout Stripe).

## 15. Inventaire des autorisations historiques (2026-12-11)

`deferred_payment_allowed = true` : **PROD 0 / 3 sociétés** (lecture seule), **DEV 0 / 6**. La migration corrigée
(`company.deferred_payment_migrated` tracé par société reprise) ne pose l'état « illimité » explicite **que s'il existe
au moins une autorisation à reprendre** : en PROD comme sur DEV, le plafond général reste donc « non configuré » — une
future autorisation `allow` sans plafond configuré est refusée (`limit_not_configured`), jamais déplafonnée par défaut.
DEV remis dans cet état (il avait reçu l'ancienne version de la migration).

## 16. Compléments concurrence 6a (réserves C et D de la revue) — harnais MySQL reproductible

Harnais : `scripts/recipe-lot6a-harness.sh` (+ `.php`, un processus par acteur, refus hors clone marqué) —
`DB_DATABASE=<clone marqué> bash scripts/recipe-lot6a-harness.sh` → une ligne JSON par étape, PASS/FAIL par scénario.
Résultat 2026-12-11 : **ALL PASS**.

**Verrou de dépense — garanties complétées** (`DeferredPaymentPolicy::spendLock`) :
- nom propre à la **base** et à la société (`leezr:{base}:spend:{id}`, ≤ 64 car.) : deux bases / environnements sur
  une même instance MySQL ne se bloquent pas ;
- l'identifiant de la **connexion** qui détient le verrou est mémorisé ; **toute transaction ouverte sous le verrou**
  vérifie d'abord (`IS_USED_LOCK = CONNECTION_ID()`) qu'elle s'exécute sur cette connexion — sinon elle est annulée avant
  toute écriture (`SpendLockLost`). Une connexion perdue PENDANT une transaction la fait échouer (jamais de commit) :
  une écriture financière ne peut donc jamais se faire sans le verrou ;
- connexion PDO persistante → refus explicite (un verrou pourrait survivre à la requête) ; ré-entrant dans le même
  processus ; délai 15 s → 409 `spend_in_progress` ; libération sur une session reconnectée sans effet (MySQL l'a déjà
  libéré) ;
- il ne remplace ni les transactions ni les verrous de ligne. **Ordre** : verrou de dépense → ligne facture → ligne
  wallet.

**Ordre de décision déterministe** : sous le verrou, la décision relit **en base** (jamais depuis le cache) la
politique générale et la société ; le changement Platform des réglages de différé d'une société
(`PlatformDeferredPaymentController`) prend **le même verrou**. Une dépense en cours s'achève sur les réglages qu'elle a
lus ; la suivante lit les nouveaux. Un changement de politique GÉNÉRALE s'applique à toute décision qui le lit après
son commit (pas de verrou global : une politique ne verrouille pas toutes les sociétés).

**Défauts trouvés et corrigés par le harnais** :
1. **Double allocation du wallet** (préexistant, réel) : `WalletLedger` recalculait le solde par une lecture simple —
   dans une transaction plus large, InnoDB (REPEATABLE READ) renvoie l'instantané de la première lecture ; une
   finalisation concurrente (renouvellement) déjà validée était ignorée → 5 760 débités sur 3 360 disponibles, solde
   « auto-réparé » à 0. Corrigé : sommes en lecture verrouillante (`sharedLock`), finalisation qui verrouille la ligne
   wallet AVANT de lire son solde (`lockForUpdate`).
2. **Règlement wallet consommé entre décision et facture** : la décision « wallet » pouvait être prise, puis le wallet
   consommé par un renouvellement → facture ouverte sans différé autorisé. Corrigé pour la 1re période : facture non
   soldée alors qu'aucun différé n'est autorisé → refus, tout est annulé (facture + débit), abonnement
   `pending_payment`. Effets externes (notification, prélèvement SEPA) déclenchés **après** le commit seulement
   (`InvoiceIssuer::dispatchFinalizedEffects` via `DB::afterCommit`). Réserve : le même cas pour l'activation de module
   réglée par wallet est traité en 6b (règlement immédiat), la fenêtre étant celle d'un renouvellement simultané.

**Scénarios** : S1 verrou perdu (connexion coupée sous le verrou) → écriture refusée, 0 ligne, verrou libre ; S2
Platform passe la société en `deny` pendant une souscription → l'appel Platform attend la fin de la dépense (3,6 s), la
dépense se termine sur les anciens réglages, la décision suivante = `override_deny` ; S3 wallet couvrant exactement la
1re période + renouvellement simultané → jamais de double allocation, solde ≥ 0, soit la 1re période soldée, soit
`pending_payment` sans facture ; S4 `kill -9` dans la transaction de 1re période → aucune facture, aucun brouillon,
formule inchangée, verrou libéré ; reprise → actif + 1 facture, rejeu → « déjà en place », toujours 1 facture.
