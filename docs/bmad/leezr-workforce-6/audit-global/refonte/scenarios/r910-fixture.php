<?php
// ADR-910 refonte R0-R3 — critical recipe fixture, MARKED clone only (php artisan e2e:php refuses any other base).
// Company 1 (FICTITIOUS people), October 2026 (a finished period), WEEKLY timesheets and a MONTHLY pre-payroll :
//   Yanis late 14/10 (not qualified) · Fatou early departure 15/10 (not qualified) · Hugo sick 16/10 (document
//   expected) replaced by Sophie · Léa 15 min absence 20/10 · Marc night 21/10 22:00–06:00 absent 23:00–02:00 ·
//   Karim 3 h beyond the threshold 22/10 · Julie : week of 19/10 approved but NOT locked, no sheet for the week of 26/10.
// Team of manager@ (Manon) : Yanis, Fatou, Hugo, Léa. Every write goes through the product's use cases.
use App\Core\Workforce\CompensationPlan;
use App\Core\Workforce\Employee;
use App\Core\Workforce\EmploymentContract;
use App\Core\Workforce\LeaveType;
use App\Core\Workforce\TimeEntry;
use App\Core\Workforce\TimesheetPeriod;
use App\Modules\Workforce\UseCases\ApproveTimesheetUseCase;
use App\Modules\Workforce\UseCases\CreateShiftUseCase;
use App\Modules\Workforce\UseCases\GenerateTimesheetUseCase;
use App\Modules\Workforce\UseCases\LockTimesheetUseCase;
use App\Modules\Workforce\UseCases\PublishShiftsUseCase;
use App\Modules\Workforce\UseCases\SubmitTimesheetUseCase;
use Illuminate\Support\Facades\DB;

$db = DB::connection()->getDatabaseName();
if (! str_starts_with($db, 'leezr_audit_') || DB::table('_recipe_clone_identity')->value('database_name') !== $db) {
    throw new RuntimeException("refused: $db");
}
$co = 1;
$owner = \App\Core\Models\User::where('email', 'owner@leezr.test')->firstOrFail();
$manon = Employee::withoutGlobalScopes()->where('company_id', $co)->whereHas('user', fn ($q) => $q->where('email', 'manager@leezr.test'))->firstOrFail();
$P = ['yanis' => 1339, 'fatou' => 1340, 'hugo' => 1341, 'lea' => 1342, 'marc' => 1343, 'sophie' => 1344, 'karim' => 1345, 'julie' => 1346];
foreach (['yanis', 'fatou', 'hugo', 'lea'] as $k) {
    Employee::withoutGlobalScopes()->where('id', $P[$k])->update(['manager_id' => $manon->id]);
}
foreach ($P as $id) { // a pay plan on the current contract (fictitious amount)
    $c = EmploymentContract::withoutGlobalScopes()->where('employee_id', $id)->where('is_current', true)->firstOrFail();
    CompensationPlan::withoutGlobalScopes()->firstOrCreate(['company_id' => $co, 'contract_id' => $c->id], ['compensation_type' => 'monthly', 'base_salary_cents' => 240000,
        'currency' => 'EUR', 'pay_frequency' => 'monthly', 'overtime_rate_bps' => 2500, 'effective_from' => '2026-01-01']);
}
$mk = fn ($e, $d, $s, $en, $ed = null) => app(CreateShiftUseCase::class)->execute(companyId: $co, employeeId: $e, date: $d, startAt: "$d $s:00", endAt: ($ed ?? $d)." $en:00", timezone: 'Europe/Paris', skipOverstaffing: true);
$punch = fn ($e, $d, $in, $out) => TimeEntry::create(['company_id' => $co, 'employee_id' => $e, 'date' => $d, 'clock_in' => \Carbon\Carbon::parse($in, 'Europe/Paris')->utc(),
    'clock_out' => \Carbon\Carbon::parse($out, 'Europe/Paris')->utc(), 'status' => TimeEntry::STATUS_COMPLETED, 'source' => 'web',
    'total_worked_minutes' => (int) \Carbon\Carbon::parse($in)->diffInMinutes(\Carbon\Carbon::parse($out)), 'total_break_minutes' => 0]);
$ids = [];
// the week of 26 Oct already exists in the base (sheets submitted / approved / locked / rejected) : kept as it is
for ($d = \Carbon\CarbonImmutable::parse('2026-09-28'); $d->toDateString() <= '2026-10-23'; $d = $d->addDay()) {
    if ($d->isWeekend()) {
        continue;
    }
    $day = $d->toDateString();
    foreach ($P as $k => $id) {
        if ($k === 'marc' && $day === '2026-10-21') {
            $ids[] = $mk($id, $day, '22:00', '06:00', '2026-10-22')->id;
            $punch($id, $day, "$day 22:00", "$day 23:00");
            $punch($id, '2026-10-22', '2026-10-22 02:00', '2026-10-22 06:00');

            continue;
        }
        if (($k === 'marc' && $day === '2026-10-22') || ($k === 'sophie' && $day === '2026-10-16')) {
            continue; // rest after the night ; Sophie free that day : she replaces Hugo
        }
        $ids[] = $mk($id, $day, '08:00', '16:00')->id;
        if ($k === 'hugo' && $day === '2026-10-16') {
            continue; // sick : no punch
        }
        [$in, $out] = match (true) {
            $k === 'yanis' && $day === '2026-10-14' => ['09:00', '16:00'],
            $k === 'fatou' && $day === '2026-10-15' => ['08:00', '14:00'],
            $k === 'karim' && $day === '2026-10-22' => ['07:00', '18:00'],
            default => ['08:00', '16:00'],
        };
        if ($k === 'lea' && $day === '2026-10-20') {
            $punch($id, $day, "$day 08:00", "$day 10:00");
            $punch($id, $day, "$day 10:15", "$day 16:00");

            continue;
        }
        $punch($id, $day, "$day $in", "$day $out");
    }
}
app(PublishShiftsUseCase::class)->execute($co, $ids, null, $owner->id, true);

// absences through the day engine (the manager / owner declares, the type's policy applies)
$sick = LeaveType::withoutGlobalScopes()->firstOrCreate(['company_id' => $co, 'code' => 'R910MAL'], ['name' => 'Arrêt maladie (recette)', 'accrual_mode' => 'none', 'enabled' => true,
    'category' => 'sickness', 'justification_policy' => 'required', 'justification_delay_hours' => 48, 'extendable' => true, 'counting_unit' => 'days']);
$aut = LeaveType::withoutGlobalScopes()->firstOrCreate(['company_id' => $co, 'code' => 'R910AUT'], ['name' => 'Absence autorisée (recette)', 'accrual_mode' => 'none', 'enabled' => true,
    'category' => 'authorized', 'justification_policy' => 'none', 'counting_unit' => 'minutes', 'durations' => ['partial', 'full', 'multi']]);
$svc = app(\App\Modules\Workforce\WorkDay\WorkDayService::class);
$emp = fn ($id) => Employee::withoutGlobalScopes()->findOrFail($id);
$hugoSick = $svc->declareAbsence($owner, $emp($P['hugo']), '2026-10-16', $sick->id, null, null, 'Prévenu par téléphone');
$svc->declareAbsence($owner, $emp($P['lea']), '2026-10-20', $aut->id, '10:00', '10:15', 'Rendez-vous banque');
$svc->declareAbsence($owner, $emp($P['marc']), '2026-10-21', $aut->id, '23:00', '02:00', 'Urgence familiale');
$hugoShift = \App\Core\Workforce\Shift::withoutGlobalScopes()->where('employee_id', $P['hugo'])->whereDate('date', '2026-10-16')->firstOrFail();
$replacement = app(\App\Modules\Workforce\UseCases\CreateReplacementShiftUseCase::class)->execute(companyId: $co, originalShiftId: $hugoShift->id, replacementEmployeeId: $P['sophie'],
    startAt: '2026-10-16 08:00:00', endAt: '2026-10-16 16:00:00', reviewerId: $owner->id, acknowledgeUnverifiable: true, complianceReason: 'recette');
$punch($P['sophie'], '2026-10-16', '2026-10-16 08:00', '2026-10-16 16:00');
$out = ['hugo_sick_leave' => $hugoSick->id, 'replacement_shift' => $replacement->id, 'replacement_status' => $replacement->fresh()->status];

// weekly timesheets : generated, submitted ; approved and locked except where the product must refuse
$weeks = [['2026-09-28', '2026-10-04'], ['2026-10-05', '2026-10-11'], ['2026-10-12', '2026-10-18'], ['2026-10-19', '2026-10-25']];
foreach ($P as $k => $id) {
    foreach ($weeks as $i => [$f, $t]) {
        $ts = app(GenerateTimesheetUseCase::class)->execute($co, $id, $f, $t);
        app(SubmitTimesheetUseCase::class)->execute($ts, $owner->id);
        try {
            app(ApproveTimesheetUseCase::class)->execute($ts->fresh(), $owner->id);
            if (! ($k === 'julie' && $i === 3)) {
                app(LockTimesheetUseCase::class)->execute($ts->fresh(), $owner->id);
            }
            $out['sheets'][$k][] = $f.':'.$ts->fresh()->status;
        } catch (\Throwable $x) {
            $out['sheets'][$k][] = $f.':'.$ts->fresh()->status.' ('.class_basename($x).')';
        }
    }
}
$run = app(\App\Modules\Workforce\UseCases\CreatePayrollRunUseCase::class)->execute($co, '2026-10-01', '2026-10-31', $owner->id);
app(\App\Modules\Workforce\UseCases\ComputePayrollUseCase::class)->execute($run, $owner->id);
$out['payroll_run'] = $run->id;
$out['population'] = \App\Modules\Workforce\Payroll\PayrollPopulation::summary($run->fresh())['counts'];
echo json_encode($out, JSON_UNESCAPED_UNICODE).PHP_EOL;
