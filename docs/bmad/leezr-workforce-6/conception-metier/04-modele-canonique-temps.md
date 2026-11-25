# 04 — Modèle canonique temps / présence / absence [P]

## 1. Les notions (définitions uniques, utilisées par tous les écrans et calculs)
| Notion | Définition | Origine | Existe aujourd'hui ? |
|---|---|---|---|
| **Temps planifié** | segments des créneaux **publiés** (heure murale + fuseau du lieu), pauses planifiées incluses | Planning | oui, `Shift` [C] |
| **Temps pointé** | segments entre arrivée et départ (instants UTC), pauses et interruptions **exclues** | Présence | oui [C] |
| **Pause** | arrêt prévu par la règle (durée min., rémunérée ou non, comptée ou non) | Présence + règle | oui [C] |
| **Interruption** | sortie en cours de journée pour un motif (rendez-vous, urgence) — n'est ni une pause ni un départ | Présence | **non** [C] |
| **Temps travaillé effectif** | temps pointé (ou déclaré pour le régime B) **qualifié** comme travail (L3121-1 [J]), après corrections motivées | Présence + décisions | partiel : `worked_minutes` [C] |
| **Temps manquant** | planifié − travaillé − absences enregistrées, par segment ; **fait** non encore qualifié | calcul | **non** (implicite dans les incidents P0) [C] |
| **Absence** | segment couvert par un motif (type) : **totale** (journée) ou **partielle** (de… à…), justifiée ou non **après qualification** | Absences / décisions | partiel : la demande accepte des heures [O], l'incident crée une journée [C] |
| **Temps validé** | journée figée à la validation : segments + qualifications + versions de règles | Validation | partiel : ligne de feuille + empreinte [C] |
| **Heures supplémentaires** | heures de travail effectif au-delà de la durée légale / conventionnelle **sur la période de décompte** du régime ; ventilées par tranche du barème | Décompte | **non conforme** : journalier + taux unique [C] |
| **Heures complémentaires** | temps partiel : au-delà de la durée contractuelle, dans la limite légale / conventionnelle | Décompte | **non** [C] |
| **Nuit / dimanche / férié** | étiquettes sur les segments travaillés (plage de nuit de la règle, jour, calendrier du Market) | Décompte | mesurés (P1) [C], non valorisés |
| **Repos et compensations** | compteurs acquis (COR, repos compensateur de remplacement, récupération, repos de nuit…) et pris | Décompte + Absences | **non** [C] |
| **Variables de paie** | quantités datées et expliquées par nature, issues du seul temps validé et des décisions | Préparation de paie | partiel [C] |

## 2. Structure d'une journée canonique (`WorkDay`, par personne et par jour local)
```
WorkDay(personne, jour local, fuseau)
 ├─ planned[]   : {de, à, créneau, poste, site, remplacé_par?}
 ├─ worked[]    : {de, à, source: pointage|déclaration|correction, étiquettes: nuit|dimanche|férié}
 ├─ breaks[]    : {de, à, comptée?, rémunérée?}
 ├─ interruptions[] : {de, à, motif, statut}
 ├─ absences[]  : {de, à, type, justificatif?, décision, partielle?}
 ├─ missing[]   : {de, à, cause présumée (retard | départ | non arrivé | interruption), incident}
 ├─ unplanned[] : {de, à}            (travail hors planning)
 ├─ decisions[] : {fait, qualification, auteur, motif, date}
 └─ totals      : planifié, travaillé effectif, absences par type, manquant non qualifié, nuit, dimanche, férié
```
**Règle de partition** : pour chaque minute planifiée, exactement une des natures suivantes : *travaillé*, *pause*,
*absence (type)*, *manquant (à qualifier)*. Le travail hors planning s'ajoute (il n'efface rien).

## 3. Invariants (testables, critères doc 12)
- I1 Une absence partielle **ne supprime jamais** un segment travaillé ; elle ne couvre que le temps non travaillé.
- I2 Un remplacement **n'efface jamais** l'absence du titulaire ; il crée un planifié pour le remplaçant et marque
  le créneau du titulaire « remplacé » (la couverture compte une seule personne sur le poste).
- I3 Un fait constaté (retard, départ) reste visible après qualification ; la qualification s'ajoute.
- I4 Le temps manquant non qualifié **bloque** la validation (P0 [C] pour les journées entières ; étendu aux segments).
- I5 Les heures supplémentaires se calculent sur la **période de décompte** du régime, à partir du travail effectif ;
  les absences ne comptent que si une règle d'**assimilation** le prévoit.
- I6 Une journée validée ne change plus ; une correction ultérieure produit une **régularisation** datée.
- I7 Toute quantité de paie se décompose en segments et règles (explicabilité).
- I8 Une minute n'est jamais payée deux fois (pas de double comptage jour / semaine — défaut actuel [C]).

## 4. Exemples de référence
### 4.1 Départ anticipé → absence partielle (demande de la refonte)
Planifié 09:00–17:00 (pause 12:00–12:30). Pointé 09:00–15:00. Fait : départ anticipé 2 h (P0 [C]).
- Le manager qualifie depuis le créneau : « Absence partielle 15:00–17:00, motif rendez-vous médical, justificatif » →
  `absences[] = {15:00–17:00, type, justifiée}` ; `worked` reste 09:00–15:00 (5 h 30) ; `missing` = ∅.
- Variante non justifiée : `absences[] = {15:00–17:00, absence injustifiée}` (pas de retenue calculée par Leezr :
  variable transmise) [D].
- Aujourd'hui : seules les qualifications « justifié / non justifié » existent pour un départ anticipé [C] ; la
  journée reste « 6 h travaillées, 2 h d'écart » sans nature.

### 4.2 Absent remplacé
Bob 09:00–17:00 ne vient pas ; Nadia le remplace 10:00–17:00.
- Bob : `planned` 09:00–17:00 (remplacé 10:00–17:00), `missing` 09:00–17:00 → qualifié (maladie, journée) ;
  la couverture compte Nadia de 10:00 à 17:00 et **personne** de 09:00 à 10:00 (sous-effectif réel visible).
- Aujourd'hui : l'incident de Bob reste (P0/P1 [C]), le remplacement est publié [O] ; la couverture prévue
  n'exclut pas le créneau remplacé [C] (à vérifier sur tous les écrans de couverture).

### 4.3 Semaine avec heures supplémentaires (régime 35 h, supplétif) [J]
Lun 9 h, mar 9 h, mer 9 h, jeu 8 h, ven 0 h = 35 h → **0 HS** (aujourd'hui : 4 h « journalières » [C]).
Lun–ven 9 h = 45 h → 8 h à +25 % (36e–43e), 2 h à +50 % (44e–45e) ; contingent annuel imputé de 10 h.

### 4.4 Temps partiel 24 h
Semaine de 27 h → 3 heures **complémentaires** (≤ 1/10 : +10 %, au-delà dans la limite d'1/3 si accord : +25 %)
[J] ; jamais des HS. Aujourd'hui : seuil = horaire contractuel → 3 h « supplémentaires » [C].

### 4.5 Nuit à cheval sur minuit, férié
Vendredi 21:00 → samedi 02:00 : 3 h vendredi + 2 h samedi (corrigé P1 [C]) ; si le samedi est le 1er mai, 2 h sur
un jour férié **et** la règle 1er mai (chômé et payé, travail majoré de 100 % [J]).

### 4.6 Forfait jours
Pas d'heures : jours travaillés / repos / absences ; plafond annuel (218 j par défaut [J]) ; suivi de charge ;
HS impossibles (déjà refusées en paie [C]).

## 5. Ce que devient l'existant
| Existant | Devient |
|---|---|
| `TimesheetLine.worked/planned/leave_minutes/daily_overtime_minutes/metadata` [C] | projection d'une `WorkDay` validée ; `daily_overtime_minutes` disparaît au profit des compteurs de période |
| `PresenceEvaluator` (P0) [C] | producteur des segments `missing` et des faits ; inchangé dans son rôle |
| `LeaveRequest` (heures) [C] | source des `absences[]` (totales ou partielles) ; créée aussi depuis le créneau ou l'incident |
| `AccountingDayAllocator` [C] | conservé (découpage par jour local) |
| Paie : `overtime_25/50` [C] | alimentés par les compteurs de période et le barème validé, jamais par une constante |
