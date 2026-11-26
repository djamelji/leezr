# C2.2.1 — Finition de la conformité prévisionnelle du planning (ADR-907)

C2.2 (commit `2dbcd932`) a été reçu. C2.2.1 corrige et complète C2.2 sur cinq points avant les autres lots.

Aucune migration. Aucune valeur légale publiée. Aucune écriture sur `leezr.test`. Aucun push.

## 1. Repos hebdomadaire

### Textes et jurisprudence vérifiés

- **Code du travail**
  - L3132-1 : pas plus de six jours de travail par semaine.
  - L3132-2 : un repos de 24 heures consécutives, auquel s'ajoutent les heures consécutives du repos quotidien.
- **Directive 2003/88/CE**
  - Art. 5 : 24 h de repos consécutives par période de sept jours, plus les 11 h de repos journalier.
- **Cass. soc., 13 novembre 2025, n° 24-10.733** (FS-B)
  - Toute semaine civile, du lundi 0 h au dimanche 24 h, doit comporter un repos de 24 heures consécutives, auquel s'ajoutent les heures du repos quotidien.
  - Le repos n'a pas à être donné au plus tard le lendemain du sixième jour de travail consécutif.
  - Un salarié peut donc travailler jusqu'à 12 jours d'affilée (repos au début de la 1ʳᵉ semaine et à la fin de la 2ᵉ), sous réserve de dispositions conventionnelles plus favorables.
  - Sources consultées : commentaires publiés (CMS Francis Lefebvre, Service-Public, Seban & Associés). L'arrêt intégral n'a pas été lu ici.

### Algorithme audité

Lecture appliquée par le moteur :
- un repos continu au moins égal au minimum du Market (35 h, valeur « à revoir ») ;
- dont au moins « minimum − repos quotidien » (24 h) tombe dans la semaine de référence ;
- les 11 h complémentaires peuvent déborder sur la semaine voisine.

Cette lecture est cohérente avec l'arrêt. L'arrêt exige les 24 h dans la semaine civile ; il ne dit pas où se placent les 11 h. Le cas d'école (repos du samedi soir au lundi matin) l'exige d'ailleurs : sans ce débordement, il serait refusé.

Cas testés (serveur et navigateur) :
- 12 jours conformes, et un 13ᵉ jour en infraction ;
- dimanche à cheval sur la semaine suivante ;
- nuits ;
- changement d'heure (temps réel) ;
- semaine commençant le dimanche (valeur FICTIVE de Market) ;
- fuseau de La Réunion (la semaine est découpée dans le fuseau du salarié).

### Ce qui reste une question pour le relecteur juridique : jamais présenté comme certain

| Question | Traitement |
|---|---|
| Un même repos peut-il servir aux deux semaines ? Exemple : un repos de 56 h donne 24 h à chaque semaine, alors que deux repos de 35 h en exigeraient 70. | **Non vérifiable**, cause « interprétation », contrôle essentiel. Ni infraction, ni conformité. |
| Une nuit qui finit le dimanche compte-t-elle un 7ᵉ jour travaillé ? | **Non vérifiable**, cause « interprétation », contrôle essentiel. |
| La semaine de référence vient du Market (lundi 0 h, valeur « à revoir »). La loi permet un autre début par accord collectif, mais le moteur ne lit pas cette donnée conventionnelle. | La semaine est signalée « à revoir » dans le rapport. |
| Le repos hebdomadaire utilise le minimum du Market (35 h), sans le recalculer quand une convention réduit le repos quotidien. | À confirmer par le relecteur. |

Le moteur détecte le repos partagé quelle que soit la plage publiée, car il lit les semaines voisines. Une semaine qui a son propre repos ne « consomme » pas celui de la semaine suivante.

## 2. Jours travaillés par semaine

- `work_days_week_max` (par semaine de référence) et `consecutive_work_days_max` (série) sont deux règles distinctes du moteur réglementaire. Aucune valeur n'est publiée pour l'une ni pour l'autre.
- Les valeurs passent par la chaîne Market → convention (population, validée) → entreprise. Une politique interne plus stricte (jours de repos, jours consécutifs) reste une **condition supplémentaire**, avec le comportement choisi par l'entreprise.
- Démonstration avec des règles **FICTIVES**, présentes dans la base de test ou le clone uniquement :
  - 7 dates avec un repos de 44 h : le repos hebdomadaire est respecté, les jours par semaine sont en infraction ;
  - 12 jours consécutifs : la règle par semaine est respectée, une limite fictive de 10 jours consécutifs est dépassée ;
  - convention (personnel roulant, 5 jours) appliquée à sa seule population ;
  - politique « 2 jours de repos » de l'entreprise, en mode bloquant.

## 3. Conformité inconnue : trois états distincts

| État | Sens | Publication |
|---|---|---|
| **Conforme** | Tous les contrôles essentiels sont vérifiés avec des règles **validées**. | Oui |
| **Non conforme** | Infraction à une règle impérative. | Bloquée. Aucune confirmation ne la lève. |
| **Non vérifiable** | La cause est indiquée : donnée manquante, règle absente, règle non validée, interprétation à confirmer, régime du contrat. | Voir ci-dessous |

Le rapport indique toujours :
- les **contrôles effectués** ;
- s'ils l'ont été avec des valeurs non validées ;
- chaque point non vérifiable, avec sa cause.

**Traitement proposé et appliqué pour un contrôle essentiel non vérifiable.**
- Contrôles concernés : repos quotidien, durées quotidienne et hebdomadaire, repos hebdomadaire. Ils deviennent non vérifiables faute de règle, faute de semaine de référence, ou pour une question d'interprétation (y compris sur une règle publiée).
- La publication exige alors une **reconnaissance explicite** : une case à cocher et un motif. Ce n'est pas une dérogation.
- Elle est enregistrée sur les créneaux et dans le journal : `unverified_acknowledged`, motif, auteur.
- Le statut reste « non vérifiée », jamais « conforme ».
- Une infraction n'est jamais levée par cette reconnaissance.
- Cela vaut pour la publication à l'écran, par l'API, pour un remplacement et pour l'approbation d'un échange.

Une règle seulement « à revoir » (cause « validation ») n'exige pas de reconnaissance. Elle est affichée telle quelle. C'est le cas des valeurs FR actuelles.

**Conséquence à arbitrer.** Une société dont le Market n'a aucune règle de temps de travail devra confirmer chaque publication. Neuf anciens fichiers de tests étaient dans ce cas : ils tournent désormais dans un Market configuré, ce qui n'affaiblit aucune de leurs assertions.

## 4. Publication sélective

- L'aperçu renvoie le plan `publish` / `keep_draft`, avec les raisons. Le dialogue affiche :
  - « Sera publié (N) » ;
  - « Restera en brouillon (M) », avec le motif de chaque créneau ;
  - un bouton « Publier les N créneaux publiables ».
- Le serveur évalue le planning **tel qu'il sera publié** : créneaux publiés plus créneaux retenus, les autres brouillons restant hors du calcul. Les dépendances sont prises en compte :
  - deux brouillons trop proches ne sont pas retenus tous les deux ;
  - un brouillon trop proche d'un créneau déjà publié est écarté.
- Le choix est déterministe (ordre chronologique par salarié). L'ensemble retenu est réévalué en entier.
- Le client envoie la liste qu'il a vue (`expected_shift_ids`). Si la liste recalculée diffère, la réponse est `planning_compliance_plan_changed` et rien n'est publié. Aucune publication partielle silencieuse.
- Sans `expected_shift_ids`, la publication reste en tout ou rien, comme avant.

## 5. Convention : disposition ciblée non validée

Cas testé : le repos quotidien de 12 h pour le personnel roulant (FICTIF, « à revoir »), face à un livreur qui a 11 h 30 de repos.
- La valeur appliquée reste celle du Market (11 h). Aucun constat n'est émis sur la base des 12 h.
- Le rapport affiche : « Disposition conventionnelle « repos quotidien » (12 h, population : personnel_roulant) identifiée mais non appliquée : non validée juridiquement ».
- La publication est enregistrée « non vérifiée », jamais « conforme selon la convention ».
- Une fois la disposition validée (validation FICTIVE en base de test), elle s'applique et bloque.

## Recette (clone neuf `leezr_audit_c221b`, données FICTIVES, `scenarios/`)

| # | Scénario | Résultat |
|---|---|---|
| 1 | 12 jours (mardi 6 → samedi 17 avril), puis un 13ᵉ jour | 12 jours publiés (200 au premier passage ; 422 au rejeu, ils étaient déjà publiés). 13ᵉ jour : alerte bloquante « repos 18 h < 35 h » et « 7 jours > 6 (FICTIF) ». Capture `01`. |
| 2 | Repos partagé (RH), dimanche publié seul depuis un téléphone | Statut « confirmation explicite requise », bouton grisé avant la case, publication 200 après reconnaissance et motif. Pas de débordement horizontal. Captures `02`, `03`. |
| 3 | 7 dates avec 44 h de repos, puis une nuit du samedi au dimanche | Jours par semaine en infraction, repos hebdomadaire respecté. Pour la nuit : « 6 jours planifiés, mais 7 jours calendaires… soumis au relecteur ». Captures `04`, `05`. |
| 4 | Publication sélective (livreur) | API avec liste périmée : 422 `plan_changed`. Dialogue : 3 publiés, 2 restent en brouillon (repos de 9 h, journée de 13 h). Vérifié après coup. Captures `06`, `07`. |
| 5 | Convention non validée | 12 h non appliquées, affichées avec la valeur et la population. Publication 200, enregistrée « non vérifiée ». Capture `08` (prise avant l'ajout de l'unité « h » sur la durée quotidienne). |
| — | `leezr.test` en lecture seule | Barre affichée, conformité 200, 0 écriture, 0 erreur. Captures `09`, `10`. |

Aucune erreur JS ou serveur pendant la recette. Dans le jeu de données, le lundi 12 avril est un import, car l'écran le refusait pour une raison de couverture (sureffectif), sans rapport avec le temps de travail.

## Tests

`tests/Feature/C221PlanningComplianceTest.php` (12 tests) :
- semaine civile, 12 et 13 jours ;
- dimanche à cheval, nuits, changement d'heure ;
- semaine du Market et fuseau du salarié ;
- repos partagé, plus reconnaissance ;
- repos partagé quelle que soit la plage publiée ;
- jours par semaine distincts des jours consécutifs ;
- convention, population et politique de l'entreprise ;
- nuit sur un 7ᵉ jour calendaire ;
- trois états et reconnaissance ;
- remplacement avec reconnaissance ;
- publication sélective ;
- convention non validée.

C2.2 (`C22PlanningComplianceTest`) a été ajusté sur un seul point voulu : la publication ne compte plus un brouillon qui n'est pas publié (50 h au lieu de 52 h, toujours bloqué). Le tableau prévisionnel, lui, le compte toujours.

Validation complète (2026-11-26) :
- PHPUnit : 5152 tests, 0 échec, 13 ignorés.
- JS : 75/75.
- Build : OK.
- E2E (4 lots sur des clones neufs de `leezr`) : 196 réussis, 2 ignorés, 0 échec.

## Hors périmètre (non commencé)

- C4, fonctions complémentaires, modes individuels de pointage.
- Dérogations légales (aucune n'est publiée), jours fériés.
- Semaine de référence fixée par un accord collectif.
