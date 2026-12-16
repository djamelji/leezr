# ADR-985 — R1 « Conformité by Design » : registre des catégories, rétention sourcée, purge prévisualisée, droits, acceptations, sous-traitants

**Statut** : PROPOSÉ (conception seule, aucune implémentation) — 2026-12-16
**Directive** : ChatGPT (architecte principal), R1 de `docs/bmad/ROADMAP-LEEZR-PRODUCT-COMPLETION.md` (ligne 46).
**Relectures appliquées** : leezr-architect (frontière Core ADR-562, un seul chemin ADR-802, conformité ADR) et leezr-tenant-guardian (scoping `company_id`, profil Workforce : aucune règle légale inventée). Hiérarchie : décisions propriétaire > gouvernance/invariants > ADR > mission. Un conflit est signalé, jamais contourné.

## 1. Contexte

Leezr stocke des données personnelles sensibles (NIR, bulletins, contrats, pièces, pointage, positions) pour des Companies, et ses propres données commerciales. Les briques existent mais sont dispersées :

| Existant | Chemin | Constat |
|---|---|---|
| Rétention par marché | `config/company_lifecycle.php` (`retention.markets => []`, exemple `'basis' => 'to be decided'`) | Vide par conception : rien n'est supprimé (ADR-845). C'est la bonne règle de sûreté, à conserver. |
| Extraction Company | `app/Modules/Core/DataExport/*`, routes `api/company/data-extracts` (`routes/company.php:216-222`), vue Platform (`routes/platform.php:148-150`) | Export complet/partiel, ticket à usage unique, ADR-974/982. Base de la portabilité. |
| Nettoyage sûr | `CompanyDataExportCleaner` (ADR-974.6) | Modèle de référence : dry-run identique au réel, « dans le doute, garder et signaler ». |
| Rétention technique | `app/Core/Devices/DeviceRetention.php` (`purge(bool $dryRun)`, durées dans `config('devices.retention')`) | Durées techniques (non légales), dry-run déjà présent. |
| Purges métier | `WorkforcePurgeTimePositionsCommand` (ADR-870, colonne `purge_after`), `PurgeReferralsCommand` (ADR-819, anonymisation, `retention_days` défaut 180 dans `ReferralSettings.php:23`) | Purges locales, sans prévisualisation centrale ni gel ; chacune décide seule. |
| Planification | `app/Core/Automation/ScheduledTaskRegistry.php` (`company-exports:prune`, `company-closures:run`, `referrals:purge`, `workforce:purge-time-positions`, `devices:*`) | Le seul ordonnanceur : toute purge future s'y inscrit. |
| Fin de contrat | `app/Company/Http/Middleware/EnsureContractOpen.php`, `app/Core/Billing/Closure/ContractClosureReminders.php`, fenêtre `closure.recovery_window_days` (ADR-984) | Accès restreint après la fenêtre ; aucune purge après. |
| Audit | `app/Core/Audit/AuditLogger.php` (`logPlatform`, `logCompany`, ADR-130) | Source de vérité des opérations ; pas d'export Company de l'audit. |
| Inscription | `app/Modules/Infrastructure/Auth/Http/Requests/RegisterRequest.php:48` | Seul `quote_hash` (empreinte du devis) : aucune acceptation versionnée CGU / confidentialité / DPA. |
| Journal IA | `app/Core/Ai/AiRequestLog.php`, migration `2026_03_26_100002` (`company_id` nullable, `nullOnDelete`, `metadata` JSON) | Pas de rétention ; risque de contenu personnel dans `metadata`/`error_message`. |
| Règles marché | `app/Core/Markets/MarketRuleSet.php` (`value`, `source`, `reference`, `effective_from/until`, `review_status`, `legal_reviewed_by/at`, ADR-907/960) | Porte déjà la source et la relecture juridique : place naturelle des durées. |
| Rectification | `docs/bmad/M-E-audit/08d-j02-j04-deep-dive.md` (J-02 : `PUT /api/profile` → 422) | Le salarié ne peut pas rectifier son profil. |

## 2. Décision

### 2.1 Principe directeur

Une **seule** chaîne de conformité dans le Core (`app/Core/Compliance/`, transversal, sans métier vertical, sans branche pays), qui **orchestre** les moteurs existants sans les remplacer. Les durées sont des **données de marché sourcées** ; une durée non qualifiée ne déclenche **jamais** une suppression.

### 2.2 Entités (esquisse, noms indicatifs)

- **`DataCategory`** (registre en code, comme `ScheduledTaskRegistry`) : `key`, `role` (`controller` | `processor`), `purpose_key` (finalité), `legal_basis_key` (placeholder, à qualifier), `subject` (salarié, membre, client, utilisateur Platform), `sensitivity` (normal / sensible / NIR / santé), `holders` (modèles/tables et fichiers concernés), `handler` (classe d'exécution : purge, anonymisation, archivage), `exportable` (bool + section de l'extraction).
- **Durées** : `MarketRuleSet` avec `domain = 'retention'`, `rule_key = <category>.<event>` (ex. `payslips.after_contract_end`), `value = {duration, unit, action: archive|anonymise|delete}`, `source`, `reference`, `review_status`. **Aucune table parallèle.** `config/company_lifecycle.php > retention.markets` devient un pointeur vers ce domaine (suppression après migration, expand/contract).
- **`RetentionPolicyResolver`** : pour (company, catégorie, événement) renvoie `qualified(durée, source)` ou `unqualified(raison)`. Est `qualified` seulement si `value.duration` non nul, `source` et `reference` renseignés, et statut de relecture effectif = validé (`effectiveReviewStatus()`). Tout le reste = `unqualified`.
- **`LegalHold`** (`BelongsToCompany`) : `company_id`, `scope` (company entière | catégorie | sujet | enregistrement), `reason`, `reference` (contentieux, contrôle, réquisition), `placed_by`, `placed_at`, `released_by/at`. Un gel actif rend le périmètre inéligible à toute opération destructive, y compris manuelle.
- **`ComplianceRun`** : `id`, `kind` (`preview` | `execution`), `company_id` (nullable pour les catégories responsable de traitement Platform), `categories`, `snapshot` (comptes par catégorie et action, exclusions motivées : gel, non qualifié, référence métier), `preview_hash`, `authorised_by/at`, `executed_at`, `outcome`.
- **`LegalDocumentVersion`** (Platform) : `type` (`cgu` | `privacy` | `dpa` | `subprocessors`), `market_key`, `version`, `content_hash`, `published_at`, `requires_reacceptance` (bool), `document_id` (contenu via l'éditeur documentaire Core, ADR à venir).
- **`LegalAcceptance`** : `legal_document_version_id`, `user_id`, `company_id` (nullable pour un utilisateur Platform), `accepted_at` (horodatage serveur), `context` (`signup` | `reacceptance` | `company_admin_on_behalf`), `ip` et `user_agent` (tronqués selon `AuditLogger::USER_AGENT_MAX`), `quote_hash` si inscription. Immuable : pas d'UPDATE, pas de DELETE hors rétention de sa propre catégorie.
- **`SubProcessor`** (Platform) : `name`, `service`, `data_categories`, `location`/transferts, `dpa_reference`, `active_from/until`, `role` (sous-traitant de Leezr pour ses données propres, et/ou sous-traitant ultérieur pour les données Company). Sa liste publiée est une `LegalDocumentVersion` de type `subprocessors` : un changement suit le même flux de version et de notification.
- **`DataSubjectRequest`** (`BelongsToCompany` quand Leezr est sous-traitant) : `type` (access, rectification, erasure, portability, objection, restriction), `subject_ref`, `received_at`, `due_at` (délai = donnée de marché sourcée, sinon non affiché), `status`, `handled_by`, `outcome`.

### 2.3 Flux A — purge : prévisualisation → autorisation → exécution → audit

1. **Prévisualisation** (`ComplianceRun kind=preview`) : pour chaque catégorie et chaque company du périmètre, le résolveur classe chaque lot en `eligible`, `unqualified` (durée absente / « à qualifier »), `held` (gel), `protected` (référence métier vivante, ex. facture payée, DSN rejetée non supprimable ADR-981, fichier référencé `TenantStorage`). Aucun changement d'état. Résultat figé par `preview_hash`. Audit `compliance.preview`.
2. **Autorisation** : un acteur Platform disposant d'une permission dédiée (catalogue RBAC, pas de super-permission implicite) approuve **un** `preview_hash`. Pour les catégories sensibles ou une company entière : double validation (patron ADR-846). Step-up récent exigé (`app/Core/Auth/RecentStepUp.php`). Audit `compliance.authorised`.
3. **Exécution** : job inscrit dans `ScheduledTaskRegistry` (`compliance:execute`), qui **revérifie à l'exécution** éligibilité, gel et qualification sous verrou (patron `DeviceRetention`) ; tout écart par rapport à la prévisualisation exclut l'élément au lieu d'élargir. Les handlers existants sont appelés (purge positions, anonymisation parrainage, `TenantStorage::release()`, `CompanyDataExportCleaner`), jamais dupliqués. Lots bornés, reprise idempotente.
4. **Audit** : `AuditLogger::logPlatform` (et `logCompany` pour la company concernée) par catégorie : comptes, action, source légale citée, `run_id`. Aucune donnée personnelle dans l'audit (identifiants techniques et comptes seulement).

Une purge **automatique** planifiée n'est admise qu'après qualification ET une première exécution manuelle autorisée de la même règle ; avant, la tâche planifiée ne fait que des prévisualisations.

### 2.4 Archivage, anonymisation, suppression, exceptions

- Ordre des actions par donnée : **archiver** (accès restreint, comme `EnsureContractOpen` après la fenêtre) → **anonymiser** (identité retirée, agrégats conservés, patron ADR-819) → **supprimer**. L'action est portée par la règle de marché, pas par le code.
- Exceptions légales (obligation comptable, contentieux, contrôle) : modélisées en règle de marché sourcée ou en `LegalHold`, jamais en condition codée.
- Company résiliée : la fenêtre ADR-984 reste la seule porte ; la purge d'une company résiliée passe par le flux A avec périmètre « company entière », extraction finale proposée avant.

### 2.5 Flux B — exports et droits des personnes

- **Portabilité / accès (Company)** : extraction existante (`data-extracts`), aucun second moteur. Ajout d'une section **audit Company** (`CompanyAuditLog`, filtré par `company_id`, sans journaux Platform) et d'une extraction **par personne** (sélection sur un sujet, même moteur, `ExtractSelection`).
- **Rectification** : correction de J-02 (profil salarié modifiable selon `FieldOwnership`), hors de cet ADR mais critère de réception R1.
- **Effacement / opposition / limitation** : `DataSubjectRequest` saisie par la Company (responsable) pour ses salariés ; Leezr exécute via le flux A restreint au sujet, en respectant gels et durées légales qualifiées (un refus motivé est tracé). Pour les comptes dont Leezr est responsable : demande traitée par la Platform.
- Toutes les demandes sont journalisées (`logCompany` / `logPlatform`).

### 2.6 Flux C — acceptations versionnées

1. Publication Platform d'une `LegalDocumentVersion` (hash du contenu figé, audit).
2. Inscription : `RegisterRequest` reçoit les identifiants des versions affichées (CGU, confidentialité, DPA pour la company) ; le serveur refuse si ce ne sont pas les versions en vigueur ; `LegalAcceptance` créée dans la même transaction que le compte (à côté de `quote_hash`).
3. Nouvelle version `requires_reacceptance` : à la connexion suivante, acceptation bloquante limitée aux routes de lecture du document (le DPA est accepté par un administrateur de la company, au nom de celle-ci).
4. Chaque acceptation : audit + horodatage serveur ; consultation et export par la company (preuve).

### 2.7 Journal IA

`ai_request_logs` devient une catégorie du registre (sous-traitant pour les appels faits pour une company, responsable pour l'usage Platform). Invariant : pas de contenu de prompt ni de document dans `metadata`/`error_message`. Le choix d'un fournisseur externe (`AnthropicAiAdapter`) ajoute un `SubProcessor` et une version de la liste avant activation.

## 3. Responsable vs sous-traitant

| Périmètre | Rôle de Leezr | Personnes | Conséquence |
|---|---|---|---|
| Comptes clients (company, administrateurs), facturation, paiements | Responsable | Clients, contacts | Rétention décidée par Leezr (sources à qualifier) |
| Utilisateurs Platform, audit Platform, sécurité, appareils (`DeviceRetention`) | Responsable | Personnel Leezr | Idem ; durées techniques séparées des durées légales |
| Prospection, inscription, devis (`quote_hash`) | Responsable | Prospects | Base légale à qualifier |
| Support (tickets) | Responsable pour la relation client ; sous-traitant pour les données salariés citées | Clients, salariés | Double rôle à qualifier |
| Données salariés (identité, NIR, contrats, bulletins, santé, banque, documents, temps, positions, signatures, parrainage) | **Sous-traitant** (art. 28) | Salariés, candidats | Instructions de la company (DPA) ; rétention = durée légale du marché qualifiée ou instruction de la company, jamais inférieure à une obligation qualifiée |
| Journal IA, extractions | Sous-traitant si appel pour une company, sinon responsable | Selon le cas | Rattachement obligatoire `company_id` |

## 4. Registre des catégories (initial)

Base légale et durée : **« à qualifier — source requise »** pour toutes les lignes.

| Catégorie | Finalité | Rôle | Base (placeholder) | Statut source rétention |
|---|---|---|---|---|
| Identité membre/salarié | Gestion du personnel | Sous-traitant | à qualifier | source requise |
| NIR | Déclarations sociales | Sous-traitant | à qualifier | source requise |
| Contrats et avenants signés | Relation de travail, preuve | Sous-traitant | à qualifier | source requise |
| Bulletins de paie | Paie, preuve | Sous-traitant | à qualifier | source requise |
| Santé / médical (aptitude, arrêts) | Obligations de suivi | Sous-traitant | à qualifier (donnée sensible) | source requise |
| Coordonnées bancaires | Paiement des salaires / frais | Sous-traitant | à qualifier | source requise |
| Documents RH (pièces, permis, attestations) | Conformité métier | Sous-traitant | à qualifier | source requise |
| Temps et présence | Durée du travail | Sous-traitant | à qualifier | source requise |
| Positions de pointage | Preuve proportionnée (ADR-870) | Sous-traitant | à qualifier | existante via `purge_after` : source à vérifier |
| Signatures électroniques | Preuve de signature | Sous-traitant | à qualifier | source requise |
| Parrainage | Recrutement (ADR-819) | Sous-traitant | à qualifier | 180 j = paramètre company, pas une source légale |
| Audit Company | Traçabilité, sécurité | Sous-traitant | à qualifier | source requise |
| Audit Platform | Sécurité de la plateforme | Responsable | à qualifier | source requise |
| Journal IA | Quotas, diagnostic | Mixte | à qualifier | source requise |
| Extractions | Portabilité | Sous-traitant | à qualifier | TTL technique 7 j (`export.ttl_days`) |
| Appareils (jetons, sessions) | Sécurité | Responsable | à qualifier | durées techniques en config |
| Facturation, paiements | Contrat client, obligations comptables | Responsable | à qualifier | source requise |
| Acceptations juridiques | Preuve du consentement contractuel | Responsable | à qualifier | source requise |
| Support | Assistance | Mixte | à qualifier | source requise |
| Prospection / devis | Commercial | Responsable | à qualifier | source requise |

## 5. Reste décision propriétaire / juridique

Toutes les durées et leurs sources ; les bases légales ; le texte des CGU, de la politique de confidentialité, du DPA ; la liste réelle des sous-traitants (hébergeur, e-mail, Stripe, prestataire de signature, fournisseur IA) et leurs localisations ; le pilote IA externe ou local ; les relecteurs juridiques habilités à passer une règle à `validated` ; le délai de réponse aux demandes ; la procédure de violation sous 72 h et le registre des traitements (documents, hors code) ; la purge démontrée d'une company résiliée en PROD.

## 6. Invariants et tests à ajouter (plus tard)

- `UnqualifiedRetentionNeverDeletes` : catégorie sans durée sourcée et relue → exécution = 0 suppression, preview = `unqualified`.
- `RetentionDurationsLiveInMarkets` : aucune durée légale littérale dans `app/` (hors config technique listée).
- `EveryCategoryRegistered` : chaque modèle `BelongsToCompany` portant des données personnelles appartient à une catégorie.
- `PurgeRequiresAuthorisedPreview` : exécution refusée sans `preview_hash` autorisé ; résultat ⊆ prévisualisation.
- `LegalHoldBlocksDestruction` : gel actif → aucune opération destructive, manuelle comprise.
- `ComplianceRunAudited` : chaque preview/autorisation/exécution produit une entrée d'audit sans donnée personnelle.
- `CompliancePurgeScopedByCompany` (tenant) : une exécution pour la company A ne touche aucune ligne de B ; tout `withoutGlobalScopes` est compensé par un `company_id` explicite.
- `SignupRequiresCurrentLegalVersions`, `LegalAcceptanceImmutable`.
- `AiLogHasNoContent` : pas de prompt/document dans `ai_request_logs`.
- `SubProcessorChangeVersioned`.

## 7. Alternatives rejetées

- **Durées dans `config/company_lifecycle.php`** : pas de source, pas de version, pas de relecture ; `MarketRuleSet` le fait déjà.
- **Moteur de purge autonome par module** : multiplie les chemins (ADR-802), sans gel ni prévisualisation communs.
- **Durées par défaut « prudentes »** : règle légale inventée, interdit.
- **Suppression en cascade par clé étrangère** : invisible, non prévisualisable, non auditée.
- **Acceptation par case à cocher côté client** : aucune preuve de version.

## 8. Risques

- Purge irréversible erronée → prévisualisation figée, double validation, revérification sous verrou, extraction finale.
- Données encore référencées (documents partagés, factures) → statut `protected`, jamais forcé.
- Rétention sous-traitant divergente de l'instruction company → la durée légale qualifiée prime ; conflit signalé.
- Fuite inter-company dans une purge système → invariant tenant dédié.
- Dette existante : `ai_request_logs.company_id` `nullOnDelete` perd le rattachement ; `retention_days` 180 littéral (paramètre, pas règle légale) ; `WorkforcePurgeTimePositionsCommand` sans dry-run ni audit — à raccorder au flux A.
- Surface de configuration ajoutée → un seul écran Platform « Conformité » (registre, règles, gels, exécutions), pas de second endroit (ADR-802).

## 9. Critères de réception

1. Registre complet couvrant tous les modèles à données personnelles (invariant vert).
2. Prévisualisation d'une company résiliée de recette avec, en l'absence de sources, 100 % `unqualified` et zéro suppression.
3. Avec une règle de recette marquée fictive et relue dans un clone : preview → autorisation → exécution → audit démontré sur MySQL, gel respecté, autre company intacte.
4. Inscription refusée sans versions en vigueur ; acceptation horodatée visible et exportable ; ré-acceptation déclenchée par une nouvelle version.
5. Export de l'audit Company et extraction par personne opérationnels.
6. J-02 corrigé (rectification).
7. Liste des sous-traitants publiée et versionnée.
8. Aucune règle non relue présentée comme validée.

## 10. Questions ouvertes

1. Le DPA est-il accepté par le premier administrateur à l'inscription ou par un signataire habilité ultérieurement ?
2. La rétention d'une catégorie sous-traitée peut-elle être allongée par la company (instruction) au-delà de la durée légale qualifiée ?
3. Les audits Platform relatifs à une company purgée sont-ils anonymisés ou conservés (preuve) ?
4. Le support relève-t-il d'un rôle unique ou double ?
5. Les durées techniques (appareils, extractions) entrent-elles dans le registre avec un statut « technique » distinct de « légal » ?
6. Faut-il un délai de grâce entre autorisation et exécution (annulation possible) ?
