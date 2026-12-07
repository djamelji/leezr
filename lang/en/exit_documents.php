<?php

// ADR-943 (ADR-937 P3) — exit documents
return [
    'missing_info' => 'Information is missing to prepare this document.',
    'not_ready' => 'This document cannot be validated: generate the up-to-date version and complete what is missing.',
    'manual_check_required' => 'Manual verification required: no validated legal rule covers this document. Confirm you checked it before validating.',
    'payment_not_declared' => 'State the declared payment date first.',
    'validate_first' => 'Validate the document before recording its hand-over.',
    'correct_first' => 'This document is validated: correct a piece of information to prepare a new version.',
    'field_not_allowed' => 'This information cannot be corrected here.',
    'value_invalid' => 'Invalid value.',
    'to_complete' => 'to complete in the official certificate',
    'none_validated' => 'no amount validated yet',
    'no_notice' => 'no notice recorded',
    'notice' => 'until :end (:decision)',
    'notice_decision' => ['worked' => 'worked', 'waived_by_employer' => 'waived by the employer, paid', 'agreed_by_both' => 'shortened by agreement', 'gross_misconduct' => 'gross misconduct, no notice'],
    'end_kind' => ['resignation' => 'Resignation', 'dismissal' => 'Dismissal', 'end_of_fixed_term' => 'End of fixed-term contract', 'conventional_break' => 'Mutual termination',
        'trial_period_end' => 'End of trial period', 'retirement' => 'Retirement', 'other' => 'Other'],
    'sum' => ['paid_leave_indemnity' => 'Paid-leave indemnity', 'notice_indemnity' => 'Notice indemnity', 'notice_paid_leave' => 'Paid leave on the notice',
        'dismissal_indemnity' => 'Dismissal indemnity', 'conventional_break_indemnity' => 'Mutual termination indemnity', 'end_of_fixed_term_indemnity' => 'End of fixed-term indemnity',
        'compensatory_rest' => 'Compensatory rest indemnity', 'other_element' => 'Other element', 'retirement_indemnity' => 'Retirement indemnity'],
];
