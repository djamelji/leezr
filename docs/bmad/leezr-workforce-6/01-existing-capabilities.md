# Workforce 6.0 · 01 — Capacités existantes (audit ciblé)

> **Périmètre** : relevé ciblé du code au commit `676cfb34` (DEV), par recherche dans le dépôt, sans relecture massive de BMAD.
> **Méthode** : chaque ligne cite le code qui la prouve. Une capacité seulement décrite dans un ADR n'est pas comptée comme existante.
> **Légende** : **E** existant et utilisable tel quel · **R** réutilisable comme socle d'une capacité 6.0 · **A** à améliorer · **M** manquant · **D** redondant ou à requalifier.

## 1. Synthèse

Leezr possède déjà presque toutes les **briques** d'une suite RH connectée. Il lui manque l'**ouverture vers l'extérieur** et la **collaboration concurrente** :

- **Points forts** : un domaine RH riche (salariés, contrats, planning réversible, temps, congés, documents, signature, bulletins), une gouvernance modulaire (manifestes, dépendances, droits), une passerelle IA gouvernée et un transport temps réel abstrait.
- **Manques structurants** :
  - aucune API externe ;
  - aucune identité machine ;
  - aucun registre d'identifiants externes ;
  - aucun moteur de synchronisation ;
  - aucun verrouillage optimiste ;
  - des webhooks sortants non signés et sans protection SSRF.
- **Point d'alerte** : un moteur de calcul de paie et de cotisations françaises existe déjà (`PayrollCalculationEngine`, DSN). La mission 6.0 doit le **requalifier**, pas l'étendre (voir [09](09-payroll-and-leave-funds.md)).

## 2. Inventaire

### 2.1 Personnes, comptes, organisation

| Capacité | Preuve dans le code | État | Note |
|---|---|---|---|
| Employees (fiche RH, avec ou sans compte) | `app/Core/Workforce/Employee.php`, `EmployeeNumbering` | **E** | ADR-759/795 : fiche sans compte, matricule |
| Users, Memberships, rôles Company | `app/Core/Models/User.php`, `app/Company/RBAC/*` | **E** | ADR-816/840 : moindre privilège |
| Interface Personnes unique | `PeopleListReadModel`, `/company/people` | **E** | ADR-864, déployé sur DEV |
| Postes (exigences), services, sites | `JobRole`, `Department`, `WorkLocation` | **E** | Le poste porte les exigences (ADR-817) ; pas d'objet « équipe » distinct du service |
| Contrats de travail | `EmploymentContract`, module `workforce_contract` | **E** | Brouillon, annulable, signature |
| Import collaborateurs (CSV, aperçu) | `EmployeeImportDrawer`, `/workforce/employees/import` | **R** | Socle d'un import générique « simulation avant import » |
| Export collaborateurs | `/workforce/employees/export` (`workforce.export`) | **R** | Périmètre RH appliqué |

### 2.2 Planning, temps, congés

| Capacité | Preuve | État | Note |
|---|---|---|---|
| Shifts brouillon / publiés / annulés | `Shift.php` (`draft`, `published`, `cancelled`), `published_at` | **E** | Publication explicite |
| Quatre vues de planning (semaine, jour, postes, mois) | `pages/company/workforce/planning/{_PlanningCalendar,_PostsView,_MonthView}.vue` | **E** | ADR-735 ; repli automatique au-delà de 60 collaborateurs |
| Opérations réversibles (annuler, rétablir) | `PlanningOperation` (ADR-722) | **R** | Base naturelle de l'historique collaboratif |
| File de notifications de planning | `PlanningNotificationOutbox` | **R** | Motif *outbox* déjà en place |
| Remplacements | `ShiftReplacementController`, `CreateReplacementShiftUseCase`, `replaces_shift_id` | **E** | Remplacement initié par le manager |
| Échanges de shifts entre salariés | — | **M** | Pas de demande d'échange ni d'acceptation par le pair |
| Modèles de semaine, couverture, compétences | `WeekTemplate`, `CoverageRequirement`, `CoverageCategory` | **E** | Audit Smart Planning (ADR-705) |
| Contrôles légaux du temps de travail | `ShiftRuleValidator` (moteur unique, ADR-797/799) | **E** | Déterministe, conforme à la règle 6.0 |
| Pointage, pauses | `TimeEntry`, `TimeEntryBreak` | **E** | |
| Feuilles de temps et validation | `TimesheetPeriod`, `TimesheetLine`, droit `timesheet_approve_team` | **E** | ADR-697→700 ; concurrence atomique sur la validation |
| Exports temps (pointages, pauses, prévu/réalisé, absences) | `Workforce/Exports/TimeExportService.php` | **R** | ADR-844 : aperçu puis CSV, périmètre, journal → base du flux « variables de paie » |
| Congés (demandes, soldes, grand livre) | `LeaveRequest`, `LeaveLedgerEntry`, `LeaveBalanceCache`, module `workforce_leave` | **E** | Grand livre avec contre-passation (`StornoLedgerEntryUseCase`) |
| Verrouillage optimiste (version, 409) | — | **M** | Aucune colonne de version ; verrous pessimistes ponctuels seulement (`lockForUpdate` dans Signature, Parrainage, Organisation) |

### 2.3 Paie

| Capacité | Preuve | État | Note |
|---|---|---|---|
| Cycles de paie, lignes, cumuls annuels | `PayrollRun`, `PayrollLine`, `PayrollYtdSnapshot` | **D** | Utile comme **pré-paie** (collecte et contrôle des variables) |
| Calcul de cotisations françaises | `PayrollCalculationEngine` (334 lignes : réductions RGDU, régularisations, anomalies), `ConventionCollectiveRule`, `CompanyPayrollRuleOverride` | **D** | **Moteur artisanal** : contraire à la règle 6.0, aucune conformité certifiée (mémoire E3-B). À geler. |
| DSN | `DsnDeclaration`, `Core/Workforce/Dsn`, `DsnDeclarationController` | **D** | La DSN relève du logiciel de paie certifié. À requalifier en export des données, ou à retirer. |
| Import de bulletins (PDF multipage, rapprochement déterministe) | DMS M5 → M5.2 (ADR-764), `PublishedPayslipController` | **R** | **Retour de paie** par fichier déjà résolu, à brancher sur les connecteurs |
| Mes bulletins (portail) | `PublishedPayslipController` | **E** | |

### 2.4 Documents, signature, portail

| Capacité | Preuve | État | Note |
|---|---|---|---|
| Coffre documentaire, versions, demandes, campagnes | `app/Core/Documents/*` (`DocumentVersion`, `DocumentRequest`, `DocumentCampaign`) | **E** | |
| Confidentialité documentaire | `DocumentConfidentiality` | **R** | Base de la classification de sensibilité pour l'API |
| Pipeline d'analyse, antivirus | `DocumentProcessingPipeline`, quarantaine *fail-closed* (ADR-796.1) | **R** | À appliquer aux fichiers reçus des partenaires |
| Signature (interne et externe) | `Signature/Providers/Contracts/SignatureProviderAdapter.php`, `ExternalSignatureAdapter` | **R** | **Modèle d'adaptateur de référence** : webhook HMAC, anti-rejeu, idempotence (ADR-765) |
| Portail salarié (Mon espace, Mon activité, Mes bulletins) | `pages/company/workforce/me.vue`, `/profile/space` | **E** | ADR-769 |
| Dossier d'intégration sans compte (jeton) | Onboarding public (ADR-796) | **R** | Base d'un accès « partenaire externe » limité |

### 2.5 Notifications, automatisation, temps réel, IA

| Capacité | Preuve | État | Note |
|---|---|---|---|
| Notifications in-app et e-mail, préférences par sujet | `NotificationDispatcher` (in_app + SSE + mail), `NotificationTopicRegistry`, `NotificationPreference` | **R** | Canal unique à étendre (SMS, push, WhatsApp, envoi probant) |
| SMS, push, WhatsApp | — | **M** | Aucun fournisseur |
| Envoi probant, LRE | — | **M** | |
| Règles d'automatisation Company (déclencheur → conditions → actions) | `WorkflowDispatcher`, `WorkflowTriggerRegistry`, `ConditionEvaluator`, `ActionExecutor`, `WorkflowExecutionLog` ; routes `/workflows` (`automations.manage`) | **A** | Seulement 5 déclencheurs (`document.updated`, `members.changed`, `modules.changed`, `plan.changed`, `rbac.changed`) et 3 actions (`send_notification`, `webhook`, `log`) |
| **Action « webhook » sortante** | `ActionExecutor::executeWebhook` | **A (risque)** | Aucune signature, aucun secret, **aucune protection SSRF** : n'importe quelle URL valide, y compris `127.0.0.1` ou `169.254.169.254`, peut être appelée par une Company qui a `automations.manage`. Prérequis P0 du lot 6 ([12](12-security-compliance.md) §3). |
| Tâches planifiées supervisées | `ScheduledTaskRegistry`, `SchedulerHeartbeat`, `AutomationSupervisor` | **R** | Base des synchronisations planifiées |
| Temps réel | `app/Core/Realtime` : `EventEnvelope`, `TopicRegistry`, `SseRealtimePublisher`, transports `PubSub` (Redis) et `Polling` | **R** | SSE : un flux occupe un worker FPM (ADR-827), DEV plafonné à 1. Pas de WebSocket ni de présence. |
| Reverb, Echo | — (absents de `composer.json` et `package.json`, `BROADCAST_CONNECTION=log`) | **M** | |
| Passerelle IA gouvernée | `app/Core/AI` : `AiGatewayManager`, `AiPolicy`, `AiPolicyResolver`, `AiQuotaManager`, `AiRequestLog` ; adaptateurs Anthropic, Ollama, Null | **R** | Politique, quotas et journal déjà présents : l'assistant RH s'y branche |

### 2.6 Gouvernance, plateforme, ouverture

| Capacité | Preuve | État | Note |
|---|---|---|---|
| Manifeste de module | `ModuleManifest` : `requires`, `minPlan`, `compatibleJobdomains`, `permissions`, `bundles`, `marketplace`, `commercialStatus`, `contributions`, `setup`, `dataNeeds` | **R** | Il manque `type: integration`, les marchés compatibles, le fournisseur et les capacités de flux ([03](03-module-architecture.md)) |
| Activation, dépendances, *dependents* | `ModuleActivationEngine`, `CompanyModuleActivationReason` | **E** | Activation en cascade déjà gérée |
| Droits commerciaux | `EntitlementResolver` (5 contrôles), `addon_pricing` par siège, `ModuleCommercialPolicy` | **E** | |
| Plans | `PlanRegistry` : `starter`, `pro`, `business` | **E** | Les offres Free et Enterprise citées dans la mission n'existent pas ([13](13-pricing-packaging.md)) |
| Markets | `app/Core/Markets` (`Market`, `MarketRuleSet`, `LegalStatus`, `FxRate`) | **E** | Un seul marché actif (FR) |
| JobDomain unique par Company | `companies.jobdomain_key` | **E** | Règle respectée |
| SystemSync | `system:sync`, référence à trois points (ADR-832) | **E** | Le catalogue des fournisseurs pourra être synchronisé de la même façon |
| Journaux d'audit, différentiel | `AuditLogger`, `CompanyAuditLog`, `PlatformAuditLog`, `DiffEngine` | **R** | `DiffEngine` sert directement à la comparaison avant écriture et au 409 |
| RBAC Platform (lecture et écriture séparées) | `platform.permission:manage_x,view_x` (ADR-863) | **E** | Modèle à reprendre pour les pages Intégrations |
| Webhooks entrants idempotents, file des rejets | `Core/Billing/WebhookEvent`, `BillingWebhookDeadLetter` (Stripe) | **R** | À généraliser hors facturation |
| Adaptateurs de fournisseurs | `PaymentGatewayManager` → `PaymentProviderAdapter`, `SignatureProviderAdapter`, `AiProviderRegistry` | **R** | Trois implémentations du même motif : le connecteur sera le quatrième |
| Jetons d'API | Sanctum installé, `HasApiTokens` sur `User` ; aucun jeton émis (seulement des jetons de réinitialisation de mot de passe) | **M** | Aucune identité machine ; un jeton lié à un utilisateur n'est pas acceptable pour une intégration |
| API externe versionnée | aucune route `v1` ; `/api/*` = SPA Company par cookie, `/api/platform/*` = Platform, `/api/public/*` = public limité | **M** | `/api/v1` est libre ([06](06-public-api.md)) |
| Registre d'identifiants externes, mapping, synchronisation | — | **M** | Cœur du lot 6 |
| Notes de frais | — (seule mention : un libellé dans `WorkforceModule`) | **M** | Extension, soumise à l'arbitrage doctrinal (D-1) |

## 3. Redondances et dettes à traiter avant d'étendre

1. **Moteur de paie artisanal** : `PayrollCalculationEngine`, la DSN et les règles de convention dépassent la règle 6.0. Ils sont à geler et à requalifier en pré-paie (décision D-4).
2. **Webhook sortant non sécurisé** dans les automatisations : à remplacer par le service d'envoi de webhooks du lot 6, jamais à dupliquer.
3. **Trois motifs d'adaptateur** (paiement, signature, IA), écrits à des moments différents. Le connecteur doit reprendre le contrat commun sans créer un quatrième style.
4. **Temps réel SSE limité par FPM** : toute fonction collaborative généralisée doit d'abord trancher la question du transport ([04](04-collaboration-realtime.md)).
5. **Doctrine** : `app/Core/Workforce/*` héberge le métier RH dans le Core, ce que la règle d'or d'ADR-562 interdit (dette connue). Workforce 6.0 ne doit **pas** y ajouter de code ; le nouveau code va dans `app/Modules/*`.

## 4. Conclusion de l'audit

Il n'y a **aucun deuxième moteur à créer** pour les fonctions suivantes, qui existent déjà :

- planning ;
- contrôles légaux ;
- congés ;
- temps ;
- documents ;
- signature ;
- notifications ;
- automatisation ;
- IA ;
- temps réel ;
- modules.

Le travail 6.0 se répartit ainsi :

- **compléter** : versions et conflits, échanges de shifts, déclencheurs métier ;
- **ouvrir** : API, identités machine, webhooks signés, synchronisations ;
- **requalifier** : la paie ;
- **habiller** : planning visuel, cockpit, centre des intégrations.
