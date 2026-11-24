# 04 — Moteur présence / retard / absence : audit réel

> 2026-11-24 · clone isolé `leezr_audit_produit` (copie fidèle de `leezr`, niveau RC), navigateur Europe/Paris, compte
> propriétaire de la société 1. Observations faites à **17:45–18:00** sur 14 situations créées simultanément
> (`scenarios/presence-scenarios-fixture.php`). « Observé » = vu dans l'interface ou dans la réponse de l'écran ;
> « Code » = constat de lecture, à confirmer.

## Réponse à la question centrale

**Il n'existe pas de moteur de cycle de vie des incidents de présence.** Leezr possède :
- des **calculs ponctuels** au moment de l'affichage (Vue RH : « En retard » si créneau commencé depuis ≥ 10 min, sans
  pointage, et non terminé ; Temps & pointages : `not_clocked` / `matched` / `no_shift`) ;
- des **anomalies figées à la génération d'une feuille de temps** (`missing_time_entry`, `late_arrival`,
  `early_departure`, `missing_clock_out`, `insufficient_break`, `unplanned_work`, `leave_conflict`, heures sup.).

Il n'existe **aucune** entité « incident », **aucun** état persistant (attendu → retard → absence présumée → justifiée /
injustifiée / pointage oublié régularisé), **aucune** échéance (fin de créneau, J+1), **aucune** décision tracée,
**aucune** notification, **aucun** lien avec les absences, la feuille de temps ou la paie. (Code : aucune table
`incident` / `attendance` / `absence`.)

## Transitions observées pour un créneau 09:00 – 17:00 (ou équivalent relatif à l'heure courante)

| Étape | Attendu métier | Vue RH (`/company/workforce/cockpit`) | Temps & pointages (`/company/workforce/time`) | Planning | Fiche | Demandes | Notifications | Feuille de temps / paie |
|---|---|---|---|---|---|---|---|---|
| 1. Avant 09:00 (S1 Camille) | Attendu, à venir | « À venir » ✓ | « Pas encore pointé » (prévu **décalé d'1 h**) | créneau ✓ | — | — | — | — |
| 2. À 09:00 (S2 Hugo, début −1 min) | Attendu, pas encore arrivé | **« À venir »** ✗ (le créneau a commencé) | « Pas encore pointé » | ✓ | — | — | — | — |
| 3. Dans la tolérance (S3 Léa, −7 min) | Pas encore arrivé (tolérance) | « À venir » ; à **11 min → « En retard »** (seuil fixe 10 min) | « Pas encore pointé » | ✓ | — | — | — | (seuil feuille = **15 min**) |
| 4. Retard constaté (S4 Marc, −30 min) | Retard en cours, alerte | « En retard · 30 min » ✓ | « Pas encore pointé » | ✓ | — | — | **aucune** ✗ | — |
| 5. Mi-créneau sans pointage (S5 Sal, −4 h) | Absence présumée à examiner | « En retard · 240 min » (jamais « absence présumée ») | « Pas encore pointé » | ✓ | — | — | **aucune**, salariée comprise ✗ | — |
| 6. Après 17:00 sans pointage (S6 Karim ; Djamel 08:45–17:30) | Absence présumée, à traiter | **« Terminé »** (Djamel) ✗ — Karim disparaît des listes | « Pas encore pointé » ✗ | ✓ | — | **rien** ✗ | **aucune** ✗ | — |
| 7. Le lendemain (S7 Julie) | Incident ouvert, échéance | — | (date veille) « Non pointé » | ✓ | — | **rien** ✗ | — | feuille générée : planifié 8 h, travaillé 0, anomalie `missing_time_entry` |
| 7 bis. Validation de cette feuille | Bloquée tant que l'incident n'est pas qualifié | — | — | — | — | — | — | **soumise 200 puis approuvée 200** ✗ : 0 h et **aucun code d'absence** vers la paie |
| 8. Pointage tardif (S8 Nadia, 10:20 pour 09:00) | Arrivée tardive enregistrée + retard 80 min | absente de « En retard » (a pointé) | **« matched »** (écart −75) — **aucun retard** ✗ | ✓ | — | — | — | `late_arrival` seulement **à la génération** de la feuille ; reporting « retards » = 0 |
| 9. Justification après coup (S9 Paul, maladie) | Absence justifiée | — | inchangé « Non pointé » | — | — | — | — | **impossible** : `Insufficient leave balance. Available: 0` (message anglais) ✗ |
| 10. Correction manager (S10 Emma, saisie 09:00–17:00) | Incident régularisé, tracé | — | « completed / matched » ✓ | ✓ | — | — | — | ✓ (saisie manuelle, motif non exigé pour une **création**) |
| Départ anticipé (S11 Thomas, 15:00 pour 17:00) | Départ anticipé signalé | — | **« matched »** écart −120 ✗ | ✓ | — | — | — | `early_departure` à la génération |
| Pointage sans créneau (S12) | À examiner | — | « no_shift » | — | — | — | — | `unplanned_work` à la génération |
| Créneau annulé (S13) | Pas d'attente | absent ✓ | absent ✓ | ✓ | — | — | — | — |
| Sortie oubliée (S14, ouvert depuis la veille) | Pointage oublié à régulariser | « Anomalie · pointage ouvert » ✓ | « working / matched » | — | — | **« Pointage à corriger »** ✓ (après 12 h) | — | `missing_clock_out` |

## États à distinguer : couverture actuelle

| État | Existe ? | Où |
|---|---|---|
| Collaborateur attendu | partiel | « À venir » (aussi après le début du créneau) |
| Pas encore arrivé (tolérance) | **non** | confondu avec « À venir » |
| Retard constaté | oui (calcul) | Vue RH « En retard » (seuil fixe 10 min, non configurable) |
| Arrivée tardive enregistrée | **non** à l'écran | seulement anomalie de feuille générée |
| Présence non constatée | partiel | « Pas encore pointé » (sans fin) |
| Pointage oublié | oui | sortie oubliée > 12 h → demande « Pointage à corriger » |
| Absence présumée à examiner | **non** | — |
| Absence justifiée | **non** (maladie impossible sans solde) | — |
| Absence injustifiée après décision | **non** | — |
| Congé approuvé | oui | Vue RH « Absents », planning |
| Repos / jour non travaillé | partiel | pas de créneau = rien attendu ; pas d'état « repos » |
| Créneau annulé | oui | exclu |
| Sans obligation de pointage (mode B / C) | oui | politique de temps (lot 5) |

Retard + présence partielle : un retard suivi d'un pointage n'est **visible nulle part** avant la génération de la
feuille ; le temps travaillé est bien calculé.

## Ce qu'il manque exactement (cible proposée, non implémentée)

1. **Entité `presence_incident`** (société, salarié, créneau, type : `not_arrived`, `late`, `no_show_presumed`,
   `early_departure`, `missing_clock_out`, `unplanned_work`, `break_violation`), avec **états** :
   `open → in_review → justified | unjustified (décision autorisée) | regularised (pointage corrigé) | cancelled`,
   horodatage, auteur, motif, pièce, historique.
2. **Détecteur périodique** (toutes les 5 min) aligné sur la convention horaire du lot 3 : ouverture à `début + tolérance`
   (tolérance **paramétrable** par société / poste, une seule valeur partout), bascule en « absence présumée » à
   `fin du créneau` (ou à un seuil), clôture automatique uniquement sur pointage / congé approuvé / annulation.
3. **Notifications** : salarié (rappel « vous êtes attendu à 09:00 »), manager du périmètre (retard au-delà du seuil,
   absence présumée), escalade (réutiliser `workforce:escalate-requests`).
4. **Boîte Demandes & validations** : catégorie « Incidents de présence » avec actions : contacter, justifier (type
   d'absence), marquer injustifiée (droit dédié), corriger le pointage, remplacer.
5. **Salarié** : « Justifier » / « Signaler un oubli » depuis le portail (pièce jointe via la chaîne antivirus).
6. **Absences sans solde** (maladie, accident…) : types `accrual_mode=none` **sans contrôle de solde**.
7. **Feuille de temps** : refuser la validation tant qu'un incident du jour est `open` / `in_review` ; un incident
   `unjustified` ou `justified` produit un **code d'absence** dans les variables de paie.
8. **Une seule source pour les compteurs** (Vue RH, Temps & pointages, anomalies, reporting).
