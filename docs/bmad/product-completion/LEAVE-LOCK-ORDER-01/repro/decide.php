<?php require __DIR__.'/boot.php';
// usage : php decide.php <employee_id> [sleep_s]  — HR's leave-rights decision ; sleeps once its contract lock is held
$e = App\Core\Workforce\Employee::withoutGlobalScopes()->findOrFail((int) $argv[1]);
if (($s = (int) ($argv[2] ?? 0)) > 0) { sleepOnce('DECIDE', ['workforce_employment_contracts', 'for update'], $s, 'holds employee + contract locks'); }
$p = App\Modules\Workforce\Leave\LeaveRightsTakeOver::pending($e);
try {
    $r = App\Core\Tenancy\CompanyContext::runFor((int) $e->company_id, fn () => App\Modules\Workforce\Leave\LeaveRightsTakeOver::decide($e, [$p['types'][0]['id'] => 500], 'recipe leave lock order', 1));
    out('DECIDE', 'OK '.json_encode($r));
} catch (Throwable $x) { out('DECIDE', 'FAILED '.get_class($x).': '.substr($x->getMessage(), 0, 160)); }
