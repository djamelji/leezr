<?php

namespace App\Modules\Workforce\Reporting;

use App\Core\Workforce\Department;
use App\Core\Workforce\Employee;
use App\Core\Workforce\Expense;
use App\Core\Workforce\LeaveRequest;
use App\Core\Workforce\TimesheetPeriod;
use Carbon\CarbonImmutable;

/**
 * ADR-873 — HR reporting from REAL data only (no estimate, no fake counter): headcount (by department), hires / exits
 * per month, approved absence days per month and type, approved worked hours per month, approved expenses per month.
 * Collective figures: reserved to the domain's « see all » authority (ADR-816), enforced by the controller.
 */
final class HrReportService
{
    public function summary(int $companyId, int $months = 12): array
    {
        $to = CarbonImmutable::now()->endOfMonth();
        $from = $to->subMonths($months - 1)->startOfMonth();
        $keys = collect(range(0, $months - 1))->map(fn ($i) => $from->addMonths($i)->format('Y-m'))->all();
        $series = fn () => array_fill_keys($keys, 0);

        $employees = Employee::query()->where('company_id', $companyId)->get(['id', 'status', 'department_id', 'hire_date', 'termination_date']);
        $deptNames = Department::query()->where('company_id', $companyId)->pluck('name', 'id');
        $hires = $series(); $exits = $series();
        foreach ($employees as $e) {
            if ($e->hire_date && isset($hires[$e->hire_date->format('Y-m')])) { $hires[$e->hire_date->format('Y-m')]++; }
            if ($e->termination_date && isset($exits[$e->termination_date->format('Y-m')])) { $exits[$e->termination_date->format('Y-m')]++; }
        }
        $absence = [];
        LeaveRequest::query()->where('company_id', $companyId)->whereIn('status', [LeaveRequest::STATUS_APPROVED, LeaveRequest::STATUS_CONSUMED])
            ->whereDate('date_from', '>=', $from->toDateString())->with('leaveType:id,code,name')->get()
            ->each(function ($l) use (&$absence, $series) {
                $type = $l->leaveType?->name ?? $l->leaveType?->code ?? '—';
                $absence[$type] ??= $series();
                $m = $l->date_from->format('Y-m');
                if (isset($absence[$type][$m])) { $absence[$type][$m] += round($l->days_count_hundredths / 100, 2); }
            });
        // ADR-898 (Lot 7) — time figures from the canonical DAY lines of approved / locked timesheets (a line = one local
        // day, ADR-893) : a week across two months is split on its real days (it was attributed to its first day's month).
        $hours = $series(); $overtime = $series(); $presence = $series();
        $night = $series(); $sunday = $series(); $holiday = $series(); // P1-8 — measured hours, no majoration
        \App\Core\Workforce\TimesheetLine::query()->where('workforce_timesheet_lines.company_id', $companyId)
            ->join('workforce_timesheet_periods as p', 'p.id', '=', 'workforce_timesheet_lines.timesheet_period_id')
            ->whereIn('p.status', [TimesheetPeriod::STATUS_APPROVED, TimesheetPeriod::STATUS_LOCKED])
            ->whereBetween('workforce_timesheet_lines.date', [$from->toDateString(), $to->toDateString()])
            ->get(['workforce_timesheet_lines.date', 'workforce_timesheet_lines.worked_minutes', 'workforce_timesheet_lines.daily_overtime_minutes', 'workforce_timesheet_lines.anomalies', 'workforce_timesheet_lines.metadata'])
            ->each(function ($l) use (&$hours, &$overtime, &$presence, &$night, &$sunday, &$holiday) {
                $m = \Carbon\Carbon::parse($l->date)->format('Y-m');
                if (! isset($hours[$m])) { return; }
                $hours[$m] += (int) $l->worked_minutes;
                $overtime[$m] += (int) $l->daily_overtime_minutes;
                $presence[$m] += (int) $l->worked_minutes > 0 ? 1 : 0;
                $meta = (array) $l->metadata;
                $night[$m] += (int) ($meta['night_minutes'] ?? 0);
                $sunday[$m] += (int) ($meta['sunday_minutes'] ?? 0);
                $holiday[$m] += (int) ($meta['holiday_minutes'] ?? 0);
            });
        $toHours = fn (array $minutes) => array_map(fn ($v) => round($v / 60, 1), $minutes);
        $hours = $toHours($hours); $overtime = $toHours($overtime);
        $night = $toHours($night); $sunday = $toHours($sunday); $holiday = $toHours($holiday);
        $company = \App\Core\Models\Company::withoutGlobalScopes()->find($companyId);
        $nightRule = $company ? (app(\App\Core\Workforce\Services\WorkforceRuleResolver::class)->resolveWorkTimeRules($company, \Carbon\Carbon::now(), null)['night_work_start']['value'] ?? null) : null;
        $nightWindow = is_string($nightRule); // P1-8 — false = no night window defined : night hours unknown, said on screen
        $holidayCalendar = collect($keys)->every(fn ($k) => \App\Core\Markets\PublicHolidays::calendarFor($company?->market_key, (int) substr($k, 0, 4)) !== null);
        $expenses = $series();
        Expense::query()->where('company_id', $companyId)->where('status', 'approved')->whereDate('spent_on', '>=', $from->toDateString())->get(['spent_on', 'amount_cents'])
            ->each(function ($x) use (&$expenses) { $m = $x->spent_on->format('Y-m'); if (isset($expenses[$m])) { $expenses[$m] += $x->amount_cents / 100; } });

        // ADR-905 — presence incidents (the canonical facts and the HR decisions on them), by month of the day concerned :
        // late arrivals (detected beyond the tolerance), absences qualified justified / unjustified, days still to qualify.
        $lateIncidents = $series(); $unjustified = $series(); $justified = $series(); $toQualify = $series();
        // ADR-962.77 (D3) — ONE « late arrivals » line, from the incidents (the canonical fact), with its detail : a late
        // arrival whose fact disappeared (punch corrected) or qualified as a forgotten punch was never one ; a justified
        // late arrival stays a late arrival observed, never a breach
        $lateDetail = ['justified' => $series(), 'unjustified' => $series(), 'pending' => $series(), 'no_follow_up' => $series(), 'minutes' => $series()];
        if (\Illuminate\Support\Facades\Schema::hasTable('workforce_presence_incidents')) {
            \App\Modules\Workforce\Presence\PresenceIncident::withoutGlobalScopes()->where('company_id', $companyId)->whereDate('local_date', '>=', $from->toDateString())
                ->get(['local_date', 'type', 'status', 'qualification', 'fact_active', 'blocks_timesheet', 'minutes'])
                ->each(function ($i) use (&$lateIncidents, &$unjustified, &$justified, &$toQualify, &$lateDetail) {
                    $m = $i->local_date->format('Y-m');
                    if (! isset($lateIncidents[$m])) {
                        return;
                    }
                    if ($i->type === 'late_arrival' && $i->fact_active && $i->qualification !== 'forgotten_punch') {
                        $lateIncidents[$m]++;
                        $lateDetail['minutes'][$m] += (int) $i->minutes;
                        $bucket = match (true) {
                            in_array($i->status, \App\Modules\Workforce\Presence\PresenceIncident::OPEN, true) => 'pending',
                            in_array($i->qualification, ['justified', 'partial_absence'], true) => 'justified',
                            $i->qualification === 'unjustified' => 'unjustified',
                            default => 'no_follow_up',
                        };
                        $lateDetail[$bucket][$m]++;
                    }
                    $unjustified[$m] += $i->qualification === 'unjustified_absence' ? 1 : 0;
                    $justified[$m] += $i->qualification === 'justified_absence' ? 1 : 0;
                    $toQualify[$m] += (in_array($i->status, \App\Modules\Workforce\Presence\PresenceIncident::OPEN, true) && $i->fact_active && $i->blocks_timesheet) ? 1 : 0;
                });
        }

        return [
            'late_detail' => $lateDetail,
            'presence_incidents' => ['unjustified_absences' => $unjustified, 'justified_absences' => $justified, 'to_qualify' => $toQualify],
            'period' => ['from' => $from->toDateString(), 'to' => $to->toDateString(), 'months' => $keys],
            'headcount' => ['active' => $employees->where('status', 'active')->count(),
                'by_department' => $employees->where('status', 'active')->groupBy('department_id')->map(fn ($g, $d) => ['department' => $deptNames[$d] ?? null, 'count' => $g->count()])->values()->all()],
            'hires' => $hires, 'exits' => $exits, 'absence_days' => $absence, 'worked_hours' => $hours, 'expenses' => $expenses,
            // ADR-898 — identified overtime (engine's daily overtime, not paid hours), late arrivals (beyond the tolerance), days present
            'overtime_hours' => $overtime, 'late_arrivals' => $lateIncidents, 'presence_days' => $presence,
            // P1-8 — hours worked at night / on Sundays / on public holidays (validated lines ; measured, no majoration) ;
            // `holiday_calendar` false = the Market has no public-holiday calendar for a month shown (said on screen)
            'night_hours' => $night, 'sunday_hours' => $sunday, 'holiday_hours' => $holiday, 'holiday_calendar' => $holidayCalendar,
            'night_window' => $nightWindow,
            'sources' => ['presence' => 'presence_incidents_by_day', 'time' => 'approved_or_locked_timesheet_lines', 'absences' => 'approved_leave_requests_by_start_month', 'expenses' => 'approved_expenses_by_spending_date'],
        ];
    }

    public function csv(array $s): string
    {
        $rows = [array_merge(['indicateur'], $s['period']['months'])];
        $rows[] = array_merge(['embauches'], array_values($s['hires']));
        $rows[] = array_merge(['sorties'], array_values($s['exits']));
        $rows[] = array_merge(['heures_travaillees_validees'], array_values($s['worked_hours']));
        $rows[] = array_merge(['heures_supplementaires_identifiees'], array_values($s['overtime_hours']));
        $rows[] = array_merge(['retards'], array_values($s['late_arrivals'])); // ADR-962.77 — the incidents, as on screen
        foreach (['justified' => 'retards_justifies', 'unjustified' => 'retards_non_justifies', 'pending' => 'retards_en_attente', 'no_follow_up' => 'retards_sans_suite', 'minutes' => 'retards_minutes_cumulees'] as $k => $label) {
            $rows[] = array_merge([$label], array_values($s['late_detail'][$k] ?? []));
        }
        $rows[] = array_merge(['jours_de_presence'], array_values($s['presence_days']));
        $rows[] = array_merge(['heures_de_nuit'], array_values($s['night_hours'] ?? []));
        $rows[] = array_merge(['heures_du_dimanche'], array_values($s['sunday_hours'] ?? []));
        $rows[] = array_merge(['heures_jours_feries'], array_values($s['holiday_hours'] ?? []));
        if (isset($s['presence_incidents'])) { // ADR-905
            $rows[] = array_merge(['absences_injustifiees_decidees'], array_values($s['presence_incidents']['unjustified_absences']));
            $rows[] = array_merge(['absences_justifiees_decidees'], array_values($s['presence_incidents']['justified_absences']));
            $rows[] = array_merge(['journees_a_qualifier'], array_values($s['presence_incidents']['to_qualify']));
        }
        $rows[] = array_merge(['notes_de_frais_validees'], array_values($s['expenses']));
        foreach ($s['absence_days'] as $type => $vals) {
            $rows[] = array_merge(['absence_jours:'.$type], array_values($vals));
        }
        $cell = fn ($v) => (is_string($v) && $v !== '' && in_array($v[0], ['=', '+', '-', '@'], true)) ? "'".$v : (string) $v;

        return implode("\n", array_map(fn ($r) => implode(';', array_map(fn ($v) => str_contains((string) $v, ';') ? '"'.str_replace('"', '""', (string) $v).'"' : $cell($v), $r)), $rows))."\n";
    }
}
