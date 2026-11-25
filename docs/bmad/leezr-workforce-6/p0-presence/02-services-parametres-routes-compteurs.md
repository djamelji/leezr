# 02 — Services, paramètres, routes, écrans et compteurs

## Services créés ou modifiés (`app/Modules/Workforce/Presence/` sauf mention)
| Service | Rôle |
|---|---|
| `PresenceRules` | paramètres effectifs clé par clé, avec leur origine |
| `PresenceEvaluator` | lecture canonique d'une journée (attendu / réel / faits / état) — aucune écriture |
| `PresenceIncidentDetector` | persistance idempotente des faits, verrou par société, rattrapage, réévaluation |
| `PresenceNotifier` | rappel salarié, alerte responsable (direct s'il peut décider, sinon `time_manage`), escalade — une fois chacun |
| `PresenceIncidentService` | demander une justification, justifier (salarié), décider (responsable) via les cas d'usage existants |
| `PresenceReevaluationObserver` | pointage, absence, créneau → réévaluation après validation de la transaction |
| `PresenceTimesheetGuard` | refus d'approbation (journées à qualifier, feuille périmée), synthèses reporting / paie |
| `RecipeClock` (`app/Core/System`) | horloge de recette, uniquement : local + clone de recette + `RECIPE_CLOCK_FILE` |
| Modifiés | `HrCockpitReadModel`, `TimeCockpitReadModel`, `CoverageReadModel`, `RequestsInboxController`, `ApproveTimesheetUseCase`, `SubmitTimesheetUseCase`, `ComputePayrollUseCase`, `HrReportService`, `ConnectorService` (variables de paie), `RequestLeaveUseCase` / `ApproveLeaveRequestUseCase` (solde), `TimePolicy*` (règles), `TimesheetPeriod::scopeForPeriod` |

Commandes : `workforce:detect-presence-incidents` (toutes les 5 min, `--company`, `--since`, `--no-notify`),
`workforce:simulate-presence-history` (simulation sans écriture). Migration additive
`2026_12_31_000001_create_workforce_presence_incidents` (réversible).

## Paramètres (politique de temps › « Retards et absences », hérités si vides)
| Clé | Défaut produit | Sens |
|---|---|---|
| `arrival_tolerance_minutes` | 15 (défaut déjà utilisé par les feuilles de temps) | au-delà : « arrivée non constatée » puis retard |
| `departure_tolerance_minutes` | 15 | en deçà de la fin : départ anticipé |
| `employee_reminder_enabled` / `employee_reminder_after_minutes` | oui / 15 | rappel in-app « vous étiez attendu à 09:00 » |
| `manager_alert_after_minutes` | 30 | première alerte au responsable |
| `escalation_after_minutes` | 120 | escalade si personne n'a agi |
| `missing_clock_out_after_minutes` | 120 | sortie oubliée après la fin du créneau |
| `flag_unplanned_work` | oui | signaler un pointage hors planning |

Ordre de résolution : collaborateur → poste → politique de la société → règle société / Market (`CompanyPolicyResolver`,
domaine `workforce`) → défaut produit. Ce sont des choix opérationnels documentés, **pas des règles légales**.

## Routes
| Méthode | Route | Droit |
|---|---|---|
| GET | `/api/workforce/planning/presence-incidents` (`status`, `date`, `from`, `to`, `employee_id`) | `time_manage` · `timesheet_approve` · `timesheet_approve_team` (périmètre) |
| GET | `/api/workforce/planning/presence-incidents/{id}` | idem |
| POST | `…/{id}/request-justification` | `time_manage` · `timesheet_approve_team` (équipe) |
| POST | `…/{id}/decide` (`qualification`, `reason`, `leave_type_id`, `clock_in`, `clock_out`, `expected_version`) | idem ; enregistrer une absence : + `leave_approve` |
| GET | `/api/workforce/me/presence-incidents` | le salarié (les siens) |
| POST | `/api/workforce/me/presence-incidents/{id}/justify` (`kind`, `text`, `clock_in`, `clock_out`, `leave_type_id`) | le salarié (les siens) |
| GET | `/api/workforce/employees/{id}/time-policy` → `presence` | règles effectives + origine |
| POST | `/api/workforce/timesheets/{id}/approve` → 422 `presence_to_qualify` / `timesheet_outdated` | inchangé |

## Écrans
Vue RH (états serveur, bouton « Traiter », compteur d'incidents ouverts) · Demandes & validations (type « Présence ») ·
Temps & pointages (état canonique, faits nommés, « Traiter ») · Feuille de temps (bandeau des journées à qualifier) ·
Planning (« Trouver un remplaçant » pour un absent non déclaré, couverture constatée) · Réglages › Temps de travail
(« Retards et absences ») · Portail salarié (« À régulariser », « Justifier ») · Reporting (4 lignes de présence).
Un seul panneau d'incident (`PresenceIncidentDrawer`), composé du stock (AppDrawer, AppStatusChip, champs App*, VTimeline).

## Signification des compteurs (une seule source : `PresenceEvaluator` / incidents)
| Compteur | Écran | Signification exacte |
|---|---|---|
| Attendus | Vue RH | personnes ayant au moins un créneau publié aujourd'hui, hors absence approuvée et hors mode B/C |
| En retard | Vue RH | créneaux commencés depuis plus que la tolérance, sans pointage, non terminés |
| Absence présumée | Vue RH, Temps | créneaux terminés sans aucun pointage ni absence approuvée |
| Incidents ouverts | Vue RH, Demandes | incidents `detected` / `awaiting_*` dont le fait existe encore |
| Retards (incidents) | Reporting | faits `late_arrival` du mois (constatés, qualifiés ou non) |
| Absences injustifiées / justifiées (décidées) | Reporting, paie | qualifications RH du mois |
| Journées à qualifier | Reporting, feuille, paie | incidents bloquants encore ouverts |
| Présents constatés | Planning (couverture) | affectés prévus moins les titulaires « non arrivés » / « absence présumée » (jours passés et aujourd'hui) |
