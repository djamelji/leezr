<?php

// ADR-897 — Platform › Market › Règles (proposals, validation)
return [
    'pending_exists' => 'A version of this rule is already waiting for validation: validate, reject or withdraw it first.',
    'only_author_withdraws' => 'Only the author can withdraw the proposal.',
    'already_decided' => 'This proposal has already been decided.',
    'four_eyes' => 'Four-eyes rule: the person who prepared this version cannot validate it.',
    'not_migrated' => 'Preparing versions is not installed on this environment yet (pending migration).',
    // C1 (ADR-907)
    'articulation_unknown_key' => 'The articulation mode targets a key absent from the value (:key).',
    'articulation_unknown_mode' => 'Unknown articulation mode (:mode).',
    'articulation_needs_direction' => 'This mode needs the favourable direction (higher or lower) for :key.',
    'unknown_definition' => 'This rule is not defined by the engine: only a new version of an existing rule or a first version of a defined rule can be proposed.',
    'definition_keys' => 'The value must contain exactly: :keys.',
    'definition_numeric' => 'The key :key must be a number.',
    'unknown_subdivision' => 'This subdivision does not exist for this Market.',
    'subdivision_exists' => 'This subdivision already exists.',
    'subdivision_in_use' => 'This subdivision is in use (rules, public holidays or establishments): it cannot be deleted.',
    'zone_not_admitted' => 'This time zone is not admitted for this Market: add it to its admitted zones first.',
    'legal_reviewer_required' => 'Only a designated legal reviewer (dedicated role) can perform this review.',
    'law_simulation_required' => 'Run a simulation first (less than an hour old, same source, no import since).',
    'legal_review_not_author' => 'The reviewer can be neither the author nor the validator of this version.',
    'category_convention_market' => "This agreement does not belong to this Market.",
    'category_exists' => "This category already exists.",
];
