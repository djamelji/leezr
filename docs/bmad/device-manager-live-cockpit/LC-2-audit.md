# LC-2 — Audit préalable : temps réel existant (2026-12-12)

Contexte : mission LC-2 (ChatGPT, GO après la validation de LC-1). Cadre : DM-0 §3.6 et §10. Audit en lecture seule, branche `feature/device-manager-live-cockpit` (commit LC-1).

## 1. Deux moteurs existent déjà ; il n'y en aura pas de troisième

| Moteur | Rôle | Portée | État |
|---|---|---|---|
| **Bus Live** (ADR-868 / 880 / 884 / 889) | outbox `domain_events` dans la transaction, séquence par entreprise, `LiveDispatcher` (consommateurs dédupliqués via `event_consumptions`), `BroadcastConsumer` (Reverb, `ShouldBroadcastNow`), reprise `GET /live/events?since=` avec `resync_required`, balayeur `live:dispatch-pending` toutes les minutes | **Company uniquement** : `company_id` NOT NULL ; autorisation des canaux Sanctum Company | cible officielle (ADR-889) |
| **SSE historique** (ADR-125 à 131, 431, 826 à 830) | `RealtimePublisher` → ZSET Redis + PUBLISH, enveloppe ULID, flux `/api/platform/realtime/stream` | Platform et Company | best-effort ; destiné à être retiré (ADR-889) |

`platform_live_events` n'existe pas encore. DM-0 §6 interdit de modifier `domain_events` et le `liveClient.js` Company. LC-2 **réutilise le patron** du bus Live (journal, dispatcher, curseur, `resync_required`, balayeur, supervision ADR-880) dans une table dédiée à la Platform, conformément à DM-0 §3.6 et §10.

## 2. Diffusion

- `config/broadcasting.php` définit une connexion `reverb`. La valeur par défaut est `null` ; `.env.example` utilise `log`.
- `config/reverb.php` :
  - `allowed_origins = ['*']` ;
  - limitation de débit désactivée ;
  - `scaling` (Redis) désactivé.
  - Ces trois points sont à durcir avant toute exposition.
- Autorisation des canaux : `Broadcast::routes` sous `auth:sanctum`, donc **utilisateurs Company seulement**. Rien n'existe pour la garde de session `platform` ni pour les appareils, qui n'ont pas de Sanctum.
- Front : `laravel-echo` 2.1.6 et `pusher-js` 8.4.0 sont déjà présents. `liveClient.js` sert de modèle : import paresseux d'Echo, resynchronisation à la connexion et sur trou de séquence, polling quand l'onglet est visible.
- Déploiement : **aucune unité `reverb:start`** n'existe. DM-0 §9.3 (Reverb sur DEV) est toujours ouvert.

## 3. Redis et les 9 tests ignorés

- Le client du projet est **predis** (`composer.json`, `^3.4`, valeur par défaut de `config/database.php`). Le serveur Redis local répond au ping via predis.
- `EventFloodDetectorTest` et `SecurityDetectionTest` exigent `extension_loaded('redis')`, c'est-à-dire phpredis, alors que le projet ne l'utilise pas. Ils sont donc **toujours** ignorés, même quand Redis tourne.
- Correction proposée : **aucune installation**. La garde ne doit vérifier que la joignabilité via le client configuré. À coordonner avec Claude Code 1, car ce sont des tests partagés.

## 4. Points d'émission (aucune classe d'événement Laravel aujourd'hui)

| Événement | Point d'émission canonique candidat | Remarque |
|---|---|---|
| Entreprise inscrite | `RegisterCompanyUseCase::execute` (transaction) | l'audit et le funnel sont écrits après la transaction |
| Entreprise créée par un administrateur | `CreatePlatformCompanyUseCase` | transaction non vérifiée |
| Entreprise activée | aucun point canonique (réactivation manuelle, `DunningTransitioner`) | définition à arbitrer |
| Abonnement activé | plusieurs écrivains ; seul `Subscription::saving` + `guardTransition` est central | crochet de modèle sur la transition vers `active` |
| Conversion d'essai | `BillingRenewCommand::extendPeriod` + sujet `billing.trial_converted` | autres chemins trialing → active à vérifier (ADR-964.1) |
| Changement de plan | `PlanChangeExecutor::execute` | publie déjà `plan.changed` en SSE après commit |
| Résiliation effective | `SubscriptionCanceller`, `BillingRenewCommand::processCancellations`, `DunningTransitioner` | ne pas compter `supersede` (ADR-968) |
| Paiement confirmé | `Payment::saved` lors du passage à `succeeded` (`wasChanged`) | crochet de modèle, déclenché **dans** la transaction de l'appelant |
| Facture émise | `InvoiceIssuer::finalize` → `dispatchFinalizedEffects` | |
| Paiement échoué | `DunningTransitioner::markOverdue`, Stripe `handlePaymentFailed` | |
| Remboursement | `PaymentRefundService::transition` / `recordProviderRefund` | |
| Incident ouvert ou résolu | `PlatformAlert` (`updateOrCreate` par empreinte, `resolve()`) ; `PlatformAlertObserver::created` seulement | aucun crochet `updated` : la résolution et la réouverture ne sont pas observées |
| Appareil appairé | `DevicePairingFlow::approve` (transaction) | |
| Appareil hors ligne / reconnecté | `DeviceAvailability::evaluate` (toutes les minutes) → `SecurityAlert` | présence calculée ; épisode ouvert ou fermé |

## 5. Conséquences pour la conception de LC-2

1. **Capture durable dans la transaction métier**, sur le modèle de l'outbox ADR-868. Une ligne `platform_live_events` en attente est écrite par le même commit que le fait métier. Une transaction annulée n'écrit donc rien.
2. **Séquence et publication après commit**, conformément à DM-0 §10 :
   - une courte transaction verrouillée attribue `seq`, ce qui garantit l'ordre de visibilité ;
   - le dispatch part tout de suite (afterCommit, puis signal Reverb `events.available`) ;
   - le balayeur ne sert qu'à **récupérer** les événements, pas à les publier.
3. **Déduplication** par `dedup_key` unique, par exemple `payment:{id}:succeeded`. Un paiement n'est jamais célébré deux fois.
4. **Les modules métier ne dépendent pas du cockpit.** Ils émettent un événement Laravel neutre ou un enregistrement d'outbox Platform du Core, et le module `platform.live_cockpit` l'écoute. C'est le patron des consommateurs de `LiveDispatcher`.
5. **Invalidation ciblée** : une matrice événement → clés d'indicateurs, appliquée avec `CockpitMetricCache::forget()`. Il faut une garde contre la réécriture d'une valeur plus ancienne (génération ou horodatage par indicateur).
6. **Canaux** :
   - un nouvel endpoint d'autorisation pour la garde `platform` et un autre pour les appareils (jeton appareil) ;
   - Reverb ne porte qu'un signal sans contenu métier ;
   - les données passent par l'API autorisée (LC-1).
