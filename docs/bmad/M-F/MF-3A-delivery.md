# MF-3A — Cohérence commerciale : livraison

Ce lot a reçu le GO de ChatGPT après la clôture de MF-2. Il s'en tient aux limites fixées :
- aucun tarif inventé ;
- aucun droit historique, aucun abonnement existant modifié ;
- aucun nouveau moteur de facturation ;
- aucune intervention en PROD.

Les décisions propriétaire OD-01, OD-02, OD-05 et OD-15 restent en attente (`owner-decisions-commercial-OD01-02-05.md`).

## A — Une seule autorité commerciale
- `SignupOffer` (nouveau) applique `ModuleCommercialPolicy` à l'inscription avec une entreprise transitoire. Il vérifie :
  - le statut ;
  - `is_listed` et `is_sellable` ;
  - le tarif ;
  - la compatibilité avec le métier ;
  - le plan minimum ;
  - l'activation globale.
- Les modules en préparation (Suivi, Flotte, Analyses) et internes (Contrats, Signature) ne sont plus proposés à l'inscription. Un appel direct est refusé.
- Côté entreprise, l'autorité commerciale répond en premier. Un module invendable est refusé comme tel (`not_commercialisable`), jamais comme un refus de paiement.

## B — Dépendances à l'inscription
- Une option payante qui en exige une autre payante l'emporte avec elle. L'écran affiche :
  - « Active aussi : … (payant, ajouté au total) » ;
  - « Nécessaire à : … ».
- Le récapitulatif montre une ligne par module (« nécessaire à … ») et les modules inclus avec le métier.
- Une dépendance payante non choisie est refusée (`paid_requirement_not_chosen`) ; rien n'est créé.
- C'est le prix qui décide, pas la présence dans le métier. Inclus par le métier ≠ inclus commercialement (ADR-821).
- Une dépendance partagée n'est facturée qu'une fois. Une dépendance déjà active ou réellement gratuite ne l'est pas.
- Un module Workforce sur un marché non prêt est refusé (`market_not_ready`).

## C — Consentement financier strict, côté serveur
- Le devis porte une empreinte canonique (`PriceBreakdown::fingerprint`, `ModuleSpendQuote::terms`) qui couvre :
  - le module et les dépendances facturées ;
  - les montants, la devise, la taxe et l'intervalle ;
  - le montant immédiat et le récurrent ;
  - la date d'effet d'une activation programmée.
- Inscription payante :
  - sans `quote_hash` → 422 « confirmez le récapitulatif » ;
  - avec des conditions changées → 422, le nouveau devis est réaffiché ;
  - une inscription gratuite n'en demande pas.
- Activation en entreprise :
  - recalculée sous le verrou de dépense ;
  - sans empreinte → 409 `quote_required` + conditions ;
  - empreinte différente → 409 `quote_changed` + conditions ;
  - rien n'est activé ni facturé dans ces deux cas.
  - Le dialogue d'achat envoie l'empreinte qu'il a affichée et redemande un devis si elle a changé.
- Le coût à l'échéance (pendant l'essai) exige aussi l'accord. Une activation gratuite ou incluse n'en demande pas.
- Activation programmée :
  - accord avec la date d'effet ;
  - un prix changé entre-temps échoue par le mécanisme P3 existant (`price_changed`).
- L'empreinte ne remplace pas les permissions. Ordre des contrôles :
  1. permission `billing.manage` (403) ;
  2. moyen de paiement (422) ;
  3. accord (409).

## D — Aucun refus silencieux, inscription cohérente
- Chaque refus a son message (`modules.signup.*`, `modules.consent.*`) et s'affiche sur l'écran concerné.
- Un refus d'activation pendant l'inscription annule tout (transaction).
- Un échec du prestataire de paiement après la création :
  - le compte existe et rien n'a été prélevé ;
  - réponse `checkout_pending` ;
  - l'écran mène à la facturation, avec un message ;
  - la reprise se fait par le checkout idempotent existant (ADR-962.89).

## E — Site public aligné sur le réel
- Accueil :
  - les métiers affichés viennent de `/public/plans` ;
  - plus de « règles du droit du travail appliquées pour vous » ;
  - « sans carte bancaire » seulement s'il est vrai : offre gratuite, ou essai sans moyen de paiement (`trial_requires_payment_method`).
- Description Logistique : « Transport, livraison, expéditions » (plus de « gestion de flotte »).
- Aperçu Expéditions réécrit sans promesse non livrée.
- Contact commercial : le bouton ouvre la messagerie, sans prétendre que le message est « envoyé ».
- Trois articles publics dépubliés : automatisation des workflows, plans disponibles, modules complémentaires. La migration réversible `2027_01_22_000700` le fait. La réécriture du centre d'aide est prévue en phase B.

## Laissés aux décisions propriétaire
- Prix par salarié de la Paie et des RH : 0 € aujourd'hui, OD-02.
- R-011, la formulation de la signature, attend OD-06.
- R-008, l'article tarifs n°11, est prévu en phase B.

## Qualification
- `MF3ACommercialAuthorityTest` (11 tests) et 8 suites existantes adaptées au flux d'accord.
- Recette navigateur `tests/e2e/mf3a-commercial-recipe.spec.js` sur le clone marqué : 3/3, plus les specs liées (catalogue P0-A, bascule module), 6/6. Elle a détecté et fait corriger :
  - l'empreinte non transmise par le store ;
  - le métier non transmis au récapitulatif ;
  - un refus commercial masqué par le refus de paiement.
- Suite cumulée et CI : voir le commit.
