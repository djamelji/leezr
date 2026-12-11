# ADR-964 — Facturation consolidée V2 : audit en lecture seule (2026-12-11)

> Statut : AUDIT, aucun code modifié, V2 non activée. Les 98 tests V2 existants passent (BillableEventServiceTest,
> BillingAddonV2RoutingTest, BillingRunEmitTest, BillingRunShadowTest, BillingV2RecetteM10Test, ConsolidatedPreviewReadServiceTest…).

## 1. Fonctionnement commercial cible (pour le propriétaire)

Une entreprise autorisée au paiement différé active un module le 16 du mois : aucune facture n'est émise ce jour-là.
Sa page Facturation affiche aussitôt « À facturer sur la prochaine facture : module X, prorata du 16 au 31 ». Le
montant prévisionnel de la prochaine facture est mis à jour. Le 1er, une seule facture regroupe l'abonnement, les
modules au prix plein et les proratas en attente (29 + 15 + 7,74 = 51,74 € HT). Ces sommes non encore facturées
comptent dans l'encours maximal autorisé. Une entreprise non autorisée au différé continue de payer immédiatement
(Lot 6b). Les factures déjà émises ne changent pas.

## 2. Constat : V2 n'est pas utilisable en l'état

Si l'on active le drapeau `billing.consolidated.route_activations`, les activations ne sont plus facturées, mais
**plus rien ne les facture ensuite** :
- `BillingRun::emit()` n'a aucun appelant ;
- `BillingRenewCommand` ne lit pas `billable_events` ;
- l'aperçu consolidé (`ConsolidatedPreviewReadService`) ne lit que les factures V1.

| Sujet | État | Preuve |
|---|---|---|
| Interception à l'activation | existe, garde « prépayé Lot 6b » placée AVANT le routage (pas de double facturation) | `AddonBillingListener.php:140,165` |
| Événement idempotent | existe (`module_activation:{addon}:{activated_at}`) | `:293-313` |
| Consommation au renouvellement | **absente** | `BillingRenewCommand` |
| `BillingRun::emit` | facture la période COURANTE (la V1 facture la suivante), sans prélèvement automatique ; aucun appelant | `BillingRun.php:60-62,150` |
| Annuel | **bug** : prorata calculé sur le prix MENSUEL (×12 absent, ADR-952), réglage « Prorata = aucun » ignoré | `AddonBillingListener.php:289` vs `:416,427` |
| Encours | événements non facturés **non comptés** | `DeferredPaymentPolicy.php:72-88` |
| Périmètre | drapeau global + `v2_effective_at`, sans lien avec l'éligibilité au différé | `config/billing.php:142` |
| Désactivation immédiate | crédit wallet V1 calculé, l'événement reste facturable → crédit d'un montant jamais facturé | `AddonCreditListener.php:62-74` |
| Résiliation | événements éligibles abandonnés | `BillingRenewCommand.php:437-485` |
| Changement d'offre | aucun événement (facture de prorata immédiate propre) | `PlanChangeExecutor.php:250-258` |
| Coupons | prorata hors coupon (inféré) ; `emit` ne décompte pas les mois de coupon | `PricingEngine.php:74-83` |
| Suspension / gel | non vérifiés par le listener ni par le renouvellement | — |
| Affichage | aucun élément « en attente » | `RenewalQuote`, `NextDueReadService` |

Pourquoi V2 est désactivée : ADR-632 (jalons M0–M10). L'audit préprod `docs/bmad/billing-v2-m10a-preprod-audit.md:84-95`
a conclu NO-GO : en PROD, des prix étaient provisoires (ADR-593) et des lignes module n'avaient pas de période, donc
la couverture et les filigranes ne pouvaient pas être reconstruits.

## 3. Proposition : réutiliser `BillableEvent`, pas `BillingRun::emit`

Aucun troisième moteur : la **facture de renouvellement V1** (celle qui est déjà en PROD, avec RenewalQuote, coupons,
wallet, relances) **consomme** les événements éligibles. `emit()` n'est pas utilisé : il facture une autre période
et suppose une couverture que la PROD ne possède pas.

Étapes, chacune avec ses tests, sur DEV seulement :
1. Prorata V2 = même calcul que la V1 (prix de la période, ×12 en annuel, réglage « aucun prorata »).
2. Routage V2 seulement si l'entreprise est autorisée au différé (décision `DeferredPaymentPolicy`), sans exiger `v2_effective_at`.
3. Encours : événements éligibles (TTC) ajoutés à `outstanding()`.
4. Renouvellement : réserve et marque les événements éligibles sur la facture de renouvellement, dans sa transaction, de façon idempotente (`reserve`/`markInvoiced` existants).
5. Désactivation immédiate et résiliation : annuler ou compenser l'événement de façon cohérente avec le crédit wallet ; à la résiliation, facture finale ou abandon (arbitrage).
6. Affichage « à facturer sur la prochaine facture » : `RenewalQuote`/`NextDueReadService`, Company et Platform.
7. `releaseStale` planifié ; recette DEV drapeau actif sur une société fictive ; décision PROD du propriétaire.

## 4. Arbitrages commerciaux nécessaires (propriétaire)

- A. **Annuel** : un module activé en cours d'année est-il facturé sur la facture annuelle suivante (jusqu'à 11 mois plus tard), ou sur une facture intermédiaire mensuelle/trimestrielle ?
- B. **Résiliation** : les proratas en attente sont-ils facturés sur une facture de clôture, ou abandonnés ?
- C. **Coupon** : s'applique-t-il au prorata d'un module (comme au prix plein), ou non ?
- D. **Upgrade programmé** : distinguer le renouvellement d'origine du supplément nécessite d'enregistrer l'ancien prix sur `PlanChangeIntent` ; la politique de différé s'appliquerait alors au seul supplément.
- E. **Platform** : ajouter au changement d'offre Platform un motif explicite (commercial payant / geste offert / dérogation), audité.
