<?php

// ADR-795 (L5) — champs dynamiques d'une fiche salarié.
return [
    'unknown_field' => "Unknown field, or not activated for your company.",
    'managed_canonical' => "This information is managed in the employee's employment or contract (single source of truth).",
    'managed_by_account' => "This personal information is managed from the person's account.",
    'sensitive_forbidden' => "You are not allowed to read or change this sensitive information.",
    'contract_confirmation_required' => "Information protected by an established contract: confirm the change explicitly.",
    'requires_hr_record' => "Company-specific information: create this person's HR record first.",
    'hr_only' => "Information managed by your company: ask HR to change it.",
    'hr_validation_required' => "Information protected by an established contract: only an HR-authorised person can change it.",
    'not_disclosed' => "This personal information has not been disclosed to your company: the person must provide it.",
    'hr_permission_required' => "Your company's HR information: only an HR-authorised person can change it.",
];
