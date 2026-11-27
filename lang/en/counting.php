<?php

return [
    'no_past' => 'The switch takes effect on a coming date (today at the earliest): a past period is never recomputed silently.',
    'simulation_required' => 'Run the comparative simulation (old / new counting) first: it is required within the 30 days before the switch.',
    'payroll_unverifiable' => 'Time counting not verifiable on part of the period (:reasons): these hours are not valued.',
    'dsn_mapping_missing' => 'DSN refused: the mapping of the new counting overtime tranches to DSN types is not configured.',
    'reasons' => [
        'reference_week_missing' => 'reference week missing from the country\'s regulation', 'reference_week_to_review' => 'reference week “to review”',
        'week_cut_by_period' => 'week cut by the period', 'regime_changed_in_week' => 'regime changed within the week',
        'days_package' => 'days package (counted in days)', 'hours_package_overrun_to_qualify' => 'hours package: overrun to qualify',
        'weekly_hours_legal_missing' => 'reference duration missing', 'weekly_hours_legal_to_review' => 'reference duration “to review”',
        'overtime_scale_missing' => 'overtime scale missing', 'overtime_scale_to_review' => 'overtime scale “to review”',
        'complementary_hours_scale_missing' => 'complementary hours scale missing', 'complementary_hours_scale_to_review' => 'complementary hours scale “to review”',
    ],
];
