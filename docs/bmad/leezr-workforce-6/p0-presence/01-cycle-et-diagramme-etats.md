# 01 — Cycle de présence : diagramme d'états

> ADR-902 → 905. Trois notions **séparées** : la **nature** du fait (`type`), le **traitement** (`status`), la
> **qualification** finale (`qualification`). Un fait n'est jamais une décision : une absence présumée n'est pas une
> absence injustifiée.

## 1. État d'un créneau (lecture canonique, `PresenceEvaluator`, calculée à la demande)

```mermaid
stateDiagram-v2
    [*] --> expected : créneau publié (mode A)
    expected --> awaiting_arrival : début du créneau
    awaiting_arrival --> present : pointage d'arrivée
    awaiting_arrival --> not_arrived : début + tolérance, aucun pointage
    not_arrived --> present : pointage (fait « late_arrival »)
    not_arrived --> presumed_absence : fin du créneau, aucun pointage
    present --> completed : pointage de sortie
    present --> open_punch : fin + délai « sortie oubliée »
    expected --> on_leave : absence approuvée (journée ou plage couvrant le créneau)
    expected --> no_obligation : mode B (déclaration) ou C (sans pointage)
    expected --> outside_contract : aucun contrat ne couvre le jour
```

Jamais « Terminé » sans pointage : un créneau fini sans pointage est `presumed_absence`.

## 2. Faits et incidents (persistés, `PresenceIncidentDetector`)

| Fait (nature) | Ouvert quand | Bloque la feuille | Poussé (notification) |
|---|---|---|---|
| `not_arrived` → devient `presumed_absence` (même incident) | début + tolérance sans pointage → fin du créneau | à partir de `presumed_absence` | rappel salarié, alerte responsable, alerte « absence présumée », escalade |
| `late_arrival` | premier pointage > début + tolérance | non (compté) | non (boîte de travail) |
| `early_departure` | dernière sortie < fin − tolérance de départ | non (compté) | non |
| `missing_clock_out` | pointage ouvert après fin + délai (ou > 12 h sans créneau) | oui | alerte responsable |
| `unplanned_work` | pointage rattaché à aucun créneau (si la politique le demande) | non | non |
| `leave_presence_conflict` | pointage pendant une absence approuvée | oui | alerte responsable |

Clé de déduplication stable : `arrival:{créneau}`, `departure:{créneau}`, `clock_out:{pointage}`, `unplanned:{pointage}`,
`leave_conflict:{absence}:{jour}`. Un salarié peut avoir plusieurs incidents le même jour.

## 3. Traitement

```mermaid
stateDiagram-v2
    [*] --> detected : fait constaté (système)
    detected --> awaiting_justification : le responsable demande une justification
    detected --> awaiting_decision : le salarié justifie
    awaiting_justification --> awaiting_decision : le salarié justifie
    detected --> confirmed : décision motivée (responsable)
    awaiting_justification --> confirmed : décision motivée
    awaiting_decision --> confirmed : décision motivée
    detected --> regularised : le fait disparaît (pointage, absence approuvée) — système, sans décision humaine
    awaiting_justification --> regularised : idem
    awaiting_decision --> regularised : idem
    detected --> dismissed : créneau annulé / pas d'obligation de pointage (système)
    regularised --> detected : le fait réapparaît (fermé par le système uniquement)
    confirmed --> confirmed : le fait évolue → événement seulement (une décision ne disparaît jamais)
```

Qualifications : `justified_absence` (absence d'un type **sans compteur** enregistrée et approuvée, ou absence approuvée
constatée), `unjustified_absence` (qualification RH, aucune conséquence de paie déduite), `forgotten_punch` (pointage
enregistré ou clôturé avec motif), `regularised_by_punch` (système), `justified` / `unjustified` (retard, départ, travail
hors planning), `presence_confirmed` / `leave_confirmed`, `no_follow_up`.

Historique append-only (`workforce_presence_incident_events`) : `detected`, `employee_reminded`, `manager_alerted`,
`nature_changed`, `absence_alerted`, `escalated`, `justification_requested`, `justified`, `decided`, `shift_changed`,
`closed_by_system`, `fact_withdrawn`, `fact_reappeared`, `reopened` — avec auteur (système, salarié, responsable).
