<?php

// ADR-940 — dated departure and rehire
return [
    // EMP-FIX-01 (round 3) — the departure refusals of SetCompanyContext, in the person's language
    'access_ended' => 'Votre accès à cette entreprise a pris fin avec votre départ.',
    'personal_only' => 'Depuis votre départ, seuls vos documents et informations personnels restent disponibles.',
    'already_left' => 'Cette personne a déjà quitté l\'entreprise : utilisez « Réembaucher ».',
    'recruit_not_started' => 'Cette recrue n\'a pas encore commencé : abandonnez plutôt son embauche.',
    'already_scheduled' => 'Un départ est déjà prévu : modifiez-le ou annulez-le.',
    'not_pending' => 'Aucun départ prévu à modifier (il a peut-être déjà pris effet).',
    'date_required' => 'Indiquez la date de fin, au plus tôt la date d\'entrée.',
    'access_until_after_exit' => 'L\'accès ne peut être prolongé que jusqu\'à une date égale ou postérieure à la sortie.',
    'not_former' => 'Seul un ancien collaborateur peut être réembauché.',
    'rehire_after_exit' => 'La nouvelle date d\'entrée doit suivre la date de sortie (:date).',
    'shift_after_exit' => 'Ce collaborateur quitte l\'entreprise le :date : aucun créneau ne peut lui être affecté après cette date.',
    'owner_successor_required' => 'Ce collaborateur est propriétaire de l\'entreprise : choisissez le membre actif qui reprendra la propriété à sa sortie.',
    'field_required' => [
        'notified_at' => 'Indiquez la date de notification.',
        'interview_at' => 'Indiquez la date de l\'entretien préalable.',
        'agreement_signed_at' => 'Indiquez la date de signature de la convention.',
    ],
    'fact_after_exit' => 'Cette date ne peut pas suivre le dernier jour.',
    'notified_before_interview' => 'La notification ne peut pas précéder l\'entretien préalable.',
    'not_fixed_term' => 'Le contrat en cours n\'est pas un CDD : choisissez un autre motif.',
    'end_after_homologation' => 'La rupture ne peut intervenir avant le lendemain de l\'homologation (L1237-13).',
];
