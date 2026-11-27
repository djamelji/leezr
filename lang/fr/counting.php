<?php

return [
    'no_past' => 'La bascule se fait à une date à venir (aujourd\'hui au plus tôt) : une période passée n\'est jamais recalculée en silence.',
    'simulation_required' => 'Lancez d\'abord la simulation comparative (ancien / nouveau décompte) : elle est exigée dans les 30 jours qui précèdent la bascule.',
    'payroll_unverifiable' => 'Décompte du temps non vérifiable sur une partie de la période (:reasons) : ces heures ne sont pas valorisées.',
    'dsn_mapping_missing' => 'DSN refusée : la correspondance des tranches d\'heures supplémentaires du nouveau décompte avec les types DSN n\'est pas configurée.',
    'reasons' => [
        'reference_week_missing' => 'semaine de référence absente de la réglementation du pays', 'reference_week_to_review' => 'semaine de référence « à revoir »',
        'week_cut_by_period' => 'semaine coupée par la période', 'regime_changed_in_week' => 'changement de régime dans la semaine',
        'days_package' => 'forfait jours (décompte en jours)', 'hours_package_overrun_to_qualify' => 'forfait heures : dépassement à qualifier',
        'weekly_hours_legal_missing' => 'durée de référence absente', 'weekly_hours_legal_to_review' => 'durée de référence « à revoir »',
        'overtime_scale_missing' => 'barème des heures supplémentaires absent', 'overtime_scale_to_review' => 'barème des heures supplémentaires « à revoir »',
        'complementary_hours_scale_missing' => 'barème des heures complémentaires absent', 'complementary_hours_scale_to_review' => 'barème des heures complémentaires « à revoir »',
    ],
];
