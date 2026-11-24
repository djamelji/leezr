<?php
// leezr_audit_produit ONLY (marked clone) — presence lifecycle scenarios, one employee per stage, relative to NOW.
use App\Core\Workforce\Shift; use App\Core\Workforce\TimeEntry; use Illuminate\Support\Carbon;
$tz = 'Europe/Paris'; $now = Carbon::now($tz); $today = $now->toDateString(); $yday = $now->copy()->subDay()->toDateString();
$w = fn (Carbon $c) => $c->format('Y-m-d H:i:s');
$mk = function (int $emp, string $date, string $start, string $end, string $label) use ($tz) {
    $s = Shift::create(['company_id' => 1, 'employee_id' => $emp, 'date' => $date, 'start_at' => $start, 'end_at' => $end, 'timezone' => $tz, 'status' => 'published', 'published_at' => now(), 'notes' => 'AUDIT '.$label]);
    return $s->id;
};
$r = [];
// before / at / within tolerance / late / mid-shift (all today, no punch)
$r['S1 before start (Camille 1338)']   = $mk(1338, $today, $w($now->copy()->addMinutes(75)->startOfMinute()), $w($now->copy()->addHours(5)->startOfMinute()), 'S1 before');
$r['S2 at start (Hugo 1341)']          = $mk(1341, $today, $w($now->copy()->subMinutes(1)->startOfMinute()), $w($now->copy()->addHours(5)->startOfMinute()), 'S2 at start');
$r['S3 within tolerance (Léa 1342)']   = $mk(1342, $today, $w($now->copy()->subMinutes(7)->startOfMinute()), $w($now->copy()->addHours(5)->startOfMinute()), 'S3 tolerance');
$r['S4 late 30 min (Marc 1343)']       = $mk(1343, $today, $w($now->copy()->subMinutes(30)->startOfMinute()), $w($now->copy()->addHours(5)->startOfMinute()), 'S4 late');
$r['S5 mid-shift no punch (Sal 1237)'] = $mk(1237, $today, $w($now->copy()->subHours(4)->startOfMinute()), $w($now->copy()->addHours(4)->startOfMinute()), 'S5 mid');
// today 09-17 finished, never punched
$r['S6 after end, no punch (Karim 1345)'] = $mk(1345, $today, "$today 09:00:00", "$today 17:00:00", 'S6 after end');
// yesterday 09-17 never punched
$r['S7 next day, no punch (Julie 1346)'] = $mk(1346, $yday, "$yday 09:00:00", "$yday 17:00:00", 'S7 yesterday');
// today 09-17 with a LATE punch 10:20 → 17:05
$r['S8 late punch (Nadia 1348)'] = $mk(1348, $today, "$today 09:00:00", "$today 17:00:00", 'S8 late punch');
TimeEntry::create(['company_id' => 1, 'employee_id' => 1348, 'date' => $today, 'clock_in' => Carbon::parse("$today 10:20", $tz)->utc(), 'clock_out' => Carbon::parse("$today 17:05", $tz)->utc(), 'status' => 'completed', 'source' => 'manual', 'total_worked_minutes' => 405, 'total_break_minutes' => 0]);
// yesterday no punch, to be justified later (Paul 1349) and corrected by a manager (Emma 1350)
$r['S9 to justify (Paul 1349)']  = $mk(1349, $yday, "$yday 09:00:00", "$yday 17:00:00", 'S9 justify');
$r['S10 to correct (Emma 1350)'] = $mk(1350, $yday, "$yday 09:00:00", "$yday 17:00:00", 'S10 correct');
// early departure today 09-17 punched 09:00 → 15:00 (Thomas 1226) ; punch without any shift today (Thomas 1227)
$r['S11 early departure (Thomas 1226)'] = $mk(1226, $today, "$today 09:00:00", "$today 17:00:00", 'S11 early');
TimeEntry::create(['company_id' => 1, 'employee_id' => 1226, 'date' => $today, 'clock_in' => Carbon::parse("$today 09:00", $tz)->utc(), 'clock_out' => Carbon::parse("$today 15:00", $tz)->utc(), 'status' => 'completed', 'source' => 'manual', 'total_worked_minutes' => 360, 'total_break_minutes' => 0]);
TimeEntry::create(['company_id' => 1, 'employee_id' => 1227, 'date' => $today, 'clock_in' => Carbon::parse("$today 08:00", $tz)->utc(), 'clock_out' => Carbon::parse("$today 12:00", $tz)->utc(), 'status' => 'completed', 'source' => 'manual', 'total_worked_minutes' => 240, 'total_break_minutes' => 0]);
$r['S12 punch without shift (Thomas 1227)'] = 'entry only';
// cancelled shift today (Thomas 1228) ; forgotten clock-out since yesterday (Thomas 1229)
$c = $mk(1228, $today, "$today 09:00:00", "$today 17:00:00", 'S13 cancelled'); Shift::whereKey($c)->update(['status' => 'cancelled', 'cancelled_at' => now(), 'cancelled_reason' => 'Audit']);
$r['S13 cancelled shift (Thomas 1228)'] = $c;
$r['S14 forgotten clock-out (Thomas 1229)'] = $mk(1229, $yday, "$yday 09:00:00", "$yday 17:00:00", 'S14 open');
TimeEntry::create(['company_id' => 1, 'employee_id' => 1229, 'date' => $yday, 'clock_in' => Carbon::parse("$yday 09:02", $tz)->utc(), 'status' => 'working', 'source' => 'manual']);
foreach ($r as $k => $v) { echo str_pad($k, 40)." shift $v\n"; }
echo "now Paris ".$now->format('H:i')."\n";
