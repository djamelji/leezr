# C2 — Contrat : régime, classification, établissement, contexte réglementaire (ADR-907)

GO du 2026-11-25 : C2 uniquement (C4 non commencé). Sources : doc 10 (lot C2), doc 11 (D01, D02, D07), dossier C0
(D01/D02/D07/D51, Q3/Q5), scénarios A01–A08 (doc 06).

## 1. Business
L'administrateur doit décrire **comment travaille** chaque salarié (temps plein, temps partiel, forfait), **où il est
rattaché** (établissement), **à quel niveau** (catégorie, coefficient) et **sous quelle convention** — une seule fois,
au contrat, puis par avenant daté. Il doit lire, à n'importe quelle date, le cadre qui s'applique, d'où vient chaque
valeur et ce qui est validé ou non — sans comprendre le moteur de règles.

## 2. Domaine — cinq notions distinctes (jamais déduites l'une de l'autre)
| Notion | Porte | Où | Effet réglementaire |
|---|---|---|---|
| **Métier de l'entreprise** (JobDomain) | modules, vocabulaire, préréglages | Company (un seul) | **aucun** : ne choisit jamais une convention |
| **Poste** (JobRole) | exigences documentaires, intitulé | salarié / avenant `job_role_id` | aucun |
| **Convention collective** | règles conventionnelles (si validées) | Company (confirmée, ADR-799) ; contrat **seulement si différente** | oui, si validée (C1) |
| **Régime contractuel** | mode de décompte (horaire, forfait jours, forfait heures), base temps plein / partiel, volume | contrat / avenant | oui (C4 consommera) |
| **Accès** (rôle RBAC) | permissions dans Leezr | membre | **aucun** |
Plusieurs régimes, catégories et établissements coexistent dans une même Company (un seul JobDomain).

## 3. Une source canonique par donnée
| Donnée | Source canonique | Lecture datée |
|---|---|---|
| mode de décompte | `contract.work_model_key` (existant) | ContractSituation |
| base temps plein / partiel | `contract.time_basis` (**nouveau**, `full_time` / `part_time`, horaire seulement) | idem |
| volume hebdomadaire | `contract.weekly_hours` (existant) | idem |
| forfait jours : plafond annuel | `contract.forfait_days` (**nouveau**) | idem |
| forfait heures : volume | `contract.weekly_hours` (existant, déjà lu par le temps et la paie) — un forfait heures annuel n'est pas couvert (D02 / C4) | idem |
| catégorie / coefficient | `contract.professional_category`, `classification_coefficient` (**nouveaux**) | idem |
| intitulé de classification | `contract.metadata.classification` (existant, texte) | idem |
| établissement de rattachement | `contract.establishment_id` (**nouveau**, FK établissements C1) | idem |
| lieu de travail (site) | `contract.metadata.work_location_id` (existant) | idem |
| convention | Company confirmée ; `contract.convention_collective_id` **uniquement si différente** (null = celle de l'entreprise) | idem |
Tout changement après signature passe par un **avenant** (champs ajoutés à `Amendment::FIELDS`, type `establishment`
ajouté). Les termes d'origine sont figés à la première application ; correctif : `work_location_id`,
`classification`, `conditions` n'étaient pas figés (une date passée affichait la valeur de l'avenant) → figés, et
reconstruits depuis le `before` du premier avenant pour les contrats déjà amendés.

## 4. Reprise des contrats existants (lecture seule, jamais imposée)
- `time_basis` vide (contrats antérieurs) : **proposé** depuis le volume comparé à la référence hebdomadaire résolue
  (C1, avec son statut) → « proposé — à confirmer par la RH » ; confirmation explicite, auditée, sans toucher aux
  termes signés. Sans référence résolue : aucune proposition.
- `establishment_id` vide : **proposé** depuis l'établissement du lieu de travail, sinon l'établissement principal →
  « déduit — à confirmer ». Sans établissement : « aucun établissement ».
- catégorie / coefficient : **saisie libre « non vérifiée »** (D01 : aucune grille conventionnelle validée n'existe ;
  les grilles relèvent de C7) — jamais inventées.
- Aucun contrôle légal (minimum temps partiel, plafond 218 j…) n'est appliqué : aucune règle validée (D02/D03, C4).

## 5. Architecture
- `RegulatoryContext::at(employee, date)` (module Workforce) : **le** lecteur du cadre effectif à une date — situation
  contractuelle datée (ContractSituation, avenants signés dont la date est atteinte compris), établissement →
  subdivision / fuseau, convention (origine : contrat, avenant, entreprise confirmée, entreprise non confirmée),
  référence hebdomadaire et règles résolues par le moteur C1 **existant** (valeur, source, statut de revue), avertissements.
- `ShiftTime::employeeZone` et `WorkforceRuleResolver::subdivisionFor` : lieu → **établissement du contrat** →
  principal → Market (D51).
- Temps et paie : `GenerateTimesheetUseCase` et `ComputePayrollUseCase` lisent volume et mode **à la date** de la période
  (plus le contrat courant) ; un changement de régime dans une période est signalé, jamais proratisé (D06 → C4).
- Aucune nouvelle règle, aucun moteur nouveau.

## 6. UI (stock : AppDrawer, AppDateField, AppSelect, AppTextField, AppStatusChip, VCard)
- Fiche salarié › **Cadre de travail** : régime, catégorie, établissement, convention, poste, accès — chacun avec son
  origine (« contrat du … », « avenant du … », « entreprise ») et son statut (confirmé, proposé, non vérifié, validé /
  à valider) ; date « au … » ; « Confirmer » pour une proposition ; « Modifier par avenant ».
- Création de contrat : base temps plein / partiel, forfait jours (plafond annuel) ou forfait heures (volume hebdomadaire), établissement prérempli (principal),
  convention « celle de l'entreprise » par défaut, catégorie (suggestions des valeurs déjà utilisées), coefficient.
- Avenant : nouveaux champs par type (temps de travail, classification, établissement).

## 7. Livré (local) — preuves
- **Données** : 1 migration additive (`2026_12_31_000006_c2_contract_regime`). Avenants : champs C2 + type
  `establishment` ; tous les termes figés à la première application (correctif : lieu, classification, conditions
  n'étaient pas figés) ; types homogènes à la lecture.
- **Lecteurs** : `RegulatoryContext` (cadre à une date), `DatedContract` (contrat tel qu'en vigueur à une date) lu par la
  feuille de temps et la préparation de paie ; changement de régime dans une période = signalement `info`
  « Régime modifié pendant la période », sans proratisation (C4). Fuseau et subdivision : lieu → établissement du
  contrat → principal → Market.
- **API** : `GET employees/{id}/regulatory-context?date=` · `POST employees/{id}/contracts/{cid}/confirm-terms`.
- **UI** : panneau « Cadre de travail » (fiche › Documents & contrats), formulaire de contrat (base, forfait jours,
  établissement prérempli, convention « celle de l'entreprise », classification), avenant (types temps de travail,
  classification, établissement ; « inchangé » au lieu de « — »).
- **Défaut antérieur corrigé** : la colonne « Anomalies » des lignes de paie lisait un champ jamais fourni par l'API
  (`has_anomalies`) → aucune anomalie de ligne n'était visible ; elle liste désormais les anomalies réelles.

### Recette navigateur (clone `leezr_audit_c2`, `scenarios/c2-recipe.mjs`, journaux `c2-*-log.json`, `captures/`)
| Parcours | Résultat |
|---|---|
| Plusieurs établissements | « Siège Paris » (principal) et « Entrepôt Réunion » (Indian/Reunion) créés par Organisation › Établissements |
| Embauche CDI 35 h | établissement principal prérempli, convention « celle de l'entreprise » ; cadre : temps plein confirmé, catégorie Employé coef. 150 « saisie libre — non vérifiée », origine « contrat du 1 novembre 2026 » |
| Temps partiel 24 h | rattaché à Réunion (fuseau Indian/Reunion) |
| Forfait jours 218 | « Forfait jours · 218 jours / an », cadre Position 2.1, aucun contrôle légal appliqué |
| Changement de régime | avenant au 01/12 : 35 h → 28 h, temps plein → partiel (avant → après lisible) ; au 30/11 : 35 h ; au 05/12 : 28 h « avenant du 1 décembre 2026 » |
| Changement d'établissement | avenant au 01/01/2027 : Paris → Réunion ; au 10/01/2027 : Réunion, origine avenant |
| Avenant de classification | Position 2.1 → 2.2 au 15/12 |
| Contrat historique (Bob) | « temps plein — proposé, à confirmer » et « établissement principal — à confirmer » → **Confirmer** → confirmés ; catégorie « à compléter » |
| Mobile (390 px, iPhone) | cadre lisible, aucun débordement ; formulaire d'avenant |
| Cohérence (`c2-coherence.php`) | contrat daté 35 → 28 h ; planning (fuseau courant) Europe/Paris jusqu'à l'avenant ; feuille 16/11 → 15/12 générée, approuvée, verrouillée ; paie de la même période : 28 h (fin de période) + « Régime modifié pendant la période (35 → 28 h, temps plein → partiel) » visible dans la pré-paie |
Aucune réponse 5xx, aucune erreur JS ou console.
