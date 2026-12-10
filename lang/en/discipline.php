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
        'case_stale' => 'The case changed in the meantime: reload it.',
        'path_required' => 'Choose the path of the case.',
        'facts_invalid' => 'Choose at least one fact of this employee.',
        'facts_taken' => 'One of the chosen facts was just taken by another case: reload the list.',
        'fact_not_eligible' => ':what: this fact is no longer available (already handled).',
        'fact_contested' => ':what: a contestation is open or was upheld; it must be examined first.',
        'fact_known_on_unconfirmed' => ':what: first confirm the date of knowledge of the facts.',
        'fact_time_barred' => ':what: the regulatory delay has passed.',
        'simplified_needs_sanction' => 'The simplified path requires choosing the planned measure.',
        'sanction_not_in_scale' => "This measure is not part of the company's confirmed scale.",
        'interview_required' => 'This measure requires a prior interview: choose the interview path.',
        'not_interview_path' => 'This case follows the simplified path: no convocation.',
        'interview_before_convocation' => 'The interview cannot precede the convocation.',
        'no_convocation' => 'Record the convocation first.',
        'engaged_cannot_abandon' => 'The proceedings are engaged (convocation sent): close the case without sanction, with a reason.',
        'case_closed' => 'This case is closed.',
        'scale_unknown_code' => 'A measure is not in the validated catalogue.',
        'catalog_unavailable' => 'The sanction catalogue is not validated yet for your country.',
        'scale_empty' => 'Enable at least one measure.',
    ],
    'case_status' => ['draft' => 'In preparation', 'abandoned' => 'Abandoned', 'closed_without_sanction' => 'Closed without sanction'],
    'case_path' => ['simplified' => 'Simplified path (no interview)', 'interview' => 'Path with prior interview'],
    'case_event' => ['opened' => 'Case opened', 'convoked' => 'Convocation', 'interview_held' => 'Interview held', 'abandoned' => 'Abandoned', 'closed_without_sanction' => 'Closed without sanction'],
    'notification_mode' => ['hand_delivery_receipt' => 'Hand delivery against receipt', 'registered_mail' => 'Registered letter with acknowledgement'],
];
