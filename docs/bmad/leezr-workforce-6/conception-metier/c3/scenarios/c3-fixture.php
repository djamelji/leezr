<?php
// C3 — RECIPE FIXTURE (marked clone only) : company 1 « Leezr Logistics », situations of the eight reference cases.
// Shifts through the planning use cases, punches as recorded facts, one approved sick leave (case 5), one approved
// timesheet (case 8). The ACTIONS (qualify, declare, replace, resolve, regularise) are done in the browser.
use App\Core\Workforce\Employee;
use App\Core\Workforce\TimeEntry;
use App\Modules\Workforce\UseCases\ActivateContractUseCase;
use App\Modules\Workforce\UseCases\CreateContractUseCase;
use App\Modules\Workforce\UseCases\CreateShiftUseCase;
use App\Modules\Workforce\UseCases\PublishShiftsUseCase;

$co = 1;
\App\Core\Tenancy\CompanyContext::runFor($co, function () use ($co) {
$utc = fn (string $paris) => \Carbon\CarbonImmutable::parse($paris, 'Europe/Paris')->utc();
$emp = function (string $first, string $last) use ($co) {
    $e = Employee::withoutGlobalScopes()->firstOrCreate(['company_id' => $co, 'first_name' => $first, 'last_name' => $last],
        ['status' => 'active', 'hire_date' => '2026-01-05', 'email' => strtolower(\Illuminate\Support\Str::ascii($first)).'.c3@leezr.invalid']);
    if (! \App\Core\Workforce\EmploymentContract::withoutGlobalScopes()->where('employee_id', $e->id)->exists()) {
        app(ActivateContractUseCase::class)->execute(app(CreateContractUseCase::class)->execute(employee: $e, contractType: 'cdi', workModelKey: 'horaire', startDate: '2026-01-05', weeklyHours: 35.0));
    }

    return $e;
};
$shift = function (Employee $e, string $date, string $from, string $to, ?string $endDate = null) use ($co) {
    $s = app(CreateShiftUseCase::class)->execute(companyId: $co, employeeId: $e->id, date: $date, startAt: "$date $from:00", endAt: ($endDate ?? $date)." $to:00", timezone: 'Europe/Paris', skipOverstaffing: true);
    app(PublishShiftsUseCase::class)->execute($co, [$s->id]);

    return $s->fresh();
};
$punch = fn (Employee $e, string $date, string $in, string $out) => TimeEntry::withoutGlobalScopes()->create(['company_id' => $co, 'employee_id' => $e->id, 'date' => $date,
    'clock_in' => $utc($in), 'clock_out' => $utc($out), 'status' => TimeEntry::STATUS_COMPLETED, 'source' => 'web', 'total_worked_minutes' => (int) $utc($in)->diffInMinutes($utc($out))]);

$out = [];
$d = '2026-11-24';
// 1 early departure
$lea = $emp('Léa', 'Départ'); $shift($lea, $d, '09:00', '17:00'); $punch($lea, $d, "$d 09:00", "$d 12:00"); $out['lea'] = $lea->id;
// 4 late arrival
$tom = $emp('Tom', 'Retard'); $shift($tom, $d, '09:00', '17:00'); $punch($tom, $d, "$d 09:40", "$d 17:00"); $out['tom'] = $tom->id;
// 5 work during an approved absence
$ines = $emp('Inès', 'Conflit'); $shift($ines, $d, '09:00', '17:00');
$sick = \App\Core\Workforce\LeaveType::withoutCompanyScope()->where('company_id', $co)->where('code', 'sick_leave')->firstOrFail();
$l = app(\App\Modules\Workforce\UseCases\RequestLeaveUseCase::class)->execute(employee: $ines, leaveTypeId: $sick->id, dateFrom: $d, dateTo: $d, daysCountHundredths: 100, reason: 'Arrêt maladie (recette C3)');
app(\App\Modules\Workforce\UseCases\ApproveLeaveRequestUseCase::class)->execute(request: $l->fresh(), reviewerId: null, reviewNote: 'recette C3');
$punch($ines, $d, "$d 09:00", "$d 12:00"); $out['ines'] = $ines->id;
// 6 several periods, a break
$max = $emp('Max', 'Périodes'); $shift($max, $d, '08:00', '12:00'); $shift($max, $d, '14:00', '18:00');
$a = $punch($max, $d, "$d 08:00", "$d 12:00");
\App\Core\Workforce\TimeEntryBreak::withoutGlobalScopes()->create(['company_id' => $co, 'time_entry_id' => $a->id, 'start_at' => $utc("$d 10:00"), 'end_at' => $utc("$d 10:15"), 'type' => 'break', 'duration_minutes' => 15]);
$punch($max, $d, "$d 14:30", "$d 16:00"); $out['max'] = $max->id;
// 7 night across midnight on the DST night
$nuit = $emp('Noé', 'Nuit'); $shift($nuit, '2026-10-24', '22:00', '06:00', '2026-10-25'); $punch($nuit, '2026-10-24', '2026-10-24 22:00', '2026-10-25 06:00'); $out['nuit'] = $nuit->id;
// 8 validated day
$val = $emp('Val', 'Validée'); $shift($val, '2026-11-23', '09:00', '17:00'); $punch($val, '2026-11-23', '2026-11-23 09:00', '2026-11-23 17:00');
$ts = app(\App\Modules\Workforce\UseCases\GenerateTimesheetUseCase::class)->execute($co, $val->id, '2026-11-23', '2026-11-24'); // (period end one day later : sqlite/mysql date bound)
app(\App\Modules\Workforce\UseCases\SubmitTimesheetUseCase::class)->execute($ts, (int) \App\Core\Models\User::where("email", "owner@leezr.test")->value("id"));
$owner = \App\Core\Models\User::where('email', 'owner@leezr.test')->value('id');
app(\App\Modules\Workforce\UseCases\ApproveTimesheetUseCase::class)->execute($ts->fresh(), $owner, 'recette C3');
$out['val'] = $val->id; $out['timesheet'] = $ts->fresh()->status;
// 2 + 3 absence announced before tomorrow's shift, then a replacement
$bruno = $emp('Bruno', 'Absent'); $out['bruno_shift'] = $shift($bruno, '2026-11-26', '09:00', '17:00')->id; $out['bruno'] = $bruno->id;
$nadia = $emp('Nadia', 'Remplaçante'); $out['nadia'] = $nadia->id;
// the employee account « bob@ » (account + active contract ; « salarie@ » has no contract in the data, the planning
// rightly refuses to assign him) : an early departure on his own day
$bob = Employee::withoutGlobalScopes()->where('company_id', $co)->whereHas('user', fn ($q) => $q->where('email', 'bob@leezr.test'))->firstOrFail();
$shift($bob, $d, '09:00', '17:00'); $punch($bob, $d, "$d 09:00", "$d 12:00"); $out['bob'] = $bob->id;

echo json_encode($out)."\n";
});
