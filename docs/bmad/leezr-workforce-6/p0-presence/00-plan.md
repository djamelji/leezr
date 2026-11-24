# P0 Présence — plan d'implémentation (GO 2026-11-24, local et clones uniquement)

Point de départ : `audit-produit-reel/` (b627a57b). Constats navigateur prioritaires sur les rapports de lot.

## 1. Requalification de l'écart horaire (fait avant toute correction)

Même créneau (Nadia, 09:00–17:00 `Europe/Paris`, pointage réel 09:20 UTC = 10:20 Paris), observé sous quatre fuseaux de
navigateur (`captures/tz-*.jpg`, script `scenarios/tz-probe.mjs`). La machine de recette est elle-même en UTC+0.

| Écran | Casablanca (UTC+0) | Paris (UTC+1) | UTC | New York (UTC−5) |
|---|---|---|---|---|
| Planning | 09:00–17:00 | 09:00–17:00 | 09:00–17:00 | 09:00–17:00 |
| Vue RH (heures) | 09:00 | 09:00 | 09:00 | 09:00 (mais état « À venir » ≠ serveur « done ») |
| Portail salarié (Sal 13:47) | 13:47 | 13:47 | 13:47 | 13:47 |
| Temps & pointages : prévu | 09:00 | **10:00** | 09:00 | **04:00** |
| Temps & pointages : réel | **09:20** | 10:20 | **09:20** | **04:20** |
| API cockpit | `09:00:00` (heure murale, sans décalage) | idem | idem | idem |
| API temps | `planned_start …T09:00:00+00:00` | idem | idem | idem |
| Stockage | créneau `09:00` + `Europe/Paris` ; pointage `09:20` UTC | | | |

**Verdict : double conversion, pas une conversion voulue.** L'heure murale du créneau est sérialisée comme un instant UTC
(`+00:00`, zone applicative), puis le navigateur la convertit dans son fuseau. Le pointage (vrai instant) est converti
dans le fuseau **du navigateur**, pas du lieu de travail. Aucun fuseau ne donne un écran juste : à Casablanca le prévu
est juste et le réel faux (09:20 au lieu de 10:20 heure du lieu), à Paris l'inverse. Planning, Vue RH et portail
affichent l'heure murale (juste) ; la Vue RH recalcule pourtant un état côté navigateur.

Règle appliquée : prévu = heure murale du lieu de travail, jamais convertie ; pointage = instant affiché **dans le
fuseau du lieu de travail** (créneau, sinon Market de la société), avec mention du fuseau quand celui du navigateur
diffère. Les données stockées sont justes : aucune migration de données.

## 2. Architecture du cycle de présence (`app/Modules/Workforce/Presence/`)

| Pièce | Rôle |
|---|---|
| `PresenceRules` | paramètres effectifs : collaborateur → poste → société (politique de temps `presence_rules`) → règle société / Market (`CompanyPolicyResolver`, domaine `workforce`) → défaut produit documenté |
| `PresenceEvaluator` | **source canonique** (calcul pur) : créneaux publiés non remplacés, contrat, mode de suivi, congés approuvés, pointages, pauses → attendu, réel, faits (incidents candidats), état d'affichage |
| `PresenceIncident` + `PresenceIncidentEvent` | persistance : nature, état de traitement, qualification finale, horaires attendus (heure murale + fuseau), politique appliquée, historique |
| `PresenceIncidentDetector` | idempotent, clé de déduplication unique, verrou par société, réévaluation (pointage, correction, congé, créneau modifié / annulé), notifications une seule fois |
| `PresenceIncidentService` | actions humaines : demander une justification, justifier (salarié), qualifier / classer (manager), avec motif et RBAC |
| commande `workforce:detect-presence-incidents` | toutes les 5 min, jour courant + veille, rattrapage `--since` |

Faits produits (un incident par fait, plusieurs par jour possibles) : `not_arrived` → `presumed_absence` (même incident,
nature qui évolue avec la fin du créneau), `late_arrival`, `early_departure`, `missing_clock_out`, `unplanned_work`,
`leave_presence_conflict`. Modes B (déclaration journalière) et C (sans pointage) : aucun incident de pointage.

États de traitement : `detected` → `awaiting_justification` → `awaiting_decision` → `regularised` | `confirmed` |
`dismissed`. Qualification finale séparée : `justified_absence`, `unjustified_absence`, `forgotten_punch`, `justified`,
`unjustified`, `no_follow_up`. Le détecteur ne modifie jamais une décision humaine ; il ajoute un événement.

## 3. Sous-lots
- **P0-A** cohérence immédiate : convention horaire, états mensongers (via `PresenceEvaluator`), absences sans solde.
- **P0-B** moteur : persistance, détection, règles, notifications, traçabilité, horloge de recette contrôlée.
- **P0-C** résolution : actions Company, justification Employee, couverture réelle et remplacement, compteurs uniques.
- **P0-D** aval : verrou des feuilles, reporting, préparation de paie, recette transverse.

Commit local par sous-lot, tests ciblés à chaque étape, suite complète + build + E2E à la fin.
