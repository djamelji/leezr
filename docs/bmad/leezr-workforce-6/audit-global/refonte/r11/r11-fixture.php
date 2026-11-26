<?php
// ADR-910 R1.1 — recipe fixture on a MARKED clone only (php artisan e2e:php). A small company created through THE
// Platform creation engine, whose October 2026 period CAN be completed legitimately : its pre-payroll shows the whole
// path in the browser (exclusion on evidence, hours not valued decided, consequences confirmed, export).
//  - Alpha : five locked WEEKLY sheets (the last one spans November), no overtime → calculated ;
//  - Beta  : five locked weekly sheets with hours beyond the inherited daily threshold → hours to decide ;
//  - Gamma : an approved UNPAID absence over the whole month → excludable on evidence (never by a note).
// The sheets are deterministic fixture rows (the generation path is proven on company 1). Password = recipe secret.
use App\Core\Workforce\CompensationPlan;
use App\Core\Workforce\Employee;
use App\Core\Workforce\LeaveRequest;
use App\Core\Workforce\LeaveType;
use App\Core\Workforce\TimesheetPeriod;
use App\Modules\Platform\Companies\Creation\CreatePlatformCompanyUseCase;
use App\Modules\Workforce\UseCases\ActivateContractUseCase;
use App\Modules\Workforce\UseCases\CreateContractUseCase;
use Illuminate\Support\Facades\DB;

$actor = \App\Platform\Models\PlatformUser::query()->where('email', 'admin@leezr.com')->firstOrFail();
$secret = trim(file_get_contents(getenv('R11_PW_FILE')));
$email = 'r11-owner@leezr.invalid';
$company = \App\Core\Models\Company::query()->where('name', 'Atelier Paie R11')->first();
if (! $company) {
    $company = app(CreatePlatformCompanyUseCase::class)->execute([
        'idempotency_key' => (string) \Illuminate\Support\Str::uuid(),
        'company' => ['name' => 'Atelier Paie R11', 'market_key' => 'FR', 'billing_same_as_company' => true, 'dynamic_fields' => ['siret' => '91011121300013']], // fictitious, Luhn-valid
        'jobdomain_key' => 'logistique',
        'module_keys' => ['workforce', 'workforce_planning', 'workforce_leave', 'workforce_payroll'],
        'subscription' => ['plan_key' => 'business', 'interval' => 'monthly', 'override' => ['type' => 'trial', 'reason' => 'Recette R1.1 sur clone marqué', 'trial_days' => 14]],
        'administrator' => ['first_name' => 'Owner', 'last_name' => 'R11', 'email' => $email],
    ], $actor)['company'];
}
\App\Core\Models\User::query()->where('email', $email)->update(['password' => \Illuminate\Support\Facades\Hash::make($secret), 'password_set_at' => now()]);
$owner = \App\Core\Models\User::query()->where('email', $email)->firstOrFail();
$active = \App\Core\Modules\CompanyModule::query()->where('company_id', $company->id)->where('is_enabled_for_company', true)->pluck('module_key')->all();

$people = [];
foreach (['Alpha' => [], 'Beta' => ['overtime' => 60], 'Gamma' => ['unpaid' => true]] as $name => $o) {
    $e = Employee::withoutGlobalScopes()->firstOrCreate(['company_id' => $company->id, 'first_name' => $name, 'last_name' => 'R11'],
        ['status' => 'active', 'hire_date' => '2025-01-06', 'employee_number' => 'R11-'.$name, 'email' => strtolower($name).'.r11@leezr.invalid']);
    if (! \App\Core\Workforce\EmploymentContract::withoutGlobalScopes()->where('employee_id', $e->id)->exists()) {
        $ct = app(CreateContractUseCase::class)->execute(employee: $e, contractType: 'cdi', workModelKey: 'horaire', startDate: '2025-01-06', weeklyHours: 35.0);
        app(ActivateContractUseCase::class)->execute($ct);
        CompensationPlan::withoutGlobalScopes()->create(['company_id' => $company->id, 'contract_id' => $ct->id, 'compensation_type' => 'monthly',
            'base_salary_cents' => 250000, 'currency' => 'EUR', 'pay_frequency' => 'monthly', 'overtime_rate_bps' => 2500, 'effective_from' => '2025-01-06']);
    }
    if (! empty($o['unpaid'])) {
        $type = LeaveType::withoutGlobalScopes()->firstOrCreate(['company_id' => $company->id, 'code' => 'unpaid'], ['name' => 'Congé sans solde', 'is_paid' => false, 'accrual_mode' => 'none', 'requires_approval' => true, 'enabled' => true]);
        LeaveRequest::withoutGlobalScopes()->firstOrCreate(['company_id' => $company->id, 'employee_id' => $e->id, 'leave_type_id' => $type->id, 'date_from' => '2026-09-14'],
            ['date_to' => '2026-11-27', 'status' => LeaveRequest::STATUS_APPROVED, 'days_count_hundredths' => 5500, 'reason' => 'Congé sabbatique (fixture R1.1)']);
    } elseif (! TimesheetPeriod::withoutGlobalScopes()->where('employee_id', $e->id)->exists()) {
        foreach ([['2026-09-28', '2026-10-04'], ['2026-10-05', '2026-10-11'], ['2026-10-12', '2026-10-18'], ['2026-10-19', '2026-10-25'], ['2026-10-26', '2026-11-01']] as [$f, $t]) {
            $ts = TimesheetPeriod::withoutGlobalScopes()->create(['company_id' => $company->id, 'employee_id' => $e->id, 'period_start' => $f, 'period_end' => $t,
                'status' => TimesheetPeriod::STATUS_LOCKED, 'total_worked_minutes' => 0, 'total_break_minutes' => 0, 'total_overtime_minutes' => 0, 'total_planned_minutes' => 0,
                'total_leave_days_hundredths' => 0, 'anomaly_count' => 0, 'counting' => 'hours', 'locked_at' => now(), 'locked_by' => $owner->id, 'approved_at' => now(), 'approved_by' => $owner->id]);
            $w = 0;
            $ot = 0;
            for ($d = \Carbon\CarbonImmutable::parse($f); $d->toDateString() <= $t; $d = $d->addDay()) {
                $m = $d->isWeekend() ? 0 : 420 + ($o['overtime'] ?? 0);
                $dot = $d->isWeekend() ? 0 : ($o['overtime'] ?? 0);
                $w += $m;
                $ot += $dot;
                DB::table('workforce_timesheet_lines')->insert(['company_id' => $company->id, 'timesheet_period_id' => $ts->id, 'employee_id' => $e->id, 'date' => $d->toDateString(),
                    'worked_minutes' => $m, 'planned_minutes' => $d->isWeekend() ? 0 : 420, 'daily_overtime_minutes' => $dot, 'tracking_mode' => 'clock',
                    'source_snapshot' => '{}', 'metadata' => json_encode(['overtime_basis' => ['daily_source' => 'inherited_threshold']]), 'created_at' => now(), 'updated_at' => now()]);
            }
            $ts->forceFill(['total_worked_minutes' => $w, 'total_overtime_minutes' => $ot])->saveQuietly();
        }
    }
    $people[$name] = $e->id;
}
echo json_encode(['company_id' => $company->id, 'modules' => $active, 'people' => $people], JSON_UNESCAPED_UNICODE), "\n";
