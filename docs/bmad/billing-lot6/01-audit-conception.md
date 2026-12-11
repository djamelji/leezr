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
