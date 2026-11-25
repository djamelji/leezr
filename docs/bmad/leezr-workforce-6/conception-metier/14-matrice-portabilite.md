# 14 — Matrice de portabilité (complément ADR-907)

But : démontrer que l'architecture universelle (doc 13) couvre des métiers et des pays différents **sans dupliquer
Workforce**. Pour chaque cas : ce qui se configure **sans code** (données Platform, presets JobDomain, configuration
Company, contrats), ce qui exige une **extension métier** (contrat d'extension, doc 13 §4), ce qui exige une
**validation juridique** avant d'être appliqué. Les règles citées sont des **pistes d'étude [J]**, jamais des valeurs
à saisir telles quelles.

État Leezr au 2026-11-25 [C] : Markets actifs **France** (règles validées : 8 de temps de travail) et
**Royaume-Uni** (**aucune** règle) ; JobDomains existants : `logistique`, `beta-services`. Restauration et coiffure
**n'existent pas** encore comme JobDomains : leur création est elle-même une opération Platform sans code (doc 13 §6).

## 1. Synthèse
| Capacité | Logistique (FR) | Restauration (FR) | Salon de coiffure (FR) | Activité de services au Royaume-Uni |
|---|---|---|---|---|
| Planning, pointage, incidents, absences totales / partielles, remplacements, validation | sans code | sans code | sans code | sans code |
| Régimes : temps plein, temps partiel, forfait | sans code (stratégies §3) | sans code | sans code | sans code ; **valeurs légales non configurées** |
| Coupures dans la journée (deux périodes) | sans code (existe [C]) | sans code — usage fréquent | sans code | sans code |
| Majorations d'heures au-delà de la référence | données (barème) + validation | données + **validation** (règles propres à la convention à étudier) | données + validation | **non applicable** tant qu'aucune règle validée |
| Nuit / dimanche / jours fériés | données (calendrier FR P1) + validation | données + validation (fréquent) | données + validation (dimanche / lundi selon usage) | calendrier non configuré → « non configuré » |
| Convention | IDCC 0016 à étudier ; suggestion JobDomain | HCR (IDCC 1979) à étudier ; suggestion JobDomain | Coiffure (IDCC 2596) à étudier ; suggestion JobDomain | sans objet tant que non étudié |
| Avantages repas / événements comptés | — | sans code si la stratégie `counted_events` existe ; règle **à valider** | — | — |
| Temps de conduite (conducteurs) | **extension** `transport.driving` (TimeSourceAdapter, FactTypeProvider, PlanningConstraintProvider, CountingStrategyProvider) | — | — | — |
| Commissions sur prestations | — | — | hors Workforce (vente / caisse) ; variable de paie via `PayrollVariableContributor` **si** demandé | — |
| Déclaration sociale | extension Market FR (DSN) | idem | idem | aucune (hors périmètre) |

## 2. Logistique — France (cas d'épreuve historique)
| Élément | Sans code | Extension | Validation juridique |
|---|---|---|---|
| Postes (préparateur, cariste, chef de quai, conducteur), modèles de semaine, besoins de couverture | preset JobDomain `logistique` (aujourd'hui profil codé `OrgProfileRegistry` [C] → à transformer en données) | — | — |
| Convention | Company confirme (existe [O]) une convention suggérée | — | **IDCC 0016** : champ d'application, classifications, règles de temps (doc 05 §2) |
| Sédentaires : décompte au-delà de la durée de référence, barème, contingent, repos acquis | stratégies `period_threshold`, compteurs génériques | — | barème supplétif / conventionnel, contingent, contreparties |
| Nuit, dimanche, fériés (activité continue) | calendrier Market (P1), plage de nuit comme règle | — | plage, contreparties, dérogations dimanche |
| Conducteurs (personnel roulant) | régime « roulant » sur le contrat (couche 6) | **extension `transport.driving`** : temps de conduite / de service depuis une source externe, contraintes de conduite, stratégie de décompte propre | temps de service, équivalences, période de décompte, contingent spécifique, taux de branche, règlement européen sur les temps de conduite |
| Intérimaires | ressources planifiables hors paie (D08) | — | — |

## 3. Restauration — France
| Élément | Sans code | Extension | Validation juridique |
|---|---|---|---|
| JobDomain « Restauration » : postes (salle, cuisine, plonge), modèles de service (midi / soir, coupure), modules pertinents | **création Platform** (données) | — | — |
| Coupures, horaires fractionnés | deux périodes par jour (existe [C]) ; amplitude comme règle | — | amplitude maximale, nombre de coupures (convention) |
| Durée de référence et majorations propres à la convention | barème par tranches (`period_threshold`), données | — | **HCR (IDCC 1979)** : durée et majorations à étudier (la branche a eu des régimes spécifiques ; aucune valeur à saisir sans revue) |
| Repos hebdomadaire (souvent 2 jours), jours fériés | règles + calendrier | — | jours fériés garantis / compensés selon convention |
| Avantage en nature repas | stratégie `counted_events` (créneau couvrant une plage de repas) → variable de paie | seulement si `counted_events` n'existe pas encore (alors : `CountingStrategyProvider` générique, réutilisable) | conditions d'attribution (convention) |
| Saisonniers, extras, CDD d'usage | types de contrat par Market (données) | — | cas de recours (Market) |
| Pourboires | hors Workforce | — | — |

## 4. Salon de coiffure — France
| Élément | Sans code | Extension | Validation juridique |
|---|---|---|---|
| JobDomain « Coiffure » : postes (coiffeur, apprenti, manager), amplitude d'ouverture, fermeture hebdomadaire | **création Platform** (données) | — | — |
| Apprentis mineurs | champ d'application par **âge** (couche 6) ; règles Market pour les jeunes travailleurs | — | durées et repos des mineurs (Market), dispositions de la convention |
| Temps partiel fréquent | stratégie `contractual_part_time` | — | durée minimale, heures complémentaires (convention **Coiffure, IDCC 2596** à étudier) |
| Fermeture dimanche / lundi | politique Company (jours travaillés) + règles de repos | — | repos dominical / dérogations éventuelles |
| Commissions sur prestations / ventes | hors Workforce ; si la Company le demande : variable de paie | `PayrollVariableContributor` alimenté par un module Ventes (futur) | — |
| Petites structures (effectif faible) | effectif comme critère de champ (couche 3/5) | — | seuils d'effectif des règles |

## 5. Activité de services au Royaume-Uni (Market existant, sans règle)
| Élément | Sans code | Extension | Validation juridique |
|---|---|---|---|
| Planning, pointage, absences, incidents, remplacements, validations | **fonctionnent tels quels** (aucune dépendance au Market) — **après** correction des écarts doc 13 §7 (fuseau Paris forcé à la création depuis un modèle, `if 'FR'` du contrôle hebdomadaire, replis `'FR'`) | — | — |
| Contrôles légaux (durées, repos, pauses) | « non vérifiables » avec bandeau « règles du pays non configurées » [C] (comportement existant `STATUS_NOT_VERIFIABLE`) | — | **à constituer** : identification des textes britanniques applicables (Working Time Regulations, statutory leave, bank holidays…) puis saisie par Platform avec sources — **aucune valeur proposée ici** |
| Jours fériés (par nation constitutive) | calendrier Market + **périmètre géographique** (couche 2, régions) | — | calendriers officiels à sourcer |
| Congés | types d'absence par Market (données) ; unités et acquisition par règles | — | droit à congé, unités, acquisition |
| Décompte au-delà de la référence | stratégie `averaging` ou `period_threshold` selon les règles validées | — | stratégie légale à qualifier |
| Paie | variables mesurées sans valorisation ; aucune déclaration | `PayrollDeclarationAdapter` GB si un jour requis | — |
| Langue, devise, fuseau | Market (existe [C] : `Europe/London`) | — | — |

## 6. Conclusion de portabilité
- **Aucun des quatre cas n'exige de dupliquer Workforce.** Trois exigent seulement données + validation ; la
  logistique exige en plus une **extension** pour les conducteurs (temps de conduite), justement parce que c'est un
  besoin métier réel et non générique.
- **Pré-requis universels** (doc 13 §7) : supprimer le fuseau Paris forcé, le `if 'FR'`, les replis `'FR'`, les
  constantes de paie et le profil logistique codé — sinon le cas Royaume-Uni échoue dès la création de créneaux depuis
  un modèle.
- Les stratégies `counted_events`, `averaging`, `equivalence` et `contractual_part_time` sont à intégrer au noyau
  (C4) pour que restauration, coiffure et Royaume-Uni restent « sans code ».
