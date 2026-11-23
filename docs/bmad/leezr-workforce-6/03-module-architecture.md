# Workforce 6.0 · 03 — Architecture des modules et des connecteurs

## 1. Cinq notions à ne jamais confondre

| Notion | Qui la possède | Exemple | Cycle de vie |
|---|---|---|---|
| **Module de capacité métier** | Catalogue Platform | `workforce`, `workforce_leave`, `workforce_planning` | Activé ou désactivé par Company, avec ses droits commerciaux |
| **Module d'intégration** (infrastructure) | Catalogue Platform | `integrations` (API, webhooks, moteur de synchronisation), `integrations.universal` (connecteur universel) | Activé par Company, selon son plan |
| **Fournisseur ou connecteur** | Catalogue des fournisseurs, géré par Platform | `adp`, `silae`, `lucca`, `generic_payroll` | Publié, déprécié, versionné ; disponible selon le marché |
| **Connexion** (instance Company) | La Company | « ADP – dossier Paris », état `connected` | `draft → testing → active ⇄ paused → revoked` |
| **Identité externe autorisée** | La connexion, ou la Company pour l'API | Client OAuth, compte de service, clé API à scopes | Créée, tournée, révoquée ; jamais un utilisateur humain |

> **Activer le module ADP ≠ être connecté à ADP.** L'activation ouvre seulement le droit de créer une connexion. Le statut affiché à la Company est celui de la **connexion**.

## 2. Extension du `ModuleManifest` (proposition, rien de créé)

Le manifeste existant porte déjà `requires`, `minPlan`, `compatibleJobdomains`, `permissions`, `bundles`, `marketplace`, `commercialStatus`, `setup` et `dataNeeds`. Je propose :

- une nouvelle valeur `type: 'integration'` ;
- un bloc `integration`, lu par le moteur d'intégration. Ce bloc décrit, il n'exécute rien.

```php
new ModuleManifest(
    key: 'connector_adp',
    type: 'integration',
    requires: ['integrations', 'workforce'],          // résolu par ModuleActivationEngine (existant)
    minPlan: 'pro',
    compatibleJobdomains: null,                       // tout métier
    permissions: [
        ['key' => 'integrations.adp.manage', 'label' => '…'],
    ],
    setup: [...],                                      // assistant existant (ADR-804)
    integration: [                                     // NOUVEAU
        'provider' => 'adp',                           // clé du catalogue des fournisseurs
        'markets' => ['FR'],                           // disponibilité par marché
        'auth' => ['oauth2_client_credentials'],       // modes que l'adaptateur sait opérer
        'capabilities' => [                            // UNIQUEMENT ce qui est vérifié pour cette version
            'payroll_variables.push' => [
                'direction' => 'out',
                'master' => 'leezr',
                'resource' => 'payroll_variables',
                'scopes' => ['payroll_variables:read'],
            ],
            'payslips.pull' => [
                'direction' => 'in',
                'master' => 'provider',
                'resource' => 'payslip_documents',
                'scopes' => ['documents.payslip:write'],
            ],
        ],
        'adapter' => \App\Modules\Connectors\Adp\AdpAdapter::class,
        'version' => '1.0.0',
        'limits' => ['requests_per_minute' => 60],
    ],
);
```

Trois règles encadrent ce bloc :

- `capabilities` est la **seule** source des flux proposés à l'écran. Une capacité absente ne s'affiche pas.
- `adapter` implémente le contrat unique du §4. Il ne déclare **ni route, ni table, ni webhook, ni journal** propres.
- Les permissions du connecteur s'ajoutent au catalogue existant (`PermissionCatalogBuilder`). Les pages Platform suivent le modèle lecture/écriture d'ADR-863.

## 2 bis. Bloc `live` (révision du 2026-11-23)

Chaque module Workforce déclare aussi un bloc `live` : événements, ressources collaboratives, règles de conflit, audience, rafraîchissement, comportement hors ligne et historique. Il est décrit en [04](04-collaboration-realtime.md) §4.

- Les connecteurs déclarent l'**autorité** de chaque donnée.
- Leurs écritures entrent dans le même bus, avec `origin=connection:{id}`.

Un test d'invariant vérifie que toute ressource collaborative a un contrat.

### Extensions activables proposées (pas un module par bouton)

| Extension | Type | `requires` | Services transverses utilisés |
|---|---|---|---|
| `workforce_planning` (existant), enrichi du **planning collaboratif** | Capacité | `workforce` | Socle vivant, validateur, IA (outils planning) |
| `workforce_time_channels` : **pointage multicanal** (borne, QR, WhatsApp, Telegram) | Capacité | `workforce` | `ClockInUseCase` existant, passerelle messagerie, centre de communication |
| `workforce_ai` : **assistant IA RH** (niveaux 1 à 3, outils, ordres permanents) | Capacité premium | `workforce` | Passerelle IA existante, registre d'outils |
| `workforce_expenses` : **notes de frais** (photo du ticket, validation, pré-paie) | Capacité | `workforce` | Documents (coffre, antivirus), IA (lecture du ticket, en option), pré-paie |
| `communications_certified` : **communications probantes** | Capacité | — | Centre de communication, coffre, prestataire qualifié |
| `connector_*` : **connecteurs de paie** et autres | Intégration | `integrations`, `workforce_payroll` | Moteur d'intégration |
| `integrations` : **API universelle**, webhooks, synchronisations, MCP | Infrastructure | — | Socle vivant (bus), identités machine |
| `core.workflows` (existant) : **automatisations RH** | Infrastructure | — | Bus, centre de communication, ordres permanents IA |

Deux règles s'appliquent à toutes ces extensions :

- les **menus** viennent des manifestes, les **droits** du RBAC, la **disponibilité** des plans et des marchés ;
- les **dépendances** sont résolues par `ModuleActivationEngine` (ADR-821).

Une Company garde un seul JobDomain.

## 2 ter. Lecteurs canoniques partagés (consolidation du 2026-11-23)

Trois services sont **les seuls lecteurs** de leurs informations. La fiche, le planning, le pointage, la pré-paie, l'IA, l'API et les connecteurs passent tous par eux :

- **`EmployeeFieldStore` + liaison `canonical`** : les champs du catalogue liés à une source canonique (poste, date d'embauche, type de contrat) deviennent des **projections** quand Workforce est actif ([19](19-employee-single-source-of-truth.md)) ;
- **`ContractSituation::at(employee, date)`** : contrat principal + avenants effectifs + rémunération datée ([20](20-contracts-amendments.md)) ;
- **`TimePolicyResolver::at(employee, date)`** : Market → Company → poste → collaborateur, plancher légal, compatibilité avec le contrat ([21](21-time-attendance-policies.md)).

Aucun module ne lit directement une colonne qu'un de ces services interprète.

## 3. Dépendances et activation

```mermaid
flowchart LR
  WF[workforce] --> LV[workforce_leave]
  WF --> PL[workforce_planning]
  WF --> PAY["workforce_payroll<br/>(pré-paie)"]
  INT["integrations<br/>(API, webhooks, synchronisations)"]
  UNI[integrations.universal] --> INT
  ADP[connector_adp] --> INT
  ADP --> WF
  ADP --> PAY
  SIL[connector_silae] --> INT
  SIL --> PAY
  LUC[connector_lucca] --> INT
  LUC --> WF
  GPAY[connector_generic_payroll] --> INT
  GPAY --> PAY
  CAISSE["connector_leave_fund<br/>(via le logiciel de paie)"] --> GPAY
```

**Parcours d'activation**, en reprenant `ModuleActivationEngine` et `EntitlementResolver` existants :

1. La Company choisit « ADP » dans le catalogue. Le moteur vérifie successivement :
   - le marché de la Company, inclus dans `integration.markets` ;
   - le plan, au moins égal à `minPlan`, ou une option payante ;
   - le JobDomain, compatible ;
   - les dépendances `requires`.
2. Les dépendances absentes sont **proposées dans la même confirmation**, avec leur prix, selon le mécanisme existant de résolution unique (ADR-821). Rien n'est activé en silence.
3. Une fois le module actif, l'assistant de configuration (`setup`, ADR-804) crée une **connexion en brouillon**.
4. La désactivation suit ces règles :
   - l'aperçu d'impact existant (`deactivation-preview`) liste les connexions qui seront **suspendues**, jamais supprimées ;
   - les identifiants externes sont conservés pour une réactivation ;
   - les secrets sont révoqués.

## 4. Contrat unique de l'adaptateur (proposition)

C'est le même motif que `PaymentProviderAdapter`, `SignatureProviderAdapter` et `AiProviderRegistry`.

```php
interface IntegrationAdapter
{
    public function describe(ConnectionContext $c): DiscoveredCapabilities;   // ce que le contrat du client permet réellement
    public function testConnection(ConnectionContext $c): HealthReport;        // sans effet de bord
    public function preview(ConnectionContext $c, FlowRequest $f): SyncPlan;   // simulation, aucune écriture
    public function push(ConnectionContext $c, OutboundBatch $b): PushResult;  // Leezr → prestataire
    public function pull(ConnectionContext $c, PullCursor $cur): InboundBatch; // prestataire → Leezr (normalisé)
    public function verifyInbound(ConnectionContext $c, InboundRequest $r): VerifiedEvent; // signature, anti-rejeu
}
```

L'adaptateur **ne touche jamais** à la base Leezr. Il transforme des lots normalisés, et c'est le moteur ([07](07-universal-integration-engine.md)) qui :

- applique le mapping ;
- compare les versions ;
- écrit à travers les cas d'usage existants ;
- journalise ;
- gère les reprises.

## 5. Arborescence du code (proposition)

```
app/Core/Integrations/          # infrastructure horizontale, AUCUN métier (règle ADR-562)
  Api/                          # garde machine, scopes, idempotence, limites
  Connections/                  # connexion, secrets chiffrés, cycle de vie
  Sync/                         # moteur : plan, exécution, conflits, curseurs
  ExternalIds/                  # registre resource ↔ identifiant externe
  Webhooks/                     # entrants (vérification) + sortants (signature, outbox)
  Mapping/                      # mapping déclaratif, transformations sûres
  Contracts/IntegrationAdapter.php
app/Modules/Integrations/       # modules : API Leezr, connecteur universel, pages Company
app/Modules/Connectors/{Adp,Silae,Lucca,GenericPayroll}/  # adaptateurs + manifestes
app/Modules/Workforce/Integration/  # ressources RH exposées (DTO, scopes, sensibilité)
```

**Garde-fou** : le Core ne connaît ni la paie, ni les congés, ni ADP. Les **ressources** exposées (collaborateurs, temps, variables) sont déclarées par chaque module métier dans un registre :

```php
IntegrationResourceRegistry::register('employees', EmployeeResource::class)
```

C'est le même principe que `TopicRegistry` et `WorkflowTriggerRegistry`.

## 6. Menus

```text
PLATFORM (RBAC Platform, lecture et écriture séparées, ADR-863)
└── Intégrations
    ├── Fournisseurs           view_integration_providers / manage_integration_providers
    ├── Connecteurs (modules)  view_modules / manage_modules            (existant)
    ├── Disponibilité marché   view_markets / manage_markets            (existant)
    ├── Scopes API et politiques  view_api_policies / manage_api_policies
    ├── Supervision            view_integration_health (données RH MASQUÉES)
    ├── Incidents              view_integration_incidents / manage_integration_incidents
    ├── Versions               manage_integration_providers
    ├── Prestataires IA        (existant, module Platform AI)
    └── Canaux et envois certifiés  view_notification_channels / manage_notification_channels

COMPANY
└── Intégrations                       integrations.view / integrations.manage
    ├── Mes connexions
    ├── Catalogue                      (filtré par marché, plan, JobDomain)
    ├── API et automatisations         integrations.api.manage (comptes de service, webhooks)
    ├── Supervision                    integrations.view
    └── Partage des données            integrations.manage + journal
```

L'entrée Company « Intégrations » rejoint **Réglages** : elle n'ajoute pas de section racine, conformément à la nav dédupliquée d'ADR-766. Le compteur d'erreurs remonte dans le cockpit.
