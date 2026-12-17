<?php require __DIR__.'/boot.php';
// usage : php prep.php <employee_id> [future_departure_date]  — a backdated contract recorded today (leave rights to take over)
use App\Core\Workforce\{Employee, EmploymentContract};
$id = (int) ($argv[1] ?? 0);
$e = Employee::withoutGlobalScopes()->findOrFail($id);
$c = EmploymentContract::withoutGlobalScopes()->where('company_id', $e->company_id)->where('employee_id', $id)->where('is_current', true)->where('status', 'active')->firstOrFail();
DB::table('workforce_employment_contracts')->where('id', $c->id)->update(['created_at' => now(), 'start_date' => '2026-09-01']);
if (! empty($argv[2])) { // a departure already scheduled (for the correction scenario)
    app(App\Modules\Workforce\Departures\DepartureService::class)->schedule($e->fresh(), ['termination_date' => $argv[2], 'reason' => 'recipe : scheduled', 'end_kind' => 'other'], App\Core\Models\User::find(1));
}
$p = App\Modules\Workforce\Leave\LeaveRightsTakeOver::pending($e->fresh());
echo json_encode(['employee' => $id, 'contract' => $c->id, 'pending' => $p ? [$p['from'], $p['to']] : null, 'departure' => $e->fresh()->metadata['departure']['status'] ?? null]), "\n";
