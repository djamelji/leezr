# DM-1B — Bilan, et proposition DM-3 (interface Platform › Appareils)

**Date** : 2026-12-12 · **ADR** : ADR-967.3

## 1. Contrats livrés

### Heartbeat

`POST /api/device/heartbeat`, avec `Authorization: Bearer lzd_at_…`.

| Champ (tous facultatifs) | Contrainte |
|---|---|
| `app_version` | chaîne ≤ 40 |
| `os_version` | chaîne ≤ 60 |
| `screen` | `on`, `off` ou `unknown` |
| `battery` | entier 0–100 |
| `power` | `ac`, `usb`, `battery` ou `unknown` |
| `transport` | `websocket`, `sse`, `polling` ou `none` |
| `config_version` | entier ≥ 0 (dernière version appliquée) |
| `live_cursor` | chaîne ≤ 64 |

Réponse 200 : `{server_time, next_heartbeat_in: 30, config_version}`, avec `Cache-Control: no-store`.

Erreurs :

| Code | Cas |
|---|---|
| 401 `invalid_token` | jeton absent ou invalide, appareil suspendu ou révoqué |
| 403 | module coupé, ou capacité absente |
| 413 `payload_too_large` | corps de plus de 2 Ko |
| 422 `invalid_payload` | `fields` donne les champs en cause |
| 429 | limite de 120 requêtes par minute dépassée |

### Présence

| État | Âge du dernier heartbeat (horloge serveur) |
|---|---|
| online | moins de 90 s |
| unstable | de 90 s à moins de 5 min |
| offline | 5 min ou plus |
| unknown | jamais reçu, ou supervision non fiable |

Elle est exposée dans `GET /api/platform/devices` (`presence`, `telemetry`, `applied_config_version`).

### Cycle d'une session

```
10:00  1er heartbeat écrit            → session ouverte
10:15  rotation du jeton             → même session
10:30  dernier heartbeat
10:35  balayage (5 min de silence)   → session fermée « timeout », ended_at = 10:30
10:42  heartbeat                      → nouvelle session
       suspension / révocation / réappairage → fermeture « suspended » / « revoked » / « replaced »
```

### Rétention

| Donnée | Règle |
|---|---|
| Appairages expirés | 7 j |
| Familles de jetons vivantes | jamais purgées |
| Familles closes ou à expiration absolue | 30 j |
| Sessions closes | 180 j |
| Identités d'appareils | conservées |
| Audit | politique Platform |

`devices:prune [--dry-run]` affiche ses compteurs et les écrit au journal ; un verrou garantit un seul passage à la fois.

## 2. Tests

- `Adr9673DeviceSupervisionTest` : 13 tests.
  - Contrat du heartbeat et limite d'écriture.
  - Refus : anonyme, jeton invalide, appareil suspendu ou révoqué, charge utile invalide, trop volumineuse, ou déclarant une capacité.
  - Bornes exactes de la présence.
  - Rotation sans nouvelle session, fermeture par silence, reconnexion.
  - Fermeture à la suspension.
  - Alerte unique par épisode et résolution.
  - Aucune alerte pour un appareil révoqué ou jamais vu.
  - Alerte de masse.
  - Grâce après un trou de supervision.
  - Pause quand le module est coupé.
  - Purge : familles vivantes protégées, simulation (`--dry-run`), idempotence, verrou.
- Recette de concurrence : 7 scénarios prêts dans `tests/concurrency/device-race.sh`. **Non exécutés sur MySQL** : la base n'est pas disponible.

## 3. Risques résiduels

- Recette MySQL non exécutée : 7 scénarios en attente.
- La présence « inconnue pour supervision non fiable » n'est pas encore alimentée côté lecture. La grâce protège les alertes, mais l'API Platform affiche encore la présence brute après une panne du planificateur. À brancher en DM-3 sur l'état du balayage.
- La résolution automatique d'une alerte laisse `resolved_by` à null : c'est l'acteur système.
- Les 17 échecs d'environnement et Modern Web Guidance (Node 22) sont toujours en attente du propriétaire.

## 4. Proposition DM-3 — interface Platform › Appareils (non démarrée)

**Préalables obligatoires** :
- Node 22 disponible, et consultation de Modern Web Guidance : formulaires, dialogues, saisie de code, accessibilité, dates relatives.
- Vérification des presets dans `resources/ui/presets/` et `docs/ui/`. Tout manque est consigné dans `docs/bmad/06-ui-policy.md`, sans rien inventer.

1. **Navigation** : entrée « Appareils » dans le manifeste `platform.devices` (`navItems` et `routeNames`), avec `view_devices`. Pages sous `pages/platform/devices/` en `index.vue`, `[id].vue` et `pair.vue`, layout `platform` (BMAD-UI-001, pas de coexistence `foo.vue` + `foo/`).
2. **Liste** (`index.vue`) : VDataTableServer et TablePagination.
   - Colonnes : nom, application, mode d'authentification, statut, présence (pastille calculée), dernier contact, responsable.
   - Filtres : statut et présence.
   - La pagination serveur suppose d'étendre `GET /api/platform/devices`, aujourd'hui limité à 200 lignes : à faire dans ce lot.
3. **Appairer** (`pair.vue`) :
   - saisie du code `XXXX-XXXX` ;
   - fiche de la demande : informations déclarées (non fiables, signalées comme telles) et **mode d'authentification à confirmer explicitement** ;
   - nom, application, capacités (cases limitées à ce que l'opérateur détient) ;
   - dialogue de second facteur frais ;
   - refus possible.

   Le QR de l'appareil pointe vers cette page, sans aucun secret.
4. **Détail** (`[id].vue`) : identité, télémétrie (informative), historique des sessions, journal d'audit filtré sur l'appareil. Actions :
   - Suspendre : motif.
   - Révoquer : motif et second facteur, avec confirmation forte.
   - Transférer : opérateur et second facteur.
   - Réappairer : renvoie vers `pair.vue` avec `device_id`.
5. **i18n** fr et en ; aucune donnée sensible dans l'URL.
6. **Tests** :
   - invariants de pages (`PageLayoutMetaTest`, couverture des routes, `FrontendApiRoutesContract`) ;
   - parcours e2e sur la recette locale si l'environnement est disponible.
7. **Hors périmètre** : configuration à distance (DM-4), écran Live Cockpit (LC-x).
