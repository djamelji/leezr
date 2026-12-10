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
        'case_stale' => 'Le dossier a été modifié entre-temps : rechargez-le.',
        'path_required' => 'Choisissez le parcours du dossier.',
        'facts_invalid' => 'Choisissez au moins un fait de ce collaborateur.',
        'facts_taken' => "Un des faits choisis vient d'être pris par un autre dossier : rechargez la liste.",
        'fact_not_eligible' => ":what : ce fait n'est plus disponible (déjà traité).",
        'fact_contested' => ":what : une contestation est en cours ou a été retenue ; elle doit être examinée d'abord.",
        'fact_known_on_unconfirmed' => ":what : confirmez d'abord la date de connaissance des faits.",
        'fact_time_barred' => ':what : le délai réglementaire est dépassé.',
        'simplified_needs_sanction' => 'Le parcours simplifié exige de choisir la mesure envisagée.',
        'sanction_not_in_scale' => "Cette mesure ne fait pas partie de l'échelle confirmée de l'entreprise.",
        'interview_required' => 'Cette mesure exige un entretien préalable : choisissez le parcours avec entretien.',
        'not_interview_path' => 'Ce dossier suit le parcours simplifié : pas de convocation.',
        'interview_before_convocation' => "L'entretien ne peut pas précéder la convocation.",
        'no_convocation' => "Enregistrez d'abord la convocation.",
        'engaged_cannot_abandon' => 'La procédure est engagée (convocation envoyée) : classez le dossier sans sanction, avec un motif.',
        'case_closed' => 'Ce dossier est clos.',
        'scale_unknown_code' => 'Une mesure ne figure pas au catalogue validé.',
        'catalog_unavailable' => "Le catalogue des sanctions n'est pas encore validé pour votre pays.",
        'scale_empty' => 'Activez au moins une mesure.',
    ],
    'case_status' => ['draft' => 'En préparation', 'abandoned' => 'Abandonné', 'closed_without_sanction' => 'Classé sans sanction'],
    'case_path' => ['simplified' => 'Parcours simplifié (sans entretien)', 'interview' => 'Parcours avec entretien préalable'],
    'case_event' => ['opened' => 'Ouverture du dossier', 'convoked' => 'Convocation', 'interview_held' => 'Entretien tenu', 'abandoned' => 'Abandon', 'closed_without_sanction' => 'Classement sans sanction'],
    'notification_mode' => ['hand_delivery_receipt' => 'Remise en main propre contre décharge', 'registered_mail' => 'Lettre recommandée avec AR'],
];
