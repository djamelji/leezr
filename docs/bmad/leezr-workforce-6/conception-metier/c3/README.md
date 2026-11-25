# Lot C3 — Journée canonique, absences partielles, remplacements (ADR-907)

GO du 2026-11-25 pour **C3 uniquement** (C2 et C4 non commencés). Local et clones marqués ; aucune écriture sur
`leezr.test`, DEV ou PROD. Audit préalable : [00-audit.md](00-audit.md).

## 1. Ce qui est construit
| Élément | Rôle | Réutilise |
|---|---|---|
| `App\Core\Workforce\WorkDay\Intervals` | arithmétique d'intervalles [de, à) sur instants UTC (minutes réelles : nuit de changement d'heure comptée comme vécue) | — |
| `WorkDayBuilder` (module Workforce, universel : ni Market ni JobDomain) | **la** journée d'une personne : prévu (créneaux publiés, remplacements), pointé moins pauses, pauses, absences approuvées (journée ou heures), incidents et décisions, validation, régularisations ; **partition** de chaque minute prévue en travaillé / pause / absence / manquant | planning, pointage, congés, incidents P0, feuilles |
| Qualification **« absence partielle »** | la fenêtre manquante exacte (retard, départ anticipé, non arrivé) devient une absence typée (moteur de congés à heures) ; le fait reste visible (I3), le travail n'est jamais touché (I1) | `PresenceIncidentService::decide`, `RequestLeaveUseCase` + `ApproveLeaveRequestUseCase` |
| **Déclarer une absence** (manager) | journée entière ou de… à…, avant ou pendant la journée, sans attendre un incident ; refusée sur du temps travaillé ; types sans solde seulement (un congé payé est demandé par le salarié) | moteur de congés |
| **Conflit congé / présence** | « présence confirmée » : le congé d'un jour (ou partiel) est annulé et le solde recrédité ; « congé confirmé » : les pointages en conflit sont retirés, leurs heures conservées dans l'historique de l'incident ; jamais les deux comptés (I8) | `CancelLeaveRequestUseCase`, `DeleteTimeEntryUseCase` |
| **Régularisation après validation** | une journée validée ne change plus : la correction est une régularisation datée (nature, de–à, minutes signées, motif, auteur, date d'enregistrement), visible sur la journée (I6) | nouvelle table `workforce_time_regularizations` |
| Absences partielles multiples | deux absences **à heures** sans recouvrement peuvent partager un jour (le contrôle de chevauchement des congés devient sensible aux heures ; les congés à la journée inchangés) | `RequestLeaveUseCase` |
| Fuseau du jour | journée dans le fuseau des créneaux, sinon du salarié (lieu → établissement → Market) ; le **pointage** est daté dans ce même fuseau | `ShiftTime::employeeZone()` |
| UX | **un seul panneau « Journée »** (`WorkDayDrawer`) : planning (menu du créneau « Voir la journée »), Vue RH (menu de la ligne), Temps & pointages, « Ma journée » (salarié, mobile) ; il délègue la qualification au panneau d'incident existant et le remplacement au panneau existant du planning | `PresenceIncidentDrawer`, remplacement ADR-906 |
| API | `GET employees/{id}/workday` (périmètre temps), `POST …/workday/absence` (droit d'approbation des congés + périmètre + module Congés), `POST …/workday/regularizations` (gestion du temps + périmètre), `GET me/workday` | `WorkforceAccess` |

Garde-fous : aucune absence injustifiée automatique, aucune retenue ni montant de paie calculé, toute écriture
journalisée (`workforce.absence_declared`, `workforce.time_regularized`, événements d'incident), isolation par société.

## 2. Défauts trouvés et corrigés pendant la recette
- **Remplacer depuis le planning n'ouvrait rien** : le panneau « Journée » change seulement la requête de l'URL,
  la page ne se rechargeait pas → le planning réagit désormais à ce changement.
- **Le remplacement se refermait aussitôt** : ouvert pendant le même clic, il le prenait pour un « clic à
  l'extérieur » → le panneau « Journée » se ferme d'abord, le remplacement s'ouvre après sa transition.
- **Absence partielle affichée en conflit rouge** dans la grille (comme une absence de toute la journée) → seule une
  absence de journée entière est un conflit ; une absence partielle est montrée par sa pastille avec sa plage.
- « Remplacer » proposé sur un créneau **passé** (retard de la veille) → réservé à un créneau non terminé, sans
  travail, avec absence ou non-arrivée.
- Nom d'index trop long pour MySQL (invisible sous SQLite) dans la migration C3 → nom court, migration montée /
  descendue / remontée sur clone.

## 3. Recette navigateur (clone `leezr_audit_c3b`, journaux `c3-*-log.json`, captures `captures/`)
Situations posées par une fixture de clone (`scenarios/c3-fixture.php`), détection lancée par la commande du produit ;
**toutes les actions faites dans l'interface**.
| Exemple | Parcours (rôle) | Résultat |
|---|---|---|
| 1 Départ 12 h au lieu de 17 h | planning › « Voir la journée » › Qualifier › Absence partielle, Maladie (Owner) | **3 h travaillées conservées**, 12:00–17:00 absence partielle Congé maladie 5 h, 0 à qualifier ; grille : pastille « Congé maladie 12:00–17:00 », pas de conflit |
| 2 Absence annoncée avant le créneau | journée de jeudi › Déclarer une absence (Owner) | absence 8 h enregistrée, aucun incident à attendre |
| 3 Remplacement | journée › Remplacer › Nadia › confirmation du dépassement existante (le besoin est déjà couvert par une autre personne) | absence de Bruno conservée, « remplacé par Nadia Remplaçante (09:00–17:00) », créneau propre de Nadia publié ; la couverture ne compte pas Bruno |
| 4 Retard 40 min | journée (Owner, puis manager) | 09:00–09:40 retard à qualifier, 7 h 20 travaillées |
| 5 Travail pendant un congé approuvé | journée › Résoudre › Présence confirmée | conflit affiché, compté une fois ; congé d'un jour annulé ; reste 3 h travaillées et 5 h à qualifier |
| 6 Plusieurs périodes | journée › Déclarer une absence 16:00–18:00 | 2 périodes, pause 15 min, retard 30 min à qualifier, absence partielle 2 h |
| 7 Nuit du changement d'heure | journée du 24 oct. | 22:00–06:00 = **9 h** prévues et travaillées |
| 8 Correction après validation | journée validée › Régulariser +1 h 17:00–18:00 | « Journée validée », régularisation datée du 25/11 avec motif ; feuille et pointages inchangés |
| Manager | même panneau | voit la journée de Tom (périmètre temps), **pas** de bouton Qualifier (droit absent) |
| Salarié (Bob, mobile 390 px) | Mon activité › Ma journée | 3 h travaillées, 5 h départ anticipé à justifier, « Justifier », « Demander une absence » ; aucune action manager |
| Vue RH, Temps & pointages | menu de ligne / bouton « Voir la journée » | même panneau |
Aucune réponse 5xx ni erreur JavaScript pendant la recette.

## 4. Tests
| Suite | Résultat |
|---|---|
| PHPUnit complète | **5 104 passés, 0 échec, 13 ignorés** (dont 9 tests `C3WorkDayTest` : les 8 exemples + RBAC / tenant) |
| JS · build | 70 / 70 · OK |
| E2E — 71 spécifications (dont `c3-workday.spec.js`), 4 clones neufs migrés avec C3 | **197 passés, 0 échec, 1 ignoré** (8 min 21) |

## 5. `leezr.test` (lecture seule) et migration
Écrans existants (accueil, Vue RH, planning, Temps & pointages, Mon activité) : toutes les requêtes en 200, aucune
erreur console. Seul le nouveau panneau « Journée » répond 500 : table `workforce_time_regularizations` absente
(migration C3 non appliquée). Mise à niveau préparée et éprouvée sur clone : [mise-a-niveau-leezr-test.md](mise-a-niveau-leezr-test.md)
— **à appliquer sur GO distinct**.

## 6. Hors C3 (non commencé)
C2 (régime / établissement sur contrat), C4 (décompte, heures supplémentaires, valorisations). Les autres
consommateurs de `companyZone` (évaluateur, validateur de créneaux) restent au fuseau du Market : identique pour les
sociétés d'un seul fuseau ; à aligner avec C2 (établissement du contrat). Détection de présence locale : elle ne
démarre que par la commande planifiée du produit (aucun planificateur sur `leezr.test`).
