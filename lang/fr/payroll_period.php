<?php

// C3.1-UX (ADR-907) — creation of a payroll period : messages shown to the person.
return [
    'end_before_start' => 'La fin de période doit être postérieure à son début.',
    'already_exists' => 'Une période de paie existe déjà pour ces dates (n° :id).',
    'overlap' => 'Ces dates recouvrent la période n° :id du :from au :to. Ouvrez cette période ou choisissez des dates sans chevauchement.',
    'blocking_line_anomalies' => 'Validation impossible : :list. Ces décisions se prennent là où elles vivent.',
    'blocking' => ['presence_to_qualify' => 'journées à qualifier', 'absence_authorization_undecided' => 'absences sans décision d\'autorisation'],
    'reopen_reason' => 'Indiquez le motif de la réouverture (5 caractères au moins).',
    'reopen_exported' => 'Période déjà exportée : elle ne se rouvre pas. Corrigez par une régularisation sur une période suivante.',
    'reopen_not_validated' => 'Seule une pré-paie validée peut être rouverte.',
    'reopen_dsn' => 'Une DSN a été préparée au-delà du brouillon à partir de cette période : corrigez par une régularisation.',
    // ADR-954.9
    'relief_not_computable' => 'Non calculable (références réglementaires en attente de validation)',
];
