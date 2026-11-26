<?php
// ADR-910 R4 (GA-39) — read only : what presence evaluates for Marc on 22/10 (the day after his night shift of the 21st).
$marc = 1343;
$day = \App\Modules\Workforce\Presence\PresenceEvaluator::day(1, '2026-10-22', [$marc]);
echo json_encode(['facts_22' => array_column($day['employees'][$marc]['facts'] ?? [], 'type'),
    'facts_21' => array_column(\App\Modules\Workforce\Presence\PresenceEvaluator::day(1, '2026-10-21', [$marc])['employees'][$marc]['facts'] ?? [], 'type')]), "\n";
