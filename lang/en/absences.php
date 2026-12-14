<?php

return [
    'justification_unavailable' => 'No antivirus engine is configured: supporting documents cannot be received for now.',
    'justification_infected' => 'The file was refused by the antivirus scan.',
    'justification_scan_failed' => 'The antivirus scan did not complete: try again.',
    'reason_required' => 'Give a reason (at least 3 characters).',
    'not_extendable' => 'This absence type cannot be extended.',
    'bad_extension' => 'The extension starts the day after the end of the absence and cannot end before.',
    'not_stoppage' => 'This absence type is not a sick leave nor a work or commute accident.',
    'not_self' => 'You cannot decide on your own absence.',
    'below_floor' => 'The document policy cannot be weaker than the one the country\'s regulation imposes for this category (:floor).',
    'archived' => 'This absence type is archived: it cannot be used for a new absence.',
    'categories' => ['paid_leave' => 'Paid leave', 'sickness' => 'Sickness', 'work_accident' => 'Work accident', 'commute_accident' => 'Commute accident', 'authorized' => 'Authorised absence', 'personal' => 'Personal absence', 'unauthorized' => 'Unauthorised absence / to review', 'medical_appointment' => 'Medical appointment', 'occupational_disease' => 'Occupational disease', 'maternity' => 'Maternity leave', 'paternity' => 'Paternity and childcare leave', 'adoption' => 'Adoption leave', 'family_event' => 'Family event', 'training' => 'Training', 'other' => 'Other'],
    'duration_not_allowed' => 'This absence type cannot be declared as “:kind”.',
    'durations' => ['full' => 'full day', 'partial' => 'hours', 'multi' => 'several days'],
    'partial_needs_hours_unit' => 'This type is counted in days: an absence at hours cannot debit it. Choose a type counted in hours, or a full day.',
    'hours_unit_needs_hours' => 'This type is counted in hours: give the hours of the absence.',
    'payroll_authorization' => ':count absence(s) without an authorization decision (to review or not authorized): decide in the absence file.',
    'payroll_documents' => ':count absence(s) with a document expected, late or refused (information, no automatic deduction).',
    'system_identity' => 'Type defined by the country\'s regulation: only its policy can be changed.',
    // ADR-910 R2 (GA-31)
    'validator_required' => 'This absence type is validated by: :who. Your decision is not accepted.',
    'declarer_refused' => 'This absence type cannot be declared by you (reserved to: :who).',
    'pending_validation' => 'Absence recorded: it awaits the validation of :who.',
    'actors' => ['employee' => 'the employee', 'manager' => 'the manager', 'hr' => 'HR'],
    'entitlement_required' => 'Enter the number of days set by your agreement or working-time organisation (0 if none is acquired): Leezr proposes none.', // M-D.1
    'period_end_not_company' => 'The end of the period of a statutory type follows the statutory rule, not a company decision.',
];
