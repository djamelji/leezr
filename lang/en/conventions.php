<?php

// ADR-915 — explanations of the collective agreements proposed to a company (no internal technical term).
return [
    'other_needs_justification' => 'This agreement is not proposed for your activity: explain why it applies to your company (a few words at least).',
    'explain' => [
        // ADR-938 — the trade's managed candidates
        'official_scope' => 'The official scope of “:name” names your activity (code :code). It is probably your agreement: check it matches your actual activity, then confirm.',
        'trade_official_scope' => 'The official scope of “:name” names an activity of your trade. Give your activity code to refine, or check it matches your actual activity.',
        'administered' => 'Leezr associates “:name” with your trade for this activity. Check it matches your actual activity before confirming.',
        'official_scope_partial' => 'The scope of “:name” covers your activity (code :code) only partly or under a condition: to examine before choosing it.',
        'declared_by_establishment' => 'One or more of your establishments declare this agreement: you will assign it to the establishments concerned.',
        'declared_by_head_office' => 'Your head office declares this agreement in its social declarations (DSN): it is your company\'s default agreement. Your other establishments declare others; you will confirm them establishment by establishment.',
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
        'preset_families' => 'Presets proposed by your agreement',
        'leave_types' => 'Absence types provided by your agreement',
        'functions' => 'New functions proposed by your agreement',
        'contracts' => 'Your current contracts',
        'convention_text' => 'New version of your agreement text',
        'convention_choice' => 'Your agreement to check',
        'candidates' => 'Proposed agreements',
    ],
    'platform' => ['convention_other_market' => 'This agreement does not belong to this market.', 'texts_unavailable' => 'Official texts are not available on this environment (KALI archive not configured).', 'registry_disabled' => 'The official directory lookup is not enabled on this environment.', 'link_needs_condition' => 'A conditional recommendation needs at least one condition (agreement, territory, category or date).', 'family_unpublished' => 'This preset family has no published version.', 'watch_disabled' => 'The convention watch is not enabled on this environment (CONVENTIONS_WATCH_ENABLED).'],
    'setup' => ['confirm_first' => 'Confirm your collective agreement first.'],
    'changes' => ['not_decidable' => 'This change does not need your decision or was already handled.'],
];
