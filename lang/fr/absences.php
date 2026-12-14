<?php

return [
    'justification_unavailable' => 'Aucun moteur antivirus n\'est configuré : les justificatifs ne peuvent pas être reçus pour le moment.',
    'justification_infected' => 'Le fichier a été refusé par l\'analyse antivirus.',
    'justification_scan_failed' => 'L\'analyse antivirus n\'a pas abouti : réessayez.',
    'reason_required' => 'Indiquez un motif (3 caractères au moins).',
    'not_extendable' => 'Ce type d\'absence ne peut pas être prolongé.',
    'bad_extension' => 'La prolongation commence le lendemain de la fin de l\'absence et ne peut pas finir avant.',
    'not_stoppage' => 'Ce type d\'absence n\'est pas un arrêt de travail ni un accident du travail ou de trajet.',
    'not_self' => 'Vous ne pouvez pas décider de votre propre absence.',
    'below_floor' => 'La politique de justificatif ne peut pas être plus faible que celle imposée par la réglementation du pays pour cette catégorie (:floor).',
    'archived' => 'Ce type d\'absence est archivé : il ne peut plus être utilisé pour une nouvelle absence.',
    'categories' => ['paid_leave' => 'Congés payés', 'sickness' => 'Maladie', 'work_accident' => 'Accident du travail', 'commute_accident' => 'Accident de trajet', 'authorized' => 'Absence autorisée', 'personal' => 'Absence personnelle', 'unauthorized' => 'Absence non autorisée / à examiner', 'medical_appointment' => 'Rendez-vous médical', 'occupational_disease' => 'Maladie professionnelle', 'maternity' => 'Congé maternité', 'paternity' => 'Congé paternité et d\'accueil de l\'enfant', 'adoption' => 'Congé d\'adoption', 'family_event' => 'Événement familial', 'training' => 'Formation', 'other' => 'Autre'],
    'duration_not_allowed' => 'Ce type d\'absence ne se déclare pas en « :kind ».',
    'durations' => ['full' => 'journée', 'partial' => 'heures', 'multi' => 'plusieurs jours'],
    'partial_needs_hours_unit' => 'Ce type se décompte en jours : une absence à heures ne peut pas le débiter. Choisissez un type décompté en heures, ou une journée.',
    'hours_unit_needs_hours' => 'Ce type se décompte en heures : indiquez les heures de l\'absence.',
    'payroll_authorization' => ':count absence(s) sans décision d\'autorisation (à examiner ou non autorisée) : à décider dans le dossier d\'absence.',
    'payroll_documents' => ':count absence(s) avec un justificatif attendu, en retard ou refusé (information, aucune retenue automatique).',
    'system_identity' => 'Type défini par la réglementation du pays : seule sa politique est modifiable.',
    // ADR-910 R2 (GA-31) — the type's « who validates / who declares », applied by the server
    'validator_required' => 'Ce type d\'absence est validé par : :who. Votre décision n\'est pas prise en compte.',
    'declarer_refused' => 'Ce type d\'absence ne peut pas être déclaré par vous (réservé à : :who).',
    'pending_validation' => 'Absence enregistrée : elle attend la validation de :who.',
    'actors' => ['employee' => 'le salarié', 'manager' => 'le manager', 'hr' => 'les RH'],
    'entitlement_required' => 'Indiquez le nombre de jours prévu par votre accord ou votre organisation du temps de travail (0 si aucun jour n\'est acquis) : Leezr n\'en propose aucun.', // M-D.1
    'period_end_not_company' => 'La fin de période d\'un type légal suit la règle du Marché, pas une décision de l\'entreprise.',
];
