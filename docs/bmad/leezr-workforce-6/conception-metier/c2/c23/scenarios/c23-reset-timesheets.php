<?php
// C2.3 — RECIPE (marked clone leezr_audit_c23 only) : the November timesheets of the recipe personas are FICTITIOUS
// leftovers of earlier recipes (C2.1 locked a monthly period for the driver and the forfait) ; they are removed so the
// week of the recipe can be generated for each tracking mode. Nothing else is touched.
use App\Core\Workforce\TimesheetPeriod;

$ids = TimesheetPeriod::withoutGlobalScopes()->where('company_id', 1)->whereIn('employee_id', [1218, 1219, 1220, 1237])
    ->whereDate('period_start', '<=', '2026-11-29')->whereDate('period_end', '>=', '2026-11-23')->pluck('id');
\Illuminate\Support\Facades\DB::table('workforce_timesheet_lines')->whereIn('timesheet_period_id', $ids)->delete();
\Illuminate\Support\Facades\DB::table('workforce_payroll_lines')->whereIn('timesheet_period_id', $ids)->delete();
TimesheetPeriod::withoutGlobalScopes()->whereIn('id', $ids)->delete();
echo json_encode(['removed_periods' => $ids->all()]), "\n";
