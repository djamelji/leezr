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
    'below_floor' => 'The document policy cannot be weaker than the one the Market imposes for this category (:floor).',
    'archived' => 'This absence type is archived: it cannot be used for a new absence.',
    'categories' => ['paid_leave' => 'Paid leave', 'sickness' => 'Sickness', 'work_accident' => 'Work accident', 'commute_accident' => 'Commute accident', 'authorized' => 'Authorised absence', 'personal' => 'Personal absence', 'unauthorized' => 'Unauthorised absence / to review', 'medical_appointment' => 'Medical appointment', 'family_event' => 'Family event', 'training' => 'Training', 'other' => 'Other'],
    'duration_not_allowed' => 'This absence type cannot be declared as “:kind”.',
    'durations' => ['full' => 'full day', 'partial' => 'hours', 'multi' => 'several days'],
    'partial_needs_hours_unit' => 'This type is counted in days: an absence at hours cannot debit it. Choose a type counted in hours, or a full day.',
    'hours_unit_needs_hours' => 'This type is counted in hours: give the hours of the absence.',
];
