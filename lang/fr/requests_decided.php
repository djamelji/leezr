<?php

// ADR-895 (Lot 5) — wording of the decision sent to the employee (workforce.request_decided).
return [
    'approved' => 'acceptée',
    'rejected' => 'refusée',
    'reason' => ' Motif : :reason',
    'what' => [
        'leave' => ':type du :from au :to',
        'day' => 'Journée du :date',
        'timesheet' => 'Feuille de temps du :from au :to',
        'presence' => ':what du :date — décision : :decision',
    ],
    'absence' => 'Absence', // ADR-910 R3 (GA-25) — a health nature is never named
];
