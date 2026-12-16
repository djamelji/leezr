# R0 — Dossier opérationnel du propriétaire (candidat `7bfd2d2e`)

> Ce dossier et les requêtes de l'audit GPS (`docs/bmad/product-completion/R1-retention/gps-retention-audit.md`) se trouvent sur la branche **`design/product-completion`**, et non dans le candidat `7bfd2d2e`. Les autres références (B2, B5, B6, runbook) sont présentes dans `7bfd2d2e`.

Toutes les opérations ci-dessous sont **faites par le propriétaire** ou sur son autorisation explicite.
- Aucune valeur secrète ne transite par une conversation : clé, mot de passe, secret de signature, contenu de `.env`.
- Ne partager que des **comptes et des identifiants techniques** : nombre de lignes, ids.
- Ordre conseillé : B1 et B2 (avant la fenêtre, sans risque), puis B5 et B6, et B4 en dernier. L'audit GPS relève de R1 et peut se faire indépendamment.

| # | Opération | Nature | Données touchées | Qui |
|---|---|---|---|---|
| B1 | Webhook Stripe TEST sur DEV, pour les **événements asynchrones** uniquement (Stripe fonctionne déjà : clés, carte, Checkout, renouvellements) | configuration DEV | aucune donnée PROD | propriétaire, puis CC1 |
| B2 | Détection checkout_pending | **lecture seule PROD** | agrégats et ids | propriétaire |
| B5 | Audit `shipments.scheduled_at` | **lecture seule PROD** | agrégats | propriétaire, puis GO 000050 |
| B6 | Répétition sur copie de sauvegarde | **copie de données PROD**, en local | sauvegarde copiée sur la machine de recette | autorisation propriétaire, puis CC1 |
| R1 | Audit de rétention GPS (**R1, ne bloque pas la PROD R0**) | **lecture seule PROD** | agrégats, jamais de coordonnées | propriétaire |
| B4 | Décision GO / NO-GO et fenêtre | décision | — | propriétaire |

---

## B1 — Webhook Stripe TEST sur DEV (environ 5 min)

**Ce qui fonctionne déjà, preuves relevées le 16/12/2026 en lecture seule via l'API Platform :**
- 1 paiement Stripe « succeeded », 34,80 €, le 12/12 à 00:00:05 UTC : débit de renouvellement par carte, confirmé de façon synchrone.
- Checkout par carte : activation par le retour navigateur (`CheckoutStatusController:65`) et par le rattrapage planifié (`BillingRecoverCheckoutsCommand:102`), indépendants du webhook.
- Récupération : 0 lettre morte, 0 checkout bloqué, 0 confirmation en retard.

**Ce qui manque, et que B1 couvre seulement :** la réception des événements asynchrones (SEPA différé, remboursements, litiges, mandats, moyen détaché). Sans secret, `StripePaymentAdapter:446-455` refuse chaque événement.

**Traitement des événements dupliqués, retardés ou hors ordre** (qualifié sur `7bfd2d2e`, sans paiement) :
- 279 tests ciblés au vert (doublons, rejeux, idempotence, retards, ordre, convergence) ;
- plus 67 tests des suites webhook, litiges, refus et attentes de confirmation.
Les 17 événements traités sont tous couverts par des tests. `refund.failed` passe par le même traitement que `refund.updated`, et l'échec de remboursement est testé dans `Adr96297PaymentRefundTest`.

État vérifié sur DEV le 16/12/2026 (lecture de l'API Platform, sans aucune valeur) : module Stripe installé, actif, **mode test**, clés publique et secrète test **présentes**, santé « healthy ». `configuration_status = webhook_missing`. Il ne manque que le webhook. Sans lui, Stripe reçoit un refus 400 sur chaque événement : paiements, mandats SEPA et remboursements ne sont jamais confirmés à Leezr.

1. **Stripe, mode Test** : dashboard.stripe.com, interrupteur « Mode test » activé, en haut à droite.
2. Développeurs › Webhooks › **Ajouter un endpoint**. URL exacte : `https://dev.leezr.com/api/webhooks/payments/stripe`
3. Événements à sélectionner : exactement les 17 que le code consomme (`StripeEventProcessor::HANDLED_EVENTS`). Les autres seraient ignorés.
   - `checkout.session.completed`
   - `payment_intent.succeeded`, `payment_intent.payment_failed`
   - `charge.refunded`, `charge.refund.updated`, `refund.created`, `refund.updated`, `refund.failed`
   - `charge.dispute.created`, `charge.dispute.updated`, `charge.dispute.funds_withdrawn`, `charge.dispute.funds_reinstated`, `charge.dispute.closed`
   - `setup_intent.succeeded`, `setup_intent.setup_failed`
   - `payment_method.detached`, `mandate.updated`
4. Ouvrir l'endpoint créé › **Clé de signature** › Révéler, puis copier la valeur `whsec_…`.
5. DEV : https://dev.leezr.com/platform/billing/settings, onglet Configuration › module **Stripe** › identifiants.
   - Coller la valeur dans le champ **« Webhook Secret »**.
   - Laisser les autres champs tels quels. Les clés déjà enregistrées sont conservées : `PaymentGovernanceCrudService::updateModuleCredentials` garde une valeur masquée ou vide.
   - Enregistrer.
6. **Vérification** :
   - l'état du module passe de « webhook manquant » à **« Actif »** ;
   - dans Stripe, sur l'endpoint, cliquer « Envoyer un événement test » (`payment_intent.succeeded`) : la réponse affichée par Stripe doit être **200** ;
   - un 400 signifie un secret erroné : recopier la clé de signature.
7. Dire à CC1 : « webhook Stripe test en place », **sans valeur**. CC1 déroule alors la recette payante (abonnement, paiement, échec, remboursement, mandat SEPA) et vérifie la réception des événements côté Leezr (Facturation › Récupération : aucun événement en lettre morte).

## B2 — Fuite checkout_pending (lecture seule PROD)

Sur le serveur, dans le répertoire de l'application PROD (`current`), avec le client de Laravel (aucun identifiant affiché) : `php artisan db`.
Requête : `docs/bmad/M-F/checkout-pending-leak-audit.sql`, encadrée par `SET SESSION TRANSACTION READ ONLY; START TRANSACTION; … ROLLBACK;`.
Résultat à partager : le nombre de lignes et les ids de sociétés. Toute régularisation se décide au cas par cas, rien n'est automatique. Ce point **ne bloque pas** le déploiement.

## B5 — `shipments.scheduled_at` et migration `2026_12_31_000050` (lecture seule PROD)

Mêmes conditions que B2. Les trois requêtes sont dans `docs/bmad/RUNBOOK-956-SCHEDULED-AT.md` §2.
Critère GO :
- `with_seconds = 0` (sinon, lister les lignes) ;
- fuseau connu pour chaque Market ;
- heures de changement d'heure examinées.
Résultat à partager : les agrégats seulement. Puis **GO écrit** du propriétaire pour la migration 000050, qui convertit une fois les heures murales en UTC.

## B6 — Répétition sur une copie de sauvegarde PROD

Nature : une **copie de données PROD** sort du serveur vers la machine de recette. Il faut l'autorisation explicite du propriétaire, qui fournit lui-même le fichier.
1. Le propriétaire dépose une sauvegarde PROD récente et vérifiée (`.sql` ou `.sql.gz`) à l'endroit convenu.
2. CC1 lance : `scripts/recipe/prod-rehearsal.sh --defaults-file=<f> --old=<checkout main d44a591e> --dump=<fichier>`
   - Le script refuse un dump incomplet (marqueur « Dump completed »).
   - Il charge un **clone marqué** `leezr_recipe_prodreh_*`, joue les 74 migrations du candidat, `system:sync`, le démarrage de l'ancien code sur le nouveau schéma, puis l'aller, le retour et la ré-application sur le clone.
3. Résultats rapportés : durée des migrations, incompatibilités (attendu : 0), contrôle des heures d'expédition converties sur un échantillon, smoke des modèles.
4. Après la répétition : le clone est supprimé (`drop-clone.sh`) et la copie de sauvegarde effacée de la machine de recette.

## R1 — Audit de rétention GPS (lecture seule PROD)

Requêtes d'agrégats : `docs/bmad/product-completion/R1-retention/gps-retention-audit.md` §2. Jamais de coordonnée, jamais d'identité.
Résultat à partager : les comptes. Le comportement déployé est maintenu à titre conservatoire, sans aucune purge manuelle.

---

## B4 — Formulaire de décision GO / NO-GO (à remplir par le propriétaire)

| Condition | Preuve attendue | État |
|---|---|---|
| CI complète verte sur **`7bfd2d2e`** (SQLite, MariaDB, JS, build) | liens des runs GitHub | ☐ |
| Verdict Release Guardian actualisé sur `7bfd2d2e` | rapport | ☐ |
| Recette navigateur de référence (17 specs, 61 tests, deux environnements bâtis à vide) | rapport R0 | ☐ |
| B1 — webhook Stripe test et recette payante DEV | rapport CC1 | ☐ |
| B2 — résultat lu, aucune anomalie bloquante | comptes | ☐ |
| B5 — critères GO remplis et GO écrit pour 000050 | agrégats et décision | ☐ |
| B6 — répétition sur copie de sauvegarde : 0 incompatibilité | rapport CC1 | ☐ |
| Secret du webhook Stripe présent en PROD : `STRIPE_WEBHOOK_SECRET` défini, ou champ « Webhook Secret » du module renseigné. Contrôle **sans afficher la valeur**, par exemple l'état du module « Actif » et non « webhook manquant » dans Platform › Facturation › Configuration ; et endpoint PROD `https://<domaine PROD>/api/webhooks/payments/stripe` déclaré en mode LIVE avec les 17 événements | oui / non | ☐ |
| Sauvegarde PROD vérifiée juste avant la fenêtre | horodatage, taille, marqueur | ☐ |
| Fenêtre de maintenance : date, heure, durée prévue, personne présente | — | ☐ |
| Procédure de retour arrière relue (`rollback.sh` = court terme ; restauration de la sauvegarde = retour complet ; **jamais** `migrate:rollback` en PROD) | `RUNBOOK-PROD-RELEASE.md` | ☐ |

Décision : ☐ **GO** pour publier `7bfd2d2e` sur main pendant la fenêtre du ____ à ____  ☐ **NO-GO**, motif : ____
Signature du propriétaire : ____  Date : ____

Déroulé une fois le GO donné : `docs/bmad/prod/RUNBOOK-PROD-RELEASE.md` (maintenance, merge en avance rapide du SHA exact, pipeline, contrôles, levée de la maintenance).
