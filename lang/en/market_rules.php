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
    // ADR-958 — anomalies shown to the reviewer (read-only, nothing corrected)
    'auto_validated_note' => 'Checked automatically (not reviewed by a lawyer): official identifier, verbatim excerpt, date, structure and consistency checked (ADR-960).',
    'anomaly_traceability' => 'Traceability to examine: no official article identifier (LEGIARTI, KALIARTI) or a generic effective date (:date).',
    'anomaly_traceability_check' => 'Find the article in force and its real effective date at the official source. This signal does not make the rule invalid.',
    'anomaly_references_disagree' => 'Two references give different values for the same quantity (:quantity) on :date.',
    'anomaly_references_disagree_check' => 'Check the official value at that date and how each reference is used (the engine that reads it) before validating either.',
    'anomaly_quantity_min_wage_hourly' => 'legal hourly minimum wage',
    'anomaly_grid_below_minimum' => 'Potential gap to examine: :n of :total steps of the grid in force (effective :from) are below the legal minimum recorded on :date (:floor €). That minimum may itself be under review.',
    'anomaly_grid_structure' => 'Grid structure to check: :n of :total rows mix amounts of different magnitudes (annual and monthly read as one series?). These rows are not compared with the legal minimum.',
    'anomaly_grid_structure_check' => 'Re-read the source article table and how it was read (columns, units, seniority).',
    'anomaly_grid_below_minimum_check' => 'A more recent grid is probably missing for this population, or the reference legal minimum itself needs checking. Compare on the same date, for the same population.',
    // ADR-962.75
    'catalog_not_list' => 'The list of types must be an array of entries.',
    'catalog_invalid' => 'Invalid catalog entries: :entries.',
];
