<?php require __DIR__.'/boot.php';
// usage : php departure.php <schedule|correct> <employee_id> <past_date> [sleep_s]
// a departure whose date has passed is applied at once (contracts closed) ; sleeps once it holds the live sequence
[$mode, $id, $date] = [$argv[1], (int) $argv[2], $argv[3]];
if (($s = (int) ($argv[4] ?? 0)) > 0) { sleepOnce('DEPART', ['company_event_sequences', 'update'], $s, 'holds employee + exit scope + sequence'); }
$e = App\Core\Workforce\Employee::withoutGlobalScopes()->findOrFail($id);
Auth::setUser(App\Core\Models\User::find(1));
try {
    $svc = app(App\Modules\Workforce\Departures\DepartureService::class);
    $d = ['termination_date' => $date, 'reason' => "recipe : $mode", 'end_kind' => 'other'];
    $r = App\Core\Tenancy\CompanyContext::runFor((int) $e->company_id, fn () => $mode === 'schedule' ? $svc->schedule($e, $d, App\Core\Models\User::find(1)) : $svc->correct($e, $d, App\Core\Models\User::find(1)));
    out('DEPART', "$mode OK status=".$r->status);
} catch (Throwable $x) { out('DEPART', "$mode FAILED ".get_class($x).': '.substr($x->getMessage(), 0, 160)); }
