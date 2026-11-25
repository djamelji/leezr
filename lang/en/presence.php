<?php

return [
    'type' => [
        'not_arrived' => 'Arrival not recorded', 'presumed_absence' => 'Presumed absence', 'late_arrival' => 'Late arrival',
        'early_departure' => 'Early departure', 'missing_clock_out' => 'Clock-out missing', 'unplanned_work' => 'Punch outside planning',
        'leave_presence_conflict' => 'Presence during an approved absence',
    ],
    'status' => [
        'detected' => 'Detected', 'awaiting_justification' => 'Justification requested', 'awaiting_decision' => 'Awaiting decision',
        'regularised' => 'Regularised', 'confirmed' => 'Decided', 'dismissed' => 'Dismissed',
    ],
    'qualification' => [
        'partial_absence' => 'Partial absence (from… to…, with a type)', // C3
        'justified_absence' => 'Justified absence', 'unjustified_absence' => 'Unjustified absence', 'forgotten_punch' => 'Forgotten punch regularised',
        'regularised_by_punch' => 'Punch recorded', 'justified' => 'Justified', 'unjustified' => 'Not justified', 'presence_confirmed' => 'Presence confirmed',
        'leave_confirmed' => 'Absence kept', 'no_follow_up' => 'No follow-up',
    ],
    'errors' => [
        'not_in_perimeter' => 'This person is not in your qualification perimeter (and you cannot qualify your own time).', // C3.1
        'not_open' => 'This incident has already been handled.', 'bad_qualification' => 'This qualification is not possible for this kind of incident.',
        'reason_required' => 'Give the reason of the decision.', 'leave_type_required' => 'Choose the absence type to record.',
        'leave_type_consumes' => 'This absence type consumes a balance: record it through a leave request.',
        'punch_required' => 'Give the arrival and departure times to record.', 'not_yours' => 'This incident does not concern you.',
        'stale' => 'This incident changed meanwhile: reload the page.', 'justification_required' => 'Explain the situation.',
        'proposed_times_required' => 'Give the real arrival and departure times.', 'decision_needs_manage' => 'You cannot decide this incident.',
        'no_absence_code' => 'No absence code is configured for this qualification: payroll preparation reports it as missing data.',
    ],
    'timesheet_blocked' => 'Approval impossible: :count day(s) to qualify (:list). Handle them in Requests & approvals.',
    'payroll_unjustified' => ':days day(s) of unjustified absence (HR decision): no absence code is configured for this qualification — data to complete before transmission.',
    'payroll_to_qualify' => ':count presence day(s) still to qualify.',
    'timesheet_outdated' => 'Approval impossible: punches or absences were regularised after this timesheet was generated (:list). Reject it, then regenerate it so it carries the real hours.',
];
