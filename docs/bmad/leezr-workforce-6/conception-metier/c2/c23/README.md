# C2.3 — Modes de suivi du travail par salarié (ADR-907), et finition C2.2.1

La conception est décrite dans `conception.md`.

Ce lot ne contient aucune règle légale ou conventionnelle nouvelle. La migration est **préparée et éprouvée sur clone**. Elle **n'est pas appliquée** sur `leezr` et attend ton GO.

Aucun push, aucun déploiement, planificateur global non activé.

## Préparation : fin de la vérification C2.2.1

| Point demandé | Ce qui est fait | Preuve |
|---|---|---|
| **Market sans référentiel essentiel** | La case à cocher n'est plus admise. Le refus est explicite (`planning_compliance_referential_incomplete`), à l'écran comme par l'API, même avec reconnaissance et motif. Le référentiel essentiel est déclaré dans le registre des règles (`RuleDefinitionRegistry::ESSENTIAL`) : semaine de référence, repos quotidien, repos hebdomadaire, durées maximales. **Parcours Platform** : l'onglet Marchés › Règles affiche l'encart « référentiel essentiel » (règle absente, à revoir ou validée). Une règle absente se complète par le circuit existant : proposition, second opérateur, revue juridique. La reconnaissance explicite reste réservée aux **questions d'interprétation** (repos partagé, nuit). | Tests C2.2.1 et C2.3. Recette : captures `16` (société bloquée, ni case ni bouton) et `17` (Platform). |
| **Règles françaises historiques « à revoir »** | Elles restent utilisables avec leur avertissement. Elles ne bloquent pas et ne sont jamais présentées comme validées : l'encart Platform les marque « à revoir ». | `test_the_platform_sees_the_essential_referential_of_a_market` |
| **Échange et remplacement dans le navigateur** | Le remplacement d'un livreur absent par un salarié qui aurait 8 h 30 de repos est refusé. Le refus reste désormais **affiché dans le volet**, alors qu'il n'apparaissait qu'en toast éphémère ; aucun remplacement n'est créé. L'échange Sal → Bob, accepté par Bob, voit son approbation refusée dans « Demandes & validations » ; l'échange reste « accepté » et rien n'est appliqué. Dans les deux cas, c'est le contrôle du créneau à sa création qui refuse en premier (repos quotidien). Le moteur de publication refait ensuite tous les contrôles, et une reconnaissance éventuelle s'y saisit (testé côté serveur). | Captures `14` et `15`, journal `c23-prep-log.json` |
| **Couverture : brouillons et publiée** | Le read model calcule à part la couverture **publiée** (`published_assigned`). Le planning affiche « publié x/n » sous la couverture prévue quand des brouillons la modifient, sur ordinateur et sur mobile. | Code de `CoverageReadModel` |
| **E2E ignorés** | Voir la section « E2E » ci-dessous. | Rapport JSON des quatre lots |

**Défaut trouvé pendant la recette et corrigé.**
- **Symptôme** : leezr.test renvoyait des erreurs 500 sur le planning, le cockpit et Mon espace.
- **Cause** : le cache de `SchemaGate` était commun à toutes les bases servies par la machine. Le clone de recette, migré, y avait inscrit « schéma C2.3 prêt », et leezr.test, non migré, l'a lu.
- **Correction** : la clé de cache contient maintenant la base (test `test_a_schema_ready_state_cached_by_another_database_is_never_read`). Après correction, leezr.test répond partout en 200 avec « mise à niveau en attente ».

## C2.3 : ce qui est livré

**Mode effectif = politique de suivi × régime du contrat à la date.** Une seule source : `TimePolicyResolver`.

| | Contrat éligible aux jours (Market `time.days_counting`) | Autre contrat |
|---|---|---|
| Politique A (pointage) | pointage, **décompte en jours**, avertissement | **pointage horaire** |
| Politique B (déclaration) | **suivi en jours** (journée, demi-journée, repos, absence) | **déclaration des heures** (début, fin, pause) |

Règles appliquées :
- **Pas de conversion.** Jamais de jours convertis en heures. Aucune heure supplémentaire horaire sur un décompte en jours, que les journées soient déclarées ou pointées.
- **Ni rôle ni poste ne dispensent du suivi horaire.** Un poste « Cadre » en déclaration, sur un contrat horaire, reste en **heures**.
- **Changer de mode ne touche pas au contrat.** Un conflit est signalé, jamais corrigé en silence.
- **Pas de repli codé.** Sans donnée Market `time.days_counting`, rien n'est décompté en jours, et c'est dit.

**Paramétrage.**
- **Société** : politique par défaut (existant), plus **politique par régime de contrat**, datée (Réglages › Temps de travail › Par régime de contrat).
- **Contrat et avenants** : le régime daté (C2) décide du décompte.
- **Fiche collaborateur** : nouvelle carte « Suivi du temps ». Elle montre :
  - le mode effectif, le décompte et l'origine ;
  - l'**historique daté** (passé, en vigueur, programmé) avec le régime ;
  - les **droits de la personne qui consulte** ;
  - l'**exception individuelle** datée et motivée ;
  - la déclaration faite pour la personne ;
  - les déclarations récentes ;
  - pour un forfait : le **compteur** et le **suivi de charge**.

**Droits** (permissions existantes, aucune nouvelle) :

| Action | Permission |
|---|---|
| Pointer ou déclarer pour soi | selon le mode (libre-service) |
| Déclarer pour un collaborateur, corriger | `time_manage`, dans le périmètre, jamais pour soi |
| Consulter | `view` |
| Approuver | `timesheet_approve` ou `timesheet_approve_team` |
| Paramétrer | `manage` |

**Libre-service (Mon espace).**
- **Déclaration des heures** : grille de la semaine, une journée future est refusée, le congé du jour est affiché.
- **Forfait** : boutons journée et demi-journée, plus compteur.
- Le pointage est refusé dans les deux modes déclaratifs.

**Intégrations.**
- **Feuille de temps** : chaque jour suit son mode.
  - Pointage : pointages.
  - Déclaration : heures déclarées, anomalies « déclaration manquante » et « en attente », jamais « pointage manquant ».
  - Jours : fraction de jour, total en jours, aucune heure supplémentaire.
  - Un congé ne demande rien ; une journée déclarée travaillée sur un congé crée un conflit.
- **Journée C3** : « à déclarer » ou « journée déclarée », jamais « manquant ».
- **Incidents** : seul le mode A en produit (ADR-903, test).
- **Cockpit RH** : « sans obligation de pointage ».
- **Planning** : mode affiché sur la ligne.
- **Conformité** : le régime du forfait est déjà lu.
- **Pré-paie** : décompte en jours, donc jours travaillés (demi-journées comprises), zéro heure de base implicite et zéro heure supplémentaire. Les profils horaires de la même paie sont inchangés.
- **Compteur du forfait** : le plafond vient du contrat (`forfait_days`, C2). Les jours déclarés ou pointés sont comptés, jamais un congé. Il est affiché par année civile, présentée comme une présentation : la période de référence n'est pas publiée, ce n'est pas une règle.
- **Suivi de charge** : revues datées (charge, repos, équilibre, actions, auteur). Aucune fréquence imposée.

## Recette (clone `leezr_audit_c23`, données FICTIVES, `scenarios/`)

| # | Scénario | Résultat |
|---|---|---|
| 1 | Livreur au pointage | Pointage horaire ; feuille en heures ; pré-paie en heures (16 h, dont 2 h supplémentaires). Congé du mercredi : aucune anomalie ce jour-là. |
| 2 | RH cadre à 35 h | **Pointe normalement** (contrat horaire, catégorie Cadre). Feuille en heures. Sa feuille n'est pas approuvable tant que des jours sans pointage restent à qualifier (comportement existant). |
| 3 | Exploitation au forfait jours | « Suivi en jours » (politique du régime). Déclare lundi, mardi et mercredi matin sur mobile, puis jeudi à l'écran. Compteur 3,5 / 218, restant 214,5. Pointage refusé (422). Feuille : 3,5 j, 0 h supplémentaire. Pré-paie : 3,5 j, 0 h supplémentaire. Suivi de charge saisi à l'écran. |
| 4 | Sal déclare ses heures sans badgeage | Grille de la semaine : lundi 7 h 30, mercredi 7 h ; mardi « Congés payés » affiché, rien à déclarer ; jeudi déclaré par le propriétaire (tracé « saisie par un tiers ») puis validé par le manager. Pointage refusé. Feuille : heures déclarées, « en attente » tant que ce n'est pas validé. Pré-paie en heures. |
| 5 | Changement de mode à date future | Temps partiel : exception « Déclaration » au 07/12 saisie **à l'écran**. Historique : « en vigueur jusqu'au 6 déc. » puis « programmé à partir du 7 déc. ». Contrat inchangé (horaire, temps partiel). |
| 6 | Absence ou congé dans chaque mode | Livreur : pas d'incident. Sal : congé affiché, rien attendu. Forfait : congé du vendredi compté à part, jamais dans les jours travaillés. |
| 7 | Plusieurs profils dans une même société | Planning (mode par ligne), cockpit, feuilles et pré-paie de la même semaine, sans conflit. |
| — | Droits | Propriétaire : tout. Manager d'équipe : approuve mais ne peut pas déclarer pour autrui (bouton absent, API 403) ; personne hors de son équipe : 404. Salarié : son espace seulement. Ordinateur et mobile (aucun débordement horizontal). |
| — | leezr.test en lecture seule | Écrans en 200, « mise à niveau en attente », aucune écriture, aucune erreur. |

Aucune erreur JS ou serveur pendant la recette.

Plusieurs données ont été préparées par des scripts **réservés au clone** :
- la semaine du 23 novembre ;
- une rémunération pour Sal ;
- le mot de passe de recette de Lucie ;
- le retrait temporaire, puis la restauration, d'une règle du référentiel ;
- la suppression de feuilles fictives laissées par une recette précédente.

## Tests

- `tests/Feature/C23TrackingModesTest.php` (10 tests) : matrice des modes, poste « Cadre », forfait au pointage, absence de donnée Market, date future et historique, heures par semaine et pour autrui avec droits et trace, feuille de temps des trois modes, forfait pointé sans heures supplémentaires, journée C3, compteur et congé, suivi de charge, détection de présence, cache par base.
- `tests/Feature/C23PayrollDaysTest.php` : pré-paie en jours à côté de profils horaires.
- Mises à jour : `C221PlanningComplianceTest` (référentiel, Platform) ; `Adr870TimePoliciesTest` (le mode B sur un contrat horaire est une déclaration d'heures, changement voulu).

## Migration (en attente de ton GO pour leezr)

`2026_12_31_000008_c23_tracking_modes`, additive :
- `scope_key` sur les affectations ;
- heures, `counting` et `declared_by` sur les déclarations ;
- `tracking_mode` et `day_fraction` sur les lignes de feuille ;
- `counting` et `total_worked_days` sur les feuilles ;
- nouvelle table `workforce_workload_reviews`.

Sur le clone : seule migration en attente, appliquée, annulée puis réappliquée sans erreur. Sur `leezr` : **en attente**. Le code fonctionne sans elle grâce à `SchemaGate`.

## Validation

- **PHPUnit** : 5164 tests, 0 échec, 13 ignorés.
- **JS** : 75/75.
- **Build** : OK.
- **E2E** (4 lots, clones neufs de `leezr` avec la migration C2.3 appliquée **sur les clones**) : 196 réussis, 2 ignorés, 0 échec.

## E2E ignorés

- **`audit842-crawl` (company)** : ignoré par conception. Il ne tourne que pendant la campagne d'audit 4.2 (`AUDIT_SCOPE`), et il l'était déjà en C2.2.
- **`workforce-lot4a-dnd` A** (modèle glissé vers une cellule) : il passait le 25 novembre et s'ignore depuis le 26, dès la passe C2.2.1, donc avant le code C2.3.
  - **Diagnostic** : la sonde API du test crée bien le créneau (201) pour le salarié retenu. Le glisser-déposer, lui, **n'envoie aucune requête** : la cible est loin dans la liste et le défilement automatique dérive. C'est le cas que le test prévoit explicitement (« base saturée »).
  - **Couverture** : le mécanisme reste prouvé par le scénario B (déplacement au pointeur) et par 4B.2 (création groupée depuis la palette), qui passent. Le dépôt d'un modèle depuis la palette n'est donc plus exercé tant que ce test dépend des données du jour : il faudrait le rendre déterministe (cible visible et préparée). Ce point reste ouvert, aucune assertion n'a été affaiblie.
  - Les autres scénarios des passes C2.2 et C2.3 sont tous présents : même liste, mêmes 198 tests.

## Points ouverts

- **Période de référence du forfait et fréquence des entretiens** : non publiées, aucune valeur inventée.
- **Obligations de décompte par régime** (diagnostic B4) : non modélisées. Elles relèvent de données Market validées.
- **Heures déclarées en pré-paie** : le seuil quotidien existant s'applique, d'où les 30 min supplémentaires de Sal le lundi. Comportement inchangé, à qualifier.
