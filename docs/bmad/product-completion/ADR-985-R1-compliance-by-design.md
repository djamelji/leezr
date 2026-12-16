# ADR-985 — R1 « Conformité by Design » : registre des catégories, rétention sourcée, purge prévisualisée, droits, acceptations, sous-traitants

**Statut** : ACCEPTÉ avec compléments (ChatGPT, 2026-12-16 ; section « Compléments ») — conception seule, aucune implémentation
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

### 2.3 Flux A — purge : politique autorisée une fois, exécution automatique, exceptions sous contrôle renforcé

*(Amendé le 2026-12-16, §11.2 : l'autorisation porte sur la politique, pas sur chaque passage.)*

1. **Prévisualisation** (`ComplianceRun kind=preview`) : pour chaque catégorie et chaque company du périmètre, le résolveur classe chaque lot en `eligible`, `unqualified` (durée absente / « à qualifier »), `held` (gel), `protected` (référence métier vivante, ex. facture payée, DSN rejetée non supprimable ADR-981, fichier référencé `TenantStorage`). Aucun changement d'état. Audit `compliance.preview`.
2. **Autorisation de la politique** (une fois) : une `RetentionPolicy` (catégorie, événement, opération, règle de marché qualifiée et sa version, plafond de volume par passage) est autorisée par un acteur Platform disposant d'une permission dédiée (pas de super-permission implicite), avec step-up (`app/Core/Auth/RecentStepUp.php`) et au vu d'une prévisualisation de son premier effet. Audit `compliance.policy_authorised`. L'autorisation tombe d'elle-même si la règle change de version, de source ou perd son statut validé : retour aux seules prévisualisations.
3. **Exécution ordinaire automatique** : tâche `compliance:execute` inscrite dans `ScheduledTaskRegistry`, **sans validation humaine par passage**. Elle **revérifie sous verrou** éligibilité, gel et qualification (patron `DeviceRetention`) ; un écart exclut l'élément au lieu d'élargir. Les handlers existants sont appelés (purge positions, anonymisation parrainage, `TenantStorage::release()`, `CompanyDataExportCleaner`), jamais dupliqués. Lots bornés, points de reprise (§11.5). Un volume au-delà du plafond arrête le passage et le bascule en exception.
4. **Opération exceptionnelle** (hors politique, massive, company entière hors calendrier, effacement sur demande avant terme) : prévisualisation figée par `preview_hash`, step-up, **double validation** (patron ADR-846 : second opérateur, journal des deux côtés), délai d'annulation avant exécution.
5. **Audit** : `AuditLogger::logPlatform` (et `logCompany` pour la company concernée) par catégorie : comptes, opération, source légale citée, `run_id`, politique et version. Aucune donnée personnelle (identifiants techniques et comptes seulement).

Une durée non qualifiée ne supprime **jamais**, ni en ordinaire ni en exceptionnel : elle reste `unqualified` dans chaque prévisualisation.

### 2.4 Quatre opérations distinctes, exceptions

- **Conservation, archivage, anonymisation, suppression** sont quatre opérations distinctes (définition, déclencheur, réversibilité, audit, effet pour la personne : §11.1). L'opération est portée par la règle de marché, pas par le code ; l'enchaînement usuel est conserver → archiver → anonymiser ou supprimer.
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
- `PurgeRequiresAuthorisedPolicy` : exécution ordinaire refusée sans politique autorisée et en vigueur ; opération exceptionnelle refusée sans `preview_hash` doublement validé ; résultat ⊆ prévisualisation.
- `PurgeRunResumable` : un passage interrompu reprend à son point de reprise sans double effet ; un second passage complet est sans effet.
- `RestoreReplaysErasures` : après restauration d'une sauvegarde de recette, le rejeu du journal ré-efface les sujets effacés ; rejeu idempotent.
- `SensitiveComplianceChangeNeedsStepUp` : autorisation ou révocation de politique, levée de gel, opération exceptionnelle refusées sans step-up récent.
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
- Dette existante : voir §11.7 (traitée par la mission R1).
- Données effacées réapparues après restauration → journal de purge rejoué (§11.4).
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
9. Une politique autorisée s'exécute seule sur plusieurs jours de recette, sans validation par passage ; un passage interrompu reprend sans double effet ; une restauration de recette suivie du rejeu ne fait réapparaître aucune donnée effacée.

## 10. Questions ouvertes

1. Le DPA est-il accepté par le premier administrateur à l'inscription ou par un signataire habilité ultérieurement ?
2. La rétention d'une catégorie sous-traitée peut-elle être allongée par la company (instruction) au-delà de la durée légale qualifiée ?
3. Les audits Platform relatifs à une company purgée sont-ils anonymisés ou conservés (preuve) ?
4. Le support relève-t-il d'un rôle unique ou double ?
5. Les durées techniques (appareils, extractions) entrent-elles dans le registre avec un statut « technique » distinct de « légal » ?
6. ~~Délai de grâce entre autorisation et exécution ?~~ Tranché (§2.3) : pour les opérations exceptionnelles seulement ; durée = configuration Platform.
7. Existe-t-il des sauvegardes côté hébergeur, hors dépôt, et avec quelle durée ? (§11.4)

## 11. Compléments — réception ChatGPT 2026-12-16

### 11.1 Quatre opérations

| Opération | Définition | Qui déclenche | Réversibilité | Audit | Effet pour la personne |
|---|---|---|---|---|---|
| **Conservation** | Donnée en base active, usage courant selon les droits | Personne : état par défaut | — | Journaux d'accès existants | Tous les droits (accès, rectification, portabilité) |
| **Archivage** | Donnée retirée de l'usage courant, figée, lisible sous permission dédiée pour une finalité de preuve ou d'obligation (patron `EnsureContractOpen` après la fenêtre ADR-984) | Politique autorisée (fin de contrat, résiliation + fenêtre) ; Company pour ses données | Réversible : désarchivage motivé et tracé | `logCompany` archive / désarchive | Reste une donnée personnelle : accès intact, effacement subordonné à l'obligation qualifiée |
| **Anonymisation** | Retrait **irréversible** de l'identité (identifiants vidés, jetons détruits, liens rompus), agrégats gardés — patron `ReferralService::purgeDue` (`app/Modules/Workforce/Referral/ReferralService.php:397-410`). Une empreinte (HMAC, `quote_hash`) n'est pas une anonymisation. | Politique autorisée ; exception sur demande d'effacement | Irréversible (hors restauration, §11.4) | Comptes + `run_id` | Hors du périmètre des droits si la ré-identification est réellement impossible |
| **Suppression** | Effacement des lignes et fichiers (`TenantStorage::release()`) | Politique autorisée ; exception sous contrôle renforcé (§2.3.4) | Irréversible (hors restauration, §11.4) | Comptes, jamais le contenu ; l'audit est la preuve de suppression | Donnée disparue |

### 11.2 Automatique par défaut, contrôle renforcé par exception

- Une purge ordinaire tourne **automatiquement** dès que sa politique est (a) légalement qualifiée (`RetentionPolicyResolver` = `qualified`) et (b) explicitement pré-autorisée (§2.3.2). Aucune validation humaine périodique d'une maintenance de routine.
- Restent sous contrôle renforcé (step-up, prévisualisation figée, double validation, délai d'annulation) : opération hors politique, volume au-delà du plafond, company entière hors calendrier, effacement avant terme, levée d'un gel.
- Les purges automatiques existantes (`referrals:purge`, `workforce:purge-time-positions`, `devices:prune`, `company-exports:prune`) **ne deviennent pas manuelles** : la mission R1 rattache chacune à une politique (§11.7). `onboarding:retention` est planifiée sans `--apply` (`app/Core/Automation/ScheduledTaskRegistry.php`, entrée `onboarding:retention` ; `app/Console/Commands/OnboardingRetentionCommand.php:18,30`) : elle ne fait aujourd'hui que simuler.

### 11.3 Step-up

Exigé (`RecentStepUp`, facteur `totp` côté Platform) pour : autoriser, modifier ou révoquer une politique ; changer son opération (ex. archivage → suppression) ; relever un plafond ; passer une règle à `validated` ; placer ou lever un gel ; toute opération exceptionnelle (les deux validateurs). Les permissions courantes sont revérifiées à chaque fois.

### 11.4 Sauvegardes et restauration

- **Fait** : la seule sauvegarde décrite dans le dépôt est le `mysqldump` vérifié avant déploiement (`deploy/deploy_release.sh:205-236`), conservé par **nombre** (les 10 plus récents, l. 235), pas par durée ; la restauration est une décision propriétaire (`deploy/rollback.sh:150`). Une sauvegarde côté hébergeur éventuelle est hors dépôt : à inventorier (question 7).
- **Rétention des sauvegardes** : catégorie « Sauvegardes » du registre, durée technique à qualifier et déclarée dans le DPA ; elle borne le délai au terme duquel une donnée effacée disparaît aussi des sauvegardes.
- **Après restauration** : les purges par politique se réparent seules (l'éligibilité se recalcule depuis les dates au passage suivant). Les effacements **hors politique** (demandes de personnes, exceptions) sont inscrits dans un **journal de purge** sans donnée personnelle (`run_id`, company, catégorie, identifiants techniques ou critère + date de coupure), conservé **hors de la base restaurée**, avec les sauvegardes. Étape obligatoire de toute restauration, avant réouverture : `compliance:replay --since=<horodatage de la sauvegarde>`, idempotent (élément absent ou déjà anonymisé = sans effet), audité.

### 11.5 Reprise sur incident et idempotence

`ComplianceRun` porte `status` (`running` | `interrupted` | `completed` | `failed`) et un **point de reprise** par (company, catégorie) : dernier identifiant traité. Un verrou par (company, catégorie) empêche deux passages concurrents (patron « une exécution par company à la fois » de `WorkforceDetectPresenceIncidentsCommand`). Chaque lot est transactionnel ; un passage interrompu est repris par une tâche de réconciliation (patron `company-exports:reconcile`, ADR-974.5) ; un échec lève une alerte, jamais un silence.

### 11.6 Responsabilités Leezr / Company

- **Leezr** (plateforme ; sous-traitant pour les données salariés, responsable pour ses données propres, §3) : qualifie les règles par ses relecteurs juridiques, tient le registre, autorise les politiques, opère le moteur, les sauvegardes et le journal de purge, publie les sous-traitants, assiste les demandes, notifie une violation à la Company.
- **Company** (responsable de traitement) : fixe finalités et instructions (DPA), place des gels sur ses données, reçoit et tranche les demandes de ses salariés, réalise son extraction avant clôture. Elle ne peut ni raccourcir une durée légale qualifiée ni déclencher une suppression exceptionnelle hors du flux §2.3.4.

### 11.7 Dettes constatées, traitées par la mission R1 (aucun changement silencieux)

1. `ai_request_logs.company_id` en `nullOnDelete` (`database/migrations/2026_03_26_100002_create_ai_request_logs_table.php:21`) : supprimer une company rend ses journaux IA orphelins ; à remplacer par une purge par catégorie avant suppression.
2. `ReferralSettings::for()` fixe `retention_days = 180` par défaut (`app/Modules/Workforce/Referral/Models/ReferralSettings.php:23`) et `purgeDue()` code 30 jours pour les liens expirés (`ReferralService.php:402`) : à requalifier en instruction Company explicite ou en règle de marché, sans modifier les réglages existants.
3. `WorkforcePurgeTimePositionsCommand` (`app/Console/Commands/WorkforcePurgeTimePositionsCommand.php:17`) : `delete()` direct hors scope, sans prévisualisation, audit ni point de reprise → handler du flux A.
4. **Constat supplémentaire** : la durée des positions vient de `MarketRuleSet` `time.geo_retention` **sans contrôle de `effectiveReviewStatus()`**, avec **30 jours codés** à défaut (`app/Modules/Workforce/Time/Policies/TimePolicyResolver.php:210`, appliqué par `TimeClockGate.php:55`). Une durée non qualifiée pilote donc déjà une suppression, contrairement à §2.1. Arbitrage propriétaire dans R1 (conserver ou supprimer par défaut une géolocalisation), pas une correction technique.
5. **Périmètre AIPD** (inventaire, aucune extension fonctionnelle) : `workforce:detect-presence-incidents` (`WorkforceDetectPresenceIncidentsCommand`, ADR-903) et `workforce:discipline-automation` (`DisciplineAutomationCommand`, ADR-962.84), avec les positions de pointage (ADR-870).
