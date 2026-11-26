<?php

// C3 (ADR-907) — canonical day
return [
    'errors' => [
        'bad_range' => 'Several days: full days only, from the first to the last day (62 days at most).',
        'range_with_work' => 'Worked time exists on :date: declare that day separately (partial absence).',
        'absence_on_worked_time' => 'This window overlaps time actually worked: an absence never replaces work done.',
        'full_day_with_work' => 'Time was worked that day: declare an absence on a time window (from… to…).',
        'no_missing_window' => 'No missing time is linked to this incident.',
        'not_validated' => 'This day is not validated: correct the punch directly or qualify the missing time.',
        'bad_kind' => 'Unknown regularisation kind.',
        'multi_day_leave' => 'This leave covers several days: shorten it from Leave, then confirm the presence.',
    ],
];
