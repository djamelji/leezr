<?php
// P0 présence — replay on a MARKED clone (php artisan e2e:php, RECIPE_CLOCK_FILE set to 2026-11-28 08:00 UTC) : Bob is
// planned 09:00–17:00 on 2026-11-27 and does not punch ; his sheet (27→28) is generated and submitted ; then his forgotten
// punch is regularised by a decision ; the approval of the sheet generated BEFORE must be refused as outdated ; the
// existing cycle (reject → reopen → regenerate → submit) then approves it with the real hours.
use App\Modules\Workforce\Presence\PresenceIncident;

$c = 1; $owner = \App\Core\Models\User::where('email', 'owner@leezr.test')->firstOrFail();
$out = [];
$s = app(\App\Modules\Workforce\UseCases\CreateShiftUseCase::class)->execute(companyId: $c, employeeId: 3, date: '2026-11-27', startAt: '2026-11-27 09:00:00', endAt: '2026-11-27 17:00:00', timezone: 'Europe/Paris', skipOverstaffing: true);
app(\App\Modules\Workforce\UseCases\PublishShiftsUseCase::class)->execute($c, [$s->id]);
app(\App\Modules\Workforce\Presence\PresenceIncidentDetector::class)->runCompany(\App\Core\Models\Company::find($c), null, false);
$sheet = app(\App\Modules\Workforce\UseCases\GenerateTimesheetUseCase::class)->execute($c, 3, '2026-11-27', '2026-11-28');
app(\App\Modules\Workforce\UseCases\SubmitTimesheetUseCase::class)->execute($sheet, $owner->id);
$i = PresenceIncident::withoutGlobalScopes()->where('company_id', $c)->where('employee_id', 3)->whereDate('local_date', '2026-11-27')->firstOrFail();
$out['incident'] = [$i->type, $i->status];
app(\App\Modules\Workforce\Presence\PresenceIncidentService::class)->decide($i, $owner, ['qualification' => 'forgotten_punch', 'reason' => 'Oubli confirmé par le chef de quai', 'clock_in' => '2026-11-27T09:00', 'clock_out' => '2026-11-27T17:00']);
$approve = function () use ($sheet, $owner) {
    try { app(\App\Modules\Workforce\UseCases\ApproveTimesheetUseCase::class)->execute($sheet->fresh(), $owner->id, 'ok'); return 'approved'; }
    catch (\DomainException $e) { return [get_class($e), $e->getMessage()]; }
};
$out['approve_before_regeneration'] = $approve();
app(\App\Modules\Workforce\UseCases\RejectTimesheetUseCase::class)->execute($sheet->fresh(), $owner->id, 'Régularisation du 27 à reprendre');
app(\App\Modules\Workforce\UseCases\ReopenTimesheetUseCase::class)->execute($sheet->fresh());
app(\App\Modules\Workforce\UseCases\GenerateTimesheetUseCase::class)->execute($c, 3, '2026-11-27', '2026-11-28');
app(\App\Modules\Workforce\UseCases\SubmitTimesheetUseCase::class)->execute($sheet->fresh(), $owner->id);
$out['approve_after_regeneration'] = $approve();
$out['line_27'] = \App\Core\Workforce\TimesheetLine::withoutGlobalScopes()->where('timesheet_period_id', $sheet->id)->whereDate('date', '2026-11-27')->first(['planned_minutes', 'worked_minutes'])?->toArray();
echo json_encode($out, JSON_UNESCAPED_UNICODE)."\n";
