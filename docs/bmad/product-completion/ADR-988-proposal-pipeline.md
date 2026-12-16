# ADR-988 — R6 Pipeline de proposition : du signal vérifiable au registre de valeur, par convergence des mécanismes existants

**Statut** : ACCEPTÉ avec compléments (ChatGPT, 2026-12-16 ; section « Compléments ») — conception seule, aucune implémentation, aucune migration de l'existant décidée ici
**Directive** : ChatGPT, R6 de `docs/bmad/ROADMAP-LEEZR-PRODUCT-COMPLETION.md` (« l'ADR Pipeline de proposition passe avant R6 ») ; arbitrages n° 5 (Ollama prioritaire), 6 (surveillance : cadrage juridique et AIPD), 7 (règles non relues jamais validées), 12 (pas de validation humaine imposée aux automatisations déterministes autorisées ; l'IA n'a aucun droit d'exécution implicite), 13 (registre de valeur sur événements vérifiables).
**Relectures appliquées** : leezr-architect (ADR-562, ADR-802, pas de réécriture globale) et leezr-tenant-guardian (core + **Workforce** : aucune règle légale inventée ; garde-fous de l'autonomie, `PRODUCT-COMPLETION-CC1` §D).

## 1. Contexte : cinq embryons, deux bus, trois journaux

| Mécanisme | Chemin | Ce qu'il fait | Limite constatée |
|---|---|---|---|
| `AutomationRule` (ADR-425) | `app/Core/Automation/AutomationRule.php`, `AutomationRunner.php`, `automation:run` | Pilotage Platform des commandes planifiées | Sans `company_id` ; seuls `AutomationRunner` et sa commande l'utilisent ; l'ordonnanceur effectif est `ScheduledTaskRegistry`. |
| `ScheduledTaskRegistry` | `app/Core/Automation/ScheduledTaskRegistry.php` (729 lignes) | Seul ordonnanceur ; détecteurs déjà présents : `documents:check-expiration`, `documents:auto-remind`, `workforce:detect-presence-incidents` (ADR-903), `workforce:discipline-automation` (ADR-962.84), `workforce:escalate-requests`, `billing:check-trial-expiring` | Chaque détecteur agit seul, sans contrat commun de proposition. |
| `WorkflowRule` (ADR-437) | `WorkflowRule.php`, `WorkflowTriggerRegistry.php`, `ConditionEvaluator.php` (10 opérateurs, ET), `ActionExecutor.php` (`send_notification`, `webhook` via `OutboundUrlGuard`, `log`), `WorkflowDispatcher.php`, `Jobs/ProcessWorkflowJob.php` (`CompanyContext::runFor`) | Déclencheur → conditions → actions, par société, quotas par plan | Déclencheurs enregistrés dans `AppServiceProvider.php:171-193` (5 sujets), **pas dans les manifestes** contrairement à ADR-437 ; branché sur `SseRealtimePublisher.php:69` (`EventEnvelope`), **pas sur l'outbox ADR-868** ; **aucun acteur** dans `$fillable` ; aucun `AuditLogger` dans le job ni l'exécuteur (seul `WorkflowExecutionLog`) ; interface masquée (`WorkflowsModule.php:20-23`, DP-16 = a). |
| `DomainEvent` / `LiveEvents` (ADR-868) | `app/Core/Live/` ; consommateurs `BroadcastConsumer`, `WebhookConsumer` (`AppServiceProvider.php:151-152`) | Outbox transactionnelle, séquence par société, audience, **sans donnée personnelle** | Aucun consommateur « détection ». |
| `AiStandingOrder` (ADR-872, niveau 3) | `app/Modules/Core/Assistant/AiStandingOrder.php`, `StandingOrderService.php` | Un administrateur pré-autorise **un** outil déterministe non sensible, plafond par passage, agit en tant que son créateur, droits revérifiés, « Suspendre l'IA » | Le seul mécanisme qui modélise déjà une **autorisation préalable** ; limité aux outils IA de niveau 3. |
| `AiDraft` (niveau 2) | `AiDraft.php` (`tool`, `kind`, `payload`, `status`, `origin`) | Brouillon typé appliqué par une personne | Propre à l'assistant. |
| `AiToolRegistry` | `app/Modules/Core/Assistant/AiToolRegistry.php` (et non `app/Core/Ai`) | Niveaux 1-3, permission, module, `EXCLUDED_FROM_AUTOMATION` (`planning.publish`, `leave.decide`, `contract.sign`, `payroll.send`…), journal `ai_tool_calls` | Pas d'`AuditLogger`. |
| Passerelle IA | `app/Core/Ai/AiGatewayManager.php` (`adapterForCapability`), adaptateurs Ollama / Anthropic / Null, `AiQuotaManager`, `AiRequestLog` | Choix du fournisseur, quota | `complete($prompt, $options)` : `company_id` **facultatif** (`OllamaAiAdapter.php:203,236`) ; le journal est écrit par chaque appelant (`AssistantService.php:134`, `TemplateReviewAssistant.php:44`) : rien n'impose le rattachement. |
| Exposition | `DecisionProvider` (ADR-912), `HomePriorityProvider` (ADR-776) | « À décider », « À traiter » | Patron d'exposition prêt. |
| Règles | `app/Core/Markets/MarketRuleSet.php` (`effectiveReviewStatus()`), `app/Core/Rules/RuleReviewStatus.php` | Statut de relecture effectif | Base du refus d'appliquer une règle non relue. |

Deux bus coexistent (`EventEnvelope`/SSE et `DomainEvent`/outbox) et trois journaux (`WorkflowExecutionLog`, `ai_tool_calls`, `AuditLogger`).

## 2. Décision

### 2.1 Principe

Un **contrat de pipeline unique en neuf étapes**, implémenté par les pièces existantes. On normalise les **interfaces entre étapes**, pas les moteurs. Chaque raccordement est un adaptateur, livré par phase avec son GO ; aucun mécanisme n'est supprimé par cet ADR.

### 2.2 Les étapes

| Étape | Définition | Implémentation (existant → ajout) |
|---|---|---|
| 1. **Signal** | Fait vérifiable, daté, scopé société, sans donnée personnelle | `DomainEvent` (outbox). Les détecteurs planifiés publient leur résultat en `DomainEvent` (`detected.*`). Le bus SSE reste la source de `WorkflowRule` jusqu'à la phase P2. |
| 2. **Détection** | Règle **déterministe** qui retient un signal | `ConditionEvaluator`, détecteurs de module (`PresenceIncidentDetector`, règles Discipline), `MarketRuleSet` **validé** seulement. Ajout : `ProposalSignalConsumer` (`LiveConsumer`) enregistré dans `LiveDispatcher`. |
| 3. **Évaluation** | Périmètre, permission du destinataire, classe d'autonomie (§2.3), statut de la règle | Ajout : `ProposalEvaluator` ; lit `effectiveReviewStatus()`, la classe déclarée du type d'action (§12.1), l'autorisation préalable, les plafonds. |
| 4. **Recommandation** | Motif lisible : fait, source, règle et version | Texte déterministe par défaut ; formulation IA facultative, étiquetée « Proposé », traitée comme non fiable. |
| 5. **Proposition** | Brouillon typé et motivé, jamais exécuté | Ajout : `Proposal` (généralisation d'`AiDraft`) ; exposé par un `DecisionProvider` (à valider) ou un `HomePriorityProvider` (alerte en lecture seule). |
| 6. **Autorisation** | Préalable (règle autorisée) ou à l'unité (validation humaine) | Préalable : `WorkflowRule` et `AiStandingOrder` portent l'autorisation, complétés d'un `authorised_by`. À l'unité : endpoint du module, avec ses permissions. |
| 7. **Exécution** | Le **use case du module**, comme pour un humain, sous acteur explicite | `ActionExecutor` reçoit une action `propose` ; aucune exécution par l'IA. |
| 8. **Vérification du résultat** | Relecture de l'état après exécution ; succès, échec, partiel | Ajout : `ProposalOutcome` ; idempotence par clé ; coupe-circuit. |
| 9. **Registre de valeur** | Événements **vérifiables** liés à une proposition aboutie | Ajout : `ValueRecord` ; jamais d'estimation IA ni de montant supposé. |

### 2.3 Classes d'autonomie : par conséquence et autorisation préalable

*(Réécrit le 2026-12-16, §12 : la classe dépend de la conséquence de l'action et de l'existence d'une autorisation préalable, **pas du domaine métier**. L'ancienne règle « domaines sensibles toujours A2 » est abandonnée.)*

- **A0 — Observer** : mesurer, détecter, alerter. Aucun effet sur les données ni sur les droits ; une alerte ou une ligne « À traiter ».
- **A1 — Automatiser** : règle **déterministe**, **pré-autorisée** par une personne détenant la permission de l'action, dans un périmètre contrôlé (§12.2). S'exécute sans validation humaine par occurrence, avec ou sans IA disponible. Une automatisation déterministe déjà autorisée **ne redevient jamais manuelle**, quel que soit son domaine (paie, facturation, documents) : rappel planifié, prélèvement récurrent déjà autorisé, notification opérationnelle ou réglementaire configurée, création d'un brouillon, application à sa date d'une décision déjà prise et signée.
- **A2 — Proposer et faire valider** : la conséquence exige une **décision humaine explicite** à l'unité : décision disciplinaire, modification d'un contrat, nouvelle dépense, suppression exceptionnelle, émission d'une action de `AiToolRegistry::EXCLUDED_FROM_AUTOMATION` (`app/Modules/Core/Assistant/AiToolRegistry.php:22`, « always needs a human »). La préparation peut être automatique (A1) ; la décision reste humaine.
- **A3 — Interdire** : hors permission, hors politique ou hors loi : automatiser une action de `EXCLUDED_FROM_AUTOMATION` ; appliquer avec effet une règle non relue ; supprimer sur une durée non qualifiée (ADR-985) ; ajouter un signal nominatif sans décision et AIPD (§2.5) ; exécuter depuis une sortie IA sans autorisation (§2.4).

La classe est fixée **par type d'action dans le code** (table §12.1), jamais calculée par l'IA ni par la règle elle-même.

### 2.4 Place de l'IA

L'IA peut formuler une recommandation et produire un brouillon **en tant que l'utilisateur** (patron `AssistantService` : le modèle planifie, Leezr exécute ce que l'utilisateur peut faire, résultat minimisé). Elle n'est **jamais l'autorité métier** : elle ne décide ni l'applicabilité d'une règle, ni la classe d'autonomie, ni l'exécution. Sa sortie est validée par schéma ; un champ inconnu ou hors périmètre est rejeté. Sans fournisseur IA, le pipeline fonctionne entièrement (A0-A2 déterministes). Fournisseur externe : seulement après qualification R1 (sous-traitant, DPA).

### 2.5 Surveillance nominative

Un signal nominatif de comportement (« activité inhabituelle », « anomalie de pointage » au-delà de l'écart au planning déjà traité) relève de la surveillance des salariés : **décision du propriétaire + AIPD** avant toute détection. Les détections nominatives existantes (incidents de présence ADR-903, dossiers Discipline ADR-962.84) sont inventoriées dans l'AIPD ; elles ne sont **pas étendues** et aucun nouveau signal nominatif n'est ajouté sans cette décision.

### 2.6 Règles juridiques

Seule une règle dont `effectiveReviewStatus()` vaut validé peut fonder une détection à effet. Une règle non relue produit au mieux une proposition A2 marquée « règle non relue — suggestion », jamais une exécution, jamais l'étiquette « validé ».

### 2.7 Garde-fous Tenant (toute action non humaine)

1. **Acteur explicite** : `actor_type` (`user` | `rule` | `standing_order` | `system`) et `actor_id`, l'auteur de l'autorisation étant toujours tracé. Comble l'absence d'acteur dans `WorkflowRule`.
2. **`company_id` issu du contexte** (`CompanyContext::runFor`), jamais du payload, de l'événement brut ni de la sortie IA.
3. **Permission vérifiée à l'exécution** (patron `StandingOrderService` : un droit perdu arrête l'action).
4. **Audit sans donnée personnelle** : `AuditLogger::logCompany` par exécution (identifiants techniques, comptes, règle et version).
5. **Conséquence couverte** : un effet irréversible ou engageant (droits, argent, contrat) non couvert par l'autorisation préalable relève d'A2.
6. **Plafonds et coupe-circuit** : par règle, par société et par jour (`max_executions_per_day`, `cooldown_minutes` existants), plus un coupe-circuit qui suspend une règle après N échecs ou un volume anormal ; « Suspendre l'automatisation » par société, comme « Suspendre l'IA ».
7. **Sortie IA non fiable** : jamais une clé, un identifiant de société ou une destination n'est pris dans une sortie IA ; appels sortants via `OutboundUrlGuard`.

### 2.8 Convergence sans migration prématurée

- **P0** : contrat des étapes, invariants, signaux en lecture seule (A0) depuis les détecteurs existants.
- **P1** : entité `Proposal` ; `AiDraft` devient un **type** de proposition par adaptateur (table conservée).
- **P2** : déclencheurs de `WorkflowRule` déclarés dans les manifestes ; pont `LiveConsumer` en double exécution contrôlée avant de quitter le bus SSE ; action `propose` ; acteur et audit ajoutés ; workflows Company réintroduits (DP-16) sur cette base.
- **P3** : `AiStandingOrder` devient une autorisation A1 du pipeline (outils déterministes non IA compris).
- **`AutomationRule`** : reste un outil de pilotage Platform, jamais un mécanisme Company ; son retrait au profit de `ScheduledTaskRegistry` est une question séparée.

## 3. Modèle de données (esquisse)

```php
// Proposal (BelongsToCompany)
company_id, type, source_kind /* domain_event|detector|workflow|assistant */, source_ref,
rule_key, rule_version, rule_review_status, autonomy_class /* A0|A1|A2 */,
motivation /* clé i18n + paramètres non personnels */, payload /* brouillon typé, schéma par type */,
subject_ref /* identifiant technique, jamais de nom */, audience /* permission + périmètre */,
status /* open|accepted|rejected|expired|executed|failed */, decided_by, decided_at,
actor_type, actor_id, idempotency_key, expires_at

// ProposalOutcome : proposal_id, verified_at, result /* succeeded|failed|partial */, evidence_event_id
// ValueRecord (BelongsToCompany) : proposal_id, kind /* contract_renewed_before_end, missing_document_supplied… */,
//   evidence_event_id (DomainEvent ou audit), occurred_at — aucune valeur monétaire estimée
```

## 4. Flux

1. **Contrat arrivant à échéance** : détecteur → `DomainEvent detected.contract_expiring` → évaluation (domaine contrat = A2) → proposition « Préparer l'avenant » dans « À décider » des détenteurs de la permission → validation par l'endpoint Contrats → vérification → `ValueRecord contract_renewed_before_end`.
2. **Document obligatoire manquant** : règle A1 autorisée → rappel interne plafonné, audité → document déposé → `ValueRecord missing_document_supplied`.
3. **Stockage proche de la limite** : A0 (alerte), la vente éventuelle restant une dépense A2 → ligne « À traiter » (et, côté commercial, ADR-987).
4. **Assistant** : question → brouillon `Proposal` (type `ai_draft`) → application par une personne.

## 5. Lentilles appliquées

**leezr-architect** : `Proposal`, `ProposalEvaluator`, `ProposalSignalConsumer` dans `app/Core/Automation/` (infrastructure, ADR-562) ; les détecteurs et types de proposition restent dans les modules ; un seul bus cible (outbox ADR-868) ; aucun second moteur de règles ; contrôleurs ≤ 250 lignes. Dette : `AiToolRegistry` vit dans un module mais sert de registre transverse ; déclencheurs hors manifestes.

**leezr-tenant-guardian** (core + Workforce) : garde-fous §2.7 ; aucune règle légale inventée (§2.6) ; aucune donnée salarié dans `DomainEvent`, `Proposal.motivation`, audit ou registre de valeur ; propositions filtrées par société **et** permission/périmètre du lecteur (ADR-786) ; webhooks via `OutboundUrlGuard`.

## 6. Reste décision propriétaire

Surveillance nominative et AIPD ; pilote IA externe ; relecteurs juridiques ; table de classification définitive (§12.1) ; seuils du coupe-circuit ; réintroduction des workflows Company ; contenu et diffusion du rapport du registre de valeur.

## 7. Invariants et tests à ajouter (plus tard)

- `AiCallRequiresCompanyId` : tout appel d'adaptateur IA hors usage Platform déclaré porte un `company_id` et produit un `AiRequestLog` rattaché.
- `AutonomousActionAudited` : toute exécution A1 produit une entrée `AuditLogger` avec acteur, règle et version, sans donnée personnelle.
- `NoAiExecution` : aucun chemin ne passe d'une sortie IA à un use case d'écriture sans `Proposal` validée.
- `AutonomyClassFixedPerActionType` : chaque type d'action a une classe déclarée (§12.1) ; décision disciplinaire, modification de contrat, nouvelle dépense, suppression exceptionnelle ne peuvent être classées A1.
- `AuthorisedAutomationStaysAutomatic` : les tâches A1 de §12.1 s'exécutent sans validation par occurrence (non-régression).
- `A1RequiresAuthorisationScopeCapKillSwitch` : une automatisation A1 sans auteur d'autorisation, périmètre, plafond ou coupe-circuit est refusée à l'enregistrement.
- `UnvalidatedRuleNeverExecutes`.
- `PermissionCheckedAtExecution` : droit retiré entre autorisation et exécution → refus.
- `CompanyIdFromContext` : `company_id` jamais lu dans un payload ou une sortie IA.
- `CircuitBreakerTrips`.
- `ValueRegisterOnlyVerifiedEvents` : chaque `ValueRecord` référence un événement existant de la même société.
- `WorkflowTriggersDeclaredInManifests` (P2), `OutboundCallsUseUrlGuard`, `NoNominativeSignalWithoutDecision`.

## 8. Alternatives rejetées

- **Réécriture en un moteur unique** : risque élevé, sans gain.
- **Validation humaine de toute automatisation** : contraire à l'arbitrage n° 12.
- **IA décisionnaire** : contraire à l'arbitrage n° 12 et à ADR-872.
- **Moteur externe (n8n, Zapier)** : déjà rejeté par ADR-437.
- **Valeur estimée en euros par l'IA** : non vérifiable (arbitrage n° 13).

## 9. Risques

- Double exécution pendant la bascule de bus → clé d'idempotence.
- Fatigue de propositions → plafonds par lecteur, expiration, priorité aux faits.
- Glissement d'A2 vers A1 → classe fixée par type dans le code et invariant.
- Fuite par motivation → clés i18n et paramètres non personnels.
- Surveillance de fait → §2.5.

## 10. Critères de réception

1. Chaque proposition affiche motif, source, règle et version ; validée ou refusée, elle est auditée.
2. 0 appel IA sans `company_id` (invariant vert).
3. Une automatisation A1 tourne sans IA ni validation unitaire, plafonnée et auditée ; un droit retiré l'arrête.
4. Aucune action A2 (décision disciplinaire, modification de contrat, nouvelle dépense, suppression exceptionnelle) exécutée sans validation humaine ; les A1 de §12.1 restent automatiques (tests par type d'action).
5. Une règle non relue n'exécute rien et n'est jamais affichée « validée ».
6. Registre de valeur alimenté uniquement par des événements existants ; recette multi-sociétés sans fuite.
7. Recette sur clone MySQL, plusieurs sessions, temps réel.

## 11. Questions ouvertes

1. ~~Rappels `documents:auto-remind` : A1 par défaut ?~~ Tranché : A1, l'autorisation étant la configuration des relances par la société (§12.1).
2. `Proposal` remplace-t-elle à terme la table `ai_drafts` (contract) ou la garde comme vue ?
3. Le registre de valeur est-il visible des managers ou seulement des administrateurs ?
4. `AiToolRegistry` doit-il migrer vers `app/Core/Ai` (registre transverse) ?
5. Quel seuil et quelle fenêtre pour le coupe-circuit ?

## 12. Compléments — réception ChatGPT 2026-12-16

### 12.1 Classification des actions existantes (code vérifié, `app/Core/Automation/ScheduledTaskRegistry.php` sauf mention)

| Action | Source | Classe | Motif |
|---|---|---|---|
| Détection d'incidents de présence | `workforce:detect-presence-incidents` (ADR-903) | A0 | Constat et alerte ; nominatif : périmètre AIPD (ADR-985 §11.7), aucune extension |
| Alertes et leur escalade | `alerts:evaluate`, `alerts:escalate` (ADR-469) | A0 | Notification d'un fait |
| Essai ou carte arrivant à échéance | `billing:check-trial-expiring`, `billing:check-expiring-cards` | A0 | Avertissement |
| Relances de documents | `documents:auto-remind` (tiers configurables, ADR-760) | A1 | Rappel planifié configuré par la société |
| Relances et escalades de demandes | `workforce:escalate-requests` (ADR-873), `workforce:sweep-absence-justifications` | A1 | Rappel planifié |
| Rappels de facturation | `billing:send-reminders` (ADR-964.4) | A1 | Notification configurée |
| Renouvellement, prélèvements SEPA échus, relance d'impayés | `billing:renew`, `billing:collect-scheduled` (marquée `sensitive`), `billing:process-dunning` | A1 | Récurrence et mandat déjà autorisés par le contrat ; exécution manuelle depuis le cockpit sous confirmation et permission dédiée (`ScheduledTaskRegistry::isSensitive`, `AutomationController.php:82`) |
| Avenants signés à leur date, départs datés, activations programmées | `workforce:apply-amendments` (ADR-867), `workforce:apply-departures` (ADR-940), `modules:execute-due` | A1 | Décision humaine déjà prise ; exécution déterministe, revérifiée, idempotente |
| Acquisition des congés | `leave:accrue` | A1 | Calcul réglementaire déterministe, sous réserve de règles validées (§2.6) |
| Dossier disciplinaire préparatoire | `workforce:discipline-automation` (ADR-962.84) | A1 (brouillon) | Ouvre un dossier, sans convocation ni décision ; nominatif : périmètre AIPD |
| Sanction, convocation, décision disciplinaire | module Discipline | A2 | Décision sur la personne |
| Proposition d'avenant, renouvellement de contrat | flux §4.1 | A2 | Modification de contrat |
| Activation payante, capacité, changement de plan | ADR-986 §12, ADR-987 | A2 | Nouvelle dépense (`billing.manage`) |
| Purges de rétention | `referrals:purge`, `workforce:purge-time-positions`, `devices:prune`, `company-exports:prune` | A1 sous politique autorisée | ADR-985 §2.3 ; suppression exceptionnelle = A2 renforcée |
| Ordres permanents de l'assistant | `assistant:run-orders` (ADR-872) | A1 | Outil déterministe niveau 3 pré-autorisé, plafonné, suspendable |
| Actions `WorkflowRule` `send_notification`, `webhook`, `log` | `ActionExecutor` (ADR-437) | A1 | Configurées par un détenteur de la permission ; webhook via `OutboundUrlGuard` |
| `planning.publish`, `leave.decide`, `contract.sign`, `payroll.send`… | `AiToolRegistry.php:22` | A2 ; leur automatisation = A3 | « Always needs a human » |

### 12.2 Conditions d'une automatisation A1

1. **Autorisation préalable** : auteur identifié détenant la permission de l'action, horodatage, version de la règle autorisée ; perte du droit = arrêt (patron `StandingOrderService`).
2. **Périmètre** : société (contexte, jamais payload), population ou objets visés, types d'action permis.
3. **Expiration facultative** : date au-delà de laquelle l'autorisation tombe.
4. **Plafonds** : par passage, par jour, par société (existants : `max_executions_per_day`, `cooldown_minutes` de `WorkflowRule.php:31-32`, plafond par passage d'`AiStandingOrder`).
5. **Audit** : `AuditLogger::logCompany` par exécution (acteur `rule`/`standing_order`/`system`, autorisation d'origine), sans donnée personnelle.
6. **Coupe-circuit** : par règle (N échecs, volume anormal), par société (« Suspendre l'automatisation », comme « Suspendre l'IA »), et global Platform (désactivation d'une tâche depuis le cockpit, `AutomationController.php:186`).

### 12.3 IA

L'IA (Ollama ou autre) n'a **aucun droit d'exécution implicite** et n'est **jamais une autorité indépendante** : elle ne crée ni n'élargit une autorisation A1, ne classe pas une action, ne lève pas un plafond. Elle formule et rédige ; ce qui s'exécute est soit une A1 autorisée par une personne, soit une A2 validée par une personne.

### 12.4 Constats reportés dans la mission R6

1. **IA sans `company_id` imposé** : `complete($prompt, $options)` lit `company_id` dans les options (`app/Core/Ai/Adapters/OllamaAiAdapter.php:203,236`) ; le journal dépend de chaque appelant. Invariant `AiCallRequiresCompanyId` (§7), et `nullOnDelete` du journal traité par R1 (ADR-985 §11.7).
2. **`WorkflowRule`** : déclencheurs enregistrés en dur (`app/Providers/AppServiceProvider.php:171-193`), pas dans les manifestes ; branché sur le bus SSE, pas sur l'outbox ADR-868 ; aucun acteur dans `$fillable` (`app/Core/Automation/WorkflowRule.php:23`) ; aucun `AuditLogger` dans le job ni l'exécuteur. Traités en P2 (§2.8), avec l'autorisation A1 (§12.2).
