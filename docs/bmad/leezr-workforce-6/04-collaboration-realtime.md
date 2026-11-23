# Workforce 6.0 · 04 — Socle collaboratif et temps réel

## 1. Constat

- **Aucun verrouillage optimiste.** Quand deux managers modifient le même shift, la dernière écriture gagne en silence.
- **Des protections existent, mais seulement ponctuellement** :
  - verrous pessimistes (`lockForUpdate`) sur la signature, le parrainage et l'organisation ;
  - contraintes d'unicité et course parallèle testées sur la validation des feuilles de temps (ADR-699) ;
  - annuler et rétablir du planning (`PlanningOperation`, ADR-722).
- **Le temps réel passe par SSE**, avec une abstraction propre (`EventEnvelope`, `TopicRegistry`, transports Redis et polling). Sous PHP-FPM, chaque flux SSE **occupe un worker** (ADR-827), et DEV est plafonné à un seul flux. Il n'y a ni WebSocket ni présence (« qui regarde ou édite »).

## 2. Socle transversal proposé : « Versioned Resource »

### 2.1 Principe

Chaque agrégat collaboratif porte une colonne `lock_version` (entier), incrémentée à chaque écriture **dans la même transaction**.

1. Le client envoie la version lue (`If-Match: "v12"` pour l'API externe, `expected_version` pour la SPA).
2. Le serveur compare **après** avoir posé le verrou de ligne, dans la transaction.
3. Si la version diffère, il renvoie **409 Conflict** avec l'état actuel et la différence calculée par `DiffEngine` (existant).
4. Aucune écriture partielle : la transaction est atomique.
5. Les événements sont publiés **après le commit** (`DB::afterCommit`), jamais sur une transaction annulée.

```mermaid
sequenceDiagram
  participant A as Manager A
  participant B as Manager B
  participant S as Serveur Leezr
  participant RT as Temps réel
  A->>S: GET shift 41 (v12)
  B->>S: GET shift 41 (v12)
  A->>S: PATCH shift 41, expected v12 (09:00→10:00)
  S->>S: transaction : verrou ligne, v12 = v12, écrit, v13
  S-->>A: 200 (v13)
  S-)RT: after commit : planning.shift.updated (v13)
  RT-)B: actualisation de la cellule (B voit 10:00)
  B->>S: PATCH shift 41, expected v12 (09:00→08:00)
  S->>S: v12 ≠ v13, aucune écriture
  S-->>B: 409 {current: v13, diff: start_at 09:00→10:00 par A à 10:42}
  B->>B: écran de résolution : garder la sienne, garder la mienne, fusionner
  B->>S: PATCH shift 41, expected v13 (choix explicite)
  S-->>B: 200 (v14) + audit « conflit résolu par B »
```

### 2.2 Agrégats concernés (par ordre de priorité)

| Agrégat | Table | Risque d'écrasement | Granularité |
|---|---|---|---|
| Shift | `workforce_shifts` | Très élevé (glisser-déposer simultané) | Ligne |
| Semaine de planning publiée | (dérivée) | Élevé : publication pendant qu'un collègue modifie | Version de la semaine = somme des versions, publication en 409 si elle a changé |
| Demande de congé | `leave_requests` | Moyen : double validation, annulation concurrente | Ligne + transitions d'état gardées |
| Période de feuille de temps | `timesheet_periods` | Moyen (déjà couvert par l'unicité) | Ligne |
| Contrat | `employment_contracts` | Moyen | Ligne |
| Fiche collaborateur | `workforce_employees` + valeurs de champs | Moyen | Ligne, puis par champ si nécessaire (D-6) |
| Variables de paie | `payroll_lines` | Élevé avant l'envoi | Ligne ; **gel** de la période après l'envoi |
| Paramètres RH partagés | réglages de module | Faible | Document entier |

### 2.3 Composants (proposition, rien n'est créé)

| Composant | Rôle | Réutilise |
|---|---|---|
| Trait `HasLockVersion` | Incrémente, compare, lève `StaleResourceException` | Eloquent, transactions |
| Middleware `ExpectsVersion` | Lit `If-Match` ou `expected_version` et rend un 409 normalisé | Réponses JSON existantes |
| `ConflictPayload` | `{resource, current_version, current, diff, changed_by, changed_at}` | `DiffEngine`, `AuditLogger` |
| Écran de résolution | Comparaison côte à côte, trois choix | Preset Vuexy de dialogue + `VTable` |
| Événement de domaine `*.updated` | Publié après le commit | `PublishesRealtimeEvents`, `TopicRegistry` |
| Historique | Qui, quoi, quand, version | `CompanyAuditLog` et `PlanningOperation` (pas de 3ᵉ journal) |

## 3. Transport temps réel : décision D-5

| Option | Avantages | Limites | Recommandation |
|---|---|---|---|
| **SSE actuel** (FPM) | Déjà en production, abstraction propre | Un worker FPM par flux ; pas de présence ; ne monte pas en charge avec des dizaines de managers | Garder comme **repli** |
| **Laravel Reverb** (WebSocket) | Présence (« Nadia édite la semaine 48 »), canaux privés autorisés par la Company, client Echo standard | Processus démon permanent (Supervisor ou systemd), proxy WebSocket Nginx, limites de fichiers ouverts, redémarrage à chaque déploiement ([doc Laravel](https://laravel.com/docs/reverb)) | **Recommandé**. Le VPS fait déjà tourner des workers systemd par environnement ; à ajouter derrière le même `RealtimePublisher`. |
| Service hébergé (Pusher, Ably) | Aucun démon à opérer | Coût par connexion, sous-traitant de données, sortie hors de l'UE à vérifier | Non recommandé (données RH) |
| Polling | Fonctionne partout | Latence, charge | Repli automatique si la connexion temps réel tombe |

**Proposition** : un **deuxième adaptateur** `ReverbRealtimePublisher` à côté de `SseRealtimePublisher`, derrière le même contrat, activé par environnement :

- DEV en premier, PROD seulement après une recette de charge ;
- aucun changement des producteurs d'événements.

## 4. Isolation et droits sur les canaux

- **Nommage** : `private-company.{companyId}.planning.{isoWeek}`, `private-company.{companyId}.employee.{employeeId}`.
- **Autorisation du canal** :
  - elle **revérifie le droit à chaque abonnement**, en réutilisant les politiques existantes ;
  - un responsable n'entend que les semaines de son périmètre, via `WorkforceAccess::employeeScopeFor`.
- **Pas de donnée sensible dans l'événement.** Le message dit seulement « ce shift a changé (v13) ». Le client relit la ressource par l'API, qui applique les droits. Une fuite par diffusion devient ainsi impossible.
- **Présence** : seulement le nom et la ressource ouverte, jamais le contenu en cours de saisie.

## 5. Reconnexion et réconciliation

1. Chaque événement porte `version` et `sequence`, déjà prévus dans `EventEnvelope`.
2. À la reconnexion, le client envoie sa dernière séquence.
   - Le serveur rejoue les événements manquants s'ils sont encore dans la fenêtre courte.
   - Sinon, il répond « rechargez la vue », et le client relit la semaine.
3. Une écriture faite hors ligne n'est **jamais** appliquée automatiquement : elle passe par le contrôle de version et peut donc finir en 409.

## 6. Notifications aux personnes concernées

Elles passent par `NotificationDispatcher`, déjà existant, et par les préférences par sujet :

- **Publication d'une semaine** : un message par salarié touché, regroupé (motif *outbox* de `PlanningNotificationOutbox`) ;
- **Conflit résolu** : notification à l'auteur de la version écrasée ;
- **Modification d'un shift publié** : notification du salarié, avec la nouvelle heure.

## 7. Tests d'acceptation du socle

- Deux écritures concurrentes : une seule réussit, l'autre reçoit 409 avec la différence. Aucune perte, prouvée par un test parallèle sur MySQL, et non sur SQLite (piège ADR-773).
- Un événement n'est jamais publié pour une transaction annulée.
- Un utilisateur hors périmètre ne reçoit aucun événement d'une autre Company ni d'un salarié hors de son périmètre (test d'abonnement refusé).
- Après une coupure de 5 minutes, la vue est réconciliée sans action de l'utilisateur.
- Charge DEV : 30 managers connectés et 200 modifications par minute, sans worker FPM bloqué.
