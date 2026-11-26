<?php

// C3 (ADR-907) — canonical day
return [
    'errors' => [
        'bad_range' => 'Plusieurs jours : uniquement des journées entières, du premier au dernier jour (62 jours au plus).',
        'range_with_work' => 'Du temps travaillé existe le :date : déclarez ce jour à part (absence partielle).',
        'absence_on_worked_time' => 'Cette plage recouvre du temps réellement travaillé : une absence ne remplace jamais du travail effectué.',
        'full_day_with_work' => 'Du temps a été travaillé ce jour-là : déclarez une absence sur une plage horaire (de… à…).',
        'no_missing_window' => 'Aucun temps manquant n’est rattaché à cet incident.',
        'not_validated' => 'Cette journée n’est pas validée : corrigez directement le pointage ou qualifiez le temps manquant.',
        'bad_kind' => 'Type de régularisation inconnu.',
        'multi_day_leave' => 'Ce congé couvre plusieurs jours : réduisez-le depuis Congés, puis confirmez la présence.',
    ],
];
