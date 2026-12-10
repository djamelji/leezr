<?php

// ADR-962.79 (D4) — professional incidents and the disciplinary facts registry
return [
    'category' => [
        'customer' => 'Customer relations', 'safety' => 'Safety', 'equipment' => 'Equipment', 'conduct' => 'Conduct',
        'instruction' => 'Instruction not followed', 'other' => 'Other',
    ],
    'status' => [
        'declared' => 'Declared, to examine', 'established' => 'Established fact', 'no_action' => 'No further action', 'cancelled' => 'Cancelled (wrong declaration)',
    ],
    'event' => [
        'declared' => 'Declaration', 'observation' => "Employee's observations", 'qualified' => 'Examination', 'cancelled' => 'Cancellation',
    ],
    'fact_state' => [
        'eligible' => 'Established, not handled', 'reserved' => 'In a procedure in progress', 'sanctioned' => 'Founded a sanction',
        'time_barred' => 'Time-barred', 'invalidated' => 'Invalidated (wrong fact)', 'dismissed' => 'No further action',
    ],
    'nature' => [
        'presence' => ':what, unjustified',
        'work_incident' => 'Incident: :what',
    ],
    'errors' => [
        'reason_required' => 'A reason is required.',
        'known_before_facts' => 'The date of knowledge cannot precede the date of the facts.',
        'observation_required' => 'Your observations are required.',
        'incident_cancelled' => 'This incident was cancelled.',
        'bad_outcome' => 'Unknown outcome.',
        'already_qualified' => 'This incident was already examined.',
        'stale' => 'The incident changed meanwhile: reload it.',
        'contest_open' => 'A contestation is already open on this fact.',
        'no_open_contest' => 'No contestation is open on this fact.',
    ],
];
