<?php

// ADR-910 R0 — who a payroll period must cover, and why a person is not prepared.
return [
    'not_salaried' => 'Independent: services are settled separately, never as a payroll line.',
    'not_prepared' => 'Nothing prepared for this person: recompute the period.',
    'nobody' => 'Nobody is expected in this period: check the hire and leaving dates.',
    'incomplete' => ':transition impossible: the period is not complete (:expected expected — :calculated computed, :excluded excluded with a reason, :missing missing, :blocked blocked). :detail A note never replaces these decisions: complete the data or exclude by name, with a reason.',
    'missing_list' => 'Missing: :names.',
    'blocked_list' => 'Blocked: :names.',
    'transitions' => ['validate' => 'Validation', 'export' => 'Export'],
    'timesheet_missing' => 'Time not locked over the whole period: :ranges.',
    'timesheet_missing_action' => 'Have the timesheets of these days approved then locked (or generate them from the pre-payroll).',
    'no_compensation' => 'No active pay plan on the contract at the end of the period.',
    'week_across_periods' => 'A timesheet spans another period: its days are split day by day; its weekly hours belong to the period where the timesheet ends.',
    'exclusion_reasons' => [
        'left_before_period' => 'Left before the period',
        'unpaid_suspension' => 'Contract suspended without pay',
        'paid_elsewhere' => 'Paid by another entity',
        'no_activity' => 'No paid activity in the period',
        'other' => 'Other reason',
    ],
    'exclusion_only_missing' => 'Only a person without a prepared line can be excluded; a blocked line is fixed where its decision lives.',
    'exclusion_status' => 'Exclusions are decided while the period is neither validated nor exported.',
    'exclusion_unknown' => 'This person is not expected in this period.',
    'export_stale' => 'Export impossible: data changed since the computation (:list). Reopen then recompute the period.',
    'stale_timesheet' => 'timesheet reopened',
    'stale_population' => 'expected person not covered',
    'stale_exclusion' => 'exclusion removed',
    'generated' => ':count timesheet(s) generated for the uncovered days; have them approved then locked.',
    'locked' => ':count approved timesheet(s) locked for payroll.',
];
