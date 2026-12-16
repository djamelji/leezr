<?php

// ADR-940 — dated departure and rehire
return [
    // EMP-FIX-01 (round 3) — the departure refusals of SetCompanyContext, in the person's language
    'access_ended' => 'Your access to this company has ended with your departure.',
    'personal_only' => 'Since your departure, only your personal documents and information remain available.',
    'already_left' => 'This person has already left the company: use « Rehire ».',
    'recruit_not_started' => 'This recruit has not started yet: abandon the hiring instead.',
    'already_scheduled' => 'A departure is already planned: change or cancel it.',
    'not_pending' => 'No planned departure to change (it may already have taken effect).',
    'date_required' => 'Give the end date, at the earliest the hire date.',
    'access_until_after_exit' => 'Access can only be kept until a date on or after the exit.',
    'not_former' => 'Only a former employee can be rehired.',
    'rehire_after_exit' => 'The new hire date must follow the exit date (:date).',
    'shift_after_exit' => 'This employee leaves on :date: no shift can be assigned after that date.',
    'owner_successor_required' => 'This employee owns the company: choose the active member who takes over ownership at the exit.',
    'field_required' => [
        'notified_at' => 'Give the notification date.',
        'interview_at' => 'Give the date of the preliminary interview.',
        'agreement_signed_at' => 'Give the date the agreement was signed.',
    ],
    'fact_after_exit' => 'This date cannot follow the last day.',
    'notified_before_interview' => 'The notification cannot precede the preliminary interview.',
    'not_fixed_term' => 'The current contract is not fixed-term: choose another motif.',
    'end_after_homologation' => 'The termination cannot take effect before the day after the approval (L1237-13).',
];
