<?php

// ADR-895 (Lot 5) — wording of the decision sent to the employee (workforce.request_decided).
return [
    'approved' => 'approved',
    'rejected' => 'refused',
    'reason' => ' Reason: :reason',
    'what' => [
        'leave' => ':type from :from to :to',
        'day' => 'Day of :date',
        'timesheet' => 'Timesheet from :from to :to',
        'presence' => ':what of :date — decision: :decision',
    ],
];
