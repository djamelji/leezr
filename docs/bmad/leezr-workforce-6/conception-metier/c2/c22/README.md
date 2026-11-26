# C2.2 — Conformité prévisionnelle du planning (ADR-907)

2026-11-25 · local, non poussé · aucune migration.

## Ce que fait C2.2
Un seul moteur, `PlanningComplianceEngine` (`app/Modules/Workforce/Planning/Compliance/`), lu par :
- les **alertes anticipées** : la barre « Conformité de la semaine » du planning, avec son détail, et la réponse de
  chaque création ou modification de créneau, glisser-déposer compris ;
- l'**aperçu de publication** (`POST /workforce/planning/shifts/publish/preview`) ;
- la **publication** elle-même (`PublishShiftsUseCase`), qui refait tous les contrôles côté serveur, quel que soit
  le client : écran, API, remplacement ou échange.

Les règles viennent de `WorkforceRuleResolver` et sont lues pour le contrat **tel qu'il est en vigueur chaque
semaine** :
- contrat daté (C2) ;
- convention et population (C2.1) ;
- statut de revue (C1).

**Aucune valeur n'est codée dans le moteur.**

### Contrôles
| Contrôle | Source de la valeur | Nature |
|---|---|---|
| Repos quotidien entre deux jours travaillés | Market `rest_daily_min`, variante conventionnelle validée, renforcement société | impératif |
| Durée quotidienne et hebdomadaire maximales | Market `daily_hours_max` / `weekly_hours_max`, semaine de référence `weekly_reference_period` | impératif ; non qualifié au forfait |
| Repos hebdomadaire | Market `rest_weekly_min` (voir l'interprétation ci-dessous) | impératif |
| Jours travaillés par semaine | Market `work_days_week_max` : **non publié**, donc « non vérifiable » | impératif si publié |
| Jours consécutifs (légal) | Market `consecutive_work_days_max` : **non publié**, donc « non vérifiable » | impératif si publié |
| Moyenne sur période glissante | Market `weekly_hours_avg_max` {amount, weeks} ou société : contrôlée **seulement si configurée** | impératif |
| Jours de repos et jours consécutifs de la société | politiques `weekly_rest_days`, `consecutive_rest_days`, `max_consecutive_work_days` | condition supplémentaire, selon le comportement de la société |

Les trois nouvelles clés Market sont déclarées publiables par la Platform dans `RuleDefinitionRegistry`. Aucune
valeur n'est publiée.

**Interprétation du repos hebdomadaire** (à confirmer par le relecteur juridique) : il faut un repos **continu**
d'au moins la valeur Market, dont la part qui excède le repos quotidien tombe dans la semaine de référence (pour le
FR : 35 − 11 = 24 h). Ces deux valeurs sont celles du Market. Conséquences :
- un repos à cheval sur deux semaines compte ;
- une série qui traverse deux semaines n'est pas bloquée arbitrairement ;
- une semaine entièrement travaillée est bloquée.

### Règle générale, variante, condition supplémentaire, dérogation
- **Règle générale** : valeur Market.
- **Variante** : variante conventionnelle de la population (C2.1), retenue seulement si elle est **validée** et
  plus favorable (plancher ou plafond).
- **Condition supplémentaire** : les politiques de la société s'**ajoutent** aux règles légales. Elles ne les
  remplacent jamais et la règle la plus spécifique n'annule pas les autres.
- **Dérogation** :
  - aucune dérogation légale n'est publiée, aucune n'est donc proposée. Toute infraction à une règle impérative
    **bloque** et le message le dit : « une confirmation ne suffit pas » ;
  - seule une politique de la société en mode « approuver » accepte un motif écrit, tracé dans l'audit et sur les
    créneaux.

### Jamais « conforme » à tort
Une règle manquante, non publiée, à revoir ou une disposition conventionnelle non applicable (non validée, conflit
de variantes, population non vérifiable) conduit à « **conformité non vérifiable** ». Sur `leezr.test`, toutes les
valeurs Market sont à revoir : personne n'y est déclaré « conforme ».

Le comportement historique est préservé : création et modification refusent toujours d'emblée le repos quotidien,
la durée quotidienne et la durée hebdomadaire (`ShiftRuleValidator`). La publication s'appuie désormais sur le moteur
complet, qui renvoie un rapport structuré au lieu d'un simple message.

## Expérience Company
Rien n'a changé dans les écrans de réglage. Pour le planning :
- **Planning** : une barre sous les brouillons, « Conformité de la semaine : N point(s) à traiter pour M
  salarié(s) », avec « Voir le détail ».
- **Boîte de publication**, pour chaque salarié : la nature du problème, les dates et heures (chacune dans son
  fuseau), la règle et son origine (référence, statut « à revoir » ou « validée », population visée), l'action
  corrective, et le cas échéant « aucune dérogation ».
  - En cas d'infraction bloquante, le bouton « Publier » disparaît.
  - Pour une règle de la société en mode « approuver », un motif est obligatoire.
- **Mobile** : on publie créneau par créneau depuis le menu ⋮, avec la même boîte.

Exemple réel : « Repos insuffisant entre mardi 26 janv. 22:00 et mercredi 27 janv. 07:00 : 9 h (minimum 11 h). »
L'action proposée est « Commencer le créneau suivant au plus tôt mercredi 27 janv. 09:00 ».

## Recette métier (clone `leezr_audit_c21`, société de transport, données FICTIVES, `scenarios/`)
Journaux : `../c22-*-log.json`. Captures : `captures/`.
| # | Scénario | Résultat |
|---|---|---|
| 1 | 7 jours dans une semaine (livreur, créés **à l'écran**) | alertes anticipées dès le 6ᵉ jour (règle société), puis repos hebdomadaire **bloquant** au 7ᵉ ; publication impossible (`03`) |
| 2 | 8 jours consécutifs sur deux semaines (RH) | **publiée** ; repos hebdomadaire respecté dans chaque semaine ; « jours consécutifs : aucune valeur publiée, non vérifiable » ; statut « non vérifiable », jamais « conforme » |
| 3 | Repos insuffisant (forfait jours et RH) | création refusée à l'écran (`06`) ; paire importée bloquée à la publication, avec le message exact et l'heure de reprise au plus tôt (`07`) |
| 4 | Repos hebdomadaire insuffisant sur 6 jours seulement | sam. 23 h → lun. 05 h = 30 h < 35 h : **bloquant** (`08`) |
| 5 | Durée maximale | 11 h 30 refusées à la création (`09`) ; à la publication, prouvé par les tests |
| 6 | Règle conventionnelle ciblée | la disposition « personnel roulant » (fictive, à revoir) apparaît pour le **livreur seulement**, comme « non appliquée : non validée » ; rien pour le temps partiel ; chemin « validée » prouvé par les tests |
| 7 | Règle manquante ou non vérifiable | forfait jours : « maxima horaires, régime non qualifié » ; jours par semaine et jours consécutifs non publiés ; valeurs Market à revoir |
| 8 | Publication directe par l'API | 422 `planning_compliance_blocked` ; refusée aussi avec un motif de « confirmation » ; aperçu identique à la décision ; 0 créneau publié |
| 9 | Fuseaux et changement d'heure | Réunion 22:00 → Paris 05:30 = **10 h 30 réelles** ; 28 mars 2027 : horloge 11 h 30, repos réel 10 h 30 ; tous deux bloquants (`10`, `11`) |
| 10 | Modification après publication | modification directe refusée (« Only draft shifts… ») ; remplacement par la RH (9 h de repos) refusé, le créneau d'origine reste publié |

La capture `04` montre le bouton « Publier la semaine » refusant tout le lot, parce que la semaine affichée par la
société (dim.–sam.) contenait aussi les brouillons bloquants du livreur. La série de 8 jours a donc été publiée en un
seul lot par l'API (même chemin serveur).

`leezr.test` en lecture seule (`c22-leezr-test-log.json`, captures `13`–`14`) :
- barre affichée, endpoint en 200, 0 écriture ;
- signale un vrai avertissement d'entreprise : 2 jours de repos non consécutifs.

## Tests
`tests/Feature/C22PlanningComplianceTest.php`, 7 tests :
- 7 jours bloqués sans contournement ;
- série de 8 jours non bloquée et règle société en mode « approuver » avec motif ;
- repos quotidien, durée quotidienne et hebdomadaire bloqués à la publication ;
- variante conventionnelle limitée à sa population, règle manquante et disposition non validée ;
- limites validées publiées, et seul cas où l'on obtient « conforme » ;
- changement d'heure et deux fuseaux ;
- après publication.

Validation complète (2026-11-26) :
- PHPUnit : 5140 tests, 0 échec, 13 ignorés.
- JS : 75/75.
- Build : OK.
- E2E (4 lots sur des clones neufs) : 196 réussis, 1 ignoré.
  - Un seul échec, `wg4b` (réaffectation) : la nouvelle barre de conformité porte aussi `role=alert`, et le test prenait le premier `[role=alert]`.
  - Correction : l'assertion attend maintenant le message exact « Collaborateur réaffecté », ce qui la rend plus stricte. Lot rejoué : 3/3.

## Hors périmètre (non commencé)
C4 ; fonctions complémentaires ; modes de suivi ; dérogations légales (aucune donnée publiée) ; jours fériés.
