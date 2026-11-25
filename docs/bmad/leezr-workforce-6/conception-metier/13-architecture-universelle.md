# 13 — Architecture universelle de Workforce (exigence non négociable, complément ADR-907)

> **Workforce est un moteur RH universel pour tous les JobDomains et tous les Markets de Leezr.**
> France, transport, logistique, 125 % / 150 %, conventions et conducteurs sont des **cas d'épreuve**, jamais des
> éléments d'architecture. Statut : PROPOSÉ — documentation uniquement.

## 1. Les six couches et leur frontière
| # | Couche | Possède (données) | Gouvernée par | Peut | Ne peut jamais |
|---|---|---|---|---|---|
| 1 | **Noyau Workforce universel** | concepts et calculs : personne, contrat (structure), créneau, pointage, journée canonique, absence (totale / partielle), incident, décision, remplacement, période de décompte, compteur, validation, variable | le code (versionné) | calculer avec **des règles résolues** | contenir un taux, un seuil, un calendrier, une convention, un nom de Market ou de métier |
| 2 | **Market** | législation datée : règles impératives / supplétives, calendriers (fériés), périmètres géographiques (régions), types d'absence légaux, unités (jours ouvrables / ouvrés…), stratégie de décompte légale | Platform (2 opérateurs + revue juridique) | fixer des bornes et des valeurs par défaut | être déduit d'un JobDomain |
| 3 | **Conventions et accords** | conventions collectives (versions, champ d'application, classifications), accords de branche, accords d'entreprise | Platform (conventions) ; Company **dépose** ses accords (document) | remplacer une règle supplétive, renforcer un plancher, dans les limites de leur mode | s'appliquer sans confirmation ; être déduit d'un JobDomain |
| 4 | **JobDomain** | presets recommandés : postes types, modèles de planning, régimes usuels, politiques par défaut, modules pertinents, **conventions suggérées** | Platform | suggérer | imposer une règle juridique ou une convention |
| 5 | **Company** | Market (un), JobDomain (un), établissements, convention(s) confirmée(s), accords déposés, politiques internes dans les bornes | Company (RBAC) | choisir dans les limites autorisées | affaiblir une règle d'ordre public ; inventer une valeur légale |
| 6 | **Collaborateur** | contrat, avenants, catégorie / classification, régime de travail, affectations (poste, établissement, site), exceptions légalement permises (clauses plus favorables) | RH (RBAC) | individualiser dans la loi et la convention | sortir du champ légal |

**Une Company = un Market + un JobDomain** ; à l'intérieur, chaque collaborateur a son propre contrat, régime,
catégorie et affectations (cadre au forfait, ouvrier à temps plein, temps partiel, personnel roulant…).

## 2. Articulation : pas une chaîne qui écrase
Chaque **définition de règle** (doc 03) déclare ses couches autorisées, son **mode d'articulation** et son **champ
d'application**. La résolution est :
1. **Collecter** les versions en vigueur à la date, dont le champ d'application correspond au contexte
   (Market, convention(s) confirmée(s), accords, établissement, catégorie, régime, poste, contrat).
2. **Filtrer** celles qui ne sont pas `validated` (elles sont signalées, jamais appliquées).
3. **Combiner selon le mode** de la définition — et non selon l'ordre des couches :
   | Mode | Combinaison |
   |---|---|
   | `public_order` | valeur Market seule ; toute autre couche ignorée et signalée en conflit |
   | `supplementary` | accord applicable s'il existe (le niveau qui prime est fixé par la définition : branche ou entreprise), sinon valeur supplétive Market |
   | `floor` / `ceiling` | la plus protectrice parmi les couches présentes, jamais en deçà / au-delà de la borne Market |
   | `branch_locked` | convention / accord de branche ; l'entreprise ne peut que faire mieux si la définition l'autorise |
   | `company_primacy` | accord d'entreprise s'il existe, sinon branche, sinon Market |
   | `company_config` | choix Company dans les bornes fixées par les couches supérieures |
   | `contract_favour` | une clause du contrat ne s'applique que si elle est plus favorable (principe de faveur) |
4. **Expliquer** : valeur, couche gagnante, couches écartées (avec motif), statut, versions utilisées.
Le **mode** est porté par la **définition de la règle pour un Market donné** (la portée juridique dépend du pays) :
la même règle universelle « seuil des heures au-delà de la durée de référence » peut être `supplementary` dans un
Market et `public_order` dans un autre. Le noyau ne connaît que la mécanique.

## 3. Stratégies de calcul (universelles, sélectionnées par les règles)
Le décompte n'est pas « hebdomadaire français » : il applique une **stratégie** choisie par le régime du
collaborateur, à partir de règles résolues. Chaque stratégie est générique et paramétrée.
| Stratégie | Paramètres (fournis par les règles) | Exemples d'usage (épreuve) |
|---|---|---|
| `daily_threshold` | seuil quotidien, barème | Markets qui décomptent à la journée |
| `period_threshold` | période (semaine, quinzaine, mois…), début de période, seuil, barème par tranches | décompte hebdomadaire |
| `averaging` | période de référence, moyenne, plafond | aménagement pluri-hebdomadaire, moyennes légales |
| `contractual_part_time` | durée contractuelle, plafond d'heures en plus, barème | temps partiel / heures complémentaires |
| `fixed_days` | plafond annuel de jours, jours de repos | forfait jours |
| `fixed_hours` | volume convenu, barème au-delà | forfait heures |
| `equivalence` | durée d'équivalence, coefficient | régimes d'équivalence (ex. transport) |
| `counted_events` | événement (créneau couvrant une plage, nuit, dimanche, férié…), unité | avantages repas, primes d'événement |
Les compteurs (au-delà du seuil, plafonds annuels, repos acquis, récupération) sont des **compteurs génériques**
alimentés par ces stratégies. **Un nouveau Market ou une nouvelle convention = des données**, pas un nouveau code,
tant que les stratégies existantes suffisent.

## 4. Contrats d'extension (quand le générique ne suffit pas)
Une extension métier est un **module** (activé comme tout module, suggéré par un JobDomain) qui implémente des
**points d'extension explicites** du noyau, sans le dupliquer ni le modifier :
| Point d'extension | Rôle | Exemple d'épreuve |
|---|---|---|
| `TimeSourceAdapter` | apporte des faits de temps d'une source externe | fichiers de chronotachygraphe (temps de conduite) |
| `FactTypeProvider` | déclare un nouveau type de fait mesurable (avec sa partition de la journée) | « temps de conduite », « temps d'attente » |
| `PlanningConstraintProvider` | ajoute une contrainte de planification fondée sur des règles résolues | limites de conduite continue |
| `CountingStrategyProvider` | ajoute une stratégie de calcul (§3) quand aucune ne convient | décompte mensuel du « temps de service » |
| `PayrollVariableContributor` | déclare des variables de paie issues de ses faits / compteurs | indemnités de déplacement |
| `RuleDefinitionPack` | ajoute des **définitions** de règles (jamais des valeurs) | définitions propres au transport |
| `PayrollDeclarationAdapter` | produit une déclaration sociale propre à un Market à partir des variables validées | DSN (France) — aujourd'hui dans `app/Core/Workforce/Dsn` [C] |
Contrat d'une extension : identifiant, version, points implémentés, définitions de règles ajoutées, données lues /
écrites, tests de conformité au contrat, **aucune** valeur juridique embarquée (les valeurs restent des versions de
règles gouvernées par Platform). Le noyau reste testable sans aucune extension.

## 5. Ce qui n'est pas validé est dit, jamais inventé
| Situation | Comportement |
|---|---|
| Market sans règle validée (ex. Royaume-Uni, actif dans Leezr, **0 règle** [C]) | toutes les fonctions universelles marchent ; contrôles « non vérifiables » ; aucune valeur affichée comme légale ; bandeau « règles du pays non configurées » |
| Règle `to_complete` sur un fait présent | la mesure est affichée, la **valorisation** est bloquée avec un message (ex. « barème non validé ») |
| Convention confirmée mais non validée dans Leezr | « convention reconnue, règles en cours de validation » ; seules les règles Market s'appliquent |
| Calendrier absent | « calendrier non configuré » (déjà le cas P1 [C]) |

## 6. Gouvernance et simplicité
- **Platform gouverne** (définitions via le code, versions de règles, conventions, calendriers, presets) avec double
  validation et revue juridique.
- **JobDomain suggère** (presets, conventions candidates, régimes usuels) ; rien n'est appliqué sans confirmation.
- **Company configure** par un parcours guidé : (1) convention suggérée → confirmer / aucune, (2) établissements,
  (3) régimes utilisés (cochés parmi les presets du JobDomain), (4) politiques internes avec **valeurs recommandées**
  pré-remplies ; ensuite « Mes règles » montre valeur + **origine** + « modifiable ? » (doc 08 W5).

## 7. Écarts actuels à l'universalité (confirmés par le code [C]) — à corriger avant C1
| Écart | Fichier | Effet | Correction proposée |
|---|---|---|---|
| fuseau **`'Europe/Paris'` forcé** à la création de créneaux depuis un modèle de semaine et en création en série | `ApplyWeekTemplateUseCase.php:226`, `BulkApplyTemplateUseCase.php:132` ; défaut dans `PlanningUndoRedoUseCase.php:158` | une Company d'un autre Market obtient des créneaux à l'heure de Paris (**défaut**) | fuseau du lieu de travail / de la Company (`ShiftTime::companyZone`) |
| `if ($market !== 'FR')` dans le contrôle hebdomadaire | `WorkTimeComplianceChecker.php:148` | contrôle réservé à la France | période de décompte issue des règles du Market |
| repli implicite `?? 'FR'` | `SeedLeaveTypesOnModuleEnabled.php:30`, `WorkforceMarketReadiness.php:23`, `PayrollCalculationEngine.php:37/323`, `SignatureAuthPolicy.php:29` | une donnée absente devient française | erreur explicite ou Market par défaut déclaré par Platform |
| profil d'organisation « logistique » dans le code | `OrgProfileRegistry.php:16` | un nouveau JobDomain exige du code | preset JobDomain (donnée Platform) |
| constantes de paie (seuil 8 h, taux unique, seuil journalier = horaire / 5) | `ComputePayrollUseCase.php`, `GenerateTimesheetUseCase.php` | règles françaises implicites | barèmes résolus + stratégies (§3) |
| types d'absence français semés par défaut | `LeaveTypeSeeder` | catalogue national dans le noyau | catalogue d'absences par Market (données) |
| DSN (déclaration sociale française) | `app/Core/Workforce/Dsn/*` | spécifique Market dans le Core | **extension Market** (point `PayrollDeclarationAdapter`, à ajouter au §4) |
