<?php
// P1 — Alice arrives at 10:20 (09:20Z), 80 min late, and punches in from her phone (clone only).
use App\Core\Workforce\TimeEntry;

TimeEntry::withoutGlobalScopes()->firstOrCreate(['company_id' => 1, 'employee_id' => 2, 'date' => '2026-11-26'],
    ['clock_in' => '2026-11-26 09:20:00', 'status' => TimeEntry::STATUS_WORKING, 'source' => 'mobile']);
echo "ok\n";
