# Workforce 6.0 · 07 — Moteur d'intégration universel et connecteur universel

## 1. Entités (proposition, aucune migration)

| Entité | Rôle | Champs clés |
|---|---|---|
| `integration_providers` | Catalogue Platform des fournisseurs | `key`, `name`, `markets`, `status` (`draft`/`published`/`deprecated`), `version`, `docs_url`, `verified_at` |
| `integration_connections` | Instance propre à une Company | `company_id`, `provider_key`, `label`, `status` (`draft`/`testing`/`active`/`paused`/`error`/`revoked`), `created_by`, `last_success_at` |
| `integration_credentials` | Secrets d'une connexion | Chiffrés (`encrypted` + clé dédiée), `rotated_at`, `expires_at` ; jamais renvoyés au client |
| `integration_flows` | Capacités activées sur une connexion | `capability` (`payroll_variables.push`), `direction`, `master`, `schedule` (`manual`, `cron`, `event`), `enabled`, `mapping_id` |
| `integration_mappings` | Mapping déclaratif des champs | Règles JSON validées par schéma, versionnées |
| `external_ids` | Registre ressource Leezr ↔ identifiant externe | `company_id`, `connection_id`, `resource_type`, `resource_id`, `external_id`, `external_version`, `last_synced_hash`, unicité sur `(connection, resource_type, external_id)` |
| `sync_runs` | Une exécution | `flow_id`, `trigger`, `status`, `counts` (créé, mis à jour, ignoré, en conflit, en erreur), `started_at`, `finished_at`, `cursor_before`, `cursor_after` |
| `sync_items` | Le résultat par enregistrement | `run_id`, `resource_ref`, `action`, `status`, `error_code`, `message` (sans donnée sensible) |
| `sync_conflicts` | Conflits à résoudre | `leezr_version`, `external_version`, `diff`, `status` (`open`/`resolved`/`dismissed`), `resolved_by` |
| `webhook_subscriptions` | Webhooks sortants | `company_id`, `url` (validée, §4), `events[]`, `secret` (chiffré), `status`, `failure_count` |
| `webhook_deliveries` | Envois | `event_id`, `attempt`, `status_code`, `next_retry_at`, `dead_lettered_at` |
| `inbound_events` | Webhooks entrants | `connection_id`, `provider_event_id` (unique), `signature_ok`, `received_at`, `processed_at` ; même motif que `Billing/WebhookEvent` |
| `api_clients`, `api_tokens`, `api_request_logs`, `idempotency_keys` | API publique | Voir [06](06-public-api.md) |

## 2. Cycle d'une synchronisation

```mermaid
flowchart LR
  T["Déclencheur<br/>manuel · planifié · événement"] --> P["Plan<br/>adaptateur.preview()"]
  P --> V{"Première fois<br/>ou volume anormal ?"}
  V -- oui --> H["Aperçu humain<br/>créations · modifications · conflits"]
  H -- confirme --> X
  V -- non --> X["Exécution par lots<br/>job en file · idempotent"]
  X --> C{"Pour chaque enregistrement :<br/>version Leezr modifiée depuis<br/>la dernière synchronisation ET<br/>version externe modifiée ?"}
  C -- non --> W["Écriture via le cas d'usage<br/>(ou envoi au prestataire)"]
  C -- oui --> K["Conflit ouvert<br/>rien n'est écrasé"]
  W --> R["external_ids : version, empreinte<br/>sync_items : résultat"]
  K --> R
  R --> S["sync_runs terminé<br/>événement integration.sync.finished"]
  S --> N["Cockpit · notification si échecs"]
```

### Règles

1. **Système maître par flux, et par champ si nécessaire** : il est déclaré dans `capabilities`, et la Company peut le restreindre mais jamais l'élargir.
   - L'écriture entrante sur une donnée dont Leezr est maître est **refusée** et journalisée.
2. **Conflit** : il est ouvert dès que les deux côtés ont changé depuis la dernière empreinte connue (`last_synced_hash`).
   - Aucune règle « le dernier gagne » par défaut.
   - La résolution est manuelle, ou suit une politique explicite par flux, et cette politique est journalisée.
3. **Garde-fous de volume** : une exécution est suspendue et demande une confirmation si elle dépasse 20 % de modifications ou 1 % de désactivations (seuils réglables).
   - C'est le cas typique d'un mapping cassé qui « vide » une liste.
4. **Suppression** :
   - jamais propagée automatiquement ;
   - une disparition côté externe devient une **proposition** de sortie, à valider ;
   - aucun effacement.
5. **Anti-boucle** : chaque écriture issue d'une synchronisation porte `origin=connection:{id}`. Les événements produits par cette écriture **ne repartent pas** vers la même connexion.
6. **Idempotence** :
   - chaque lot porte une clé déterministe (connexion, flux, période ou curseur) ;
   - rejouer un lot ne crée rien de plus ;
   - les entrants sont dédupliqués par `provider_event_id`.
7. **Reprise** :
   - les curseurs ne sont avancés qu'après le succès d'un lot ;
   - une exécution interrompue reprend au dernier curseur validé ;
   - backoff exponentiel (1, 5, 15, 60 min, puis 6 h), puis file des rejets et alerte.
8. **Isolation** :
   - les jobs passent par l'hygiène de queue existante (`CompanyContext`, mode strict, P0-D) ;
   - une connexion ne lit que sa Company.

## 3. Événements métier et webhooks sortants

1. **Publication des événements** : les modules publient des **événements de domaine** après le commit (`employee.created`, `employee.updated`, `shift.published`, `leave.approved`, `timesheet.approved`, `payroll_period.ready`, `contract.signed`, `document.published`, `integration.sync.failed`).
   - Ils sont enregistrés dans `WorkflowTriggerRegistry`, qui reste le registre unique : les automatisations et les webhooks consomment la même source.
2. **Livraison** : un *outbox* transactionnel garantit l'envoi « au moins une fois ».
3. **Contenu du webhook** : `{id, type, occurred_at, company: "cmp_…", data: {id, version}}`. On envoie une **notification légère**, sans données personnelles. Le destinataire relit la ressource par l'API avec ses propres scopes.
4. **Signature** : `Leezr-Signature: t=…,v1=HMAC_SHA256(secret, t.body)`, avec une tolérance de 5 min et une rotation du secret à double signature.
5. **L'action `webhook` des automatisations actuelles** sera **réécrite** pour passer par ce service : signature, protection SSRF, journal, reprises. Aucun deuxième émetteur.

```mermaid
sequenceDiagram
  participant M as Module (congés)
  participant DB as Transaction
  participant O as Outbox
  participant D as Livreur (job)
  participant X as Système client
  M->>DB: approuver le congé (v5)
  DB->>O: insert event leave.approved (même transaction)
  DB-->>M: commit
  D->>O: lire les événements en attente
  D->>X: POST signé {type: leave.approved, data: {id, version: 5}}
  alt 2xx
    X-->>D: 200
    D->>O: livré
  else erreur ou délai dépassé
    D->>O: nouvel essai (backoff), puis file des rejets et alerte Company
  end
  X->>X: GET /api/v1/absences/{id} (avec ses scopes)
```

## 4. Protection des destinations (SSRF) et des secrets

Une URL saisie par une Company passe **cinq** contrôles, au moment de l'enregistrement **et** au moment de l'envoi :

1. HTTPS obligatoire. HTTP n'est accepté qu'en bac à sable.
2. Résolution DNS par le serveur ; refus des adresses privées, de boucle locale, link-local (dont `169.254.169.254`), CGNAT, multicast et IPv6 équivalentes.
3. Connexion **à l'adresse résolue** : on fixe l'IP, ce qui empêche le *DNS rebinding*.
4. Pas de redirection suivie, délai court (10 s), taille de réponse plafonnée, ports autorisés 443 et 8443.
5. Liste de refus Platform (domaines internes, IP du VPS) et liste d'autorisation propre à la Company, en option.

Les secrets suivent quatre règles :

- chiffrés au repos avec une clé dédiée, distincte de `APP_KEY` si possible ;
- jamais journalisés, jamais renvoyés ;
- masqués dans l'interface (`••••4f2a`) ;
- rotation guidée.

## 5. Connecteur universel (module `integrations.universal`)

Il s'adresse aux Companies qui n'ont pas de module dédié. Il n'exécute **aucun code arbitraire** : seulement des transformations déclaratives et sûres.

| Mode | Sens | Détails |
|---|---|---|
| **Import CSV ou XLSX** | Entrant | Aperçu, mapping assisté (IA en option), simulation (« 12 créations, 3 mises à jour, 2 doublons »), confirmation. C'est la généralisation de l'import collaborateurs existant. |
| **Export CSV** | Sortant | Modèles d'export (colonnes, format de date, séparateur) ; repose sur `TimeExportService` et l'export collaborateurs |
| **SFTP** | Les deux | Dépôt planifié d'un export ; relève d'un dossier de retour. Clé SSH par connexion, empreinte d'hôte épinglée, destination soumise aux contrôles du §4. |
| **Webhooks entrants** | Entrant | URL unique par connexion, secret HMAC, schéma d'événement validé, puis passage par le mapping et les cas d'usage |
| **Webhooks sortants** | Sortant | §3 |
| **API REST externe (lecture planifiée)** | Entrant | `GET` uniquement en v1, authentification par clé ou OAuth client, pagination déclarée, réponse JSON mappée |
| **API REST externe (écriture)** | Sortant | v2 seulement, après retour d'expérience (risque d'écriture chez le client) |

**Transformations autorisées** (liste fermée) :

- renommer ;
- convertir un format de date ou de nombre ;
- table de correspondance de valeurs (`CDI → permanent`) ;
- concaténer ou découper ;
- valeur par défaut ;
- majuscules ou minuscules ;
- supprimer les espaces ;
- condition simple « si vide ».

**Pas d'expression libre** ni de modèle exécutable.

**Doublons** : la recherche se fait dans cet ordre :

1. par `external_id` ;
2. par matricule ;
3. par e-mail professionnel ;
4. par nom + date de naissance (proposition seulement).

Un doublon probable n'est jamais fusionné automatiquement.

## 5 bis. Les intégrations participent à la vie temps réel (révision du 2026-11-23)

Un connecteur n'est pas un tuyau isolé : **toute écriture issue d'une intégration passe par le même cas d'usage et produit les mêmes événements** qu'une action dans l'interface.

```mermaid
flowchart LR
  X["Logiciel de paie dépose un bulletin"] --> V["Connecteur : signature, anti-rejeu, autorité"]
  V --> UC["Cas d'usage Documents<br/>antivirus · rapprochement M5.2"]
  UC --> OUT[("Outbox<br/>origin=connection:12")]
  OUT --> BUS["Bus"]
  BUS --> P["Portail du salarié actualisé"]
  BUS --> N["Notification au salarié"]
  BUS --> C["Cockpit RH : Paie n remis"]
  BUS -. "pas de retour vers connection:12" .-> X
```

1. **Autorité vérifiée** à chaque écriture entrante : une donnée dont Leezr est maître est refusée et journalisée.
2. **Conflit** traité selon la matrice de [04](04-collaboration-realtime.md) §7 : jamais d'écrasement, une file de conflits par connexion.
3. **Origine traçable** dans l'interface : « Déposé par Silae le 25/10 à 18:04 ».
4. **Anti-boucle** : un événement né de `origin=connection:12` n'est jamais renvoyé à la connexion 12.
5. **Aucun privilège de Company.** Le prestataire agit sous une identité limitée à ses scopes et à ses périodes. Il ne reçoit jamais les droits complets de la Company.

Scénarios détaillés : [17](17-live-scenarios.md) §8 et §9.

## 6. Supervision

| Vue | Company | Platform |
|---|---|---|
| Dernières synchronisations | Oui, avec le détail par enregistrement | Oui, **compteurs seulement**, sans donnée RH |
| Échecs, avec cause en clair et action proposée | Oui | Oui, agrégés par fournisseur et par version |
| Conflits | Oui, à résoudre | Nombre seulement |
| Rejets | Rejouer, après correction | Rejouer seulement sur demande du support, avec journal |
| Arrêt d'urgence | « Mettre en pause » et « Révoquer » par connexion ; « Tout arrêter » | Suspension d'un fournisseur pour toutes les Companies (incident) |

## 7. Identité d'entreprise : SSO et SCIM (ajout du 2026-11-23)

La référence annonce ces deux capacités. Elles s'appuient sur l'infrastructure d'intégration.

| Capacité | Rôle | Garde-fous |
|---|---|---|
| **SSO** (SAML 2.0 ou OpenID Connect) | Connexion des salariés avec le compte de l'entreprise | Configuration par Company ; domaine vérifié ; secours par mot de passe pour le propriétaire ; 2FA existante conservée pour Platform |
| **SCIM 2.0** | Création, mise à jour et désactivation automatiques des comptes depuis l'annuaire de l'entreprise | Un **compte de service** SCIM ; **désactivation, jamais suppression** ; aucun rôle administrateur attribuable par SCIM ; chaque changement produit `members.changed` (événement existant) et apparaît en direct |

Leur place dans la feuille de route : F5 (ouverture), après l'API v1.
