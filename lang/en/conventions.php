<?php

// ADR-915 — explanations of the collective agreements proposed to a company (no internal technical term).
return [
    'explain' => [
        'declared_by_company_several' => 'Your company declares several agreements in its social declarations (DSN), including this one: choose the company\'s, then the one of each establishment concerned.',
        'declared_by_company' => 'Your company already declares this agreement in its social declarations (DSN). Please confirm it.',
        'activity_code_observed' => ':share % of companies in your activity (code :code, sample of :sample) declare “:name”. Check that it applies to you, then confirm.',
        'activity_code_matches' => 'Your activity code :code is within the published scope of “:name”. It is probably your agreement: please confirm it.',
        'activity_code_differs' => 'Proposed for your activity, but your activity code :code is not within its published scope. Check before choosing it.',
        'no_criteria' => 'Proposed for your activity. Its scope is not referenced yet: check that it fits your company.',
    ],
    'items' => [
        'notice_period' => 'Notice period',
        'trial_period' => 'Trial period',
        'exceptional_leave' => 'Family event leave',
        'annual_leave' => 'Paid leave',
        'overtime_premium' => 'Overtime premium',
        'daily_rest_min_hours' => 'Daily rest',
        'weekly_rest_min_hours' => 'Weekly rest',
        'salary_minimum' => 'Minimum wages',
        'classification' => 'Classification and jobs',
        'break_min_minutes' => 'Minimum break',
        'overtime_daily_threshold_hours' => 'Daily overtime threshold',
        'other' => 'Provision of your agreement',
    ],
    'kinds' => [
        'functions' => 'New functions proposed by your agreement',
        'contracts' => 'Your current contracts',
        'convention_text' => 'New version of your agreement text',
        'convention_choice' => 'Your agreement to check',
        'candidates' => 'Proposed agreements',
    ],
    'changes' => ['not_decidable' => 'This change does not need your decision or was already handled.'],
];
