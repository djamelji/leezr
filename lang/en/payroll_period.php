<?php

// C3.1-UX (ADR-907) — creation of a payroll period : messages shown to the person.
return [
    'end_before_start' => 'The period end must be after its start.',
    'already_exists' => 'A payroll period already exists for these dates (no. :id).',
    'overlap' => 'These dates overlap period #:id from :from to :to. Open that period or choose non-overlapping dates.',
    'blocking_line_anomalies' => 'Cannot validate: :list. These decisions are taken where they live.',
    'blocking' => ['presence_to_qualify' => 'days to qualify', 'absence_authorization_undecided' => 'absences without an authorization decision'],
    'reopen_reason' => 'Give the reason for reopening (at least 5 characters).',
    'reopen_exported' => 'Period already exported: it is not reopened. Correct it by a regularization in a later period.',
    'reopen_not_validated' => 'Only a validated pre-payroll can be reopened.',
    'reopen_dsn' => 'A DSN beyond draft was prepared from this period: correct it by a regularization.',
    // ADR-954.9
    'relief_not_computable' => 'Not computable (regulatory references awaiting validation)',
];
