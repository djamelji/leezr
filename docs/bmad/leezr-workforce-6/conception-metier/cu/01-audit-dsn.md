# CU — Audit du couplage de la DSN française au Core (extraction préparée, non réécrite)

## 1. Ce qui existe [C]
- **17 fichiers** dans `app/Core/Workforce/Dsn/` (≈ 2 300 lignes) + `Dsn/Gateway/` (passerelle Net-Entreprises, fichier,
  nulle) + modèle `app/Core/Workforce/DsnDeclaration.php`.
- **Consommateurs** : `DsnDeclarationController` (routes `workforce/dsn/*`), `ExportPayrollDsnUseCase`,
  `SubmitDsnDeclarationUseCase`, `PollDsnDeclarationUseCase`, `DsnDeclarationReadModel`,
  `WorkforceDashboardController`, commandes `dsn:*` (validate, inspect, sandbox, credentials, gateway health),
  `CompleteCompanyLegalIdentityCommand`, liaisons dans `AppServiceProvider` (`DsnGatewayManager`, client Net-Entreprises).
- **Accès** : routes sous `company.access:use-module,workforce_payroll` — **aucun filtre de Market** : une société d'un
  autre Market ayant le module Paie atteindrait des routes de déclaration françaises (elles échoueraient sur les
  identifiants légaux, mais l'entrée existe).
- Hypothèses françaises internes (normales pour une DSN) : `addressCountryCode ?? 'FR'` (`DsnCompanyResolver`,
  `DsnBlockSerializer`), CTP URSSAF (`DsnCtpMapping`), SIRET / NIC, normes NEODeS.

## 2. Couplages à défaire
| Couplage | Gravité | Cible |
|---|---|---|
| Emplacement `app/Core/Workforce/Dsn` (Core = sans métier ni pays, ADR-562) | architecture | module d'extension Market `app/Modules/Markets/FR/PayrollDeclaration` (ou équivalent) |
| Routes non filtrées par Market | moyenne | middleware « déclaration disponible pour le Market de la société » |
| Paie (`PayrollCalculationEngine`, `RgduCalculator`, CTP) qui alimente directement des blocs DSN | architecture | variables de paie validées → `PayrollDeclarationAdapter::build(variables)` |
| `AppServiceProvider` lie la passerelle globalement | faible | liaison faite par l'extension quand elle est active |
| Défauts `'FR'` dans la sérialisation | faible (correct pour une DSN) | conservés dans l'extension |

## 3. Contrat d'extension proposé (doc 13 §4)
```
interface PayrollDeclarationAdapter
  market(): string                         // « FR »
  supports(Company): bool                  // identité légale complète, module actif
  preflight(PayrollRun): PreflightResult   // existe : DsnPreflightChecker
  build(PayrollRun): DeclarationPayload    // existe : DsnBlockSerializer + resolvers
  submit(DeclarationPayload): SubmissionResult   // existe : DsnGatewayInterface
  poll(Declaration): PollingResult         // existe : DsnPollingInterface
```
Les classes existantes couvrent déjà chaque méthode : l'extraction est un **déplacement + une façade**, pas une
réécriture.

## 4. Plan d'extraction (hors CU, sur GO)
1. Introduire l'interface et un registre « Market → adaptateur » (donnée), DSN = premier adaptateur, sans déplacer
   de fichier ; filtrer les routes par Market.
2. Déplacer `Dsn/*` dans le module d'extension (namespaces), alias temporaires pour les commandes.
3. Brancher l'adaptateur sur les **variables de paie** du lot C6 (plus de lecture directe du calcul).
Risque : élevé (déclaration légale) → recette DSN sandbox existante (`dsn:sandbox-submit`) avant / après, sans DEV.
