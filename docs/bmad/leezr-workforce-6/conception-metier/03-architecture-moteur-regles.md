# 03 — Architecture du moteur de règles (réglementaire et conventionnel)

## 1. Existant (audit)
| Élément | État | Preuve |
|---|---|---|
| Résolution datée Market → convention → Company → contrat, avec chaîne explicative | **bon principe, à conserver** | `WorkforceRuleResolver` [C] |
| Natures `legal_min`, `legal_max`, `fixed_legal`, `config` ; une couche qui affaiblit un minimum légal est ignorée et signalée | **bon, à étendre** | idem [C] |
| Valeur non documentée → `to_complete`, jamais inventée | **bon** | idem [C] |
| Gouvernance des règles Market : nouvelle version, jamais de réécriture du passé, validation par un second opérateur | **bon** | Platform › Market › Règles [O] `o7-market-fr-regles.jpg` |
| Catalogue des règles | **quasi vide** : 8 règles FR (35 h, 10 h/j, 48 h/sem, repos 11 h / 35 h, pause 20 min après 6 h, 25 jours de congés « ouvrés », SMIC), aucune règle HS / contingent / nuit / dimanche / férié / temps partiel / forfait | `MarketRuleSetSeeder` [C] |
| Conventions | **une seule** (Métallurgie 3248, 3 règles de paie, aucune de temps de travail) ; rien pour le transport / la logistique | `ConventionCollectiveSeeder` [C] |
| Dimensions de résolution | Market, convention, Company, contrat ; **pas** de catégorie professionnelle, régime, établissement, accord d'entreprise, effectif | [C] |
| Taux et seuils dans les composants | **oui** : seuil 8 h et taux unique en paie, seuil journalier = horaire / 5, nuit « non définie » par défaut | `ComputePayrollUseCase`, `GenerateTimesheetUseCase` [C] |
| Articulation des normes | uniquement « plus favorable » (min / max) — **insuffisant** depuis 2017 (primauté de l'accord d'entreprise sur de nombreux thèmes, verrous de branche) | [C] / [J] |

## 2. Principes de la cible [P]
1. **Une règle = une définition typée + des versions datées + un champ d'application + une source + un statut.**
2. **Aucun composant ne porte de valeur juridique** : planning, présence, décompte et paie demandent au résolveur.
3. **L'articulation des normes est une propriété de la règle** (pas une chaîne générique) :
   | Mode | Sens | Exemple FR [J] |
   |---|---|---|
   | `public_order` | la loi s'impose, nul ne déroge | durée max quotidienne hors dérogation, repos quotidien sauf dérogation encadrée |
   | `supplementary` | la loi s'applique **à défaut** d'accord | majoration HS +25 % / +50 % (L3121-36), contingent 220 h (D3121-24) |
   | `floor` | un accord peut faire mieux, jamais moins | majoration HS ≥ 10 % (L3121-33) |
   | `branch_locked` | la branche s'impose à l'entreprise sur ce thème | équivalences, temps partiel (durée min., taux HC), thèmes du « bloc 1 » (L2253-1) |
   | `company_primacy` | l'accord d'entreprise prime sur la branche | thèmes du « bloc 3 » ; **exception transport : taux HS fixé par la branche (décret 2020)** à vérifier |
   | `company_config` | choix d'organisation sans enjeu légal | heure de début du travail de nuit **dans** la plage légale, tolérance de retard |
4. **Une Company ne contourne rien** : elle ne peut agir que (a) par un **accord collectif enregistré** (texte, date,
   signataires, thème) sur une règle `supplementary` / `company_primacy`, (b) par un **choix de configuration** sur une
   règle `company_config` ou en **plus favorable** sur une règle `floor`, (c) par une **clause contractuelle** plus
   favorable. Tout le reste est en lecture seule, expliqué.
5. **Ne rien appliquer d'invalidé** : seules les versions au statut `validated` (Market : deux opérateurs Platform ;
   conventions : deux opérateurs + relecture juridique ; accord d'entreprise : document déposé par la Company) entrent en
   calcul. Une règle manquante produit `to_complete` et **bloque** ce qui en dépend (ex. pas de HS valorisées sans règle
   de majoration validée) plutôt que de deviner.

## 3. Modèle de données cible [P]
```
RuleDefinition            key, domaine (durée, HS, repos, nuit, dimanche, férié, temps partiel, forfait, congés, …),
                          type (scalaire, durée, plage horaire, barème par tranches, liste, booléen, formule nommée),
                          unité, mode d'articulation, dimensions de champ autorisées, consommateurs (planning,
                          décompte, paie, contrôle), libellé métier (Company) et libellé juridique
RuleVersion               definition, couche (market | branch_agreement | company_agreement | company_config |
                          contract | individual_exception), valeur, effective_from / until,
                          scope (prédicats : catégorie ∈, régime ∈, coefficient, poste ∈, établissement ∈,
                                 effectif ≥/<, activité (roulant / sédentaire), âge, ancienneté…),
                          source {type: loi | décret | CCN article | avenant n° | accord | décision},
                          référence (article, IDCC, n° avenant, date, URL Légifrance), document joint,
                          status (draft → proposed → validated → retired), proposé par, validé par (2),
                          revue juridique (date, auteur, réserve)
CollectiveAgreement [P]   Company, thème, date de signature, dépôt, période, texte (DocumentRequest/coffre existant),
                          versions de règles qu'il porte
RuleResolution (lecture)  (règle, personne, date, fait) → valeur, couche gagnante, chaîne, conflits, statut,
                          versions utilisées (empreinte pour la validation / la paie)
```
Correspondance avec l'existant : `MarketRuleSet` = couche market [C] ; `ConventionCollectiveRule` = couche branche
(+ scope) [C] ; `CompanyPolicy` = couche company_config [C] ; `contract.custom_compliance_rules` = couche contrat [C] ;
`CollectiveAgreement` est **nouveau**. Le résolveur existant devient l'implémentation unique ; on ajoute le mode
d'articulation, le scope et les nouveaux types (barèmes).

## 4. Contexte de résolution [P]
`RuleContext(personne, date, fait)` = Market (de la Company **et** du lieu de travail si différent — à décider [D]),
conventions applicables (Company + contrat ; pluralité possible par établissement), accords d'entreprise en vigueur,
établissement, **catégorie / coefficient**, **régime**, poste, activité (roulant / sédentaire), effectif de l'entreprise
(seuils légaux : COR 50 % / 100 % à 20 salariés [J]), contrat et avenants à la date.

## 5. Types de règles qui manquent (doc 05 pour le contenu)
- **Barème par tranches** : `[{de: 35 h, à: 43 h, taux: +25 %}, {de: 43 h, taux: +50 %}]`, période (semaine civile,
  semaine définie par accord, mois transport, cycle), base (heures travaillées effectives, hors absences sauf
  assimilations prévues).
- **Période de décompte** : semaine (avec jour et heure de début, L3121-35 [J]), cycle, aménagement pluri-hebdomadaire
  (L3121-44 [J]), mois / trimestre (transport roulant [J]).
- **Plage horaire** (nuit 21 h–6 h par défaut supplétif [J]), **liste de dates** (fériés), **compteur avec seuil**
  (contingent, COR), **assimilation** (quelles absences comptent comme temps de travail pour quel calcul).

## 6. Consommateurs et contrats d'interface [P]
| Consommateur | Demande au résolveur | Utilise le résultat pour |
|---|---|---|
| Planning (`ShiftRuleValidator` [C]) | max jour / semaine / amplitude / repos / jours consécutifs / bornes temps partiel | bloquer, avertir, demander dérogation motivée |
| Présence (`PresenceRules` [C]) | tolérances, délais | faits et alertes |
| Journée canonique [P] | pauses (incluses ou non), assimilations | segments |
| Décompte [P] | période, barèmes HS / HC, contingent, COR, nuit, dimanche, férié, équivalence | compteurs |
| Paie [C→P] | correspondance variable ↔ rubrique, taux validés | variables expliquées, jamais un taux local |
| Écrans Company [P] | règles effectives + origine + modifiable ? | « Mes règles » (doc 08) |

## 7. Garanties
- Rejouabilité : toute valeur calculée garde l'empreinte des versions de règles (comme l'empreinte des pointages P0 [C]).
- Changement de règle après validation d'une période : la période validée n'est pas recalculée ; une
  **régularisation** est proposée sur la période ouverte suivante (N2).
- Une règle `to_complete` sur un fait présent (ex. HS sans barème validé) **bloque la préparation de paie** de cette
  variable avec un message, jamais un 0 silencieux (aligné sur P1 « plage de nuit non définie » [C]).
