<?php
// P1 — afternoon punches of the verification day (clone only) : Sophie leaves 14:00Z (15:00, 2 h early), Recette B3
// leaves 16:00Z (17:00), Alice leaves 16:05Z (17:05). Bob never comes.
use App\Core\Workforce\TimeEntry;

foreach ([[1344, '14:00:00'], [1233, '16:00:00'], [2, '16:05:00']] as [$emp, $out]) {
    $e = TimeEntry::withoutGlobalScopes()->where('company_id', 1)->where('employee_id', $emp)->whereDate('date', '2026-11-26')->first();
    $e->forceFill(['clock_out' => "2026-11-26 $out", 'status' => TimeEntry::STATUS_COMPLETED,
        'total_worked_minutes' => (int) \Carbon\Carbon::parse($e->clock_in)->diffInMinutes(\Carbon\Carbon::parse("2026-11-26 $out"))])->save();
}
echo "ok\n";
