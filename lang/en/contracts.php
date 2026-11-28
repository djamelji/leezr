<?php

// ADR-783 (UX6.2) — contract generation
return [
    'employer_identity_incomplete' => 'The employer address is incomplete in the company profile (address, postal code, city). Complete it before generating the contract.',
    // ADR-894 — contract refusals in the user's language
    'overlap' => "This contract period overlaps an active contract of this employee: succession must not overlap (end the current contract first).",
    'cannot_activate' => "This contract cannot be activated in its current status.",
    'days_package_hourly' => "A days-based package cannot be paid by the hour: choose a monthly or daily pay.",
    'unknown_work_model' => "Unknown work model « :key ».",
    'unknown_time_basis' => "Unknown time basis: full time or part time.",
    'unknown_establishment' => "This establishment does not exist (or is archived) in your company.",
    'confirm_closed' => "This contract is closed or cancelled: nothing to confirm.",
    'already_set_use_amendment' => "The contract already carries this value: to change it, draw up an amendment.",
    'nothing_to_confirm' => "Nothing to confirm.",
    'unknown_category' => "This normalized category is not published for your country.",
    // ADR-922
    'trial_above_convention' => "The trial period exceeds the maximum of your agreement (ending :date at the latest — :reference).",
    'below_conventional_minimum' => "The pay is below your agreement's minimum for coefficient :coefficient (:minimum per hour — :reference).",
];
