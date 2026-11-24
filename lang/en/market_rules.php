<?php

// ADR-897 — Platform › Market › Règles (proposals, validation)
return [
    'pending_exists' => 'A version of this rule is already waiting for validation: validate, reject or withdraw it first.',
    'only_author_withdraws' => 'Only the author can withdraw the proposal.',
    'already_decided' => 'This proposal has already been decided.',
    'four_eyes' => 'Four-eyes rule: the person who prepared this version cannot validate it.',
    'not_migrated' => 'Preparing versions is not installed on this environment yet (pending migration).',
];
