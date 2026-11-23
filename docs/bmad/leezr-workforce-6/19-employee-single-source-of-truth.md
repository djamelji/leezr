# Workforce 6.0 · 19 — Une seule source de vérité RH

> Consolidation du 2026-11-23. Constat établi **en lecture seule** sur la base locale, où `employee-2` correspond exactement à l'exemple du propriétaire, ainsi que sur DEV. Aucune donnée modifiée.

## 1. Le doublon constaté sur `/company/people/employee-2/profile`

### 1.1 Ce que voit l'utilisateur

| Vue d'ensemble (synthèse) | Onglet Informations (éditeur) |
|---|---|
| Poste : **Livreur** · Service : **DPD** | « Intitulé de poste » : champ **vide** à saisir |
| Contrat : **CDI, 35 h/semaine**, depuis le 01/01/2026, **actif** | « Type de contrat » : champ **vide** à saisir |
| Rémunération : **3 800 €/mois** | « Date d'embauche » : champ **vide** à saisir |

### 1.2 Données réelles (base locale, société 1)

| Information | Valeur canonique stockée | Doublon proposé à la saisie |
|---|---|---|
| Poste | `workforce_employees.job_role_id = 3` → `workforce_job_roles.title = "Livreur"` | Champ catalogue `job_title` (définition id 18, active pour la société) |
| Service | `workforce_employees.department_id = 46` → `workforce_departments.name = "DPD"` | — |
| Date d'embauche | `workforce_employees.hire_date = 2026-01-01` | Champ catalogue `hire_date` (id 29, actif, **exigé pour le JobDomain logistique**) |
| Type de contrat | `workforce_employment_contracts` #2 : `contract_type = cdi`, `is_current = 1`, `status = active` | Champ catalogue `contract_type` (id 28, actif) |
| Régime | même contrat : `work_model_key = horaire`, `weekly_hours = 35.00` | — |
| Rémunération | `workforce_compensation_plans` : `monthly`, `base_salary_cents = 380000`, `effective_from = 2026-01-01` | — |
| Statut | `workforce_employees.status = active` | — |

Aucune valeur n'est stockée dans `field_values` pour ces trois champs. **Le risque n'est donc pas encore une divergence de données, mais la double saisie** : si quelqu'un remplit l'onglet, une seconde valeur naît (`field_values`, `model_type = employee`), sans lien avec le poste ni le contrat.

### 1.3 Mécanisme responsable

| Élément | Rôle dans le doublon |
|---|---|
| `app/Core/Fields/FieldDefinitionCatalog.php` (l. 189, 282, 292) | Déclare `job_title`, `contract_type` et `hire_date` comme champs **libres** du profil (`SCOPE_COMPANY_USER`) |
| `app/Core/Fields/FieldOwnership.php` | Les classe `EMPLOYMENT`, donc stockés sur l'Employee (`EmployeeFieldStore`, table `field_values`). La notion de **colonne canonique** n'existe pas. |
| `GET /company/members/{id}/fields` (`MembershipController::fields`) | Alimente `_PersonIdentity.vue` (`dynamicFields`) |
| `GET/PUT /workforce/employees/{id}/fields` (`EmployeeFieldController`) | Alimente `_EmployeeFields.vue`, qui émet `editable-codes` |
| `_PersonFile.vue` (l. 295, 612, 673) | Règle d'ADR-823 « un seul éditeur par champ » : on cache dans l'identité les codes **que l'éditeur RH affiche**. Elle ne connaît pas les données gérées par **d'autres** éditeurs canoniques (`_EmployeeProfile.vue` pour poste, service et date d'embauche ; section Contrat pour le type et le régime). |
| `_PersonOverview.vue` (l. 169, 181) | Lit déjà la source canonique (`emp.position.job_role`, `emp.contract`) : elle est correcte |
| Complétude (ADR-858) et exigences | `hire_date` est « exigé » par le JobDomain : la fiche peut être déclarée **incomplète** alors que la date existe dans la colonne canonique |

## 2. Matrice des sources canoniques RH

**Règle** : une information a **un seul stockage et un seul éditeur**. Elle peut être affichée partout, avec un lien « Modifier dans … » vers son éditeur.

| Information | Source canonique | Éditeur unique | Affichée (lecture seule) dans |
|---|---|---|---|
| Identité (nom, e-mail pro, téléphone pro) | `workforce_employees` (sans compte) ou `users` partagés (avec compte, ADR-752→755) | Informations › Identité | Vue d'ensemble, aperçu Personnes |
| Données personnelles (adresse, naissance, NIR, IBAN…) | `FieldOwnership::PERSON` : `users` (avec compte) ou Employee (sans compte) | Informations › Données personnelles (droits sensibles) | — |
| Matricule | `workforce_employees.employee_number` | Informations › Emploi | Liste, Vue d'ensemble |
| **Poste** | Affectation `workforce_employees.job_role_id` → `JobRole` | Informations › Emploi (sélecteur de poste) ; **par avenant** si le contrat le fige (§4) | Vue d'ensemble, contrat, planning |
| Intitulé libre | **Supprimé comme saisie** quand Workforce est actif : c'est le titre du poste. Sans Workforce, le champ reste l'unique éditeur (annuaire simple). | — | — |
| **Service** | `workforce_employees.department_id` → `Department` | Informations › Emploi | Vue d'ensemble, Personnes |
| Responsable | `workforce_employees.manager_id` | Informations › Emploi | Vue d'ensemble |
| **Date d'embauche** (entrée dans la relation d'emploi, ancienneté) | `workforce_employees.hire_date` | Informations › Emploi | Vue d'ensemble ; le contrat affiche **sa** date de début, qui est une autre donnée |
| **Type de contrat** | Contrat principal **applicable à la date** (`EmploymentContract.contract_type`) | Contrats & avenants | Vue d'ensemble, Personnes (filtre) |
| **Régime de travail** (horaire, forfait jours, forfait heures ; durée) | Contrat applicable + avenants effectifs (`work_model_key`, `weekly_hours`) | Contrats & avenants | Vue d'ensemble, politique de pointage ([21](21-time-attendance-policies.md)) |
| **Rémunération** | `CompensationPlan` du contrat applicable, **daté** (`effective_from`) | Contrats & avenants (un changement passe par un avenant) | Vue d'ensemble (droit rémunération) |
| Convention collective | `EmploymentContract.convention_collective_id` | Contrats & avenants | — |
| **Statut** | `workforce_employees.status`, **dérivé** des faits (contrat actif, suspension, sortie) | Aucun éditeur libre : il change par les actions (embauche, suspension, sortie) | Partout |
| Site habituel | (Proposé) affectation par défaut sur `WorkLocation` | Informations › Emploi | Planning, pointage |
| Politique de pointage | Résolution Company → poste → collaborateur ([21](21-time-attendance-policies.md)) | Réglages RH (défaut), Postes (référence), fiche (exception) | Fiche : « résultat effectif + origine » |

## 3. Comment supprimer le doublon sans second stockage

1. **Liaison canonique déclarée sur la définition de champ.** Une règle `validation_rules.canonical` (par exemple `employee.job_role`, `employee.hire_date`, `contract.contract_type`) est déclarée dans le catalogue. Elle étend `FieldOwnership`, déjà prévu pour ce type de règle explicite.
   - **Quand le module propriétaire est actif** (Workforce), le champ devient une **projection en lecture seule**. Sa valeur est lue depuis la source canonique, il porte le badge « Géré dans Emploi / Contrat » et un lien vers l'éditeur. Il n'est plus éditable ni stocké dans `field_values`.
   - **Quand le module est inactif**, le champ reste un champ libre ordinaire (annuaire simple), avec un seul éditeur.
2. **Complétude et exigences** : une exigence portant sur `hire_date` est satisfaite par la colonne canonique. Une fiche ne doit plus être déclarée incomplète à tort.
3. **La règle d'ADR-823** est étendue : on cache dans l'identité les codes édités par l'éditeur RH **et** les codes liés à une source canonique.
4. **Vue d'ensemble** : inchangée, elle lit déjà les sources canoniques. Elle devient **strictement une synthèse**, sans aucun champ éditable.
5. **Test d'invariant** : aucun code de champ n'a deux éditeurs pour une même personne, et aucune donnée canonique n'est inscriptible dans `field_values`.

## 4. Réconciliation réversible des données historiques

Certaines Companies ont pu saisir ces champs libres avant la correction.

| Étape | Règle |
|---|---|
| 1. Inventaire (lecture seule) | Pour chaque `field_values` lié à un code canonique, comparer à la source canonique. Classer en **identique**, **canonique vide** (la valeur libre peut la compléter), **divergent** ou **sans équivalent** (intitulé libre sans poste correspondant). |
| 2. Rapport par Company | Liste nominative, valeurs des deux côtés, proposition |
| 3. Application (sur GO, d'abord sur clone) | **Identique** : la valeur libre est archivée. **Canonique vide** : la canonique est complétée **via le cas d'usage** (audit, événement), puis la valeur libre est archivée. **Divergent** et **sans équivalent** : **rien d'automatique** ; une tâche « à arbitrer » est ouverte pour la RH (« Intitulé saisi : Chauffeur PL ; poste : Livreur — garder le poste, changer de poste, créer un poste ? »). |
| 4. Réversibilité | Les valeurs libres ne sont **jamais supprimées** : elles passent dans une table d'archive `field_values_reconciled` (valeur, date, décision, auteur). Une commande de restauration remet la valeur libre et annule la projection pour une Company donnée. |
| 5. Preuve | Exécution complète sur le clone marqué, rapport avant/après, puis DEV sur GO. **Les sociétés historiques ne sont jamais modifiées sans GO explicite.** |

## 5. Scénario : deux RH modifient la même fiche

**Contexte** : Emma et Hugo, RH, ouvrent la fiche de Karim (version 21).

| Temps | Emma | Hugo | Leezr |
|---|---|---|---|
| t0 | Ouvre Informations | Ouvre Informations | Présence : « Hugo consulte cette fiche » chez Emma, et réciproquement |
| t1 | Modifie l'**adresse personnelle** (non enregistrée) | Modifie le **téléphone professionnel**, enregistre | v22 ; événement `employee.updated {fields:[phone_work]}` (sans valeur) |
| t2 | Son formulaire **n'est pas écrasé** ; bandeau « Hugo a modifié : téléphone professionnel » ; le champ est actualisé, puisqu'elle n'y avait pas touché | — | Diffusion aux personnes ayant le droit de voir la fiche |
| t3 | Enregistre (`expected_version` 21, champs : adresse) | — | **Fusion sûre** : champ différent, sans invariant commun → acceptée (v23) |
| t4 | — | Change le **poste** de Karim (Livreur → Chef d'équipe) | **Pas de fusion automatique**. Le poste touche le contrat, la politique de pointage et le planning (invariant métier). L'action passe par le cas d'usage « changer de poste », qui exige l'avenant ou la date d'effet ([20](20-contracts-amendments.md)). |
| t5 | Modifie aussi le **téléphone professionnel** avec une vue v22 périmée | — | Conflit **sur ce champ seulement** : « Hugo l'a modifié à 10:42 : garder la sienne, la vôtre ? » |

### Champs jamais fusionnés automatiquement

Ils passent toujours par une action dédiée ou un conflit explicite :

- poste, service et responsable (impact sur le périmètre RH et le planning) ;
- statut (dérivé des faits) ;
- données contractuelles et rémunération (avenant) ;
- données sensibles : NIR, IBAN (conflit explicite et journalisé).

Pour une personne sans le droit sensible, la différence affiche seulement « un champ protégé a été modifié ».
