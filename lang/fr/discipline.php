<?php

// ADR-962.79 (D4) — professional incidents and the disciplinary facts registry
return [
    'category' => [
        'customer' => 'Relation client', 'safety' => 'Sécurité', 'equipment' => 'Matériel', 'conduct' => 'Comportement',
        'instruction' => 'Consigne non respectée', 'other' => 'Autre',
    ],
    'status' => [
        'declared' => 'Déclaré, à examiner', 'established' => 'Fait établi', 'no_action' => 'Classé sans suite', 'cancelled' => 'Annulé (déclaration erronée)',
    ],
    'event' => [
        'declared' => 'Déclaration', 'observation' => 'Observations du salarié', 'qualified' => 'Examen', 'cancelled' => 'Annulation',
    ],
    'fact_state' => [
        'eligible' => 'Établi, non traité', 'reserved' => 'Dans une procédure en cours', 'sanctioned' => 'A fondé une sanction',
        'time_barred' => 'Prescrit', 'invalidated' => 'Invalidé (fait erroné)', 'dismissed' => 'Classé sans suite',
    ],
    'nature' => [
        'presence' => ':what non justifié(e)',
        'work_incident' => 'Incident : :what',
    ],
    'errors' => [
        'reason_required' => 'Un motif est obligatoire.',
        'known_before_facts' => "La date de connaissance ne peut pas précéder la date des faits.",
        'observation_required' => 'Vos observations sont obligatoires.',
        'incident_cancelled' => 'Cet incident a été annulé.',
        'bad_outcome' => 'Issue inconnue.',
        'already_qualified' => 'Cet incident a déjà été examiné.',
        'stale' => "L'incident a été modifié entre-temps : rechargez-le.",
        'contest_open' => 'Une contestation est déjà en cours sur ce fait.',
        'no_open_contest' => 'Aucune contestation en cours sur ce fait.',
    ],
];
