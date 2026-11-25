# C3 — Audit ciblé de l'existant (avant implémentation)

| Besoin (doc 04) | Existant [C] | Écart → C3 |
|---|---|---|
| Faits de présence | `PresenceEvaluator` / `PresenceIncidentDetector` (P0) : non arrivé, absence présumée, retard, départ anticipé, oubli de sortie, travail hors planning, conflit congé / présence ; tolérances de `PresenceRules` ; un congé partiel déplace l'heure attendue (le fait couvert disparaît) | réutilisés tels quels |
| Qualification | `PresenceIncidentService::decide` : justifié / injustifié / oubli de pointage (saisie du pointage) / justifiée avec type (**journée entière** seulement, types sans solde) | **absence partielle typée** sur la fenêtre manquante exacte (I1) ; conflit congé / présence : effets réels (aucun aujourd'hui → double compte possible) |
| Absence partielle | `LeaveRequest` accepte `start_time` / `end_time` + heures ; `absentWindowOn()` ; couverture (`CoverageReadModel`) déjà découpée aux fenêtres d'absence | **réutilisé** : une absence partielle = une absence approuvée à fenêtre horaire (même moteur, mêmes soldes, mêmes gardes) |
| Absence annoncée avant la prise de poste | le manager ne peut que **attendre** l'incident (ou passer par Congés, sans lien avec la journée) | **déclaration directe** depuis la journée / le planning |
| Remplacement | `shifts.replaces_shift_id`, `ShiftReplacementController` (ADR-906) ; l'évaluateur garde l'incident du titulaire ; la couverture ne double pas | réutilisé ; la journée montre titulaire remplacé + remplaçant |
| Journée canonique | **aucune** : chaque écran recompose (évaluateur, cockpit, feuilles) | **`WorkDayBuilder`** (noyau) + lecture Company / salarié |
| Correction après validation | `UpdateTimeEntryUseCase` refuse sur feuille `approved` / `locked` ; `ReopenTimesheetUseCase` ne rouvre qu'une feuille **rejetée** → aucune voie | **régularisation datée** (I6), la journée validée reste intacte |
| Fuseau du jour | pointage daté dans le fuseau du **Market** (`companyZone`, 12 consommateurs) | journée canonique dans le fuseau du **créneau / lieu / établissement** ; pointage : fuseau du salarié (lieu → établissement → Market) |
| UX | `PresenceIncidentDrawer` (traitement d'un incident), cockpit, planning, `_MyPresenceIncidents` (salarié) | un **seul panneau « Journée »** réutilisé depuis planning, Vue RH, temps, et « Ma journée » côté salarié |
