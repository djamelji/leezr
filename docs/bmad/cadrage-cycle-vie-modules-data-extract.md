# Cadrage — Cycle de vie des modules et Data Extract Engine (réversibilité des données)

> 2026-12-11. **Cadrage seul, aucune implémentation.** Les ADR ci-dessous sont **proposés**, pas décidés.
> Ouvrir ce chantier (développement) est une **décision du propriétaire** (nouveau chantier), après revue ChatGPT.

## 0. Résumé pour le propriétaire

- Aujourd'hui, désactiver un module **ne supprime rien**. En revanche, ses données deviennent **totalement invisibles** pour l'entreprise, même en consultation. Certaines tâches automatiques de ce module **continuent pourtant de tourner** en arrière-plan.
- Une entreprise dont l'abonnement a pris fin passe déjà en **lecture seule** (consultation oui, modification non). Ce mécanisme existe au niveau de l'**entreprise**, pas du **module**.
- L'export complet d'une entreprise existe (une archive ZIP téléchargeable 7 jours). Mais sa liste de contenus est **figée dans le code** : un nouveau module n'y entre pas tout seul, et certaines données n'y sont pas, comme les actes Workforce.
- Proposition : un **état « archivé » par module** (consultable, non modifiable, automatismes coupés) et un **registre d'extraction** où chaque module déclare ses données. L'archive globale et les exports par module en découlent, sans logique métier dans le Core.

## 1. Business

- Une entreprise qui arrête un module ne perd jamais l'accès à son **historique** : elle doit pouvoir le consulter et l'exporter. Exemples : les congés passés, les dossiers disciplinaires, les expéditions.
- Une entreprise qui part reçoit **toutes** ses données dans un format réutilisable (réversibilité, portabilité RGPD art. 20). Elle peut y accéder pendant une durée définie après la fin du contrat.
- Réactiver un module restitue ses données **sans ressaisie** (PP2).
- Chaque futur module (socle horizontal ADR-563, verticales) doit hériter de ces garanties **par construction**, pas par un développement au cas par cas.

## 2. Existant prouvé (audit en lecture seule)

| Sujet | Existant | Preuve |
|---|---|---|
| État d'un module | Raisons d'activation (`direct`, `required`, `plan`) dans `company_module_activation_reasons`, avec un cache dans `company_modules` | `ModuleActivationEngine.php:16-23` |
| Désactivation | Retire la raison `direct`, refuse si des modules dépendants existent (409 `has_dependents`, cascade explicite), **ne supprime aucune donnée** | `ModuleActivationEngine.php:224-309`, `ModuleDeactivationImpact.php:8-13` |
| Aperçu d'impact | Interface `ModuleDeactivationImpact`, implémentée par 3 modules seulement (Signature, Documents, Expéditions) | `*SetupReadiness.php` |
| Réactivation | Raisons recréées, `firstTime` connu (ADR-808), les données redeviennent accessibles | `ModuleActivationEngine.php:139-141` |
| Accès à un module inactif | **Tout est refusé, y compris la lecture** : 403, sans dérogation pour le propriétaire (« module inactif = aucune donnée ») ; page « module indisponible » | `CompanyAccess.php:27-29`, `guards.js:150-156` |
| Tâches planifiées | **Incohérentes** : `leave:accrue` et la clôture des congés filtrent les modules actifs ; discipline, relances de documents, expiration des signatures, consommation des congés et incidents de présence **ne le font pas** | `AccrueLeaveCommand.php:28-30`, `DisciplineAutomationCommand.php:20-22` |
| Lecture seule de l'entreprise | Abonnement terminé : lecture permise, écriture refusée (402), sauf liste blanche (facturation, exports) | `EnsureBusinessAccess.php:9-76` |
| Suspension | 403 partout, sauf facturation, support, cycle de vie, exports | `SetCompanyContext.php:33-37` |
| Export complet | ZIP (CSV UTF-8 `;` + `manifest.json` + documents dans une limite de taille), asynchrone, réservé au propriétaire avec saisie du mot de passe, délai entre deux demandes, 7 jours puis purge, audité. Contenus **codés en dur**. | `CompanyDataExportBuilder.php:50-92` |
| Autres exports | 7 exporteurs **sans interface commune** (salariés, temps, actes, paie, DSN, conformité documentaire, factures et audit Platform). Seul point commun : `CsvCell`. | audit §6 |
| Fin de relation | Résiliation réversible ; **aucune** suppression définitive, archivage ni règle de rétention (`archiving: not_supported`, `retention.markets` vide) | `CompanyLifecycleReadModel.php:55-60`, ADR-845 |
| Fichiers | Registre `stored_files` (ADR-963) par entreprise, mais **l'export ne s'en sert pas** | `CompanyDataExportBuilder.php:255-260` |
| Manifeste de module | Clés, permissions, `requires`, `dataNeeds` (données **requises**). **Rien** sur les données **possédées**, les tâches ou l'export. | `ModuleManifest.php:27-59` |

## 3. Domaine — concepts proposés

- **État fonctionnel d'un module pour une entreprise** : `actif` → `archivé` (lecture seule) → `actif` (réactivation).
  - `archivé` remplace l'actuel « inactif » quand le module **a des données**. Un module sans données reste simplement inactif.
  - Cet état est **distinct de l'état commercial** (abonnement à l'add-on, ADR-964). La désactivation commerciale entraîne l'archivage fonctionnel, jamais une suppression.
- **Fournisseur d'extraction (`DataExtractProvider`)** : déclaré dans le manifeste de chaque module. Il nomme les jeux de données du module (clé, libellé, colonnes, sensibilité) et sait les produire pour une entreprise, de façon paginée et sans logique dans le Core. Les fichiers sont lus via `stored_files`.
- **Archive globale** : l'assemblage par le Core de tous les fournisseurs des modules **ayant des données**, qu'ils soient actifs ou archivés, plus un manifeste versionné (schéma, date, entreprise, sommes de contrôle).
- **Fenêtre post-contrat** : après la fin du contrat, l'entreprise garde un accès en lecture seule et peut exporter pendant N jours (valeur par **Market**, jamais de `if('FR')`). La suite (conservation légale, purge, anonymisation) suit la politique de rétention du Market.

## 4. Architecture — frontières

- **Core** (sans aucun métier) :
  - le moteur d'état (actif / archivé) ;
  - la garde d'accès (lecture permise si archivé, écriture refusée) ;
  - la garde des tâches et des jobs ;
  - le registre des fournisseurs ;
  - l'orchestrateur d'archive (ZIP, manifeste, budget, reprise, TTL et audit, repris de `CompanyDataExportService`) ;
  - la politique de rétention par Market.
- **Modules** : leur `DataExtractProvider`, et éventuellement un aperçu d'impact (`ModuleDeactivationImpact`, étendu à tous les modules ayant des données).
- **Réutilisation** :
  - `CompanyDataExportBuilder` devient l'orchestrateur, et ses blocs codés en dur deviennent les fournisseurs des modules concernés (membres, salariés, temps, expéditions, factures, documents) ;
  - `TimeExportService`, `EmployeeExportService` et l'export des actes sont réutilisés comme fournisseurs ;
  - `CsvCell` reste obligatoire ;
  - `TenantStorage` et `stored_files` fournissent les fichiers.
- **Accès** :
  - `company.access:use-module` gagne un mode « lecture si archivé » : seules les routes GET marquées consultables du module sont permises ;
  - l'écriture renvoie 403 `module_archived`, et le front affiche la vue en lecture seule (presets Vuexy existants, aucun composant inventé) ;
  - la garde existante de l'entreprise en lecture seule (`EnsureBusinessAccess`) sert de modèle.
- **Automatisations** : chaque tâche planifiée et chaque job métier déclare son module, via le manifeste ou un attribut. Une garde commune ignore les entreprises dont le module n'est pas actif. Cela corrige l'incohérence constatée au §2.

## 5. ADR proposés (à valider)

1. **Module archivé** : désactiver un module ayant des données le met en **archive lecture seule**. Aucune écriture, aucune automatisation, consultation et export permis, réactivation sans perte.
2. **Automatisations gardées par l'état du module** : une seule garde, obligatoire pour toute tâche ou tout job métier, vérifiée par un test invariant.
3. **Fournisseur d'extraction obligatoire** : tout module qui possède des données déclare un `DataExtractProvider`. Un test invariant échoue si un modèle d'entreprise n'est couvert par aucun fournisseur.
4. **Archive globale = assemblage des fournisseurs**, avec un manifeste versionné, `stored_files` comme source des fichiers, et une limite de taille découpée en volumes plutôt que tronquée.
5. **Fenêtre post-contrat et rétention par Market** : la durée d'accès en lecture et d'export, puis la conservation et la purge, sont des **données Market** ; la purge exige une décision explicite.
6. **Critères obligatoires de tout nouveau module** : fournisseur d'extraction, aperçu d'impact, déclaration des automatisations, routes de lecture marquées consultables.

## 6. Plan par phases (après validation, une décision du propriétaire par phase)

| Phase | Contenu | Valeur |
|---|---|---|
| P0 | **Garde des automatisations** (ADR 2) + test invariant. Corrige le défaut actuel : des tâches tournent pour des modules inactifs. | Sûreté, petit |
| P1 | Registre `DataExtractProvider` + migration de `CompanyDataExportBuilder` vers les fournisseurs, **à contenu identique** (test de non-régression du ZIP) + ajout des actes et autres données manquantes + invariant de couverture | Réversibilité complète |
| P2 | Export **par module** (Company, propriétaire ou permission dédiée), même format | Portabilité ciblée |
| P3 | État **archivé** : garde d'accès en lecture seule, front en lecture seule (presets), aperçu d'impact pour tous les modules, réactivation | Historique conservé et consultable |
| P4 | Fenêtre post-contrat et politique de rétention par Market (données), purge seulement sur décision | Conformité, fin de relation |

## 7. Risques

- **Fuite de données** si la lecture d'un module archivé ouvre trop de routes : seules les routes marquées sont permises (liste fermée), avec des tests par module.
- **Régression de l'export existant** pendant la migration vers les fournisseurs : test de non-régression sur le contenu du ZIP.
- **Volume** : les grosses entreprises exigent un découpage en volumes et un traitement asynchrone, avec reprise.
- **Coordination** : le chantier touche les manifestes, les routes, la garde d'accès et le Core, comme le chantier Device Manager / Live Cockpit de Claude Code 2. Il faut se coordonner avant toute modification partagée.
- **Juridique** : les durées de conservation, la purge et l'anonymisation exigent une **validation juridique** (décision du propriétaire).

## 8. Décisions réservées au propriétaire

- Ouvrir le chantier (développement), phase par phase.
- La durée de la fenêtre post-contrat et les règles de conservation et de purge, avec validation juridique.
- Qui peut exporter un module : le propriétaire seul, ou une permission dédiée.

## 9. Revue ChatGPT (2026-12-11) et inventaire P0

**Arbitrages ChatGPT** (données, pas une autorisation) :
- Quatre états fonctionnels : *disponible*, *actif*, *désactivation programmée* (utilisable jusqu'au terme), *archivé* (lecture seule, aucune facturation récurrente). Ils s'appuient sur `ModuleActivationEngine` et les raisons d'activation, sans seconde machine d'état. Un module requis par un autre, ou inclus dans le plan, n'est jamais archivé. La présence de données se détermine sans parcourir toutes les tables à chaque requête.
- UX : un espace central « Vos modules » (actifs, archivés, disponibles) plutôt que les modules archivés dans le menu. Dans un module archivé : un bandeau, la consultation, l'export et la réactivation selon les permissions. Presets Vuexy obligatoires, pas de refonte globale.
- Export individuel : une permission d'export dédiée **et** les permissions métier des jeux de données. Export global : le propriétaire, avec une réauthentification renforcée. Le moteur n'élève jamais implicitement les permissions.
- Invariants ajoutés :
  - la lecture seule repose sur la nature réelle des opérations, pas sur le verbe HTTP ; aucune mutation métier indirecte par une route de lecture ;
  - une réactivation ne duplique ni les données, ni la configuration, ni les automatisations ;
  - les exports restent disponibles quel que soit l'état commercial ;
  - P1 préserve à l'identique le contenu et le format de l'export historique.
- P0 : « correction prioritaire ». Les opérations de sécurité, de conservation légale, de rapprochement financier et de finalisation d'opérations engagées **ne sont pas** bloquées.

**Statut** : ChatGPT a donné son GO à P0. **L'ouverture du chantier, P0 compris, reste une décision du propriétaire** : rien n'est implémenté.

**Inventaire P0 (lecture du code, 2026-12-11)** — tâches planifiées liées à un module d'entreprise :

| Tâche | Module | Nature | Garde aujourd'hui | Proposition |
|---|---|---|---|---|
| `workforce:discipline-automation` (et le déclencheur `afterChange`) | `workforce_discipline` | métier (ouvre des dossiers) | ✔ via `DisciplineAutomation::enabled()` → `DisciplineFactRegistry::active()` → `ModuleGate` (l'audit initial s'était trompé) | inchangé |
| `workforce:sweep-absence-justifications` | `workforce` | métier (retards, relances) | **aucune** | garder |
| `workforce:escalate-requests` | congés → `workforce_leave` ; échanges de poste → `workforce_planning` ; déclarations, notes de frais → `workforce` | métier (relances, escalades) | **aucune** | garder par type, et filtrer dans la requête : sinon la limite de 200 lignes peut être occupée par des entreprises inactives |
| `leave:accrue` | `workforce_leave` | métier (acquisition) | via le **cache** `company_modules` | passer à la garde commune (raisons d'activation) |
| `workforce:detect-presence-incidents` | `workforce` | métier | `ModuleGate::isActive` ✔ | aligner sur la garde commune |
| `workforce:apply-amendments` | `workforce_contract` | finalisation (avenant signé) | — | **ne pas bloquer** |
| `workforce:apply-departures` | `workforce` | finalisation (départ planifié) | — | **ne pas bloquer** |
| `leave:consume-due` | `workforce_leave` | finalisation (congé approuvé) | — | **ne pas bloquer** |
| `workforce:signature-expire` | `workforce_signature` | finalisation / sécurité | — | **ne pas bloquer** |
| `workforce:flush-planning-notifications` | `workforce_planning` | finalisation (notifications déjà engagées) | — | **ne pas bloquer** |
| `workforce:purge-time-positions`, `referrals:purge`, `onboarding:retention` | — | conservation / vie privée | — | **ne pas bloquer** |
| `onboarding:expire`, `onboarding:scan-uploads` | — | sécurité | — | **ne pas bloquer** |
| `assistant:run-orders` | outil IA | métier | `AiToolRegistry` vérifie le module de l'outil ✔ | inchangé |

- Jobs en file : uniquement de la finalisation ou de la sécurité. Aucun job métier de module ne produit de nouvelles données hors des tâches ci-dessus.
  - finalisation : `IngestPayslipBatchJob`, `PlanningPublishedNotification` ;
  - sécurité : `ScanOnboardingUploadJob` ;
  - `ProcessWorkflowJob` exécute des actions génériques (notification, webhook, journal) du module cœur `core.workflows`.
- `live:dispatch-pending` relève du chantier Device Manager / Live Cockpit (Claude Code 2) : il est hors de ce lot.
- **Contrat de la garde proposée** : `App\Core\Modules\ModuleAutomationGuard::allows($company, $module)` (`ModuleGate`, raisons d'activation, mémoïsé par exécution), `filterCompanyIds()` et `reset()`. La vérification a lieu à l'exécution. Test invariant : toute tâche planifiée est classée (métier gardée, finalisation, sécurité, conservation, cœur). Une nouvelle tâche non classée fait échouer la suite.

## 10. P1 — Conception détaillée du Data Extract Engine (proposée, à revoir avant le code)

> 2026-12-12. Rédigée après la clôture du P0 (ADR-965 → 965.3). **Aucun code** : ouvrir P1 relève du propriétaire, après la revue ChatGPT.

### 10.1 Constat de départ (code réel)

- `app/Modules/Core/DataExport/CompanyDataExportBuilder.php` assemble à la main **9 blocs** : company, members, employees, contracts, time (5 jeux annuels), shipments, billing, audit, documents. Il les assemble dans un ZIP avec `manifest.json` (`format_version: 1`, files, exclusions, errors, outcome, missing).
- Le comportement en cas d'échec (ADR-846) est déjà bon : un bloc en échec est consigné, et seul un échec total fait échouer l'export. Le défaut est structurel : la liste est figée.
- Environ **175 tables** portent un `company_id`. Rien ne dit aujourd'hui lesquelles sont exportées, exclues volontairement ou oubliées, par exemple les actes Workforce, la discipline, les congés hors demandes ou les signatures.
- Tests existants à garder verts : `Adr845CompanyLifecycleTest` et `Adr846CompanyDataRecoveryTest`.

### 10.2 Contrat (Core, aucun métier)

```php
interface DataExtractProvider {            // app/Core/DataExtract/
    public function datasets(): array;     // list<DatasetDefinition>
}
final class DatasetDefinition {            // valeur, déclarative
    string $key;          // 'workforce.leave.ledger' (préfixe = module)
    string $path;         // 'workforce/leave/ledger.csv' (chemin dans le ZIP, stable)
    array  $columns;      // en-têtes stables (contrat de format)
    string $sensitivity;  // 'standard' | 'personal' | 'sensitive' (art. 9 / disciplinaire)
    array  $tables;       // tables company_id couvertes (pour l'invariant)
    ?string $partition;   // null | 'year:<colonne>' (découpage annuel, comme time aujourd'hui)
    Closure $rows;        // fn (Company, ?array $partition): iterable<array> — générateur paginé
}
interface FileExtractProvider {            // facultatif : fichiers via stored_files (ADR-963)
    public function files(Company $c): iterable; // {kind, id, stored_file_id|path, name}
}
```

- **Déclaration** : une seule clé de manifeste, `dataExtract: [ProviderClass::class]`, à côté de `dataNeeds`. Elle est enregistrée par `ModuleRegistry`. Le Core ne connaît que l'interface.
- **Données du Core** (company, members, audit) : un fournisseur du module `core`, ou des modules Core existants. Il n'y a pas d'exception dans l'orchestrateur.
- **Règles d'écriture** : `CsvCell` est obligatoire (l'invariant existant l'impose déjà), sans calcul métier dans le Core. Les montants et les durées sont formatés par le fournisseur, avec la convention du manifeste.

### 10.3 Orchestrateur

- `CompanyDataExportBuilder` devient un **orchestrateur**. Il parcourt les fournisseurs des modules **ayant des données** (activés au moins une fois : ligne `company_modules`, comme pour P0), **actifs ou non**. Une donnée reste exportable après désactivation.
- Il garde `attempt`, les erreurs par jeu de données, le résultat partiel, les exclusions et le budget de taille des documents.
- **Manifeste `format_version: 2`** : on ajoute `datasets[]` (clé, module, chemin, nombre de lignes, partition, sensibilité, sha256) et `modules[]` (clé, état au moment de l'export). Les champs de la version 1 restent présents pour les lecteurs existants.
- **Volumes** (ADR 4) : hors P1. P1 garde la limite actuelle et la consigne dans `missing`.

### 10.4 Invariants (tests)

1. **Couverture** : toute table qui porte `company_id` est soit couverte par une `DatasetDefinition.tables`, soit déclarée dans une liste fermée `NOT_EXPORTED` avec un motif (secrets, sessions, caches, données techniques, files d'attente, table d'état P0). Une nouvelle table non classée fait échouer le test : **c'est la garantie « anciens et futurs modules »**.
2. **Non-régression P1a** : à jeu de données égal, le ZIP produit par l'orchestrateur a **les mêmes chemins, en-têtes et lignes** que le constructeur actuel (comparaison fichier par fichier, sauf `manifest.generated_at` et les ajouts de la version 2).
3. **Isolement** : un fournisseur n'émet que des lignes de l'entreprise demandée. Le test croise deux entreprises.
4. **Sensibilité** : un jeu de données `sensitive` est listé dans le manifeste. Son inclusion suit la même autorisation que l'export complet, réservé au propriétaire avec saisie du mot de passe. Aucun assouplissement.

### 10.5 Découpage proposé

| Lot | Contenu | Risque |
|---|---|---|
| P1a | Contrat, registre et orchestrateur. Les **9 blocs actuels** deviennent des fournisseurs dans leurs modules. **ZIP identique** (invariant 2). | Faible, refonte sans changement visible |
| P1b | Invariant de couverture (1) avec la liste `NOT_EXPORTED` justifiée, et ajout des jeux manquants qu'il révèle : actes, discipline (`sensitive`), grand livre et régularisations des congés, signatures, conformité documentaire… | Moyen : classement table par table |
| P1c | Manifeste version 2 (sha256 et états des modules), et documentation du format pour l'entreprise | Faible |

### 10.6 Coordination et limites

- **Manifestes** : `dataExtract` est une clé nouvelle et additive. Il faut se coordonner avec Claude Code 2 (Device Manager / Live Cockpit) **avant** de toucher à leurs manifestes ; leurs tables entrent dans l'invariant 1.
- **Hors P1** : l'export par module (P2), l'état archivé (P3), la fenêtre post-contrat et la rétention (P4, validation juridique).
- **Questions ouvertes** :
  1. Les données `sensitive` (discipline, santé) entrent-elles dans l'archive globale par défaut, ou à la demande explicite ?
  2. Faut-il un format JSON en plus du CSV pour les structures imbriquées, comme les règles et les paramètres ?
