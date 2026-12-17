<?php

// ADR-887 — planning rule refusals (ShiftRuleValidator), returned in the interface language.
return [
    'daily_rest' => 'Insufficient daily rest: at least :hoursh required between working days.',
    'daily_max' => 'Daily working time exceeds the :hoursh maximum for this day.',
    'weekly_max' => 'Weekly working time exceeds the :hoursh maximum for this week.',
    'consecutive' => 'Consecutive worked days (:run) exceed the company limit (:max).',
    'consecutive_reason' => 'Consecutive worked days (:run) exceed the company limit (:max) : a derogation reason is required.',
    // CU (ADR-907) — no zone is ever assumed
    'zone_unknown' => 'Unknown time zone: :sent.',
    'zone_mismatch' => 'The shift time zone (:sent) is not the zone of its place of work (:expected): its times would be shifted.',
    'zone_not_configured' => 'No time zone is configured: set the work location\'s time zone or the company\'s market time zone.',
];
