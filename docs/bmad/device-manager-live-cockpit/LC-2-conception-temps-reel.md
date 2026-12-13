# LC-2 — Temps réel Reverb + Echo : conception détaillée (proposition, avant tout code)

**Auteur** : Claude Code 2 · **Date** : 2026-12-12 · **Statut** : validée avec corrections (ChatGPT, 2026-12-12) — voir l'encadré de révision
**Objectif fixé** : une valeur modifiée apparaît sur l'écran en 500 ms dans de bonnes conditions, et le p95 reste sous 1 s. Le contrat de lecture ne change pas (ADR-967.8).

> **Révision après arbitrage ChatGPT (2026-12-12) — fait foi sur les §2 à §4 ci-dessous.** GO LC-2 + LC-3 en une seule mission. Trois garanties de l'architecture validée en DM-0 §3.6 et §10 sont réintégrées :
> 1. **Reverb transporte un SIGNAL, jamais une valeur.** Aucune valeur financière ni donnée personnelle ne passe par le canal. Le signal `events.available` (ou `metrics.changed` avec les seules clés) déclenche une lecture par l'API authentifiée, qui vérifie les droits **au moment de la lecture**. Un abonnement autorisé hier ne reçoit donc rien de lisible après un retrait de droit.
> 2. **Journal durable `platform_live_events`** : uuid, `seq` global, `type`, `priority`, `dedup_key` unique, `occurred_at`, `payload` minimal sans donnée personnelle, `required_permission`.
>    - **Capture transactionnelle** : une ligne en attente est écrite dans la transaction métier. Un simple écouteur `afterCommit` ne suffit pas, car un plantage entre le commit et l'écoute perdrait l'événement.
>    - Après le commit, une courte transaction verrouillée attribue `seq`, et le dispatch part immédiatement.
>    - Un balayeur assure la récupération.
>    - Curseur opaque `GET …/live/events?since=`, `has_more`, `resync_required` hors rétention.
>    - Déduplication métier ; aucune célébration rejouée à la reconnexion (dernier `seq` célébré, fenêtre de 2 min).
> 3. **Un événement métier n'est pas un changement de valeur.** Deux paiements font deux événements, même si l'agrégat n'a pas encore bougé. On ne supprime jamais un événement parce que la valeur affichée est identique.
>    - L'invalidation des indicateurs est ciblée (matrice événement → clés), avec une garde contre l'écrasement par une valeur plus ancienne.
>    - Les indicateurs sans source d'événement sont rafraîchis par battement, seulement s'ils ont des abonnés.
>
> **Mesure** : de la validation métier jusqu'au rendu dans le navigateur (dispatch, recalcul, réseau, lecture API, rendu), avec p50, p95, p99, max et les conditions de mesure. Recette de 200 événements réels plus essais en charge sur plusieurs appareils. Les lectures sont mutualisées : le nombre de requêtes SQL ne croît pas avec le nombre d'écrans.
>
> **Réponses** : canal par appareil validé ; Reverb DEV validé (je prépare la configuration, Claude Code 1 pilote l'intégration) ; périmètre événementiel = billing, abonnements, entreprises, appareils **et incidents significatifs et leurs résolutions** ; le retrait de droits ne dépend **jamais** de la seule déconnexion volontaire du client (garanti par la règle 1).
>
> Les §3.1 (« contenu filtré par appareil ») et §4 (« envoi si la valeur change ») sont **remplacés** par ces règles.

## 1. Ce qui existe

| Sujet | État |
|---|---|
| Paquets | `laravel/reverb ^1.14`, `laravel-echo 2.1.6`, `pusher-js 8.4.0` installés |
| Reverb sur DEV / PROD | **non activé** (ADR-868). Aucun `reverb:start`, aucune unité systemd, aucun proxy WSS nginx dans le dépôt |
| Autorisation de diffusion | `Broadcast::routes` sous `auth:sanctum`, garde `web` (utilisateurs Company) uniquement. **Aucun opérateur Platform ni appareil ne peut s'abonner** |
| Canaux | Company seulement : `user.{id}`, `company.{id}`, `company.{id}.p.{perm}` (ADR-884), présence |
| Chaîne d'événements | outbox `DomainEvent` par entreprise → `LiveDispatcher` → `BroadcastConsumer` (`ShouldBroadcastNow`), reprise par `seq` |
| Client | `core/live/liveClient.js` (Company) : Echo chargé à la demande, resynchronisation par `seq`, repli en polling |
| Indicateurs | `CockpitMetricRegistry` (liste fermée) et `CockpitMetricCache` (calcul paresseux, TTL de 30 à 3600 s, verrou par indicateur, `forget()` prévu pour LC-2 mais jamais appelé) |
| Écrans | polling 30 s (`LiveCockpitDisplay.vue`), la réponse annonce `transport: polling` |

## 2. Principes

1. **Le temps réel prévient, la lecture fait foi.** Un message porte la nouvelle valeur d'un indicateur, au même format que `GET /cockpit/metrics`, plus un numéro de séquence. En cas de doute (trou de séquence, reconnexion, refus), le client relit par le GET existant.
2. **Aucune donnée qu'un destinataire n'a pas le droit de voir ne transite vers lui.** Le filtrage se fait au serveur avant l'envoi, jamais côté client.
3. **Le polling reste le filet de sécurité.** Si Reverb est absent ou injoignable, l'écran continue à 30 s, comme aujourd'hui, et l'indique.
4. **Aucun nom d'application dans le shell.** Le canal de l'appareil est générique et la vue Live Cockpit s'y abonne via `request`/`subscribe` fournis par le shell.

## 3. Canaux et autorisation

### 3.1 Appareils : un canal privé par appareil, `private-device.{public_id}`
- **Nouvelle route** `POST /api/device/broadcasting/auth`, derrière `device.auth` (jeton porteur, ni session ni CSRF).
- Elle ne signe que le canal de **l'appareil authentifié lui-même**, et seulement si l'appareil est actif. Elle refuse tout autre canal.
- **Contenu filtré au serveur, par appareil.**
  - Quand un indicateur change, le diffuseur envoie la valeur uniquement aux appareils à qui `cockpit.metric.{key}` est accordé, après le contrôle « le responsable couvre l'octroi » déjà utilisé par `uncoveredGrant`.
  - Conséquence : un retrait de droit prend effet **au message suivant**. Le protocole Pusher ne permet pas de forcer un désabonnement ; un canal par indicateur laisserait donc un appareil retiré continuer d'écouter. C'est la raison du choix d'un canal par appareil.
- **Même canal pour la configuration.**
  - L'événement `config.changed` porte le nouveau `config_version`. L'écran relit `/me` à l'instant, au lieu d'attendre le prochain signal de vie.
  - Les changements d'application (LC-1.3) passent donc aussi en moins d'une seconde.
- **Volume.** Les écrans Platform se comptent en dizaines : une diffusion par appareil et par changement reste négligeable. On mesure quand même la diffusion, et un plafond d'appareils par indicateur déclenche une alerte.

### 3.2 Opérateurs Platform : un canal par permission, `private-platform.cockpit.p.{permission}` (même modèle qu'ADR-884)
- **Autorisation.** Une route Platform `POST /api/platform/broadcasting/auth` (garde de session `platform`), qui ne signe que `platform.cockpit.p.{perm}` quand l'opérateur détient la permission. La garde Sanctum `web` n'est pas modifiée.
- **Usage.** Page Indicateurs, aperçu de la fiche appareil, vue d'ensemble.
- **Limite assumée, comme ADR-884** : si un opérateur perd une permission pendant la session, son abonnement en cours tient jusqu'à la reconnexion. Pour la fermer, `PermissionsChanged` déclenche une déconnexion côté client et une nouvelle autorisation au retour.

## 4. Production des changements

Deux sources, toutes deux passant par `CockpitMetricCache` (un seul calcul, verrou existant) :

1. **Événements (le chemin des 500 ms).** Des écouteurs dans le module Live Cockpit, et pas dans le Core, réagissent aux événements déjà émis :
   - paiement encaissé, facture émise ou annulée, abonnement créé, résilié ou passé en impayé, litige → indicateurs `billing.*` et `subscriptions.*` ;
   - entreprise créée ou activée → `companies.*` ;
   - présence d'un appareil (signal de vie qui change l'état en ligne / hors ligne) → `devices.*`.

   Chaîne : `forget(key)` → recalcul → comparaison avec la dernière valeur envoyée → envoi seulement si la valeur a changé. Cela se fait **après la validation de la transaction** (`afterCommit`), pour ne jamais annoncer une valeur annulée.
2. **Battement d'horloge.** Une tâche planifiée `cockpit:refresh` passe toutes les 15 s. Elle recalcule les indicateurs dont le TTL a expiré **et qui ont au moins un abonné** (écran ou opérateur connecté), puis envoie les différences. Elle couvre les indicateurs sans événement (`system.*`, `users.sessions_*`, taux).

Message : `{ seq, key, value, quality, computed_at, stale }`. `seq` est un compteur global au cockpit (en cache atomique), qui sert à détecter les trous.

## 5. Client

- Un `cockpitLive.js` Platform reprend la mécanique de `liveClient.js` (chargement à la demande, `state_change`, resynchronisation par `seq`). Il reçoit son `authorizer` en paramètre : bearer pour l'écran, session pour l'opérateur.
- **Écran** :
  - le shell fournit `subscribe(event, handler)`, et la vue Live Cockpit l'utilise s'il est présent, sinon elle reste en polling ;
  - le polling passe de 30 s à 5 min tant que le canal est connecté ;
  - il revient à 30 s dès la déconnexion ;
  - le signal de vie rapporte `transport: reverb | polling`.
- **Indication à l'écran** : « En direct » quand le canal est connecté, « Actualisé toutes les 30 s » sinon.

## 6. Infrastructure (coordination avec Claude Code 1, propriétaire du déploiement)

- Activer Reverb sur **DEV seulement** :
  - unité `leezr-reverb-dev` **préparée** sur le modèle du gabarit billing ;
  - proxy WSS nginx (ISPConfig) sur `/app` ;
  - `BROADCAST_CONNECTION=reverb` et clés `REVERB_*` / `VITE_REVERB_*` en DEV, jamais dans le dépôt ;
  - limites de fichiers ouverts.
- Je fournis les gabarits et la vérification. Claude Code 1 valide l'intégration au déploiement. **Aucune activation PROD** (NO-GO jusqu'à RC-1).
- Recette locale : Reverb lancé à côté du serveur de recette (`reverb:start` sur un port local, proxy WSS dans le nginx de recette).

### 6.1 Règles de coordination reçues de Claude Code 1 (ADR-973, topologie des files)

1. **`cockpit:refresh`.**
   - Planifiée **en synchrone** : `everyFifteenSeconds()->withoutOverlapping()`, avec l'instrumentation habituelle des tâches. Pas de job.
   - Toute tâche lancée à la demande passe par `RunScheduledTaskJob` (file `long`).
   - Un éventuel job passe par `RoutesQueue::routeTo('default')`, avec un délai d'au plus 60 s. Jamais de `onQueue()` nu : `Adr973QueueTopologyTest` le refuse.
   - À vérifier avec `scheduler:heartbeat` et la phase ADR-972.
2. **Diffusion** : `ShouldBroadcastNow`, ou bien `ShouldBroadcast` en file `default`.
3. **Unité Reverb.**
   - Gabarit **PRÉPARÉ, NON BRANCHÉ** (comme billing).
   - Le brancher dans `deploy_release.sh` revient à l'activer en PROD au prochain déploiement de `main`. C'est donc une **décision du propriétaire**.
   - Si on la branche un jour :
     - préparation à l'étape 6, installation après la bascule [9.5/9] ;
     - `restart --no-block` ;
     - arrêt et désactivation dans `rollback.sh` si la version cible ignore Reverb (`deploy/queue-units-compat.sh`).
4. **Clés `VITE_REVERB_*` intégrées au build.**
   - Le JS doit traiter leur absence (temps réel coupé → polling).
   - Il n'affiche jamais « En direct » à tort : l'indication ne repose que sur l'état réel du canal.
   - Conséquence pour l'activation sur DEV : Reverb est démarré **à la main sur le serveur DEV**, sans branchement dans le déploiement commun, tant que le propriétaire n'a pas décidé.
   - **À trancher par l'architecte** : activation manuelle sur DEV (unité installée à la main par Claude Code 1), ou recette du temps réel uniquement en local en attendant la décision.

## 7. Mesure de la latence (preuve de l'objectif)

- Chaque message porte `emitted_at`, l'horodatage serveur juste après la validation de la transaction. L'écran calcule `reçu − emitted_at`, corrigé par le décalage d'horloge déjà mesuré (`server_time` du signal de vie), et rapporte p50, p95 et max dans sa télémétrie.
- Une recette dédiée enchaîne 200 changements réels (paiements de test sur le clone, changements de présence) et vérifie p50 ≤ 500 ms et p95 < 1 s sur la machine de recette. Elle enregistre aussi les valeurs mesurées sur DEV.

## 8. Tests prévus

- **Autorisation**
  - Un appareil ne signe que son propre canal.
  - Un appareil révoqué ou suspendu est refusé.
  - Un opérateur sans la permission est refusé.
  - Le canal Company n'est pas accessible avec un jeton d'appareil, ni l'inverse.
- **Filtrage**
  - Un indicateur non accordé n'est jamais envoyé à l'appareil.
  - Un retrait de droit prend effet au message suivant.
  - L'octroi non couvert par le responsable est exclu.
- **Diffusion**
  - Rien n'est envoyé si la valeur n'a pas changé.
  - Rien n'est envoyé avant la validation de la transaction.
  - `seq` est strictement croissant.
  - Un trou de séquence déclenche une relecture.
- **Repli** : Reverb coupé → polling 30 s, sans erreur visible.
- **Recette réelle** : opérateurs non super_admin, deux écrans, coupure réseau, changement de contenu en direct, mesure de latence. Captures.

## 9. Questions à trancher par l'architecte

1. **Canal par appareil, filtré au serveur**, plutôt qu'un canal par indicateur ? C'est ma recommandation, pour que la révocation soit effective.
2. **Activation de Reverb sur DEV dans LC-2** : gabarits préparés par moi, intégration au déploiement par Claude Code 1 ?
3. **Indicateurs déclenchés par événement en LC-2** : billing, subscriptions, companies, devices, puis le reste par battement de 15 s. Ce périmètre convient-il ?
4. **Retrait de permission d'un opérateur** : déconnexion et nouvelle autorisation sur `PermissionsChanged`, comme ADR-884. Acceptable ?
