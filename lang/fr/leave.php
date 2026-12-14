<?php

// P0 présence — messages des absences (étaient en anglais dans les réponses aux formulaires).
return [
    'employee_not_active' => 'Ce collaborateur n\'est pas actif : aucune absence ne peut être enregistrée.',
    'no_active_contract' => 'Ce collaborateur n\'a pas de contrat en cours : enregistrez d\'abord son contrat.',
    'type_unavailable' => 'Ce type d\'absence n\'est pas activé dans votre entreprise.',
    'overlap' => 'Ces dates chevauchent une autre absence déjà demandée ou approuvée.',
    'insufficient_balance' => 'Solde insuffisant : :available jour(s) disponible(s) pour :requested jour(s) demandé(s).',
    'insufficient_balance_approval' => 'Solde insuffisant pour approuver : :available jour(s) disponible(s) pour :requested jour(s) demandé(s).',
    'not_pending' => 'Cette demande a déjà été traitée.',
    'closing_blocked' => 'Clôture refusée : règles applicables inconnues ou non validées (:reasons). Rien n\'a été modifié ; seul l\'aperçu des conséquences est disponible.',
    'closing_reason' => ['reference_period_unknown' => 'période de référence non validée', 'reference_period_not_calendar_year' => 'période de référence différente de l\'année civile', 'carry_over_rule_unknown' => 'règle de report / expiration non validée', 'expiry_requires_employer_information' => 'l\'expiration suppose une information préalable de l\'employeur non tracée'],
    'accrual_not_over' => 'Acquisition refusée pour :period : un mois en cours ou futur n\'est pas encore acquis (dernier mois acquérable : :last). Il apparaît comme « en cours d\'acquisition ».',
    'accrual_gap' => 'Acquisition refusée pour :period : les mois s\'acquièrent dans l\'ordre, le prochain est :next.',
    'not_salaried' => 'Ce type d\'absence (congés acquis chaque mois) est réservé aux salariés ; statut : :status.',
    // ADR-922
    'above_convention' => "Ce congé dépasse le droit prévu par votre convention : :days jour(s) (:reference). Utilisez un autre type d'absence pour le reste.",
    'convention_seniority' => "L'ancienneté requise par votre convention pour ce congé n'est pas atteinte (:reference).",
    'paid_leave_only' => 'Seul un type de congés payés a une base de décompte légale.',
    'paid_leave_rule_not_validated' => 'La règle légale des congés payés est en attente de validation : la suivre n\'acquerrait aucun jour. Gardez votre droit actuel, ou fixez votre propre droit annuel.',
    'paid_leave_own_below_rule' => 'Votre droit annuel est inférieur à la règle applicable : choisissez de suivre la règle, ou un droit au moins égal.',
    'paid_leave_conversion_required' => 'Le changement de base convertit les soldes de vos salariés : confirmez la conversion pour qu\'aucun droit ne soit perdu.',
    'paid_leave_current_more_favourable' => 'Votre droit actuel (:current jours par an) est plus favorable que la règle (:legal) : conservez-le comme droit propre (« Notre droit annuel »).',
    'rounding_blocked' => 'Arrondi légal impossible : :reasons.',
    'regularisation' => [
        'preview_changed' => "L'aperçu n'est plus à jour (contrats, règles ou acquisitions modifiés depuis) : rien n'a été crédité, relisez le nouvel aperçu.",
        'handed_to_hr' => "Le mois :period est confié à la régularisation RH (Congés › Soldes) : l'acquisition mensuelle ne le crédite pas.",
        'unknown' => "Ce mois n'est pas à régulariser.",
        'period_closed' => 'Cette période de congés est déjà clôturée : le mois ne peut plus être crédité, seulement constaté.',
    ],
    'self_no_active_contract' => "Vous n'avez pas de contrat en cours : une demande d'absence n'est pas possible pour le moment. Contactez votre service RH.",
    'takeover' => [
        'nothing_pending' => "Aucune reprise de droits n'est en attente pour ce collaborateur.",
        'unknown_type' => "Ce type de congé n'est pas acquis mensuellement : il ne fait pas l'objet d'une reprise.",
    ],
];
