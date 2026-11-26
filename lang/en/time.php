<?php

// ADR-818 (chantier F) — messages du temps de travail (pointages, corrections).
return [
    'open_entry_needs_clock_out' => 'This time entry is still open: enter the clock-out time to close it.',
    'entry_not_correctable' => 'This time entry cannot be corrected in its current state.',
    'clock_out_in_future' => 'The clock-out time cannot be in the future.',
    'clock_in_before_out' => 'Clock-in time must be before clock-out time.',
    'locked_timesheet' => 'This time entry belongs to an approved or locked timesheet: it can no longer be changed.',
    'already_completed' => 'This time entry is already completed.',
    'already_clocked_in' => 'A time entry is already in progress: clock out first.',
    'period_overlaps' => 'This period overlaps another recorded period (:from – :to, on :date). Several periods a day are allowed, never at the same time.',
    // ADR-910 R1 (GA-14)
    'period_not_finished' => 'The period is not over: work is still planned on :dates. Approve or lock after the end of the period.',
    // ADR-910 R3 (GA-13)
    'manual_reason_required' => 'Give the reason of the manual entry (5 characters at least).',
    'manual_not_self' => 'You cannot record working time for yourself: ask a manager.',
    'manual_locked' => 'This day belongs to an approved or locked timesheet: correct it with a regularisation.',
];
