<?php
// C2.2.1 review — RECIPE (marked clone leezr_audit_c23 only), FICTITIOUS data :
//  - employee 14 works Tuesday 24 until 23:30 (published) : replacing the driver (approved leave on Wednesday 25) at 08:00
//    would leave 8 h 30 of rest — the replacement must be refused by the publication engine, with its report ;
//  - Bob (bob@) works Thursday 26 until 23:59 (published) : taking Sal's Friday 27 08:30 shift would leave 8 h 31 of rest —
//    the swap approval must be refused the same way.
use App\Core\Workforce\Shift;

foreach ([[14, '2026-11-24', '20:00', '23:30'], [3, '2026-11-26', '21:00', '23:59']] as [$emp, $d, $from, $to]) {
    Shift::withoutGlobalScopes()->firstOrCreate(['company_id' => 1, 'employee_id' => $emp, 'date' => $d, 'start_at' => "$d $from:00"],
        ['end_at' => "$d $to:00", 'timezone' => 'Europe/Paris', 'status' => Shift::STATUS_PUBLISHED, 'published_at' => now(), 'notes' => 'C2.2.1 recette (FICTIF)']);
}
echo json_encode(['ok' => true]), "\n";
