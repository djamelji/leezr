<?php

// ADR-783 (UX6.2) — contract generation
return [
    'employer_identity_incomplete' => 'The employer address is incomplete in the company profile (address, postal code, city). Complete it before generating the contract.',
    // ADR-894 — contract refusals in the user's language
    'overlap' => "This contract period overlaps an active contract of this employee: succession must not overlap (end the current contract first).",
    'cannot_activate' => "This contract cannot be activated in its current status.",
    'days_package_hourly' => "A days-based package cannot be paid by the hour: choose a monthly or daily pay.",
    'unknown_work_model' => "Unknown work model « :key ».",
];
