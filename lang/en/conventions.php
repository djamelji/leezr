<?php

// ADR-915 — explanations of the collective agreements proposed to a company (no internal technical term).
return [
    'explain' => [
        'activity_code_matches' => 'Your activity code :code is within the published scope of “:name”. It is probably your agreement: please confirm it.',
        'activity_code_differs' => 'Proposed for your activity, but your activity code :code is not within its published scope. Check before choosing it.',
        'no_criteria' => 'Proposed for your activity. Its scope is not referenced yet: check that it fits your company.',
    ],
];
