# Workforce 6.0 · 04 — Socle vivant : collaboration et temps réel par conception

> **Révision du 2026-11-23 (rectification du propriétaire)** : le temps réel n'est plus une option du planning. C'est **le socle commun de tout Workforce**, partagé par le planning, le pointage, les congés, les documents, la paie, les notifications, l'IA et les intégrations. Aucun module ne développe son propre mécanisme d'actualisation.

## 1. État réel de l'infrastructure (vérifié dans le dépôt et sur DEV)

| Élément | Constat | Conséquence |
|---|---|---|
| Publication | `app/Core/Realtime` : `EventEnvelope`, `TopicRegistry` (≈ 20 sujets, surtout de l'**invalidation de cache** : `rbac.changed`, `modules.changed`, `members.changed`, `document.updated`, `notification.created`…), adaptateurs `SseRealtimePublisher` et `NullRealtimePublisher` | Bonne base d'enveloppe et de registre ; **aucun événement métier Workforce** (shift, pointage, congé) |
| Transport serveur | Flux **SSE** `GET /api/realtime/stream` (Company) et `/api/platform/realtime/stream` ; transports `PubSubTransport` (Redis, lu en boucle sous FPM) et `PollingTransport` | **Un flux SSE occupe un worker PHP-FPM** pendant `stream_timeout` (300 s), puis reconnexion (ADR-827). Limites `max_streams_per_company` = 100 et `max_streams_global` = 500. |
| Client | `resources/js/core/realtime/RealtimeClient.js` : SSE, 3 échecs puis polling, reprise SSE bornée (ADR-829), onglet visible seulement | Reconnexion existante ; **pas de numéro de séquence, pas de détection de trous, pas de déduplication** |
| Configuration DEV | `REALTIME_DRIVER=null`, `BROADCAST_CONNECTION=log`, `REDIS_CLIENT=predis` | **Le temps réel est inactif sur DEV aujourd'hui** : l'interface vit en polling |
| WebSocket | Ni Reverb, ni Echo, ni Pusher dans `composer.json` et `package.json` | À installer |
| Concurrence | Aucune colonne de version ; `lockForUpdate` ponctuel ; unicité testée sur les feuilles de temps | À construire |

**Conclusion** : l'enveloppe et le registre sont réutilisables. En revanche, le **transport** (FPM + SSE) ne peut pas porter des dizaines de managers et de salariés connectés en permanence. Il faut aussi construire la **cohérence** : séquence, reprise, versions.

## 2. Principe : distinguer transport et cohérence

```mermaid
flowchart LR
  subgraph Ecriture["Écriture (une seule voie)"]
    UI["Web · App · Borne · WhatsApp · Telegram<br/>API · Connecteur · IA (outil)"] --> UC["Cas d'usage du module<br/>droits · règles · version"]
    UC --> TX[("Transaction<br/>agrégat v+1<br/>+ outbox (même commit)")]
  end
  subgraph Diffusion["Diffusion (après commit)"]
    TX --> BUS["Bus d'événements Leezr<br/>séquence par Company · id unique"]
    BUS --> RT["Temps réel<br/>(WebSocket, puis SSE, puis polling)"]
    BUS --> NOTIF["Centre de communication<br/>notifications · escalades"]
    BUS --> AUTO["Automatisations"]
    BUS --> HOOK["Webhooks sortants"]
    BUS --> SYNC["Connecteurs"]
    BUS --> PROJ["Projections<br/>cockpit · présence · complétude · pré-paie"]
  end
  subgraph Client["Client"]
    RT --> LC["LiveClient<br/>dédoublonnage · ordre · trous → resync"]
    LC --> VIEW["Vue actualisée<br/>indicateur honnête"]
    VIEW -. relit la ressource avec SES droits .-> API["API / read-models"]
  end
```

Trois règles d'architecture en découlent :

1. **Une seule voie d'écriture** : le cas d'usage du module. Il vérifie les droits, applique les règles métier, compare la version et écrit l'agrégat **et** l'événement dans la même transaction (*outbox*).
2. **Une seule voie de diffusion** : le **bus d'événements Leezr**. Il dispatche chaque événement, après le commit, vers six consommateurs :
   - le temps réel ;
   - les notifications ;
   - les automatisations ;
   - les webhooks ;
   - les connecteurs ;
   - les projections.

   Chaque consommateur est **idempotent**, grâce à un registre `(event_id, consommateur)` traité. Un événement déclenche donc plusieurs effets, **sans doublon**.
3. **Le transport ne garantit pas la cohérence.** Un message temps réel dit seulement « telle ressource a changé, version N, séquence S ». Le client vérifie la séquence et, s'il manque quelque chose, **relit** les ressources par l'API avec ses propres droits. Perdre un message ne coûte qu'un délai, jamais une donnée fausse.

## 3. Choix du transport (décision D-5, précisée)

| Usage | Transport | Pourquoi |
|---|---|---|
| Collaboration, présence, propagation des modifications (tous les écrans Workforce ouverts) | **WebSocket via Laravel Reverb** (protocole Pusher, client Echo) | Bidirectionnel, présence native, un processus asynchrone qui tient des milliers de connexions **hors de PHP-FPM**. Démon géré comme les workers de file existants (unité systemd par environnement), proxy WebSocket devant le serveur web, redémarrage à chaque déploiement ([doc Reverb](https://laravel.com/docs/reverb)). |
| Écrans Platform à faible trafic ; réseaux d'entreprise qui bloquent le WebSocket | **SSE existant** (repli) | Déjà en place ; limité par FPM, acceptable en repli et à faible volume |
| Dernier recours (proxy hostile, SSE impossible) | **Polling explicite** (15 à 30 s) avec `?since=seq` | L'interface affiche alors « Actualisé il y a … », jamais « En direct » |

**Prérequis d'exploitation**, à vérifier avant le lot F1 :

- le serveur web du VPS (géré par ISPConfig) accepte un proxy WebSocket (`Upgrade`) vers un port local ;
- une unité systemd `leezr-reverb-{env}` est créée sur le modèle de `leezr-queue-default-web3` ;
- les limites de fichiers ouverts sont dimensionnées ;
- Redis est disponible pour la mise à l'échelle horizontale de Reverb (facultatif au départ).

**Décision liée D-12 (consolidée le 2026-11-23)** : le temps réel **n'est pas activé sur DEV** tant que les prérequis d'infrastructure ci-dessus ne sont pas vérifiés et validés (aujourd'hui `REALTIME_DRIVER=null`). Toute opération sensible est **revalidée côté serveur** (droits, version, règles), quel que soit l'état de la connexion.

## 4. Contrat « vivant » déclaré par chaque module

Chaque module Workforce **déclare** son comportement vivant dans son manifeste, comme il déclare aujourd'hui ses permissions et ses menus. Un test d'invariant échoue si une ressource éditable de plusieurs endroits n'a pas de contrat, sur le modèle de `PageLayoutMetaTest`.

```php
live: [
  'resources' => [
    'shift' => [
      'versioned' => true,                    // lock_version
      'conflict' => 'row',                    // row | fields | append_only | state_machine
      'independent' => ['other_shift', 'other_employee'], // ne se bloquent jamais
      'channel' => 'planning.{site}.{isoWeek}',
      'presence' => true,                     // « Nadia consulte cette semaine »
      'offline' => 'read_only',               // read_only | queue_with_version | blocked
      'history' => 'planning_operations',     // journal existant réutilisé
    ],
  ],
  'events' => [
    'shift.published' => [
      'audience' => ShiftAudience::class,     // qui a le droit de savoir
      'projections' => ['cockpit.planning', 'employee.my_schedule'],
      'notify' => 'planning.published',       // sujet de notification (préférences existantes)
      'webhook' => true,
      'sensitive' => false,
    ],
  ],
]
```

| Rubrique exigée | Contenu |
|---|---|
| Événements métier | Nom, schéma de la charge utile (sans données personnelles), version du schéma |
| Ressources collaboratives | Agrégat, granularité de version, règle de conflit, opérations indépendantes |
| Utilisateurs abonnés | Classe `Audience` qui calcule les destinataires à partir des **droits réels** (périmètre RH, `employeeScopeFor`, rôle, soi-même) |
| Droits de visibilité | Canal par ressource (autorisé à l'abonnement) ou canal personnel (audience calculée côté serveur) |
| Rafraîchissement | Projection ou ressource à relire ; invalidation ciblée |
| Déconnexion | `read_only`, `queue_with_version` ou `blocked` (une publication ou une validation n'est jamais faite hors ligne) |
| Reprise | Relecture par séquence et par version |
| Historique | Journal réutilisé (`PlanningOperation`, `CompanyAuditLog`, grand livre des congés…) |

## 5. Garanties techniques

| Sujet | Règle |
|---|---|
| Versionnement des agrégats | `lock_version` entier, incrémenté dans la transaction ; exposé comme `version` (SPA) et `ETag` (API) |
| Comparaison optimiste | `expected_version` comparé **après** le verrou de ligne ; si l'écart est constaté, 409 avec la version courante, la différence (`DiffEngine`), l'auteur et l'heure |
| Transactions atomiques | Agrégat + outbox + historique dans la même transaction ; jamais d'effet externe dans la transaction |
| Après commit | Le bus ne lit que l'outbox validée ; un événement n'existe pas si la transaction a échoué |
| Outbox fiable | Table `domain_events` : `id` (ULID), `company_id`, `seq` (monotone **par Company**), `type`, `resource`, `version`, `origin` (`user:…`, `connection:…`, `ai:…`, `system`), `occurred_at`, `payload_minimal` ; livraison « au moins une fois » |
| Canaux privés | `private-company.{c}.planning.{site}.{week}`, `private-company.{c}.employee.{id}`, `private-user.{u}` ; **autorisation à chaque abonnement**, avec les politiques existantes |
| Présence | Canaux `presence-…` : nom et vue ouverte seulement ; le « champ en cours d'édition » ne transmet jamais la valeur saisie |
| Reconnexion automatique | Backoff 1, 2, 4, 8 s, puis 30 s maximum, avec gigue ; reprise immédiate au retour du réseau ou de l'onglet |
| Réconciliation | Le client envoie sa dernière `seq`. Le serveur rejoue la fenêtre conservée (24 h ou 10 000 événements par Company) ; au-delà, il répond `resync_required` et le client relit ses vues. |
| Événements manqués | Un trou de séquence déclenche immédiatement une relecture ciblée |
| Ordonnancement | Ordre total par Company (`seq`) ; ordre par ressource garanti par `version` (un événement de version inférieure est ignoré) |
| Déduplication | Par `event_id`, côté client et chez chaque consommateur serveur |
| Indicateur de connexion | Quatre états (§6) ; « En direct » seulement si le transport est ouvert, le dernier battement date de moins de 30 s et aucun trou n'est en attente |
| Mode données périmées | Bandeau « Données possiblement périmées — dernière mise à jour à 10:42 ». Les **actions irréversibles** (publier, valider, envoyer la paie) sont **désactivées** ; les brouillons restent possibles, avec contrôle de version au retour. |
| Journal d'audit | Chaque écriture porte `origin` ; les résolutions de conflit sont journalisées (`CompanyAuditLog`) |

## 6. Indicateur honnête

| État | Condition | Affichage |
|---|---|---|
| **En direct** | WebSocket ouvert, battement de moins de 30 s, séquence continue | Point vert « En direct » |
| **Reconnexion** | Reconnexion ou relecture en cours | Point animé « Reconnexion… » |
| **Mode dégradé** | Polling ou SSE de repli | « Actualisé il y a 12 s » (pas de point vert) |
| **Hors ligne / périmé** | Pas de réseau, ou échec de relecture | Bandeau orange ; actions irréversibles bloquées |

> L'interface n'affiche **jamais** « En direct » sur la seule base d'une connexion ouverte. Un WebSocket connecté avec un trou de séquence non résolu reste en état **Synchronisation**.

## 7. Matrice des conflits par ressource

| Ressource | Granularité | Changements indépendants (jamais bloqués) | Règle de conflit | Résolution | Sensibilité |
|---|---|---|---|---|---|
| Shift | Ligne (`lock_version`) | Autres shifts, autres salariés, autres jours | Même shift modifié depuis la version lue → 409 | Écran « sa version / la mienne / annuler » ; un déplacement vers une case occupée entre-temps → proposition | Faible |
| Semaine publiée | Instantané des shifts inclus | Brouillons d'autres semaines ou sites | Publication refusée si un shift inclus a changé depuis l'aperçu → nouvel aperçu | Aperçu rafraîchi, puis confirmation | Faible |
| Échange de shift | Machine à états (`proposed → accepted → approved`) | Autres demandes | Transition interdite si un shift source a changé ou si le contrôle légal échoue après coup | Demande « à revoir », avec motif | Faible |
| Demande de congé | Machine à états + grand livre | Autres demandes | Double validation : la seconde reçoit 409 « déjà validée par X » ; une annulation concurrente gagne si elle précède | Message explicite, aucune double écriture au grand livre | Motif médical sensible |
| Pointage | **Ajout seul** (append-only) | Tous les autres pointages | Doublon (même salarié, même minute, même canal) dédupliqué par clé d'idempotence ; une correction est une nouvelle écriture | Correction tracée, validation manager | Géolocalisation sensible |
| Feuille de temps | Ligne + état | Autres périodes | Validation pendant une correction → 409 | Relecture, puis validation | Faible |
| Fiche collaborateur | **Par champ** (version de ligne + empreinte par champ) | Champs différents **sans invariant commun** → fusion automatique ; poste, service, responsable, statut, données contractuelles : **jamais fusionnés**, toujours par action dédiée ([19](19-employee-single-source-of-truth.md) §5) | Même champ modifié des deux côtés → conflit sur ce champ seulement | Formulaire : champs changés surlignés, choix champ par champ ; le formulaire en cours n'est jamais écrasé | Champs sensibles masqués dans la différence selon les droits |
| Contrat | Ligne + état (brouillon, à signer, signé) | Autres contrats | Modifier un contrat envoyé en signature → refus ; un contrat signé est immuable (avenant) | Créer un avenant | Rémunération sensible |
| Avenant | Ligne + état + `before` figé | Avenants sur d'autres champs | Deux avenants sur le même champ et des dates d'effet qui se recouvrent → 409 ; `before` différent de la situation à la date → 409 « régénérer » ([20](20-contracts-amendments.md) §5) | Régénérer l'avenant | Rémunération sensible |
| Politique de suivi du temps | Affectation datée | Autres niveaux | Deux exceptions sur la même période → 409 | Choix explicite | Géolocalisation sensible |
| Dossier documentaire | Ajout seul, en versions | Autres pièces | Nouvelle version, jamais un écrasement | — | Selon `DocumentConfidentiality` |
| Note de frais | Machine à états | Autres notes | Validation après modification → 409 | Relecture | Faible |
| Période de pré-paie | Ligne + **gel** | Autres périodes | Après gel, toute modification devient une régularisation | Régularisation proposée | Contractuelle |
| Paramètres RH partagés | Document entier | — | 409 | Comparaison | Faible |
| Donnée reçue d'un système externe | Empreinte de la dernière synchronisation | Champs dont l'externe n'est pas maître (ignorés) | Modifié des deux côtés depuis la synchronisation → conflit, jamais d'écrasement | File des conflits de la connexion | Selon le champ |

## 8. Matrice événements → modules → utilisateurs → effets

Destinataires (audience) toujours calculés à partir des droits réels. RT = mise à jour temps réel. N = notification (canaux selon les préférences).

| Événement | Module émetteur | Audience temps réel | Projections mises à jour | Notification | Webhook / connecteur |
|---|---|---|---|---|---|
| `shift.draft_changed` | Planning | Managers du site et de la semaine (canal planning) | Grille | — | — |
| `shift.published` / `shift.changed_after_publish` | Planning | Salarié concerné (canal personnel) + managers du périmètre | Mon planning, cockpit « Planning » | N salarié (regroupée) | Oui |
| `shift.swap_requested` | Planning | Collègue sollicité ; manager si validation requise | Centre de demandes | N collègue, puis manager | — |
| `shift.swap_approved` | Planning | Deux salariés + managers | Grille, Mon planning, demandes | N aux deux | Oui |
| `time.clocked_in` / `time.clocked_out` | Temps | Salarié (son espace) ; managers de son périmètre ; RH « voir tout » | Présence en direct, écarts au planning, cockpit « Temps » | N manager si retard au-delà du seuil (règle) | Oui (agrégé) |
| `time.anomaly_detected` | Temps | Managers du périmètre | Cockpit « Alertes » | N selon la règle | — |
| `leave.requested` | Congés | Manager validateur | Centre de demandes, planning (indisponibilité « en attente ») | N manager, avec **escalade** après le délai | — |
| `leave.approved` / `leave.rejected` | Congés | Salarié ; managers du périmètre ; RH | Planning (indisponibilité ferme), soldes, demandes, pré-paie | N salarié | Oui → connecteurs congés et paie |
| `contract.sent_for_signature` / `contract.signed` | Contrats + Signature | Salarié ; RH | Dossier (complétude), intégration, cockpit « Signatures » | N RH à la signature | Oui |
| `document.received` / `document.validated` | Documents | Salarié ; RH | Dossier (complétude), demandes | N salarié à la validation | Selon le type |
| `expense.submitted` / `expense.approved` | Notes de frais | Manager / salarié | Demandes, dossier, pré-paie | N | Oui |
| `payroll_period.frozen` / `payroll_period.sent` / `payroll_period.acknowledged` | Pré-paie | RH paie | Cockpit « Paie » | N RH | **Oui → prestataire** |
| `payslip.published` | Documents (via connecteur ou dépôt) | Salarié concerné ; RH paie | Portail du salarié, cockpit « Paie » (n remis) | N salarié | — |
| `communication.delivered` / `communication.opened` | Communications | Expéditeur RH | Dossier (preuve) | — | — |
| `integration.sync.finished` / `failed` / `conflict.opened` | Intégrations | Administrateurs des intégrations | Cockpit « Intégrations », supervision | N administrateur en cas d'échec | — |
| `ai.proposal.ready` | IA | **Le demandeur seulement** | Panneau IA | N au demandeur si la tâche était longue | — |

## 9. Critères de performance mesurables (cibles, à confirmer sur DEV)

| Mesure | Cible | Méthode |
|---|---|---|
| Propagation commit → affichage chez un 2ᵉ utilisateur | p95 < 1 s, p99 < 2 s (WebSocket) ; < intervalle de polling en mode dégradé | Horodatage du commit dans l'événement ; mesure dans le navigateur B |
| Reconnexion après coupure réseau | < 5 s après le retour du réseau | `context.setOffline(true/false)` en E2E |
| Réconciliation après 5 min hors ligne | Vue exacte en < 3 s, sans action de l'utilisateur | Comparaison de la vue avec l'API après la reprise |
| Perte d'événements | 0 donnée incorrecte affichée sur 10 000 événements avec 5 % de messages volontairement perdus | Injection de pertes ; la relecture doit tout corriger |
| Doublons | 0 effet dupliqué (notification, webhook) sur rejeu complet de l'outbox | Rejeu forcé |
| Charge | DEV : 300 connexions simultanées, 50 écritures par seconde, aucun worker FPM bloqué ; PROD (cible) : 2 000 connexions par processus Reverb | Banc de charge sur clone |
| Conflits | 0 écriture perdue sur 1 000 écritures concurrentes (MySQL, pas SQLite) | Test parallèle |
| Isolation | 0 événement reçu hors droits (autre Company, hors périmètre) | Abonnements refusés + audit de la charge utile |

## 10. Preuve E2E exigée : deux navigateurs, deux utilisateurs

Elle tourne sur le clone marqué, avec Reverb lancé par le script de recette.

1. **Navigateur A** (manager Nadia) et **navigateur B** (manager Paul) : deux **instances Chrome distinctes**, pas deux onglets, deux comptes, même semaine ouverte.
2. Présence : A voit « Paul consulte cette semaine » en moins de 2 s, et réciproquement.
3. Modifications indépendantes : A déplace le shift de Karim lundi pendant que B modifie le shift de Léa mardi, **dans la même seconde**. Les deux réussissent, et chacun voit le changement de l'autre en moins de 2 s.
4. Conflit : A et B modifient le **même** shift. L'un réussit, l'autre reçoit l'écran de conflit avec la différence et l'auteur ; rien n'est perdu (vérification en base).
5. Coupure : B passe hors ligne, A publie. L'indicateur de B quitte « En direct » en moins de 35 s et le bouton Publier de B est désactivé. B revient : la vue est réconciliée en moins de 5 s.
6. Isolation : un 3ᵉ navigateur, celui d'un chauffeur d'une autre équipe, ne reçoit aucun événement de cette semaine (contrôle des trames reçues).
7. Pointage : un 3ᵉ utilisateur (salarié) pointe par l'API du canal web. A voit la présence passer de n à n + 1 en moins de 2 s, sans recharger.

Le rapport donne les temps mesurés (p50, p95) et les captures des deux navigateurs côte à côte.

## 11. Ce que ce socle remplace et ce qu'il réutilise

| Réutilisé | Remplacé ou complété |
|---|---|
| `EventEnvelope` (ajout de `seq`, `version`, `origin`) | Le polling implicite de chaque écran |
| `TopicRegistry` (devient le registre des événements métier, avec audience) | L'action `webhook` des automatisations (consommateur du bus) |
| `RealtimeClient` (devient `LiveClient` : WebSocket, puis SSE, puis polling ; séquence, dédoublonnage, indicateur) | Les rafraîchissements ad hoc |
| `PlanningOperation`, `CompanyAuditLog`, `DiffEngine`, `NotificationDispatcher`, `WorkflowDispatcher`, outbox du planning | — |
