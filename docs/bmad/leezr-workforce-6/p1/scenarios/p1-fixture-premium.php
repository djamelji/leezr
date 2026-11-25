<?php
// P1 — premium hours (clone only) : Recette B3 (1233) works on Wednesday 11 November 2026 (Armistice, a public holiday)
// 09:00–13:00 Paris, and on Sunday 22 November 21:00 → Monday 02:00 Paris (night + Sunday). Punches as UTC instants.
use App\Core\Workforce\TimeEntry;

foreach ([['2026-11-11', '2026-11-11 08:00:00', '2026-11-11 12:00:00', 240], ['2026-11-22', '2026-11-22 20:00:00', '2026-11-22 23:00:00', 180], ['2026-11-27', '2026-11-27 20:00:00', '2026-11-28 01:00:00', 300]] as [$d, $in, $out, $min]) {
    TimeEntry::withoutGlobalScopes()->firstOrCreate(['company_id' => 1, 'employee_id' => 1233, 'date' => $d],
        ['clock_in' => $in, 'clock_out' => $out, 'status' => TimeEntry::STATUS_COMPLETED, 'total_worked_minutes' => $min, 'source' => 'mobile']);
}
\Illuminate\Support\Facades\Artisan::call('db:seed', ['--class' => 'Database\\Seeders\\MarketPublicHolidaySeeder', '--force' => true]);
echo json_encode(['holidays_fr_2026' => \Illuminate\Support\Facades\DB::table('market_public_holidays')->where('market_key', 'FR')->whereYear('date', 2026)->count()])."\n";
