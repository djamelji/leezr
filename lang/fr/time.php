<?php

// ADR-818 (chantier F) — messages du temps de travail (pointages, corrections).
return [
    'open_entry_needs_clock_out' => 'Ce pointage est encore ouvert : indiquez l\'heure de sortie pour le clôturer.',
    'entry_not_correctable' => 'Ce pointage ne peut pas être corrigé dans son état actuel.',
    'clock_out_in_future' => 'L\'heure de sortie ne peut pas être dans le futur.',
    'clock_in_before_out' => 'L\'heure d\'arrivée doit précéder l\'heure de sortie.',
    'locked_timesheet' => 'Ce pointage appartient à une feuille de temps validée ou verrouillée : il ne peut plus être modifié.',
    'already_completed' => 'Ce pointage est déjà terminé.',
    'already_clocked_in' => 'Un pointage est déjà en cours : pointez votre sortie d\'abord.',
    'period_overlaps' => 'Cette période chevauche une autre période déjà pointée (:from – :to, le :date). Plusieurs périodes par jour sont possibles, jamais en même temps.',
    // ADR-910 R1 (GA-14) — a timesheet is decided once its period is over (or when nothing more is planned in it)
    'period_not_finished' => 'La période n\'est pas terminée : du travail est encore planifié le :dates. Approuvez ou verrouillez après la fin de la période.',
    // ADR-910 R3 (GA-13) — a manual period of work : who, why, never for oneself, never in a locked sheet
    'manual_reason_required' => 'Indiquez le motif de la saisie manuelle (5 caractères au moins).',
    'manual_not_self' => 'Vous ne pouvez pas saisir du temps de travail pour vous-même : demandez à un responsable.',
    'manual_locked' => 'Ce jour appartient à une feuille de temps approuvée ou verrouillée : corrigez par une régularisation.',
];
