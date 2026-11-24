<?php
// P0 présence — central scenario on a MARKED clone only (run through `php artisan e2e:php`) : Bob (employee 3,
// bob@leezr.test) is planned 09:00–17:00 Europe/Paris on 2026-11-25 ; his direct manager is Alice (employee 2,
// owner@leezr.test, a manager who can decide — Alice/dispatcher has no Workforce right) ; a second planned person (Thomas 1225) to show coverage. Detection activated from 2026-11-25.
use App\Modules\Workforce\UseCases\CreateShiftUseCase;
use App\Modules\Workforce\UseCases\PublishShiftsUseCase;

$c = 1;
$day = '2026-11-25';
\App\Core\Workforce\Employee::withoutGlobalScopes()->where('company_id', $c)->where('id', 3)->update(['manager_id' => 1]); // Djamel (owner) : a manager who can decide
$out = [];
foreach ([3, 1225] as $emp) {
    $exists = \App\Core\Workforce\Shift::withoutGlobalScopes()->where('company_id', $c)->where('employee_id', $emp)->whereDate('date', $day)->where('status', '!=', 'cancelled')->first();
    if ($exists) {
        $out[$emp] = $exists->id;
        continue;
    }
    $s = app(CreateShiftUseCase::class)->execute(companyId: $c, employeeId: $emp, date: $day, startAt: "$day 09:00:00", endAt: "$day 17:00:00", timezone: 'Europe/Paris', skipOverstaffing: true);
    app(PublishShiftsUseCase::class)->execute($c, [$s->id]);
    $out[$emp] = $s->id;
}
\App\Core\Workforce\CoverageRequirement::firstOrCreate(['company_id' => $c, 'date' => $day, 'start_time' => '09:00', 'end_time' => '17:00', 'label' => 'Quai P0'], ['headcount' => 2, 'enabled' => true]);
\Illuminate\Support\Facades\DB::table('workforce_presence_detection_states')->insertOrIgnore(['company_id' => $c, 'since' => $day, 'created_at' => now(), 'updated_at' => now()]);
$bob = \App\Core\Workforce\Employee::withoutGlobalScopes()->find(3);
echo json_encode(['shifts' => $out, 'bob_policy' => \App\Modules\Workforce\Presence\PresenceRules::for($bob, $day)])."\n";
