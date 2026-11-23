<?php

// ADR-887 — refus des règles du planning (ShiftRuleValidator), dans la langue de l'interface.
return [
    'daily_rest' => 'Repos quotidien insuffisant : au moins :hours h entre deux journées travaillées.',
    'daily_max' => 'La durée de travail du jour dépasse le maximum de :hours h.',
    'weekly_max' => 'La durée de travail de la semaine dépasse le maximum de :hours h.',
    'consecutive' => 'Jours travaillés consécutifs (:run) au-delà de la limite de l\'entreprise (:max).',
    'consecutive_reason' => 'Jours travaillés consécutifs (:run) au-delà de la limite de l\'entreprise (:max) : un motif de dérogation est requis.',
];
