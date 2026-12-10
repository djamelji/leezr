# Recette Billing / Stripe TEST — bout en bout (2026-12-09)

Demandée par le propriétaire (« aucun prélèvement prévu, la facturation semble bloquée… je veux voir comment ça se passe »).
Réalisée sur un **clone isolé marqué** `leezr_recipe_billing` (copie de la base DEV locale `leezr`, lue seulement), avec **Stripe en mode TEST**
(le script refuse toute clé autre que `sk_test_`, tous les objets Stripe portent `livemode=false`). Aucune action sur dev.leezr.com ni PROD.

## Fonctionnement réel (phase 1)

- **Leezr pilote les échéances**, pas Stripe : aucun objet Stripe Subscription. Le scheduler lance chaque jour `billing:renew`, `billing:process-dunning`,
  `billing:expire-trials`… Stripe ne sert qu'aux Customers, SetupIntents et PaymentIntents hors session (`off_session`).
- Les Test Clocks Stripe ne s'appliquent donc pas : le temps est simulé par l'horloge de recette Leezr (`RecipeClock`, clone seulement).
- Chaîne : échéance (`subscriptions.current_period_end`) → contrôle du prix contractuel (ADR-593) → facture (idempotente par période) → wallet →
  prélèvement SEPA programmé (seul créateur de `scheduled_debits`) **ou** PaymentIntent sur le moyen de paiement par défaut → webhook.
- `scheduled_debits` vide ≠ absence d'encaissement : la carte est débitée le jour de l'échéance, sans ligne programmée.

### dev.leezr.com (lecture seule)
- Scheduler (cron chaque minute) et workers actifs ; toutes les tâches billing ont un heartbeat `ok` du jour.
- `billing:renew` diffère **chaque jour** l'abonnement #1 (Leezr Logistics) : « contracted price not reliably verified, source null ».
- Aucun profil de paiement (`company_payment_profiles` = 0) → aucun encaissement carte possible ; `scheduled_debits` = 0.
- Abonnement #5 : essai terminé le 06/12, facture `open` → `expire-trials` l'ignore (dunning propriétaire), toujours `trialing`.

## Moyens de la recette
- Serveur du clone `127.0.0.1:8954` (`scripts/audit842-serve.sh`, clone marqué, horloge de recette).
- Webhooks réels : `stripe listen --forward-to http://127.0.0.1:8954/api/webhooks/payments/stripe` (CLI authentifiée par la clé TEST détenue par
  Leezr, jamais affichée ; secret de signature du listener passé en variable d'environnement du serveur du clone uniquement).
- Entreprises créées par le vrai parcours `CreatePlatformCompanyUseCase` (offre Pro 29 €/mois, essai 14 j, SIRET fictifs).
- Cartes enregistrées par le vrai parcours Leezr : SetupIntent Stripe confirmé avec les moyens de test officiels, puis
  `CompanyPaymentSetupController::confirmSetupIntent`.

## Scénario A — paiement accepté ✅
| Élément | Valeur |
|---|---|
| Entreprise / abonnement | #106 « [RECETTE STRIPE] A accepte » / sub #55, prix 2900 source `subscribed` |
| Carte | `pm_card_visa` → `seti_1Uku6PDI550p59Yn38WiE7Je` succeeded, profil « Visa •••• 4242 » |
| Horloge | 2026-12-24 00:30 UTC (fin d'essai 23/12) → `billing:renew --ids=55` |
| Stripe | `pi_3Uku6aDI550p59Yn0hDf9gS9` **succeeded**, 3480 EUR, `livemode=false`, metadata invoice_id=113 |
| Facture | INV-2026-000052 **paid**, 34,80 € (29 € + TVA 20 %), période 23/12 → 23/01 |
| Grand livre | AR +3480 / REVENUE −2900 / VAT −580 ; CASH +3480 / AR −3480 (équilibré) |
| Abonnement | trialing → **active**, échéance → 2027-01-23 |

### Idempotence ✅
`payment_intent.succeeded` (`evt_3Uku6aDI550p59Yn03Cuz8qR`) reçu **3 fois** (livraison + 2 `stripe events resend`) : 1 seul `webhook_events`
(processed), 1 paiement, 5 écritures, aucune dead letter nouvelle. Relancer `billing:renew` ne refacture rien.

## Scénario C — renouvellement suivant sans intervention ✅
Horloge 2027-01-24 → `billing:renew` : INV-2027-000053 **paid** 34,80 €, `pi_3Uku75DI550p59Yn1v6FwM0C` succeeded, période → 2027-02-23,
même prix contractuel, aucune approbation, 10 écritures au total. Seconde exécution : 0 abonnement éligible.

## Scénario B — paiement refusé ❌ (défaut confirmé)
| Élément | Valeur |
|---|---|
| Entreprise / abonnement | #107 « [RECETTE STRIPE] B refuse » / sub #56 |
| Carte | `pm_card_chargeCustomerFail` → `seti_1Uku7ODI550p59Yn6RagQqLG` succeeded, « Visa •••• 0341 » |
| Horloge | 2027-02-08 → `billing:renew --ids=56` : « invoice #115 awaiting payment (failed) » |
| Stripe | `pi_3Uku7QDI550p59Yn0ld6UeI9` payment_failed (`evt_3Uku7QDI550p59Yn0e8JBV7s`) |
| Facture 115 | passée **overdue** par le webhook, `next_retry_at` **NULL**, retry_count 0 |
| Abonnement | reste **trialing** (essai pourtant terminé), jamais `past_due` |
| Paiements | **2 lignes failed** pour le même échec (`failed-115-…` synchrone + `pi_…` webhook) |

Suite : `process-dunning`, `expire-trials`, `renew` exécutés au 12/02, 15/03 et 01/05/2027 → **aucune** nouvelle tentative, aucune relance,
aucune suspension ; la facture reste overdue sans suivi et l'entreprise garde le service. `expire-trials` l'écarte (« dunning propriétaire »),
le dunning l'ignore (overdue sans `next_retry_at`), le renouvellement ne charge que les factures `open`.

## Dysfonctionnements réels constatés
1. **P1 — refus de paiement sans suivi** (B) : webhook `payment_failed` → `overdue` direct, sans `next_retry_at`, sans `past_due`.
2. **P1 — abonnement « trialing » après la fin de l'essai** quand la 1re facture est impayée : service maintenu indéfiniment.
3. **P2 — double enregistrement de l'échec** (une ligne synchrone + une ligne webhook) pour une seule tentative.
4. **P1 — renouvellements différés indéfiniment** (prix « provisional »/null) : DEV #1 n'est plus facturé depuis le 30/11.
5. Mineur : facture payée immédiatement conservant `due_at` +30 j.

Non couverts ici (recettes complémentaires) : SEPA `processing` compté comme échec par `collect-scheduled` ; profil SEPA créé par le seul webhook
sans `mandate_accepted_at`.

## Après F2 (ADR-962.48) — scénario B rejoué sur un clone neuf `leezr_recipe_billing2` ✅
Politique applicable lue dans le clone : grâce 3 j, 3 tentatives, intervalles [1, 3, 7], action finale `suspend`.

| Date simulée | B2 « refus » (carte 0341 conservée) | B3 « refus puis carte remplacée » |
|---|---|---|
| 24/12 J0 (renew) | `pi_3UkuEpDI550p59Yn1hPNbzqT` refusé → overdue, retry 25/12, sub **past_due**, 1 ligne | `pi_3UkuEqDI550p59Yn0k7KD4Le` refusé → idem |
| avant J+1 | — | nouvelle carte Visa 4242 (`seti_1UkuF5DI550p59YnzgPQb0N9`), par défaut |
| 25/12 J+1 (dunning) | **nouveau** `pi_3UkuF7DI550p59Yn1VECDGcX` refusé → retry 28/12 | `pi_3UkuF8DI550p59Yn16xS29Xa` **succeeded** → facture payée, relances arrêtées, sub **active** ; renew → période 23/01 |
| 28/12 J+4 | `pi_3UkuFTDI550p59Yn0w6dxZZD` refusé → retry 04/01 | — |
| 04/01 J+11 | `pi_3UkuFbDI550p59Yn1aHgEdVg` refusé → **uncollectible**, sub et entreprise **suspended** | — |

Notifications B2 : `billing.invoice_created` (24/12), `billing.payment_failed` (25/12, 28/12), `billing.account_suspended` (04/01).
Rejeu Stripe (`stripe events resend`) du succès B3 et du premier refus B2 : aucun paiement, écriture ni dead letter supplémentaire.
Une ligne de paiement par tentative, sous l'identifiant `pi_` réel. Mineur relevé : le renouvellement d'une facture déjà payée par la relance
s'affiche « Renewed (wallet) » dans la sortie de commande.

## F2e (ADR-962.51) — refus puis remplacement de carte avec règlement immédiat consenti ✅ (clone `leezr_recipe_billing2`, opérations bornées aux entreprises de recette)
- Stripe TEST refuse d'**enregistrer** une carte déjà expirée (`pm_card_chargeDeclinedExpiredCard` : SetupIntent « Your card has expired ») : le classement « carte expirée → inutilisable » est prouvé par les tests (Adr96251), pas par une transaction réelle.
- E1 #108 / E2 #109 : carte `pm_card_chargeCustomerFail` (Visa 0341, `seti_1Ukul1…`, `seti_1Ukul4…`), renouvellement au 26/12 → `pi_3Ukul6…` et `pi_3Ukul7…` refusés (refus générique → **non** marqué inutilisable), overdue, reprise 27/12, past_due.
- E1 : le client enregistre Visa 4242 (`seti_1UkulO…`) ; avant consentement il voit **34,80 € — INV-2026-000054** ; consentement → job unique → **nouveau** `pi_3UkulQDI550p59Yn1IKxL5J7` succeeded → facture payée, abonnement **active** ; la reprise planifiée du 27/12 sur cette facture → « not_due » (aucun double débit).
- E2 : reprise bornée du 27/12 → **nouvelle** tentative réelle `pi_3UkulZ…` refusée → prochaine le 30/12 (politique normale).

## F2e — recette navigateur du formulaire Company (ADR-962.52) ✅ `tests/e2e/ui962-f2e-consent.spec.js`, clone 2, E2 #109
- Le formulaire carte n'apparaissait pas : il dépendait du fournisseur de l'abonnement (`internal`) et non du module de paiement. Corrigé (`can_register_payment_method`).
- 1/2 : le formulaire affiche **34,80 € — INV-2026-000054**, case « Régler maintenant » **décochée** ; Visa 4242 enregistrée sans consentement → **aucun** paiement, montant dû inchangé (`f2e-1-consent-shown.png`).
- 2/2 : case cochée, puis une facture de 5 € HT est émise entre l'affichage et la confirmation → `amount_changed`, **rien prélevé** ; la page affiche « 46,80 € (3 facture(s)) » avec les numéros (`f2e-2-amount-changed.png`) ; nouvelle confirmation → `pi_3UkvjE…`, `pi_3UkvjF…`, `pi_3UkvjG…` succeeded → les 3 factures payées, abonnement **active** (`f2e-3-settled.png`). La facture en recouvrement garde retry_count = 1 (paiement client hors quota).

## SEPA (ADR-962.53) ✅ — clone 2, S1 #110 (IBAN FR…2606, accepté), S2 #111 (IBAN FR…2607, rejeté)
- **Défaut 1 prouvé** : mandat enregistré (`seti_1UkvpA…`, mandat Stripe présent) → juste après la confirmation `mandate_accepted_at` présent → après le webhook `setup_intent.succeeded` il est **effacé** → au renouvellement, refus local « SEPA mandate not accepted », facture overdue, abonnement past_due. Après correction (`seti_1Ukvs6…`) : acceptation conservée, mandat Stripe ajouté (`stripe_mandate_id`).
- **Défaut 2 prouvé** : la relance SEPA échouait chez Stripe — « The PaymentMethod provided (sepa_debit) is not allowed for this PaymentIntent ». Corrigé.
- S1 : relance → `pi_3Ukvur…` **processing** (ligne de paiement « processing ») ; pendant ce temps paiement client → `in_flight`, relance admin → `in_flight` (aucun appel bancaire) ; `payment_intent.succeeded` ~90 s plus tard → facture payée, abonnement **active**, une seule ligne de paiement.
- S2 : débit programmé au 16/01 ; `billing:collect-scheduled` réel → débit **processing** (avant : marqué « failed / unknown ») ; second passage : rien ; `payment_failed` (« account information missing or incorrect… collect a new mandate ») → débit failed, facture **overdue**, reprise le 17/01, past_due ; une seule ligne de paiement.
- Rejeu de `succeeded`, `payment_failed` et `processing` : 0 paiement de plus, états inchangés.
- **Classement des retours SEPA (ADR-962.55)** : le motif bancaire est sur la charge (`failure_code = incorrect_account_holder_name`, « collect a new mandate »), pas dans l'erreur du PaymentIntent (`payment_intent_payment_attempt_failed / generic_decline`). S2, reprise du 17/01 → `pi_3UkwBj…` processing → refusé, motif enregistré, IBAN marqué inutilisable ; reprise du 20/01 → **aucun** nouveau PaymentIntent, calendrier qui avance.
