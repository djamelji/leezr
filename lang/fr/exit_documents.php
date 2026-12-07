<?php

// ADR-943 (ADR-937 P3) — documents de sortie
return [
    'missing_info' => 'Des informations manquent pour préparer ce document.',
    'not_ready' => 'Ce document ne peut pas être validé : générez la version à jour et complétez ce qui manque.',
    'manual_check_required' => 'Vérification manuelle requise : aucune règle juridique validée ne couvre ce document. Confirmez l’avoir vérifié avant de le valider.',
    'payment_not_declared' => 'Indiquez d’abord la date de paiement déclarée.',
    'validate_first' => 'Validez le document avant d\'enregistrer sa remise.',
    'correct_first' => 'Ce document est validé : corrigez une information pour en préparer une nouvelle version.',
    'field_not_allowed' => 'Cette information ne peut pas être corrigée ici.',
    'value_invalid' => 'Valeur invalide.',
    'to_complete' => 'à compléter dans l\'attestation officielle',
    'none_validated' => 'aucune somme validée à ce jour',
    'no_notice' => 'aucun préavis enregistré',
    'notice' => 'jusqu\'au :end (:decision)',
    'notice_decision' => ['worked' => 'effectué', 'waived_by_employer' => 'dispensé par l\'employeur, payé', 'agreed_by_both' => 'écourté d\'un commun accord', 'gross_misconduct' => 'faute grave, sans préavis'],
    'end_kind' => ['resignation' => 'Démission', 'dismissal' => 'Licenciement', 'end_of_fixed_term' => 'Fin de contrat à durée déterminée', 'conventional_break' => 'Rupture conventionnelle',
        'trial_period_end' => 'Rupture de la période d\'essai', 'retirement' => 'Départ à la retraite', 'other' => 'Autre motif'],
    'sum' => ['paid_leave_indemnity' => 'Indemnité compensatrice de congés payés', 'notice_indemnity' => 'Indemnité compensatrice de préavis', 'notice_paid_leave' => 'Congés payés sur préavis',
        'dismissal_indemnity' => 'Indemnité de licenciement', 'conventional_break_indemnity' => 'Indemnité spécifique de rupture conventionnelle', 'end_of_fixed_term_indemnity' => 'Indemnité de fin de contrat',
        'compensatory_rest' => 'Indemnité de repos compensateur', 'other_element' => 'Autre élément', 'retirement_indemnity' => 'Indemnité de départ à la retraite'],
];
