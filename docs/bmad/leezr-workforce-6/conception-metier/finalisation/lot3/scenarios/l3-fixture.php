<?php
// Finalisation Lot 3 — RECIPE FIXTURE (marked clone only). FICTITIOUS, on TODAY (the detection runs on the real clock) :
//  - Bob (3, pointage) : published shift today 08:00–16:00 (Paris), no punch ; in manager@'s team ;
//  - Collab Interne (1218, pointage) : published shift today 13:00–17:00 (he will be absent : replaced) ;
//  - Lucie (1220, forfait jours) and Sal (1237, déclaration d'heures) : shifts today, no punch — they must get NO incident ;
//  - Nadia replacement candidate : Thomas (1219, pointage) has no shift this afternoon.
use App\Core\Workforce\Employee;
use App\Core\Workforce\Shift;

$co = 1;
$today = now('Europe/Paris')->toDateString();
$mgr = Employee::withoutGlobalScopes()->where('company_id', $co)->where('email', 'manager@leezr.test')->value('id');
Employee::withoutGlobalScopes()->where('company_id', $co)->whereIn('id', [3, 1218])->update(['manager_id' => $mgr]);
$mk = function (int $emp, string $from, string $to) use ($co, $today) {
    $utc = fn ($t) => "$today $t:00"; // start_at / end_at hold the WALL time in the shift's timezone (ShiftTime::instant)
    Shift::withoutGlobalScopes()->where('company_id', $co)->where('employee_id', $emp)->whereDate('date', $today)->delete();

    return Shift::withoutGlobalScopes()->create(['company_id' => $co, 'employee_id' => $emp, 'date' => $today, 'start_at' => $utc($from), 'end_at' => $utc($to),
        'timezone' => 'Europe/Paris', 'status' => Shift::STATUS_PUBLISHED, 'published_at' => now(), 'notes' => 'Lot 3 recette (FICTIF)'])->id;
};
$out = ['bob' => $mk(3, '08:00', '16:00'), 'collab' => $mk(1218, '13:00', '17:00'), 'lucie' => $mk(1220, '08:30', '17:00'), 'sal' => $mk(1237, '08:30', '17:00'), 'manager_employee' => $mgr, 'today' => $today];
\App\Core\Workforce\TimeEntry::withoutGlobalScopes()->where('company_id', $co)->whereIn('employee_id', [3, 1218, 1219])->whereDate('date', $today)->delete();
// a punch left open on an earlier day in the copied data (Bob) is closed, so he can punch in today
\App\Core\Workforce\TimeEntry::withoutGlobalScopes()->where('company_id', $co)->whereIn('employee_id', [3, 1218, 1219])->whereNull('clock_out')
    ->each(fn ($e) => $e->forceFill(['clock_out' => $e->clock_in->copy()->addHours(8), 'status' => \App\Core\Workforce\TimeEntry::STATUS_COMPLETED, 'total_worked_minutes' => 480])->save());
echo json_encode($out), "\n";
