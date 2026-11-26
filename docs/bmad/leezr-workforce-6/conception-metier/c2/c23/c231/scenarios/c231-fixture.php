<?php
// C2.3.1 — RECIPE FIXTURE (marked clone leezr_audit_c231 only, run through `php artisan e2e:php`). FICTITIOUS data.
// Prerequisite : c23-fixture.php (policies, team, shifts, punches, leaves). Adds :
//  - the recipe contracts : livreur 1218 hourly 35 h, RH 1219 hourly 35 h « Cadre », Lucie 1220 forfait jours 218 days,
//    Sal 1237 hourly (c23-fixture) ; monthly compensations ;
//  - D : a day « confirmed » in the former mode (no hours) for Sal on Monday 23, as written before C2.3 ;
//  - C : the livreur's Monday punch extended to 10 h 30 (hours beyond the inherited daily threshold).
// The Market data (`time.days_counting`) are removed / restored by c231-days-counting.php, never here.
use App\Core\Workforce\DayDeclaration;
use App\Core\Workforce\Employee;
use App\Core\Workforce\TimeEntry;
use App\Modules\Workforce\UseCases\ActivateContractUseCase;
use App\Modules\Workforce\UseCases\CreateContractUseCase;

$co = 1;
$mk = function (int $id, string $model, ?float $weekly, array $terms) use ($co) {
    $e = Employee::withoutGlobalScopes()->where('company_id', $co)->findOrFail($id);
    if (! $e->currentContract) {
        $c = app(CreateContractUseCase::class)->execute(employee: $e, contractType: 'cdi', workModelKey: $model, startDate: '2026-01-01', weeklyHours: $weekly, baseSalaryCents: 300000, terms: $terms);
        app(ActivateContractUseCase::class)->execute($c);
    }

    return $e->fresh()->currentContract->only(['id', 'work_model_key', 'forfait_days', 'weekly_hours']);
};
$out = [
    'livreur' => $mk(1218, 'horaire', 35.0, []),
    'rh' => $mk(1219, 'horaire', 35.0, ['professional_category' => 'Cadre']),
    'lucie' => $mk(1220, 'forfait_jours', null, ['forfait_days' => 218, 'time_basis' => 'full_time']),
];
DayDeclaration::withoutGlobalScopes()->firstOrCreate(['company_id' => $co, 'employee_id' => 1237, 'date' => '2026-11-23'],
    ['kind' => 'worked', 'status' => 'approved', 'note' => 'C2.3.1 recette (FICTIF) : journée confirmée, ancien mode']);
TimeEntry::withoutGlobalScopes()->where('company_id', $co)->where('employee_id', 1218)->whereDate('date', '2026-11-23')
    ->update(['clock_in' => '2026-11-23 05:00:00', 'clock_out' => '2026-11-23 15:30:00', 'total_worked_minutes' => 630]);
echo json_encode($out), "\n";
