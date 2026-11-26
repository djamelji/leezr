<?php
// C2.3 — RECIPE FIXTURE (marked clone leezr_audit_c23 only, C2.3 migration applied on the clone). FICTITIOUS data ;
// nothing legal is created (the Market data are the seeded ones, « to review »). Week of Monday 23 November 2026.
//  - policies « Pointage » (A, default) and « Déclaration » (B, manager validation, 14 days to correct) ;
//  - « days package → Déclaration » : configured on 16 November (written as set up then : a policy is never retroactive) ;
//  - Sal Arie (salarie@) gets an hourly contract and the individual exception « declares his weekly hours » ;
//  - manager@ is the manager of the team (livreur, exploitation, Sal Arie, temps partiel) ;
//  - published shifts Mon → Fri, punches for the livreur and the HR manager, two approved leaves ;
//  - Lucie (exploitation, forfait jours) gets the recipe password (clone account, read from a file, never printed).
use App\Core\Workforce\Employee;
use App\Core\Workforce\LeaveRequest;
use App\Core\Workforce\LeaveType;
use App\Core\Workforce\Shift;
use App\Core\Workforce\TimeEntry;
use App\Core\Workforce\TimePolicy;
use App\Core\Workforce\TimePolicyAssignment;
use Illuminate\Support\Facades\DB;

$co = 1;
$owner = (int) DB::table('users')->where('email', 'owner@leezr.test')->value('id');
$clock = TimePolicy::withoutGlobalScopes()->firstOrCreate(['company_id' => $co, 'name' => 'Pointage'],
    ['mode' => 'A', 'channels' => ['web', 'mobile'], 'geolocation' => 'off', 'validation' => 'manager', 'is_default' => true, 'half_day_allowed' => true]);
$declare = TimePolicy::withoutGlobalScopes()->firstOrCreate(['company_id' => $co, 'name' => 'Déclaration'],
    ['mode' => 'B', 'channels' => ['web', 'mobile'], 'geolocation' => 'off', 'validation' => 'manager', 'is_default' => false, 'half_day_allowed' => true, 'correction_delay_days' => 14]);
TimePolicyAssignment::withoutGlobalScopes()->firstOrCreate(['company_id' => $co, 'scope' => 'work_model', 'scope_key' => 'forfait_jours'],
    ['policy_id' => $declare->id, 'effective_from' => '2026-11-16', 'reason' => 'Forfait jours : suivi en jours', 'created_by' => $owner]);

// Sal Arie : an hourly contract, and the individual exception « declares his hours » (set up on 16 November)
$sal = Employee::withoutGlobalScopes()->where('company_id', $co)->findOrFail(1237);
if (! $sal->currentContract) {
    $c = app(\App\Modules\Workforce\UseCases\CreateContractUseCase::class)->execute(employee: $sal, contractType: 'cdi', workModelKey: 'horaire', startDate: '2026-01-01', weeklyHours: 35.0);
    app(\App\Modules\Workforce\UseCases\ActivateContractUseCase::class)->execute($c);
}
\App\Core\Workforce\CompensationPlan::withoutGlobalScopes()->firstOrCreate(['company_id' => $co, 'contract_id' => $sal->fresh()->currentContract->id],
    ['compensation_type' => 'monthly', 'base_salary_cents' => 230000, 'currency' => 'EUR', 'pay_frequency' => 'monthly', 'overtime_rate_bps' => 2500, 'effective_from' => '2026-01-01']);
TimePolicyAssignment::withoutGlobalScopes()->firstOrCreate(['company_id' => $co, 'scope' => 'employee', 'scope_id' => $sal->id],
    ['policy_id' => $declare->id, 'effective_from' => '2026-11-16', 'reason' => 'Télétravail : déclaration hebdomadaire des heures', 'created_by' => $owner]);

// the team of manager@
$mgrUser = (int) DB::table('users')->where('email', 'manager@leezr.test')->value('id');
$mgr = Employee::withoutGlobalScopes()->firstOrCreate(['company_id' => $co, 'user_id' => $mgrUser],
    ['first_name' => 'Manon', 'last_name' => 'Équipe', 'email' => 'manager@leezr.test', 'status' => 'active', 'hire_date' => '2025-01-01']);
Employee::withoutGlobalScopes()->where('company_id', $co)->whereIn('id', [1218, 1220, 1237, 16])->update(['manager_id' => $mgr->id]);

// published shifts Mon 23 → Fri 27, punches (livreur, RH), leaves
$days = ['2026-11-23', '2026-11-24', '2026-11-25', '2026-11-26', '2026-11-27'];
foreach ([1218 => ['08:00', '16:00'], 1219 => ['09:00', '17:30'], 1220 => ['08:30', '17:00'], 1237 => ['08:30', '17:00'], 16 => ['09:00', '13:00']] as $emp => [$from, $to]) {
    foreach ($days as $d) {
        Shift::withoutGlobalScopes()->firstOrCreate(['company_id' => $co, 'employee_id' => $emp, 'date' => $d, 'start_at' => "$d $from:00"],
            ['end_at' => "$d $to:00", 'timezone' => 'Europe/Paris', 'status' => Shift::STATUS_PUBLISHED, 'published_at' => now(), 'notes' => 'C2.3 recette (FICTIF)']);
    }
}
foreach ([1218 => ['07:00', '15:00'], 1219 => ['08:00', '16:30']] as $emp => [$in, $out]) { // UTC instants (Paris = UTC+1)
    foreach (['2026-11-23', '2026-11-24'] as $d) {
        TimeEntry::withoutGlobalScopes()->firstOrCreate(['company_id' => $co, 'employee_id' => $emp, 'date' => $d],
            ['clock_in' => "$d $in:00", 'clock_out' => "$d $out:00", 'status' => TimeEntry::STATUS_COMPLETED, 'source' => 'web', 'total_worked_minutes' => 480, 'total_break_minutes' => 0]);
    }
}
$type = LeaveType::withoutGlobalScopes()->where('company_id', $co)->orderBy('id')->firstOrFail();
foreach ([[1218, '2026-11-25'], [1237, '2026-11-24'], [1220, '2026-11-27']] as [$emp, $d]) {
    LeaveRequest::withoutGlobalScopes()->firstOrCreate(['company_id' => $co, 'employee_id' => $emp, 'date_from' => $d, 'date_to' => $d],
        ['leave_type_id' => $type->id, 'days_count_hundredths' => 100, 'status' => LeaveRequest::STATUS_APPROVED, 'reason' => 'C2.3 recette (FICTIF)']);
}

// Lucie : the recipe password on this clone account (read from a file, never printed)
$pw = getenv('C23_PWFILE');
if ($pw && is_file($pw)) {
    DB::table('users')->where('email', 'lucie.290594@leezr-test.invalid')->update(['password' => \Illuminate\Support\Facades\Hash::make(trim(file_get_contents($pw))), 'password_set_at' => now()]);
}
echo json_encode(['clock' => $clock->id, 'declare' => $declare->id, 'manager_employee' => $mgr->id]), "\n";
