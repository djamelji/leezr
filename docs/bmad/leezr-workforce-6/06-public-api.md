# Workforce 6.0 · 06 — API publique Leezr

## 1. Emplacement et séparation

| Préfixe actuel | Usage | Authentification |
|---|---|---|
| `/api/*` (`routes/company.php`) | SPA Company | Cookie Sanctum + `X-Company-Id` + `company.context` |
| `/api/platform/*` | SPA Platform | Garde `platform` |
| `/api/public/*` | Inscription, signature publique, intégration | Jetons à usage unique, limites de débit |
| **`/api/v1/*`** (libre, aucune route `v1` dans le dépôt) | **API externe versionnée** | **Identité machine uniquement** |

Je propose un fichier de routes distinct, `routes/integration_v1.php`, monté dans `bootstrap/app.php` avec sa propre pile : `integration.auth`, `integration.scope`, `integration.rate`, `integration.idempotency` et `integration.audit`.

- **Pas de cookie, pas de session, pas de `X-Company-Id`** : la Company est **déduite de l'identité**, côté serveur.
- **L'en-tête `X-Company-Id` est refusé (400)** s'il est présent et contradictoire. Cela évite toute confusion avec l'API de la SPA.

## 2. Identités machine (décision D-2)

| Mode | Pour qui | Mécanisme proposé | Phase |
|---|---|---|---|
| **Compte de service + clé API à scopes** | DSI d'une Company, cabinet comptable, scripts internes | Modèle `ApiClient` (pas un `User`) + jetons Sanctum *tokenable* hachés, avec scopes (`abilities`), expiration et IP autorisées en option | Lot 5 (MVP) |
| **OAuth 2.0 client credentials** | Prestataire connecté à une Company (machine à machine) | Serveur OAuth (Laravel Passport) ; client lié à **une** Company | Lot 5 bis |
| **OAuth 2.0 authorization code + PKCE** | Application partenaire publiée, installée par plusieurs Companies (marketplace) | Écran de consentement Company : liste des scopes, données sensibles signalées, révocation | Lot 13 |

Règles communes :

- Une identité machine **n'est jamais** super-admin, ne traverse jamais deux Companies et ne porte aucun droit Platform.
- Ses droits sont l'**intersection** de trois éléments :
  - ses scopes ;
  - les droits de l'administrateur Company qui l'a créée, revérifiés à chaque appel : si l'administrateur perd un droit, le scope correspondant tombe ;
  - les modules actifs.
- **Secrets** :
  - affichés une seule fois, stockés uniquement sous forme de hachage ;
  - rotation avec une période de chevauchement ;
  - révocation immédiate, avec un cache invalidé au plus en 60 s.

## 3. Scopes

Format : `ressource:action`. La lecture et l'écriture sont toujours distinctes, et **aucun scope générique** (`*`, `admin`) n'existe.

| Ressource | Lecture | Écriture | Sensibilité par défaut |
|---|---|---|---|
| Collaborateurs (identité de travail) | `employees:read` | `employees:write` | Travail |
| Collaborateurs (données personnelles) | `employees.personal:read` | `employees.personal:write` | **Personnelle** (adresse, date de naissance) |
| Données sensibles | `employees.sensitive:read` | — (aucune écriture en v1) | **Sensible** (NIR, IBAN, handicap, santé) |
| Postes, services, sites | `organization:read` | `organization:write` | Travail |
| Contrats (métadonnées) | `contracts:read` | `contracts:write` | Contractuelle |
| Rémunération | `contracts.compensation:read` | — | **Sensible** |
| Plannings et shifts | `schedules:read` | `schedules:write` | Travail |
| Temps validés, pointages | `time:read` | `time:write` (pointages bruts seulement) | Travail |
| Congés et absences | `absences:read` | `absences:write` | Travail ; **motif médical : sensible** |
| Variables de paie | `payroll_variables:read` | — | Contractuelle |
| Retours de paie | — | `payroll_returns:write` | Contractuelle |
| Documents autorisés | `documents:read` (types listés) | `documents.payslip:write`, `documents:write` | Selon `DocumentConfidentiality` |
| Notes de frais | `expenses:read` | `expenses:write` | Futur (D-1) |
| Événements métier | `events:read`, webhooks | — | Selon l'événement |

Les scopes **sensibles** :

- exigent une confirmation renforcée de l'administrateur, avec le motif et la base légale ;
- sont journalisés à **chaque lecture** ;
- apparaissent dans « Partage des données » ;
- ne sont jamais accordés par défaut, ni par un modèle de connecteur.

Chaque champ est classé : un nouvel attribut `sensitivity` complète `field_definitions` et `DocumentConfidentiality` (décision D-3). Un champ sans classe est traité comme **sensible**.

## 4. Conventions

| Sujet | Règle |
|---|---|
| Version | Dans l'URL (`/v1`). Changement incompatible = `/v2`. Dépréciation annoncée par les en-têtes `Deprecation` et `Sunset`, au minimum 12 mois. |
| Identifiants | Identifiants publics opaques (`emp_01HV…`), jamais l'ID auto-incrémenté ; `external_id` du client accepté en recherche |
| Pagination | Par curseur (`?cursor=…&limit=100`, maximum 500) ; `updated_since` pour la synchronisation incrémentale |
| Filtres | Liste blanche par ressource (`status`, `department`, `updated_since`) |
| Concurrence | `ETag` sur chaque ressource ; `If-Match` obligatoire en `PATCH` et `DELETE` ; 409 en cas d'écart ([04](04-collaboration-realtime.md)) |
| Idempotence | En-tête `Idempotency-Key` obligatoire en `POST`. La clé et l'empreinte du corps sont conservées 24 h ; la même clé avec un autre corps donne 422. |
| Erreurs | Format RFC 9457 (`application/problem+json`) : `type`, `title`, `status`, `detail`, `errors[]`, `request_id` |
| Limites | Par identité et par Company, selon le plan (§6) ; en-têtes `RateLimit-*` ; 429 avec `Retry-After` |
| Suppression | Pas de suppression physique par l'API en v1 : `status=terminated` ou `archived`. La propagation de suppressions est la cause principale des incidents de synchronisation. |
| Écritures | Toujours par les cas d'usage métier (`CreateEmployeeData`, `RequestLeaveData`…), donc mêmes validations, mêmes droits et même audit que l'interface |
| Documentation | OpenAPI 3.1 générée depuis les contrôleurs et DTO, publiée sur `/api/v1/openapi.json` et rendue dans la page « API Leezr » |
| Bac à sable | Une Company « sandbox » par compte développeur, créée par Platform avec des données fictives, isolée comme les clones de recette, sans e-mail réel |

## 5. Journal d'accès

Chaque appel produit une ligne `api_request_logs` :

- identité, Company, route, scopes utilisés, statut, durée, `request_id`, IP ;
- **aucun corps de requête ni de réponse** ;
- conservée 90 jours ;
- les lectures de scopes sensibles **en plus** dans `CompanyAuditLog`.

La page « API Leezr » de la Company montre les appels, les erreurs et les jetons inactifs depuis 90 jours. Elle propose aussi de les révoquer.

## 6. Quotas proposés (valeurs à arbitrer, D-8)

| Plan | Comptes de service | Requêtes par minute | Webhooks sortants |
|---|---|---|---|
| Starter | 1 | 60 | 2 |
| Pro | 5 | 300 | 10 |
| Business | 20 | 1 200 | 50 |

## 7. Exemples

```http
GET /api/v1/employees?updated_since=2026-11-01T00:00:00Z&limit=100
Authorization: Bearer lzr_live_…
→ 200 {"data":[{"id":"emp_01HV…","external_ids":{"adp":"A123"},"first_name":"Karim","last_name":"Mansour",
        "employee_number":"M-042","status":"active","department":{"id":"dep_…","name":"Livraison"},
        "job_role":{"id":"job_…","title":"Chauffeur-livreur"},"hire_date":"2024-03-01",
        "updated_at":"…","version":13}],
      "next_cursor":"…"}
# Aucun IBAN, NIR ni adresse sans scope dédié.

POST /api/v1/absences
Idempotency-Key: 6f1c…
{"employee_id":"emp_01HV…","type":"paid_leave","start_date":"2026-12-22","end_date":"2026-12-26"}
→ 201 (statut « demandée » : la validation reste humaine dans Leezr, sauf politique contraire explicite)
```
