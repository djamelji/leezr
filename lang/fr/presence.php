<?php

// ADR-903 (P0 présence) — vocabulaire du cycle des incidents de présence (faits, traitement, qualification).
return [
    'type' => [
        'not_arrived' => 'Arrivée non constatée',
        'presumed_absence' => 'Absence présumée',
        'late_arrival' => 'Arrivée en retard',
        'early_departure' => 'Départ anticipé',
        'missing_clock_out' => 'Sortie non pointée',
        'unplanned_work' => 'Pointage hors planning',
        'leave_presence_conflict' => 'Présence pendant une absence approuvée',
    ],
    'status' => [
        'detected' => 'Détecté',
        'awaiting_justification' => 'Justification demandée',
        'awaiting_decision' => 'En attente de décision',
        'regularised' => 'Régularisé',
        'confirmed' => 'Décidé',
        'dismissed' => 'Classé sans suite',
    ],
    'qualification' => [
        'partial_absence' => 'Absence partielle (de… à…, avec un type)', // C3
        'justified_absence' => 'Absence justifiée',
        'unjustified_absence' => 'Absence injustifiée',
        'forgotten_punch' => 'Oubli de pointage régularisé',
        'regularised_by_punch' => 'Pointage enregistré',
        'justified' => 'Justifié',
        'unjustified' => 'Non justifié',
        'presence_confirmed' => 'Présence confirmée',
        'leave_confirmed' => 'Absence maintenue',
        'no_follow_up' => 'Sans suite',
    ],
    'errors' => [
        'not_in_perimeter' => 'Ce collaborateur n’est pas dans votre périmètre de qualification (et vous ne pouvez pas qualifier votre propre temps).', // C3.1
        'not_open' => 'Cet incident est déjà traité.',
        'bad_qualification' => 'Cette qualification n\'est pas possible pour ce type d\'incident.',
        'reason_required' => 'Indiquez le motif de la décision.',
        'leave_type_required' => 'Choisissez le type d\'absence à enregistrer.',
        'leave_type_consumes' => 'Ce type d\'absence décompte un solde : enregistrez-le par une demande d\'absence.',
        'punch_required' => 'Indiquez les heures d\'arrivée et de sortie à enregistrer.',
        'not_yours' => 'Cet incident ne vous concerne pas.',
        'stale' => 'Cet incident a changé entre-temps : rechargez la page.',
        'justification_required' => 'Expliquez la situation.',
        'proposed_times_required' => 'Indiquez les heures réelles d\'arrivée et de sortie.',
        'decision_needs_manage' => 'Vous ne pouvez pas décider de cet incident.',
        'no_absence_code' => 'Aucun code d\'absence n\'est configuré pour cette qualification : la préparation de paie la signale comme donnée manquante.',
    ],
    'timesheet_blocked' => 'Validation impossible : :count journée(s) à qualifier (:list). Traitez-les dans Demandes & validations.',
    'payroll_unjustified' => ':days jour(s) d\'absence injustifiée (décision RH) : aucun code d\'absence n\'est configuré pour cette qualification — donnée à compléter avant transmission.',
    'payroll_to_qualify' => ':count journée(s) de présence encore à qualifier.',
    'timesheet_outdated' => 'Validation impossible : des pointages ou absences ont été régularisés après la génération de cette feuille (:list). Refusez-la puis régénérez-la pour qu\'elle reprenne les heures réelles.',
];
