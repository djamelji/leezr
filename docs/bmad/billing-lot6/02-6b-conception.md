# Billing Lot 6b — Règlement immédiat d'une nouvelle dépense : conception (BMAD)

> Statut : conception soumise à revue (2026-12-11). Socle : Lot 6a (`DeferredPaymentPolicy`, verrou de dépense) et
> 6a-bis (`FirstPeriodSettlement`). Développement et recette sur DEV et le clone, **Stripe TEST uniquement**.
> L'installation de Stripe en PROD (clés LIVE, webhooks) relève d'un runbook séparé et d'une décision du propriétaire.

## 1. Business

Une société **non éligible au paiement différé** (mode manuel sans autorisation, plafond atteint, facture en retard…)
doit pouvoir **régler tout de suite** une dépense autorisée, sans passer par le support :
- activation d'un module payant ;
- dépendances payantes et addons ;
- upgrade ;
- souscription payante et reprise d'une souscription `pending_payment`.

Les blocages absolus restent appliqués : identité de facturation, suspension, gel financier.

## 2. Domain — l'existant (audit)

| Brique existante | Ce qu'elle fait | Limite pour 6b |
|---|---|---|
| `AddonBillingListener` (module) puis `PlanChangeExecutor` (upgrade immédiat) | **active d'abord**, puis facture et tente un prélèvement *off-session* (`InvoiceAutoChargeService`) ; un échec part en relance | ordre inverse de celui voulu : le service est rendu avant d'être payé |
| `ConfirmRegistrationPaymentController` (inscription Stripe) | carte enregistrée, facture du 1er terme, prélèvement, activation si payé | **prix recalculé à part** (prix du plan + coupon, sans `PricingEngine`) ; ne couvre que l'inscription |
| `InvoiceBatchPayService` + `createOnSessionPaymentIntent` | PaymentIntent *on-session* via Payment Element (carte, 3-D Secure, moyen enregistré), wallet d'abord, blocages de factures (`HOLD_SECONDS`), confirmation synchrone + webhook | ne porte que sur des factures **déjà finalisées** (dette) |
| `CheckoutSessionActivator` (ADR-229) | triple reprise : webhook, interrogation par l'interface, tâche planifiée ; idempotent | modèle à reprendre |
| `PaymentInFlight` | interdit toute autre collecte tant qu'un paiement est en vol | réutilisable tel quel |
| `PlanChangeIntent` | planifie un changement de formule | aucun état de paiement |
| `Subscription.pending_payment` | attente de règlement d'une souscription | ne vaut que pour une souscription |

**Conclusion** : aucun objet existant ne garde, pour une activation de module ou un upgrade, à la fois l'opération à
exécuter, le devis accepté et la référence du paiement. Il faut un tel objet pour reprendre l'opération et en garantir
l'intégrité. C'est la condition posée en revue pour créer une nouvelle structure.

## 3. Architecture proposée

### 3.1 L'intention de dépense

Nouvelle table `billing_spend_intents`, un enregistrement par opération acceptée :

| Champ | Contenu |
|---|---|
| `kind` | `module_activation` \| `plan_change` \| `subscription_period` |
| `payload` | modules (avec leurs dépendances résolues), ou formule et intervalle cibles, ou id de souscription |
| `quote` | lignes canoniques, HT, TVA, TTC, devise, mode de taxe |
| `quote_hash` | empreinte du devis accepté |
| `amount_ttc`, `currency` | montant et devise réglés |
| `draft_invoice_id` | brouillon de facture : les lignes sont figées, aucun numéro n'est attribué |
| `provider`, `provider_payment_id` | moteur et PaymentIntent |
| `status` | voir 3.3 |
| `expires_at`, `accepted_at`, `paid_at`, `fulfilled_at`, `failure_reason` | horodatages et motif d'échec |
| `idempotency_key` | unique |

### 3.2 Déroulé

1. **Devis.** Les points d'entrée de devis existants (`ModuleQuoteController`, `PricingEngine::forPlanChange` /
   `forCurrentPeriod`) indiquent `settlement: immediate` quand la dépense n'est ni différable ni couverte par le
   wallet, et qu'un paiement par carte est possible.
2. **Acceptation, sous le verrou de dépense.**
   - Le serveur recalcule le prix par les primitives canoniques. Si l'empreinte ne correspond plus au devis accepté,
     il répond **409 `quote_changed`** et une nouvelle acceptation est demandée. Rien n'est jamais prélevé au-delà
     du montant accepté.
   - Une transaction crée l'intention et le brouillon de facture.
   - **Ensuite seulement**, hors transaction, le serveur crée le PaymentIntent *on-session*. Clé d'idempotence =
     l'intention ; metadata `spend_intent_id`. Il renvoie le `client_secret` : la Payment Element gère la carte
     enregistrée, une nouvelle carte et le 3-D Secure.
3. **Confirmation**, avec la triple reprise d'ADR-229 : retour synchrone, webhook `payment_intent.succeeded`, tâche
   `billing:reconcile-spend-intents`. Les trois appellent un seul service, `SpendIntentFulfiller`.
   - **Phase 1, une transaction sous le verrou.** Le service verrouille l'intention. Il vérifie que le
     PaymentIntent a abouti (`succeeded`), avec **le montant et la devise** de l'intention. Il finalise le brouillon
     **sans imputer le wallet** (la carte a tout payé). Il enregistre un `Payment`, unique par PaymentIntent, avec les
     écritures de grand livre, puis passe la facture et l'intention à **`paid`**.
   - **Phase 2.** Le service exécute l'opération avec les moteurs existants (`ModuleActivationEngine`,
     `PlanChangeExecutor`, activation de la souscription), qui **ne refacturent pas** : la ligne de la période est déjà
     facturée et payée, ce qui réutilise `invoicedThisPeriod`. L'intention passe à `fulfilled`.
   - **Si la phase 2 échoue**, l'intention reste `paid`, c'est-à-dire payée mais non activée. L'échec est audité et
     la tâche réessaie. Le paiement reste tracé et **aucun nouveau prélèvement** n'est possible : le PaymentIntent a
     déjà abouti et la clé est unique.
4. **Refus** (`payment_failed`) : l'intention passe à `failed`, le brouillon est supprimé (sans numéro, donc pas de
   trou de numérotation) et rien n'est activé.
5. **Expiration** (devis valable **30 min**) : la tâche annule le PaymentIntent chez Stripe s'il n'a pas abouti,
   supprime le brouillon et passe l'intention à `expired`. Si le PaymentIntent aboutit malgré tout, l'opération est
   **honorée au prix accepté**, jamais refacturée.

### 3.3 États

Les états reprennent les situations demandées en revue. Pour la souscription, les états existants sont réutilisés.

| État | Situation |
|---|---|
| `awaiting_payment` | en attente de règlement |
| `requires_action` | authentification nécessaire |
| `processing` | paiement en cours ; SEPA en vol (`PaymentInFlight`) |
| `paid` | paiement confirmé, activation **non terminée** |
| `fulfilled` | activation terminée |
| `failed` | paiement refusé |
| `uncertain` | erreur prestataire de résultat inconnu ; la tâche relit le PaymentIntent |
| `expired`, `cancelled` | devis expiré ou opération annulée |

Une souscription reste `pending_payment` jusqu'à ce que son intention soit `fulfilled`.

### 3.4 Wallet

- **v1** : soit **le wallet seul**, s'il couvre tout le montant (règle 6a), soit **la carte seule** pour le montant
  total, wallet non touché. Pas de règlement mixte en v1.
- **Proposition 6b.2, pour le règlement mixte** : à l'acceptation, la part du wallet est **débitée tout de suite**
  avec la source `spend_intent`, dans la même transaction que l'intention. C'est une réservation ferme, impossible
  à allouer deux fois depuis la correction de 6a. Elle est **recréditée** si l'opération échoue ou expire. La carte
  règle le reste, et la facture finalisée porte l'imputation déjà faite.
- **Le règlement « wallet seul » passe aussi par l'intention**, avec une finalisation imputée sous le verrou **avant**
  l'activation. Cela ferme la réserve 6a : un wallet consommé entre la décision et la facture d'un module empêche
  l'activation.

### 3.5 Upgrade

L'observation 6a devient une **application** : un upgrade immédiat non différable passe par une intention
`plan_change`. `PlanChangeExecutor` reçoit la facture déjà payée au lieu d'en émettre une.

### 3.6 Moteurs `internal` et `null` (PROD actuelle)

Ces moteurs n'ont pas de carte, donc pas de règlement immédiat : le refus 6a reste inchangé. **6b n'a aucun effet en
PROD tant que Stripe n'y est pas installé**, ce qui est une décision du propriétaire.

### 3.7 Convergence

Le règlement du premier terme à l'inscription (`ConfirmRegistrationPaymentController`) passera par une intention
`subscription_period`, avec le prix canonique au lieu du prix recalculé. Il sera migré **après** la v1, avec des
tests de non-régression sur l'inscription.

## 4. Points soumis à arbitrage

1. Création de `billing_spend_intents` : nécessaire selon l'audit du §2.
2. Durée de validité du devis : 30 min.
3. Wallet : v1 = wallet seul ou carte seule ; règlement mixte en 6b.2 par débit ferme puis recrédit.
4. Paiement abouti après expiration : honoré au prix accepté.
5. Ordre de livraison :
   1. activation de module ;
   2. reprise de souscription `pending_payment` ;
   3. upgrade ;
   4. convergence de l'inscription.

## 5. Livraison (DEV, Stripe TEST) — 2026-12-11

| Étape | Commits | Ce qui est livré | Preuves |
|---|---|---|---|
| 1. Activation de module | bae2924c, cf67db53, 0448089d, bd7c4ebc, d094cdff, 0546466e | intention `module_activation` ; une dépense payable par module ; l'add-on porte `spend_intent_id` ; facture prépayée en annexe de la facture principale de la période | `BillingLot6bSpendIntentTest` (16) ; recette navigateur 9/9 |
| 2. Reprise `pending_payment` | b8c37af1, 59f4fcce, 7f22188d | intention `subscription_period` ; `FirstPeriodSettlement::breakdown` est le seul calcul (les jours d'add-ons déjà facturés sont l'union des intervalles facturés) ; le checkout Stripe Company sans abonnement en cours passe par le premier terme | `BillingLot6bSubscriptionPeriodTest` (11) ; recette navigateur |
| 3. Upgrade immédiat | 9e63120b, b55af49f | la décision 6a est APPLIQUÉE (`PlanChangeSpendGate`, l'observation `enforced:false` est supprimée) : autorisé → chemin historique ; blocage absolu → 422 ; sinon 402 `payment_required` avec le devis (`PlanChangeSpendQuote`), rien n'est modifié. `POST /billing/plan-change/settle` → intention `plan_change`. Le brouillon est construit par `PlanChangeExecutor::addProrationLines` et comparé au devis. L'exécuteur applique la proration ACCEPTÉE sur la facture prépayée, sans seconde facture ni prélèvement. Même abonnement, même offre de départ et MÊME période exigés, sinon anomalie (`subscription_changed`), paiement conservé | `BillingLot6bPlanChangeTest` (7) ; suite complète 5863 verts ; recette Stripe TEST réelle 9/9 sur 3 passages (carte, 3DS, refus puis webhook seul), 0 doublon de journal |

**Réserves de la recette finale Billing (revue du 2026-12-11), non bloquantes pour l'audit V2 :**
1. Portefeuille : prouver sous MySQL l'absence de concurrence entre un upgrade et une autre imputation du portefeuille (renouvellement, paiement de facture), au-delà du verrou de dépense.
2. Upgrade programmé (fin de période) : il est facturé au renouvellement au nouveau prix, sans prorata. Son régime financier est traité dans l'audit V2 (ADR-964), en distinguant le renouvellement contractuel d'origine du supplément issu du changement.
3. Platform (`PUT /companies/{id}/plan`) : distinguer un changement commercial payant d'un avantage offert ou d'une dérogation autorisée et auditée ; `manage_billing` ne doit pas contourner implicitement la politique financière.
