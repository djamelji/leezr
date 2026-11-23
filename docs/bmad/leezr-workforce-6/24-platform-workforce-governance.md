# Workforce 6.0 · 24 — Gouvernance Platform

> **Consolidation du 2026-11-23.** Platform **gouverne le produit et son infrastructure**. Il n'administre jamais les salariés d'une Company.
>
> **Inventaire** : pages et routes réellement présentes dans le dépôt. La règle est d'enrichir une page existante avant d'en proposer une nouvelle.
>
> **Hypothèse de travail** : aucun opérateur n'est supposé super-admin.

## 1. Le partage des responsabilités

```text
Platform   définit les POSSIBILITÉS et les LIMITES   (modules, capacités, fournisseurs, quotas, versions)
Market     fournit les RÈGLES applicables            (MarketRuleSet daté : repos, durées, géoloc, conservation…)
JobDomain  fournit des PRESETS pertinents            (postes, documents, modèles de travail, politiques suggérées)
Company    choisit ses PRÉFÉRENCES autorisées        (dans les limites ci-dessus)
Poste      porte une POLITIQUE héritée               (exigences, suivi du temps)
Salarié    peut avoir une EXCEPTION autorisée        (datée, motivée)
RBAC       décide QUI peut voir ou modifier          (jamais une règle métier)
```

**Une seule résolution, et non sept systèmes.** Un résolveur générique par domaine, sur le modèle des résolveurs existants `WorkforceRuleResolver` et `CompanyPolicyResolver` et de la résolution par source de `WorkingTimeSetupService`, renvoie pour chaque réglage :

- la **valeur effective** ;
- son **origine** : Market, JobDomain, Company, poste ou salarié ;
- le **plancher** non dérogeable ;
- la **raison** d'un refus éventuel.

La Company voit la valeur effective et son origine **dans ses propres écrans**. Elle n'a jamais besoin d'ouvrir Platform.

## 2. Domaines Platform confrontés à l'existant

Groupes de menu Platform existants (manifestes) : `cockpit`, `clients`, `configuration`, `finance`, `governance`, `system`.

| Domaine proposé | Existant réutilisé (page · route · droits) | Réellement manquant | Forme retenue |
|---|---|---|---|
| **Produits et modules** : catalogue, dépendances, compatibilité, plans | `/platform/modules/[key]` (onglets général, dépendances, permissions, commercial, fonctionnalités) · `view_modules` / `manage_modules` (ADR-863) ; `/platform/plans/[key]`, `/platform/catalog/offer` · `manage_plans` ; `/platform/jobdomains/[id]/[tab]` + brouillon et publication des presets (ADR-799) · `view_jobdomains` / `manage_jobdomains` | Disponibilité **par Market** d'un module ; **statut de version** d'un module (`commercialStatus` existe déjà) ; type `integration` | **Enrichir** la page module (section « Disponibilité » : Markets + JobDomains + version) |
| **Référentiels RH** : contrats, avenants, modèles de travail, politiques de pointage, congés | Modèles de contrat `/platform/contract-templates` ; presets organisation `/platform/organization-presets` ; catalogue documentaire `/platform/documents` · `view_document_catalog` ; champs `/platform/catalog/data` · `manage_field_definitions` | Types de contrat et modèles de travail : **constantes de code** (`CONTRACT_TYPES`, `WORK_MODELS`) ; types d'avenant ; **modes et politiques de pointage proposés** ; types de congés de référence | **Une** nouvelle page « Référentiels Workforce » à onglets (contrats et avenants · modèles de travail · politiques de pointage · congés), versionnée comme les presets |
| **Règles par Market** | `/platform/markets/[key]` (statuts juridiques, TVA) · `manage_markets` ; `MarketRuleSet` **déjà daté** (`effective_from`, `effective_until`, `source`, `reference`) mais **sans éditeur** | Éditeur versionné des règles (repos, durées, géolocalisation, conservation, mode C) avec simulation | **Onglet** « Règles » dans la page Market existante |
| **Intégrations** : fournisseurs, connecteurs, API et scopes, webhooks, supervision | Rien d'équivalent (seuls Stripe et la signature externe existent) | Catalogue des fournisseurs, politiques d'API et quotas, supervision agrégée des synchronisations, incidents | **Une** nouvelle page « Intégrations » à onglets. Les **modules connecteurs** restent dans la page Modules (type `integration`). |
| **Intelligence artificielle** | `/platform/operations/…` (`_OperationsAi`) ; routes `/ai/providers`, `/ai/config`, `/ai/routing`, `/ai/usage`, `/ai/health`, installation et activation des fournisseurs · `view_ai` / `manage_ai` | Capacités et **outils métier** exposés, disponibilité par Market, **budgets** par plan, politique de conservation | **Enrichir** la page IA existante (onglets Capacités, Budgets) |
| **Communication** | `/platform/messaging/[tab]` (contenu, livraison, boîte de réception), `/platform/communications/[tab]`, `/platform/settings/…` (notifications, e-mail) · `manage_email`, `manage_notifications` | Prestataires SMS, WhatsApp et **envoi probant** ; coûts et quotas par canal | **Enrichir** la messagerie : onglet « Canaux et prestataires » ; les prestataires probants sont séparés visuellement des e-mails |
| **Infrastructure** : temps réel, événements, files, incidents | `_OperationsRealtime` : `/realtime/status`, `/metrics`, `/connections`, `/flush`, coupure d'urgence · `realtime.metrics.view`, `realtime.connections.view`, `realtime.governance` ; `_OperationsHealth`, `_OperationsAlerts` · `view_system_health`, `manage_alerts` | Statut de **Reverb** (après F1), **outbox et bus** (retard, rejets, rejeu), latence de propagation | **Enrichir** « Opérations › Supervision » (sections Transport, Événements, Files). Aucune nouvelle page. |
| **Accès et audit** | `/platform/access/[tab]` · `manage_roles`, `manage_platform_users` ; journal · `view_audit_logs` | Nouvelles permissions (§4) | Catalogue de permissions existant |

**Bilan** : **2 nouvelles pages** (Référentiels Workforce, Intégrations), **1 onglet** (règles Market), et des **sections** ajoutées à 4 pages existantes. Aucun écran dupliqué.

### Menu Platform (compact, issu des manifestes)

```text
CONFIGURATION   Modules (+ disponibilité, connecteurs) · Plans · JobDomains & presets · Référentiels Workforce · Markets (+ Règles)
INTÉGRATIONS    Intégrations (Fournisseurs · API & scopes · Webhooks · Supervision · Incidents)   ← une entrée
SYSTÈME         Opérations (Supervision : temps réel · événements · files · IA · automatisations · alertes) · Messagerie (+ Canaux) · IA
GOUVERNANCE     Accès · Journal
```

Chaque entrée n'apparaît que si l'opérateur a le droit **view_** correspondant (filtrage par permission existant, ADR-855). Appartenir au scope Platform ne suffit pas pour voir une page.

## 3. Matrice Platform / Company / Employee

| Fonction | Platform configure | Company configure | Qui utilise | Qui valide | Qui supervise | Qui voit les données | Modules · droits Company | Événements |
|---|---|---|---|---|---|---|---|---|
| Collaborateurs et fiche | Champs du catalogue, liaisons canoniques | Champs actifs, exigences par poste | RH, managers | — | Company (complétude) | Company selon le RBAC ; **jamais Platform** | `workforce` · `members.view`, `workforce.view` | `employee.*` |
| Contrats et avenants | Types, types d'avenant, modèles | Modèles de documents, circuit de signature | RH | RH + signature du salarié | Company | RH ; salarié (les siens) | `workforce_contract`, `workforce_signature` · `workforce.manage` | `contract.*`, `contract.amendment_*` |
| Planning | Capacités, limites (taille, IA) | Postes, sites, couverture, validations | Managers | Manager (publication) | Company (cockpit) | Managers du périmètre ; salarié (le sien) | `workforce_planning` | `shift.*` |
| Échanges de shifts | Activation de la capacité | Politique (libre entre pairs ou validation) | Salariés | Pair + manager | Company | Concernés | `workforce_planning` | `shift.swap_*` |
| Pointage | Modes, canaux, garde-fous, règles Market | Company → poste → salarié ([21](21-time-attendance-policies.md)) | Salariés (selon le mode) | Manager (corrections) | Company (présences) | Managers du périmètre ; position : droit dédié | `workforce` (+ `workforce_time_channels`) · `workforce.timesheet_view` | `time.*` |
| Géolocalisation | Règles Market (autorisation, conservation) | Désactivée, conditionnelle ou requise + justification | Salariés | — | Company (journal des consultations) | Droit dédié seulement | idem | `time.clocked_in` (avec position) |
| Congés et absences | Types de référence, règles Market | Types activés, acquisition | Salariés | Manager (+ escalade) | Company | Concernés ; motif médical sensible | `workforce_leave` | `leave.*` |
| Documents et signatures | Catalogue documentaire, prestataires de signature | Types activés, demandes | RH, salariés | RH (revue) | Company | Selon la confidentialité | `workforce_documents`, `workforce_signature` | `document.*`, `contract.signed` |
| Préparation de la paie | Formats d'export, connecteurs publiés | Période, gel, prestataire | RH paie | RH paie | Company | RH paie | `workforce_payroll` | `payroll_period.*` |
| Bulletins | Connecteurs, règles de rapprochement | Connexion au prestataire | Salariés (consultation) | RH (revue des incertains) | Company ; Platform : **compteurs** | Salarié (les siens), RH paie | `workforce_payroll` | `payslip.*` |
| Notes de frais | Capacité, quotas IA (lecture du ticket) | Plafonds, validations | Salariés | Manager | Company | Concernés | `workforce_expenses` | `expense.*` |
| Demandes et validations | — | Délais d'escalade | Tous | Selon le type | Company | Concernés | selon la source | `request.*` |
| Notifications | Canaux, prestataires, modèles globaux, quotas, coûts | Règles métier, destinataires, modèles locaux | Tous | — | Platform : **livraison technique** ; Company : usage | Destinataires | `core.notifications` | consommateur du bus |
| Communications probantes | Prestataires qualifiés, validation juridique par Market | Activation, consentements | RH | RH (envoi validé) | Company (preuves) ; Platform (incidents) | RH ; destinataire | `communications_certified` | `communication.*` |
| IA | Fournisseurs, modèles, capacités, outils, budgets, conservation | Activation, ordres permanents | Managers, RH, salariés (assistant) | Humain pour toute action sensible | Platform : erreurs et coûts **agrégés** ; Company : usage | Selon les droits de l'utilisateur | `workforce_ai` | `ai.*` |
| Connecteurs et API | Fournisseurs, versions, scopes, quotas, prix | Connexions, flux, comptes de service | Systèmes externes | Administrateur Company (activation) | Platform : technique agrégée ; Company : détail | Company ; Platform **sans contenu RH** | `integrations`, `connector_*` · `integrations.manage` | `integration.*` |
| Temps réel | Infrastructure, quotas techniques | — | Tous (réception) | — | Platform | Platform : **compteurs**, jamais de contenu | — | toutes |
| Automatisations | Déclencheurs disponibles, garde-fous (SSRF) | Règles | Système | Administrateur (création) | Company ; Platform : erreurs agrégées | Company | `core.workflows` · `automations.manage` | `automation.*` |

## 4. RBAC Platform par action

Les droits sont séparés selon six actions : consulter, configurer, publier, superviser, révoquer, administrer. Le modèle reprend `view_`/`manage_` (ADR-863) et la séparation édition / publication des presets (`presets.edit` / `presets.publish`).

| Domaine | Consulter | Configurer | Publier | Superviser | Révoquer / opérer |
|---|---|---|---|---|---|
| Modules et disponibilité | `view_modules` ✅ | `manage_modules` ✅ | `publish_modules` (nouveau) | — | — |
| Plans et offres | `view_billing` ✅ | `manage_plans` ✅ | (inclus dans `manage_plans`) | — | — |
| JobDomains et presets | `view_jobdomains` ✅ | `manage_jobdomains` ✅ | `presets.publish` ✅ | — | — |
| Référentiels Workforce | `view_workforce_referentials` | `manage_workforce_referentials` | `publish_workforce_referentials` | — | — |
| Règles Market | `view_markets` (nouveau) | `manage_markets` ✅ | `publish_market_rules` (nouveau, **distinct**) | — | — |
| Intégrations : fournisseurs et connecteurs | `view_integrations` | `manage_integration_providers` | `publish_connectors` | `supervise_integrations` | `revoke_integrations` (suspendre un fournisseur pour toutes les Companies) |
| API : scopes et quotas | `view_api_policies` | `manage_api_policies` | — | (inclus dans `supervise_integrations`) | — |
| IA | `view_ai` ✅ | `manage_ai` ✅ | — | (inclus dans `view_ai`) | coupure IA : `manage_ai` |
| Communication | `view_communication_channels` | `manage_communication_channels` ; `manage_email` ✅ | — | (inclus dans la consultation) | `manage_certified_providers` (distinct) |
| Temps réel | `realtime.metrics.view` ✅ | — | — | `realtime.connections.view` ✅ | `realtime.governance` ✅ (vidage, coupure) |
| Événements et outbox | `view_event_bus` | — | — | (inclus) | `operate_event_bus` (rejeu des rejets) |
| Accès | — | `manage_roles` ✅, `manage_platform_users` ✅ | — | — | — |
| Journal | `view_audit_logs` ✅ | — | — | — | — |

✅ = droit existant.

**Règles de séparation** :

- Un **opérateur intégrations** (`*_integrations`, `*_api_policies`) n'a ni `manage_markets`, ni `publish_market_rules`, ni `manage_plans`.
- Un **juriste ou responsable conformité** (`manage_markets`, `publish_market_rules`, `*_workforce_referentials`) n'a pas les droits sur les connecteurs ni sur les offres.
- `publish_*` ne s'accorde jamais automatiquement avec `manage_*` (principe des quatre yeux, recommandé et non imposé).
- Les nouveaux droits ne sont proposés automatiquement à **aucun** rôle historique, comme `notOfferedToAdmin` (ADR-863).
- Toute action de publication, de révocation ou d'opération est **auditée** (journal Platform existant).

## 5. Versionnement des règles et référentiels

Le modèle de **presets versionnés** existant (ADR-793 et 799 : brouillon puis publication, adaptateurs par famille) est réutilisé, avec les dates d'effet déjà présentes dans `MarketRuleSet`.

| Étape | Règle |
|---|---|
| Brouillon | Copie de la version publiée ; modifiable ; invisible des Companies |
| Vérification | Diff avec la version en vigueur ; **analyse d'impact** : nombre de Companies, de politiques, de salariés concernés, en compteurs seulement |
| Simulation | Cas représentatifs (scénarios types par JobDomain) rejoués par le résolveur : « 3 politiques Company deviendraient non conformes » |
| Approbation | Personne détenant `publish_*`, différente de l'auteur si la règle des quatre yeux est activée |
| Publication | **Date d'effet future ou immédiate**, jamais passée. Les données RH historiques ne sont jamais réécrites. Une politique Company devenue non conforme passe en « à revoir », avec une notification à son administrateur. |
| Historique | Versions conservées, avec auteur, approbateur et date ; retour arrière possible par une nouvelle version |

## 6. Parcours Platform

| Parcours | Étapes | Écran |
|---|---|---|
| **Publier un module** | Capacités → dépendances (`requires`) → Markets + JobDomains → droits du module → offre (plan, option, prix) → **aperçu** (« visible pour 12 Companies, 3 dépendances activées ») → vérification (tests d'invariants) → publication (`publish_modules`) | Page Module enrichie |
| **Publier une règle Market** | Nouvelle version → date d'effet → impacts → simulation → approbation → publication → historique | Market › Règles |
| **Publier un connecteur** | Fournisseur (grille de qualification de [08](08-partner-connectors.md) §3) → adaptateur → opérations vérifiées → scopes et permissions → test en bac à sable → publication (`publish_connectors`) → supervision des connexions | Intégrations › Fournisseurs + Modules |
| **Incident temps réel** | Alerte (latence, rejets, déconnexions) → périmètre touché (compteurs par Company, **sans noms**) → métriques → mesure autorisée (vidage, coupure d'urgence existante, rejeu de l'outbox) → vérification de la reprise → note d'incident (journal) | Opérations › Supervision |

## 7. Wireframes Platform

### W9 — Catalogue de modules (page module enrichie)

```text
┌ Modules › Connecteur Silae ─────────────────── v1.2 · Publié · [Nouvelle version] ┐
│ [Général] [Dépendances] [Disponibilité] [Droits] [Offre] [Fonctionnalités]         │
│ DISPONIBILITÉ                                                                       │
│  Markets      [FR ✓] [BE —] [CH —]           JobDomains   Tous ▾                    │
│  Statut       Publié · 14 Companies connectées · 2 en erreur                        │
│  Requiert     Intégrations (auto) · Préparation de la paie (proposée à l'activation)│
│  Offre        Option · 15 €/connexion/mois                                          │
│  Aperçu       [Voir comme une Company FR · plan Pro]                                │
└─────────────────────────────────────────────────────────────────────────────────────┘
```

### W10 — Référentiels Workforce / règles Market

```text
┌ Markets › France › Règles ──────────────────────────────── Version en vigueur : 2026.3 ┐
│ Domaine [Temps de travail ▾]                    [Nouvelle version (brouillon)]          │
│ Règle                          Valeur      Source / référence          Effet            │
│ Repos quotidien minimal         11 h        C. trav. L3131-1            01/01/2026       │
│ Pause dès                       6 h → 20 min C. trav. L3121-16          01/01/2026       │
│ Mode « sans pointage » permis   si horaire collectif affiché (D3171-8) à valider juriste │
│ Géolocalisation : conservation  à définir (D-11)                                          │
│ ─ Brouillon 2026.4 ──────────────────────────────────────────────────────────────────── │
│  Δ Conservation géoloc. → 2 mois · Impact : 23 Companies · 0 politique non conforme      │
│  [Simuler] [Demander l'approbation]   (publication : publish_market_rules)               │
└──────────────────────────────────────────────────────────────────────────────────────────┘
 Référentiels Workforce : mêmes conventions — onglets Contrats & avenants · Modèles de travail ·
 Politiques de pointage · Congés.
```

Les valeurs juridiques ci-dessus sont des **exemples à faire valider**. Elles ne sont pas affirmées par ce plan.

### W11 — Catalogue de connecteurs

```text
┌ Intégrations ─ [Fournisseurs] [API & scopes] [Webhooks] [Supervision] [Incidents] ┐
│ Fournisseur   Statut           Version  Markets  Opérations vérifiées    Connexions │
│ Silae         Publié           1.2      FR       variables ↗, salariés ↙  14 (2 ⚠)   │
│ ADP           En qualification —        FR       grille 6/10              —          │
│ Sage Paie     Fichier seulement 1.0     FR       export variables ↗       31         │
│ Paie générique Publié          1.0      FR       export ↗, bulletins ↙    58         │
│ [+ Déclarer un fournisseur]                                                          │
└──────────────────────────────────────────────────────────────────────────────────────┘
```

### W12 — Supervision temps réel et intégrations

C'est la page « Opérations › Supervision » existante, enrichie :

```text
┌ Opérations › Supervision ─────────────────────────────────────────── Dernière heure ▾ ┐
│ TRANSPORT    Reverb ● disponible · SSE de secours ● · polling 3 % des clients          │
│              Connexions 1 284 · reconnexions 12/min · latence p95 420 ms               │
│ ÉVÉNEMENTS   Outbox en attente 3 · retard max 1,2 s · rejets 0 · [Rejouer] (operate)   │
│ FILES        default ● 2 jobs · ai ● 0 · integrations ● 5                              │
│ INTÉGRATIONS Synchronisations 1 h : 412 ✓ · 6 ✗ (Silae 4, SFTP 2) · conflits ouverts 9 │
│ INCIDENTS    ⚠ Silae : 4 échecs d'authentification (2 Companies) · [Ouvrir l'incident] │
│ Données affichées : compteurs uniquement — aucun nom, aucun contenu RH                  │
│ [Vider le cache temps réel] [Coupure d'urgence] (realtime.governance)                   │
└──────────────────────────────────────────────────────────────────────────────────────────┘
```

## 8. Critères d'acceptation Platform

- Chaque page et chaque action est vérifiée **côté serveur** par sa permission. Un opérateur sans `view_*` ne voit ni l'entrée ni la route (test par rôle, comme ADR-863).
- La séparation des rôles est prouvée : un opérateur intégrations reçoit 403 sur la publication de règles Market et sur les plans.
- Une publication avec une date d'effet passée est refusée. Une publication ne réécrit aucune donnée historique (test sur clone, empreintes avant et après).
- Les écrans de supervision n'exposent aucun nom ni aucun contenu RH (instantané de la réponse API).
- Toute publication, révocation ou opération est présente dans le journal Platform.
- Toute l'interface est en V35 : bureau et tablette, clair et sombre, fr et en, accessibilité clavier.
