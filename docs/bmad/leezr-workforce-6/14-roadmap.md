# Workforce 6.0 · 14 — Feuille de route consolidée

> **Consolidation du 2026-11-23**, ordre des phases fixé par le propriétaire : sécurité → cohérence RH → socle vivant → expérience → temps et pointage → ouverture → IA → extensions.
>
> Les phases ne se chevauchent que si leurs dépendances et leurs frontières métier le permettent (§2). Aucune ne développe son propre mécanisme d'actualisation, de notification ou de diffusion : tout passe par le socle de la phase 2.
>
> **Effort** : S ≈ 1 semaine · M ≈ 2-3 semaines · L ≈ 4-6 semaines, pour un développeur avec l'agent, recette comprise.

## 1. Vue d'ensemble

```mermaid
flowchart LR
  P0["Phase 0<br/>Sécurité SSRF"] --> P1["Phase 1<br/>Cohérence RH<br/>source unique · contrat · avenants"]
  P1 --> P2["Phase 2<br/>Socle vivant F1"]
  P2 --> P3["Phase 3<br/>Expérience<br/>planning · cockpit · validations"]
  P2 --> P4["Phase 4<br/>Temps et pointage<br/>politiques · modes · géoloc · canaux"]
  P1 --> P4
  P2 --> P5["Phase 5<br/>Plateforme ouverte"]
  P3 --> P6["Phase 6<br/>IA et automatisations"]
  P5 --> P6
  P5 --> P7["Phase 7<br/>Extensions"]
  P3 --> P7
```

| Phase | Effort | Dépend de | Chevauchement possible |
|---|---|---|---|
| 0 Sécurité | S | — | Peut démarrer immédiatement (GO distinct) |
| 1 Cohérence RH | M | — | Parallèle à la phase 0 |
| 2 Socle vivant | L | 1 (versions sur les objets canoniques définitifs) | Ses prérequis d'infrastructure (Reverb sur l'hébergement) se vérifient pendant la phase 1 |
| 3 Expérience | M | 2 | Avec la phase 4 (frontières distinctes : planning et cockpit d'un côté, politiques et pointage de l'autre) |
| 4 Temps et pointage | M (+ S par canal de messagerie) | 1 (`ContractSituation`), 2 (présence) | Avec les phases 3 et 5 |
| 5 Plateforme ouverte | L | 2 (bus, outbox) | Avec les phases 3 et 4 |
| 6 IA | M | 3 (outils planning et demandes), 5 (OAuth pour MCP) | — |
| 7 Extensions | L | 3, 5, et les décisions D-9 et D-4 | — |

**Durée indicative** : environ 6 à 7 mois avec une personne, 4 à 5 mois avec deux.

## 2. Détail par phase

### Phase 0 — Sécurité (S)

- **Fonctions** : correctif SSRF de l'action webhook des automatisations ([18](18-ssrf-fix-plan.md)).
- **Réutilise** : `ActionExecutor`, `WorkflowRuleController`, `WorkflowExecutionLog`.
- **Modifie** : un nouveau service `OutboundUrlGuard`, la validation par type d'action, la signature HMAC.
- **Migrations** : aucune, si le secret est chiffré dans la configuration de l'action (option recommandée).
- **Risques** : règles existantes vers des adresses internes (DEV : 0 règle).
- **Tests** : la batterie anti-SSRF de [18](18-ssrf-fix-plan.md) §3.
- **Acceptation** : 100 % des destinations interdites sont refusées à l'enregistrement et à l'envoi ; les règles valides fonctionnent ; une règle bloquée est journalisée et notifiée.
- **Valeur** : condition préalable à toute ouverture (sécurité, confiance).

### Phase 1 — Cohérence RH (M)

- **Fonctions** :
  - source unique des données de la fiche ([19](19-employee-single-source-of-truth.md)) ;
  - fin des doublons `job_title`, `hire_date` et `contract_type` ;
  - contrat principal en vigueur ;
  - **avenants** ;
  - situation à une date ;
  - historique ;
  - intégrité ([20](20-contracts-amendments.md)).
- **Réutilise** : `FieldOwnership`, `EmployeeFieldStore`, la règle d'ADR-823, `EmploymentContract`, `CompensationPlan`, `CreateContractUseCase`, signature, coffre, `ScheduledTaskRegistry`.
- **Modifie** :
  - liaison `canonical` des définitions de champ ;
  - projection en lecture seule ;
  - complétude satisfaite par la source canonique ;
  - service `ContractSituation` ;
  - immuabilité du contrat signé.
- **Migrations** (additives, réversibles) :
  - table des avenants ;
  - colonne générée et index unique pour le contrat courant ;
  - table d'archive de réconciliation.
- **Risques** : données historiques divergentes. Parade : réconciliation par rapport puis arbitrage, testée sur clone, sans modification automatique des cas ambigus.
- **Tests** :
  - invariant « un seul éditeur par information » ;
  - situation à 10 dates ;
  - concurrence des avenants (MySQL) ;
  - réconciliation sur clone.
- **Acceptation** :
  - `employee-2` n'affiche plus aucun champ en double ;
  - un avenant de durée du travail s'applique à sa date et se reflète dans la fiche, le planning et la pré-paie ;
  - aucune valeur historique n'est perdue.
- **Valeur** : élevée (« zéro ressaisie »), et prérequis de la paie et du pointage.

### Phase 2 — Socle vivant F1 (L)

- **Fonctions** : versions, transactions, outbox avec séquence par Company, bus, temps réel (Reverb, puis SSE, puis polling), indicateur honnête, reprise, contrat `live` des modules ([04](04-collaboration-realtime.md)).
- **Réutilise** : `EventEnvelope`, `TopicRegistry`, `RealtimeClient`, `DiffEngine`, audit, `PlanningOperation`, `NotificationDispatcher`.
- **Migrations** : `domain_events`, `event_consumptions`, colonnes `lock_version`.
- **Risques** : exploitation de Reverb sur l'hébergement ISPConfig ; à vérifier **avant** le développement. Sans validation, DEV reste sans temps réel (D-12).
- **Tests** : **preuve à deux navigateurs réels** ([04](04-collaboration-realtime.md) §10), mesures de [04](04-collaboration-realtime.md) §9, isolation des Companies.
- **Acceptation** : deux comptes, deux modifications concurrentes, un conflit géré, une diffusion immédiate, une reconnexion qui récupère les événements manqués, aucune fuite entre Companies.
- **Valeur** : fondation de toute l'expérience.

### Phase 3 — Expérience Workforce (M)

- **Fonctions** :
  - planning interactif : heures prévues et réalisées, sites, équipes, glisser-déposer versionné, échanges, remplacements, publication par instantané ;
  - **cockpit (Vue RH)** sur le moteur de widgets, sans compteur fictif ;
  - **centre de demandes et validations** avec escalades ;
  - centre de communication.
- **Réutilise** : 4 vues de planning, validateur, moteur de widgets, cas d'usage des congés, feuilles de temps et documents.
- **Migrations** : `shift_swap_requests`.
- **Tests** : E2E en bureau, tablette et mobile ; propagation en direct ; aucun doublon de notification.
- **Acceptation** : les scènes 1, 2 et 6 de la référence ([16](16-reference-tramitapp.md)) fonctionnent avec de vraies données.
- **Valeur** : très élevée (démonstration commerciale).

### Phase 4 — Temps et pointage (M, plus S par canal de messagerie)

- **Fonctions** :
  - politiques Company, poste et collaborateur ;
  - modes A, B et C ;
  - géolocalisation proportionnée ;
  - canaux web, app, borne et QR, puis WhatsApp et Telegram ([21](21-time-attendance-policies.md)).
- **Réutilise** : `ClockInUseCase`, résolveur de règles de `WorkingTimeSetupService`, `MarketRuleSet`, `WorkLocation`, `ContractSituation`.
- **Migrations** : `time_tracking_policies`, `time_policy_assignments` ; colonnes de géolocalisation ponctuelle sur `TimeEntry`, avec purge planifiée.
- **Risques** : juridiques (mode C, géolocalisation). Ils sont encadrés par les règles du Market et par D-11.
- **Tests** : résolution, plancher légal, changement de poste daté, purge des positions, mode C sans bouton.
- **Acceptation** : les exemples de [21](21-time-attendance-policies.md) §6 et §7 passent de bout en bout.
- **Valeur** : élevée (différenciation, multisectoriel).

### Phase 5 — Plateforme ouverte (L)

- **Fonctions** :
  - API v1 et comptes de service ;
  - OAuth ;
  - webhooks consommateurs du bus ;
  - moteur d'intégration et connecteur universel ;
  - paie générique par fichier ;
  - SSO et SCIM ;
  - supervision.

  Le contenu technique de [06](06-public-api.md) et [07](07-universal-integration-engine.md) est inchangé. Cette infrastructure sert **tous les JobDomains**.
- **Migrations** : `api_clients`, `api_tokens`, `api_request_logs`, `idempotency_keys`, tables d'intégration ([07](07-universal-integration-engine.md) §1).
- **Acceptation** : un bulletin déposé par un prestataire apparaît dans le portail et le cockpit en direct ; aucune boucle ; révocation effective en moins de 60 s.
- **Valeur** : élevée (grands comptes, cabinets de paie).

### Phase 6 — IA et automatisations (M)

- **Fonctions** :
  - niveaux 1, 2 et 3 ([10](10-ai-assistant.md)) : planning à partir d'une phrase, import Excel, préparation d'avenants et de variables (brouillons), workflows, relances ;
  - serveur MCP en lecture et brouillon.
- **Réutilise** : la passerelle IA (politiques, quotas, journal).
- **Acceptation** : 100 % des propositions conformes passent le validateur ; aucune action sensible automatique ; aucune donnée sensible envoyée au fournisseur.

### Phase 7 — Extensions (L)

- **Fonctions** : notes de frais (`workforce_expenses`), communications probantes (après vérification juridique par Market), reporting avancé, premier connecteur partenaire par API (pilote signé), marketplace.
- **Dépendances** : décisions D-4 (paie), D-9 (canaux) et Q-2 (pilote).

## 3. Existant / à développer

| Fonction demandée | Existant (vérifié) | À développer | Phase |
|---|---|---|---|
| Gestion des collaborateurs, interface unique | ✅ `/company/people` (ADR-864) | — | — |
| Dossier RH, complétude | ✅ (ADR-858) | Complétude satisfaite par les sources canoniques | 1 |
| Source unique fiche / contrat | ⚠️ Règle ADR-823 partielle | Liaison canonique, projection, réconciliation | 1 |
| Postes et organisation | ✅ `JobRole`, `Department`, `WorkLocation` | Politique de suivi par poste ; site habituel | 1, 4 |
| Contrat principal | ✅ `EmploymentContract`, non-chevauchement | Unicité en base, immuabilité après signature | 1 |
| **Avenants** | ❌ reportés (ADR-574) | Objet avenant, situation à une date | 1 |
| Rémunération datée | ✅ `CompensationPlan.effective_from` | Création par avenant | 1 |
| Planning (4 vues, publication, remplacements) | ✅ (ADR-735, 722) | Grille vivante, versions, échanges, heures réalisées | 2, 3 |
| Pointage | ✅ `ClockInUseCase` (manual, mobile, kiosk, import) | Modes A, B, C, politiques, géolocalisation, borne, QR, messageries | 4 |
| Règles de temps de travail | ✅ assistant + résolveur + validateur | Niveau poste et collaborateur pour le suivi | 4 |
| Congés et absences | ✅ module `workforce_leave` | Diffusion en direct, centre de demandes | 2, 3 |
| Documents et signature | ✅ coffre, signature interne et externe | Rattachement aux avenants | 1 |
| Préparation de la paie | ⚠️ cycles + **moteur de cotisations et DSN** | Pré-paie depuis `ContractSituation` ; décision D-4 | 1, 5, 7 |
| Bulletins externalisés | ✅ import et rapprochement (M5.2), Mes bulletins | Dépôt par connecteur | 5 |
| Portail salarié | ✅ Mon espace, Mon activité | Onglets Mon planning, pointage, congés, documents, demandes | 3, 4 |
| Demandes et validations | ⚠️ dispersées par module | Centre unique + escalades | 3 |
| Notifications | ✅ in-app, SSE, e-mail, préférences | Centre de communication, push, SMS, WhatsApp, Telegram | 3, 7 |
| Temps réel | ⚠️ SSE + polling, **désactivé sur DEV** | Socle vivant | 2 |
| Automatisations | ⚠️ 5 déclencheurs, webhook **non sûr** | SSRF, puis déclencheurs métier | 0, 6 |
| IA | ✅ passerelle gouvernée | Outils métier, trois niveaux, MCP | 6 |
| API et intégrations | ❌ | Tout le périmètre de la phase 5 | 5 |
| Communications probantes | ❌ | Prestataire qualifié, consentement | 7 |
| Notes de frais | ❌ | Module | 7 |
| Reporting | ⚠️ widgets, exports de temps (ADR-844) | Analytique RH | 7 |

## 4. Décisions D-1 à D-13

**Owner** : une décision est marquée « Oui » seulement si elle demande un arbitrage produit, juridique ou commercial.

| N° | Sujet | Proposition recommandée | Justification | Impacts | Risques | Owner ? |
|---|---|---|---|---|---|---|
| D-1 | Doctrine ADR-561 (Workforce en stabilisation) | Extension contrôlée de Workforce | Le propriétaire a explicitement demandé ces extensions et cette trajectoire | Un ADR de doctrine sera rédigé au GO | Dispersion. Parade : phases ordonnées, socle commun. | **Non** : acté par la demande |
| D-2 | Identités machine | Comptes de service (Sanctum *tokenable*) + OAuth 2.1 en phase 5 | Standard, révocable, sert aussi MCP | Phase 5 | Complexité OAuth | Non (technique) |
| D-3 | Sensibilité des champs | 5 classes ; un champ non classé est traité comme sensible | Protection par défaut | Phases 1 et 5 | — | Non |
| **D-4** | **Moteur de cotisations et DSN existants** | Le geler pour les nouvelles Companies, le requalifier en pré-paie, puis décider de son retrait après inventaire des usages ; **rien n'est désactivé avant la décision** | Le calcul certifié relève du logiciel de paie ; responsabilité juridique | Phases 1, 5, 7 ; Companies utilisatrices | Perte d'une fonction utilisée ; responsabilité en cas d'erreur de calcul | **Oui (produit et juridique)** |
| D-5 | Transport temps réel | Reverb, puis SSE, puis polling | Présence, montée en charge hors FPM | Phase 2 | Exploitation sur ISPConfig, vérifiée avant | Non (validation technique préalable) |
| D-6 | Conflits sur la fiche | Fusion par champ **seulement si sûre** ; champs à invariant jamais fusionnés | Demande du propriétaire | Phases 1 et 2 | — | Non |
| D-7 | Agrégateur d'API RH | Pas avant la phase 7 | Sous-traitant de données en plus, écriture limitée | — | — | Non |
| D-8 | Offres Free et Enterprise, quotas, prix | Hors de ce plan ; quotas proposés en [06](06-public-api.md) §6 | Commercial | Phases 5 et 7 | — | Oui, **plus tard** (non bloquant) |
| **D-9** | **WhatsApp et Telegram** | WhatsApp Business (Meta) activable par Company, facturé à l'usage ; Telegram désactivé par défaut, option Company après qualification | Coût par message, sous-traitant hors UE, consentement | Phases 4 et 7 | RGPD, coût | **Oui (commercial et juridique)** |
| **D-10** | **Fournisseurs d'IA autorisés et MCP** | IA désactivée par défaut ; fournisseurs autorisés par Market ; MCP en lecture et brouillon | Données RH, sous-traitance | Phase 6 | Fuite de données | **Oui (juridique et commercial)** |
| **D-11** | **Géolocalisation** | Désactivée par défaut ; conditionnelle et requise seulement avec justification ; position ponctuelle ; conservation courte par Market | Proportionnalité (doctrine CNIL à faire valider) | Phase 4 | Contentieux, image | **Oui (juridique)** |
| D-12 | Temps réel sur DEV | Non activé avant la validation des prérequis d'infrastructure | Consigne du propriétaire | Phase 2 | — | Non (déjà tranché) |
| **D-13** | **Niveau « rôle » des politiques de pointage** | Le **poste** (`JobRole`) porte la politique, pas le rôle d'accès RBAC | ADR-817 (« poste = exigences, rôle = accès ») ; un seul poste par salarié, donc une règle déterministe | Phase 4 ; écran Postes | Si le rôle RBAC est préféré : règle de désignation pour plusieurs rôles ([21](21-time-attendance-policies.md) §3) | **Oui (produit)** |
| Q-2 | Logiciel de paie du premier pilote | — | Conditionne le premier connecteur API | Phase 7 | — | Oui, **plus tard** (non bloquant avant la phase 7) |
