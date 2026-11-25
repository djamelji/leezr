# C2.1 — Trois diagnostics complémentaires (audit, non implémentés)

2026-11-25 · lecture du code + reproduction sur clone `leezr_audit_c21` (C : `diag-c-planning.mjs`, journal
`../diag-c-log.json`). Aucune valeur légale inventée ; aucune écriture sur leezr.

---

## A. Avenants ajoutant ou retirant des fonctions complémentaires (ex. chauffeur + formateur)

**Existant**
- Un salarié porte **un seul poste** (`employees.job_role_id`). L'avenant de type « Poste » remplace ce poste à sa date
  (`Amendment::FIELDS['job_role_id']`) ; l'ancien est figé dans les termes d'origine (C2).
- Les exigences documentaires (permis, habilitations, visites) s'appliquent **par poste** (`applicability.job_role_ids`,
  `EffectiveRequirementResolver` : correspondance sur l'unique `job_role_id`).
- Les politiques de suivi du temps peuvent viser un poste (`TimePolicyAssignment` scope `job_role`), une seule fois.
- Le rôle d'accès (RBAC) est distinct et unique par membre.

**Manques**
| # | Constat | Effet |
|---|---|---|
| A1 | Aucune notion de **fonction complémentaire** : ajouter « formateur » à un chauffeur oblige à changer de poste. | les exigences du poste chauffeur (permis, FIMO…) disparaissent du suivi quand on choisit « formateur » |
| A2 | Aucune date de fin de fonction : « retirer la fonction formateur au 1er mars » n'est pas représentable sans réécrire le poste. | historique inexact |
| A3 | Exigences, politique de temps, planification par compétence : calculées sur un seul poste. | une fonction cumulée n'apporte ni ses exigences ni ses contraintes |
| A4 | L'avenant n'exprime pas la fonction ajoutée / retirée, seulement « avant → après » d'un poste unique. | la RH ne voit pas « + formateur depuis le … » |

**Lot proposé (A)** : `employee_functions` datées (poste principal + fonctions complémentaires, début / fin, origine
avenant), avenant « Ajout / retrait de fonction » ; exigences = **union** des fonctions actives à la date ; politique de
temps : salarié > poste principal > entreprise, conflit signalé si une fonction complémentaire impose un autre mode ;
le poste principal reste la seule base de la classification (C2) sauf avenant de classification explicite.

---

## B. Modes individuels de suivi du travail (pointage, déclaration, suivi en jours)

**Existant (ADR-870)**
- Politiques nommées en **mode A** (pointage), **B** (confirmer ma journée), **C** (pas de pointage individuel, avec
  mécanisme de substitution accepté par le Market), canaux, géolocalisation proportionnée, validation auto / manager / RH.
- Affectations **datées** à l'entreprise, à un poste ou à un salarié (exception individuelle avec motif) ;
  `TimePolicyResolver::at()` : salarié > poste > entreprise > mode A, avec origine et avertissements.
- Le moteur de pointage refuse le pointage en mode B / C ; le détecteur de présence ne relève retards / absences qu'en
  mode A ; le mode B compte des **jours** seulement sur un contrat `forfait_jours` (donnée Market `time.days_counting`).
- Planchers Market (mode C sans mécanisme refusé, rétention de géolocalisation) gouvernés par la Platform.

**Manques**
| # | Constat | Effet |
|---|---|---|
| B1 | Le mode n'est **pas lié au régime du contrat** : un forfait jours peut rester en mode A (pointage), un horaire en mode B sans contrôle. | incohérence contrat ↔ suivi (signalée nulle part) |
| B2 | Feuille de temps, conformité (`WorkTimeComplianceChecker`) et paie ne lisent pas la politique : elles partent des pointages. Les déclarations de mode B ne sont pas un décompte d'heures. | un salarié en mode B ou C a des feuilles vides / « aucune heure » en paie |
| B3 | Forfait jours : le plafond annuel (`forfait_days`, C2) n'est **consommé** par aucun compteur ; aucun entretien de suivi de charge tracé (D02). | dépassement du plafond invisible |
| B4 | Obligations de décompte par régime (ex. enregistrement quotidien des heures pour certains horaires collectifs, attestation pour un forfait) : **non modélisées** — à publier comme données Market validées, jamais codées. | aucune alerte « obligation non tenue » |
| B5 | Dérogations : seule l'exception individuelle de politique existe (motif libre) ; aucune distinction « dérogation autorisée par accord / par le Market ». | traçabilité juridique faible |

**Lot proposé (B)** : cohérence régime ↔ mode (proposée, signalée, jamais imposée) ; le décompte suit le mode (A : pointages,
B : journées déclarées → minutes prévues ou jours, C : planning + mécanisme) dans feuille, conformité et pré-paie ;
compteur de jours de forfait (plafond C2) ; obligations par régime en données Market avec statut de revue (C1).

---

## C. Conformité du planning avant publication

**Reproduction (navigateur, clone)** : un livreur planifié **8 jours consécutifs**, 6 h par jour (8 → 14 h) :
- création des 7 premiers jours **par le planning** (clic cellule → formulaire) : **201, aucun avertissement** ;
- 8ᵉ jour par l'**API** : **201** ;
- **déplacement** du dimanche (endpoint appelé par le glisser-déposer) : **200** ;
- **duplication** de la semaine (aperçu) : les 7 jours « applicables », 25 décembre compris ;
- **publication** des 8 créneaux : **200**.
Aucun blocage, aucun avertissement : la semaine compte **0 jour de repos**.

**Contrôles existants** — tous les points d'entrée (création, modification / glisser-déposer, duplication, modèles de
semaine, application de modèles, création groupée, répétition, publication) appellent `ShiftRuleValidator` :
| Contrôle | Source de la valeur | Fonctionne ? |
|---|---|---|
| repos quotidien entre deux créneaux | Market (`daily_rest_min_hours` 11 h) | oui — refus 422 (lu dans le code) |
| durée quotidienne maximale | Market (`daily_hours_max` 10 h) | oui — refus 422 (lu dans le code) |
| durée hebdomadaire maximale | Market (`weekly_hours_max` 48 h) | oui — refus 422 au-delà de la valeur (lu dans le code ; la reproduction à 42 h passe, le cas > 48 h n'a pas été rejoué) |
| jours consécutifs | **politique société** `max_consecutive_work_days` | **inactif** : non renseigné (`to_complete`) → contrôle sauté ; sinon inform / warn / block / approve |
| travail de nuit | Market (non renseigné) | indicatif seulement |
| règles conventionnelles | convention (C1/C2.1) | appliquées seulement si validées ; aucune règle de planning conventionnelle validée aujourd'hui |

**Contrôles absents**
| # | Manque | Preuve |
|---|---|---|
| C1 | **Repos hebdomadaire** : la règle Market `weekly_rest_min_hours` (35 h) est **résolue** mais aucun contrôle de planning ne la lit ; elle n'est vérifiée qu'**après coup** sur les heures pointées (`WorkTimeComplianceChecker`). | 8 jours publiés |
| C2 | **Politique société de repos** (`weekly_rest_days` = 2, `consecutive_rest_days`) : lue uniquement par l'écran de réglage, jamais appliquée. | idem |
| C3 | **Jours consécutifs** : dépend d'une valeur société facultative ; aucune valeur par défaut (correct : pas de valeur inventée) mais **aucun signal** « contrôle inactif » au planificateur. | aucun message |
| C4 | Forfait jours : les maxima horaires s'appliquent tels quels au planning (le validateur ignore le mode de décompte), alors que le contrôle des feuilles les écarte ; plafond annuel de jours non contrôlé. | incohérence planning ↔ temps |
| C5 | Contrôles **contournables** : en mode « approve », tout motif non vide suffit ; un contrôle à `to_complete` est sauté silencieusement. | — |
| C6 | Jours fériés et exceptions légalement autorisées (dérogations au repos dominical, travail de nuit) : non contrôlés avant publication. | duplication du 25/12 « applicable » |

**Lot proposé (C — « Conformité du planning »)** :
1. Contrôle du **repos hebdomadaire** sur la semaine glissante du salarié, valeur **lue** au Market (statut de revue
   affiché), à la création, au déplacement, à la duplication et **à la publication** ; résultat bloquant ou à approuver
   selon la nature de la règle (légale : bloquant ; société : selon sa politique).
2. Application des politiques société de repos (`weekly_rest_days`, `consecutive_rest_days`) avec les mêmes 4 niveaux
   (informer / avertir / bloquer / approuver avec motif tracé).
3. Signal explicite **« contrôle inactif : valeur à renseigner »** dans le planning et l'aperçu de publication quand une
   règle est `to_complete` — jamais de valeur inventée.
4. Régime du contrat pris en compte (forfait jours : pas de maxima horaires, compteur de jours vs plafond C2).
5. Aperçu de publication : synthèse des contrôles par salarié (passés, avertis, approuvés avec motif, inactifs).
6. Exceptions juridiquement autorisées = données Market / convention **validées** (C1), jamais codées.
