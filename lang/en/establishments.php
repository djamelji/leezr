<?php

// C1 (ADR-907) — establishments of a company
return [
    'unknown' => 'Establishment not found for this company.',
    'unknown_subdivision' => 'This subdivision is not declared for the company\'s country.',
    'zone_not_admitted' => 'The time zone :zone is not admitted for :market: check it with Leezr before using it.',
    'convention_other_market' => "This agreement does not belong to the company's country.",
    'scope_not_in_convention' => 'This activity does not exist in the establishment\'s agreement.', // ADR-918.1
    'already_has_one' => 'The company already has an establishment.', // ADR-954.6
];
