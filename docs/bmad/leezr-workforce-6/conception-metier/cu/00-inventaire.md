# CU — Inventaire des dépendances codées en dur et de leurs consommateurs

GO du 2026-11-25 : lot **CU uniquement** (universalité du socle, ADR-907 amendement 1). Inventaire fait par lecture du
code (`grep` systématique de `Europe/Paris`, `'FR'`, `'EUR'`, `logistique`, valeurs par défaut des signatures) puis
classé. **Corrigé** = modifié dans CU ; **Conservé** = hors périmètre CU, justifié ; **Dette** = à traiter dans un lot
ultérieur (pas de nouveau calcul réglementaire dans CU).

## 1. Fuseau horaire
| Emplacement | Avant | Consommateurs | Statut |
|---|---|---|---|
| `ApplyWeekTemplateUseCase.php:226` | `timezone: 'Europe/Paris'` | appliquer une semaine type, répétition M4 | **Corrigé** → `ShiftTime::placeZone(company, lieu)` |
| `BulkApplyTemplateUseCase.php:132` | `'Europe/Paris'` | appliquer un modèle à une sélection | **Corrigé** |
| `PlanningUndoRedoUseCase.php:158` | `?? 'Europe/Paris'` | rétablir une création annulée | **Corrigé** (fuseau de l'intention, sinon du lieu) |
| `BulkCreateShiftsUseCase.php` | `$company->timezone ?? config('app.timezone')` — **colonne inexistante** → UTC | création en série | **Corrigé** + défaut révélé : heures converties en UTC puis stockées comme heures murales (un modèle 09:00 aurait donné 08:00 à Paris) → heures du modèle conservées |
| `ShiftTime::companyZone` (lecture) | repli fuseau de l'application | lectures (Vue RH, évaluation) | **Conservé** (lecture ; le fuseau du Market est toujours renseigné) |
| Front `_TabMarkets.vue` | nouveau Market prérempli EUR / fr-FR / Paris / +33 | création de Market (Platform) | **Corrigé** : saisie explicite (le serveur exige déjà ces champs) |
| Front planning (`shiftZone`) | lieu → zone du Market | création manuelle | **Conservé** (déjà correct) |
| `WorkforcePlanningLoadTestCommand`, `TenancyWorkerProofCommand` | Paris / FR | commandes de charge et de preuve (outillage) | **Conservé** (outillage, pas le produit) |

## 2. Replis réglementaires et de Market
| Emplacement | Avant | Statut |
|---|---|---|
| `WorkforceMarketReadiness::ready` | `?? 'FR'` | **Corrigé** : Market de la société → Market **déclaré par défaut** (donnée Platform) → « non prêt » explicite |
| `LeaveTypeSeeder::typesForMarket` | `default => frenchTypes()` (tout Market recevait les absences françaises) | **Corrigé** : aucun type pour un Market sans référentiel ; `hasOwnTypes` dérivé |
| `SeedLeaveTypesOnModuleEnabled` | `market_key ?: 'FR'` | **Corrigé** (résolveur unique) |
| `WorkforceReferentialsController` | `'fallback' => key !== 'FR'` | **Corrigé** → `not_configured` (UI Platform : « aucun type, aucune règle d'un autre pays ») |
| `WorkTimeComplianceChecker::weekly` | `if ($market !== 'FR')` | **Corrigé** : semaine réglementaire = règle de Market `weekly_reference_period` (FR : lundi 0 h, art. L3121-35) ; comportement français identique |
| `PayrollCalculationEngine` | `market_key ?? 'FR'` ; contrôle `FR ⇒ EUR` | **Corrigé** : résolveur unique ; devise de la société = devise de son Market |
| Signature (`SignatureAuthPolicy`, `SignatureSettingsService`, `SignatureFormatCatalog`, `CreateSignatureRequestUseCase`) | `?? 'FR'` | **Corrigé** : résolveur unique ; sans Market, aucun renforcement ni format propre à un pays |
| `CompanyMarket` (nouveau) | — | **résolveur unique** : `market_key` → Market déclaré par défaut → aucun |
| `FieldDefinitionCatalog`, `DocumentTypeCatalog` `applicable_markets: ['FR']` | — | **Conservé** : déclaration de **données** par Market (conforme à l'architecture) |
| `TaxContextResolver` (facturation Leezr) | `config('billing.platform.market_key', 'FR')` | **Conservé** : Market du vendeur Leezr (hors Workforce) |
| `DevCertificateAuthority` | pays `FR` des certificats de DEV | **Conservé** (outillage de développement) |

## 3. Devise
| Emplacement | Avant | Statut |
|---|---|---|
| `CreateContractUseCase` | `currency = 'EUR'` | **Corrigé** → devise du Market (`MarketCurrency`) |
| `ContractController` | `?? 'EUR'` | **Corrigé** |
| `AmendmentService` | base `['currency' => 'EUR']` | **Corrigé** |
| `CreatePayrollRunUseCase` | `$company->currency ?? 'EUR'` (**colonne inexistante** → toujours EUR) | **Corrigé** |
| `ExpenseService` | `?? 'EUR'` | **Corrigé** |

## 4. Presets métier
| Emplacement | Avant | Statut |
|---|---|---|
| `OrgProfileRegistry` | profils « logistique » codés dans le module Workforce | **Corrigé** : `jobdomains.workforce_presets.org_profiles` (donnée du JobDomain, synchronisée par `JobdomainRegistry`, gouvernée par Platform) |
| `JobdomainRegistry::workforcePresetsFor('logistique')` | presets logistiques | **Conservé** : c'est la **définition du JobDomain** (couche 4), pas le noyau |

## 5. Dette explicitement laissée (aucun nouveau calcul réglementaire dans CU)
| Élément | Pourquoi pas dans CU | Lot |
|---|---|---|
| `CreateContractUseCase` : `overtimeRateBps = 2500` (25 %) par défaut pour tout Market | le retirer changerait la paie française sans règle de remplacement | C4 (barèmes résolus) |
| `ComputePayrollUseCase` : seuil de tranche `8.0`, taux unique ; seuil journalier = horaire / 5 | calcul réglementaire | C4 |
| `LeaveTypeSeeder::frenchTypes()` dans le code | catalogue de données encore dans le code (mais plus jamais servi à un autre Market) | C5 (catalogue d'absences par Market) |
| Politiques non datées (`TimePolicy` : mode, tolérances ; politique de sureffectif ; premier jour de semaine) | les versionner sort du périmètre CU ; un changement s'applique au recalcul de journées passées (pas aux conditions contractuelles) | C1 |
| DSN dans `app/Core/Workforce/Dsn` | extraction préparée, non réécrite (doc 01-audit-dsn) | après C6 |
