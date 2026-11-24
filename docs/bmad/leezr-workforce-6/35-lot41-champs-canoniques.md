# Workforce 6.0 · 35 — Lot 4.1 : une seule source par donnée RH, campagne de recette fiable

> 2026-11-24 · ADR-894.1 · local, non poussé, non déployé. Base : lot 4 (`899bf205`). Écritures sur le clone
> `leezr_recipe_lot0` uniquement ; `leezr` lue seulement (aucune donnée modifiée).

## 1. Matrice des champs (audit)

Valeurs mesurées en lecture sur `leezr` (`field_definitions`, `field_activations`, `field_values`).

| Libellé (avant) | Identifiant | Stockage | Éditeur avant | Consommateurs | Source canonique | Sociétés (activé) | Valeurs historiques | Décision |
|---|---|---|---|---|---|---|---|---|
| Intitulé de poste | `job_title` (déf. 18, système) | `field_values` (employé / adhésion / compte) | formulaire « Informations complémentaires » **si aucun poste RH** | profil, complétude, variables de documents | **Poste RH** `workforce_employees.job_role_id` → `job_roles.title` | 1, 2, 3, 31-34, 101, 105 | **0** | projection **lecture seule toujours** (avec Workforce + fiche RH) ; lien vers l'éditeur Emploi |
| Type de contrat | `contract_type` (28) | idem | idem si aucun contrat | profil, complétude, documents | **contrat courant** `employment_contracts.contract_type` | idem | **0** | idem (éditeur Contrat) |
| Date d'embauche | `hire_date` (29) | idem | idem | complétude (obligatoire logistique) | **fiche RH** `workforce_employees.hire_date` | idem | **0** | idem (Emploi) |
| Statut | `employee_status` (30) | idem | idem | profil | **cycle de vie** `workforce_employees.status` | 1, 2, 3, 31-34, 101 | **0** | idem (Emploi) |
| Mode de travail | `work_mode` (44) | `field_values` | formulaire | profil | **aucune** : sur site / hybride / télétravail ≠ modèle de temps du contrat (horaire, forfait jours, forfait heures) | 1, 2, 3, 31-34, 101 | **0** | **conservé** (donnée propre à la société) ; libellé clarifié « Lieu d'exercice (sur site, hybride, télétravail) » |
| Planning horaires | `work_schedule` (43) | `field_values` | formulaire | profil | **aucune** : horaire habituel déclaré (jour / soir / nuit / roulement) ≠ créneaux datés du planning | idem | **0** | **conservé** ; libellé clarifié « Horaire habituel (jour, soir, nuit, roulement) » |
| Rôle (dans « Informations personnelles ») | `company_role_id` de l'adhésion | `memberships` (RBAC) | formulaire d'identité **et** section Accès | permissions | **RBAC** (section « Accès & autorisations », droits existants) | toutes | — | **retiré** du formulaire d'identité de la fiche (géré dans Accès) ; inchangé ailleurs (paramètres du compte, fiche membre) |

Libellés semblables mais concepts différents : `work_mode` / modèle de travail du contrat, `work_schedule` / planning — **non supprimés**.

## 2. Règle appliquée (une seule source)

- **Avec Workforce et une fiche RH**, un champ du catalogue qui duplique une donnée canonique est **toujours** une projection en lecture seule (`source: canonical`, `editable: false`), même vide (`status: missing` → « à renseigner dans l'éditeur Emploi / Contrat »). Toute écriture est refusée (422, message traduit). Avant, il redevenait un champ libre tant que la donnée canonique était vide → double saisie possible.
- **Une ancienne saisie n'est jamais supprimée** : elle reste en base et est renvoyée comme `historical` (valeur de la fiche ou de l'adhésion), jamais utilisée ni comptée dans la complétude.
- **Sans Workforce** (ou sans fiche RH), rien ne change : le champ reste libre (test `without_workforce_the_field_stays_an_ordinary_free_field`).
- Responsabilités : poste = affectation RH ; contrat + avenants = conditions contractuelles ; modèle de travail = contrat ; planning = créneaux ; RBAC = rôles d'accès ; champs personnalisés = données propres à la société.
- Aucune table, aucune migration, aucun stockage parallèle. Les libellés du catalogue évoluent par la synchronisation système (ADR-832 : les valeurs administrées sont préservées) — appliquée au clone seulement.

## 3. Fiche collaborateur

- « Informations personnelles » : identité et coordonnées seulement (plus de sélecteur de rôle d'accès).
- « Informations complémentaires » : uniquement les champs propres à la société (plus d'« Intitulé de poste », d'où la seule saisie du poste dans l'éditeur Emploi).
- Éditeur Emploi : crochets de test `employment-edit`, `employment-job-role`, `employment-save`.

## 4. E2E « Ajouter une personne » (causes réelles)

| Échec | Cause réelle | Correction |
|---|---|---|
| case « accès » hors écran | le bouton « Ajouter une personne » ouvre un **menu** (Embauche complète · Ajout rapide) depuis l'ADR-818 ; les scénarios (et le helper partagé) cherchaient le tiroir sans choisir « Ajout rapide » | le scénario choisit « Ajout rapide » (20 appels, dont le helper `createEmployeeViaTeam`) ; les 4 specs qui vérifient déjà le menu sont inchangés |
| tiroir rendu dans la page | `PersonAddDrawer` était un `VNavigationDrawer` brut (hors ADR-890) | converti en `AppDrawer` (rendu à la racine, défilement, `data-test` conservé sur l'élément du tiroir) |
| recherche introuvable | libellé « Rechercher un collaborateur… » devenu « Rechercher une personne… » | crochet stable `people-search` (5 specs) |
| textes attendus | « Invitation en attente » → « Invitation envoyée » ; état vide filtré « Aucune personne ne correspond à ces critères. » | assertions alignées sur les libellés réels (même état vérifié) |

## 5. Captures de recette

64 specs écrivent désormais sous `E2E_OUT/<dossier>` quand la variable est définie (sinon : comportement de référence inchangé). Les modifications déjà présentes dans l'arbre de travail (`docs/bmad/ux2-777`, `ux4-779`, `adr795`, `tests/e2e/__screens__/m7-lot4`) n'ont été ni restaurées ni commitées. 12 specs écrivent encore par des chemins littéraux (à migrer).

## 6. Recette (clone)

| Contrôle | Résultat |
|---|---|
| Champ `job_title` sans poste | `source canonical`, `editable false`, `status missing` ; saisie libre → **422** |
| Poste modifié depuis l'éditeur Emploi | `PUT /workforce/employees/3` 200 → projection « Livreur » et en-tête de fiche « Livreur » |
| Poste par avenant daté du jour (signature papier) | avenant **en vigueur** à la signature → poste « Planification » → projection mise à jour |
| Ancienne saisie | conservée (fiche ou adhésion), renvoyée en `historical`, jamais écrasée (tests) |
| Autre société | `GET …/employees/3/fields` avec la société 2 → **403** |
| Société sans Workforce | champ libre (test serveur) |

**Tests** : PHP complet **5 033 réussis, 0 échec, 13 ignorés** ; nouveaux / adaptés : `Adr867…::test_an_empty_canonical_field_is_still_projected_and_history_is_kept`, `Adr795EmployeeFieldsTest` / `Adr7951HrDataConsistencyTest` (scénarios de champs libres portés sur `geographic_zone` / `work_schedule`, refus des doublons conservés), `Adr796PrerequisitesTest` (valeur d'adhésion visible en historique). E2E (clone) : `m7-lot2-people` + `m7-lot4-recette` + `workforce-lot4-contracts` **10 réussis, 1 ignoré, 0 échec** après correction ; `e3r-r4 › filtres en bottom-sheet` vise la page retirée `/company/workforce/employees` (scénario obsolète, laissé tel quel, décision à prendre). Accessibilité : 21 cases de sélection sans nom sur la liste Personnes → 0.

## 7. Blocages / restes

1. L'historique (`historical`) est exposé par l'API mais pas encore affiché dans la carte Emploi.
2. 12 specs E2E écrivent encore leurs captures par chemin littéral.
3. Les libellés clarifiés n'atteindront `leezr` / DEV / PROD qu'à la prochaine synchronisation système (déploiement).
