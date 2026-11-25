<?php
// P1 — verification scenario on a MARKED clone only (php artisan e2e:php) : Thursday 2026-11-26, four people planned
// 09:00–17:00 Europe/Paris, published ; a coverage need of 4 on 09:00–17:00 ; detection active from that day.
// Morning punches (UTC) : Sophie 08:00Z (09:00), Recette B3 08:06Z (09:06). Alice (admin@, an employee with an
// account) and Bob (bob@) have not arrived.
use App\Core\Workforce\TimeEntry;
use App\Modules\Workforce\UseCases\CreateShiftUseCase;
use App\Modules\Workforce\UseCases\PublishShiftsUseCase;

$c = 1;
$day = '2026-11-26';
$people = ['alice' => 2, 'sophie' => 1344, 'recette' => 1233, 'bob' => 3];
$out = [];
foreach ($people as $k => $emp) {
    $s = \App\Core\Workforce\Shift::withoutGlobalScopes()->where('company_id', $c)->where('employee_id', $emp)->whereDate('date', $day)->where('status', '!=', 'cancelled')->first()
        ?? app(CreateShiftUseCase::class)->execute(companyId: $c, employeeId: $emp, date: $day, startAt: "$day 09:00:00", endAt: "$day 17:00:00", timezone: 'Europe/Paris', skipOverstaffing: true);
    if ($s->status !== 'published') app(PublishShiftsUseCase::class)->execute($c, [$s->id]);
    $out[$k] = $s->id;
}
\App\Core\Workforce\CoverageRequirement::firstOrCreate(['company_id' => $c, 'date' => $day, 'start_time' => '09:00', 'end_time' => '17:00', 'label' => 'Quai P1'], ['headcount' => 4, 'enabled' => true]);
\Illuminate\Support\Facades\DB::table('workforce_presence_detection_states')->insertOrIgnore(['company_id' => $c, 'since' => $day, 'created_at' => now(), 'updated_at' => now()]);
foreach ([['sophie', '08:00:00'], ['recette', '08:06:00']] as [$k, $in]) {
    TimeEntry::withoutGlobalScopes()->firstOrCreate(['company_id' => $c, 'employee_id' => $people[$k], 'date' => $day],
        ['clock_in' => "$day $in", 'status' => TimeEntry::STATUS_WORKING, 'source' => 'mobile']);
}
echo json_encode(['shifts' => $out])."\n";
