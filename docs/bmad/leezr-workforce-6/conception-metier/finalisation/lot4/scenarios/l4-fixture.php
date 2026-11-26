<?php
// Finalisation Lot 4 — RECIPE FIXTURE (marked clone only). FICTITIOUS :
//  - Lucie (1220, forfait jours 218 j) : the reference period of her package agreement starts on 1 June (contract data
//    entered by HR, never a legal value) ;
//  - Testor (16) : an hours package of 20 h per month (contract), three days of 8 h punched in November.
use App\Core\Workforce\Employee;
use App\Core\Workforce\EmploymentContract;
use App\Core\Workforce\TimeEntry;
use App\Modules\Workforce\UseCases\ActivateContractUseCase;
use App\Modules\Workforce\UseCases\CreateContractUseCase;

$co = 1;
$lucie = Employee::withoutGlobalScopes()->where('company_id', $co)->findOrFail(1220);
EmploymentContract::withoutGlobalScopes()->where('id', $lucie->currentContract->id)->update(['forfait_reference_start' => '06-01']);
$t = Employee::withoutGlobalScopes()->where('company_id', $co)->findOrFail(16);
if (! $t->currentContract) {
    $c = app(CreateContractUseCase::class)->execute(employee: $t, contractType: 'cdi', workModelKey: 'forfait_heures', startDate: '2026-01-01', weeklyHours: 38.0,
        baseSalaryCents: 260000, terms: ['forfait_hours_volume' => 20, 'forfait_hours_period' => 'month']);
    app(ActivateContractUseCase::class)->execute($c);
}
foreach (['2026-11-16', '2026-11-17', '2026-11-18'] as $d) {
    TimeEntry::withoutGlobalScopes()->firstOrCreate(['company_id' => $co, 'employee_id' => 16, 'date' => $d],
        ['clock_in' => "$d 07:00:00", 'clock_out' => "$d 15:00:00", 'status' => TimeEntry::STATUS_COMPLETED, 'source' => 'web', 'total_worked_minutes' => 480, 'total_break_minutes' => 0]);
}
echo json_encode(['lucie_ref' => EmploymentContract::withoutGlobalScopes()->find($lucie->currentContract->id)->forfait_reference_start, 'testor' => $t->fresh()->currentContract->only(['work_model_key', 'forfait_hours_volume', 'forfait_hours_period'])]), "\n";
