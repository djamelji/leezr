<?php

// ADR-942 — end-of-contract settlement
return [
    'no_departure' => 'No departure planned.',
    'no_settlement' => 'No settlement for this departure.',
    'reason_required' => 'Give the reason (at least 5 characters).',
    'amount_invalid' => 'Invalid amount.',
    'not_validatable' => 'This item cannot be validated: no amount or missing data.',
    'manual_check_required' => 'Manual verification required: no validated rule sets the calculation method. Confirm you checked it before validating.',
    'not_validated' => 'This item is not validated.',
    'locked_in_payroll' => 'This item is in a validated or exported payroll period: it can no longer be changed.',
    'nothing_to_transmit' => 'No validated item to transmit.',
    'no_open_period' => 'No open payroll period covering or following the exit date: create the period, then transmit.',
];
