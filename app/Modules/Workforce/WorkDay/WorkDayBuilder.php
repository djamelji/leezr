<?php

namespace App\Modules\Workforce\WorkDay;

use App\Core\Workforce\Employee;
use App\Core\Workforce\LeaveRequest;
use App\Core\Workforce\Shift;
use App\Core\Workforce\ShiftTime;
use App\Core\Workforce\TimeEntry;
use App\Core\Workforce\TimeEntryBreak;
use App\Core\Workforce\TimeRegularization;
use App\Core\Workforce\TimesheetPeriod;
use App\Core\Workforce\WorkDay\Intervals;
use App\Modules\Workforce\Presence\PresenceIncident;
use Carbon\CarbonImmutable;

/**
 * C3 (ADR-907, doc 04 §2) — THE canonical day of one person : one read of the existing sources (published shifts,
 * punches and breaks, approved absences with their hours, presence incidents and their decisions, replacements,
 * validation and regularisations), never a second store. Universal : no Market, no JobDomain, no rule value.
 *
 * Partition (doc 04 §2) : every PLANNED minute is exactly one of worked | break | absence (type) | missing (to
 * qualify, or qualified without an absence). Work outside planning is added (unplanned), it erases nothing.
 *  - I1 an absence never covers worked time (absence ∩ worked = conflict, counted ONCE as worked, shown as conflict) ;
 *  - I2 a replaced shift stays the holder's planned time (flag + replacement shown) ;
 *  - I3 a fact stays visible after its qualification ;
 *  - I6 a validated day is shown as validated ; corrections after validation are listed regularisations ;
 *  - I8 every minute is counted once (worked, then break, then absence, then missing).
 * The day is the LOCAL day of the shifts (their zone) ; without a shift, the employee's zone (place → establishment →
 * Market). Durations are real minutes (a DST night is counted as lived).
 *
 * C2.3 — the day follows the person's tracking mode that day : declared hours are the worked time of a person who
 * declares (no punch expected) ; a person tracked by declaration who has not declared yet is « to declare », never
 * « missing » / absent ; a person counted in days has a declared DAY (whole / half), never minutes invented.
 */
final class WorkDayBuilder
{
    private const MISSING_FACTS = ['late' => ['late_arrival'], 'early_departure' => ['early_departure'], 'not_arrived' => ['not_arrived', 'presumed_absence'], 'interruption' => []];

    public function build(int $companyId, int $employeeId, string $date, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now('UTC');
        $employee = Employee::withoutGlobalScopes()->where('company_id', $companyId)->findOrFail($employeeId);

        $shifts = Shift::withoutGlobalScopes()->where('company_id', $companyId)->where('employee_id', $employeeId)
            ->whereDate('date', $date)->whereIn('status', [Shift::STATUS_PUBLISHED, Shift::STATUS_COMPLETED])->with('workLocation:id,name')->orderBy('start_at')->get();
        $zone = ShiftTime::zone($shifts->first()?->timezone ?: ShiftTime::employeeZone($companyId, $employeeId));
        $dayStart = CarbonImmutable::parse($date.' 00:00:00', $zone)->utc();
        $dayEnd = $dayStart->addDay();

        // ── planned (holder's shifts, replaced or not) and their replacements
        $replacements = Shift::withoutGlobalScopes()->where('company_id', $companyId)->whereIn('replaces_shift_id', $shifts->pluck('id'))
            ->where('status', '!=', Shift::STATUS_CANCELLED)->with('employee:id,first_name,last_name')->get()->groupBy('replaces_shift_id');
        $planned = $shifts->map(fn ($s) => ['shift' => $s, 'from' => ShiftTime::startInstant($s), 'to' => ShiftTime::endInstant($s)])->all();
        $plannedIv = array_map(fn ($p) => [$p['from'], $p['to']], $planned);

        // ── worked (punches minus breaks) ; an open punch counts until now (shown as running)
        // ADR-910 R4 (GA-39) — the punches whose REFERENCE day is this one (PunchDay) : a resumption after midnight inside
        // the night shift of this day is shown here, and not as work without shift on the next day
        $around = Shift::withoutGlobalScopes()->where('company_id', $companyId)->where('employee_id', $employeeId)
            ->whereDate('date', '>=', CarbonImmutable::parse($date)->subDay()->toDateString())->whereDate('date', '<=', CarbonImmutable::parse($date)->addDay()->toDateString())
            ->whereIn('status', [Shift::STATUS_PUBLISHED, Shift::STATUS_COMPLETED])->get();
        $entries = TimeEntry::withoutGlobalScopes()->where('company_id', $companyId)->where('employee_id', $employeeId)
            ->whereDate('date', '>=', CarbonImmutable::parse($date)->subDay()->toDateString())->whereDate('date', '<=', CarbonImmutable::parse($date)->addDay()->toDateString())
            ->orderBy('clock_in')->get()->filter(fn ($e) => \App\Core\Workforce\PunchDay::of($e, $around) === $date)->values();
        $breaks = TimeEntryBreak::withoutGlobalScopes()->whereIn('time_entry_id', $entries->pluck('id'))->get();
        $entryIv = [];
        foreach ($entries as $e) {
            if ($e->clock_in) {
                $entryIv[] = [CarbonImmutable::instance($e->clock_in)->utc(), CarbonImmutable::instance($e->clock_out ?? $now)->utc()];
            }
        }
        $breakIv = Intervals::intersect($breaks->filter(fn ($b) => $b->start_at)->map(fn ($b) => [CarbonImmutable::instance($b->start_at)->utc(), CarbonImmutable::instance($b->end_at ?? $now)->utc()])->all(), $entryIv);
        $workedIv = Intervals::subtract($entryIv, $breakIv);

        // ── C2.3 : the tracking mode of the day and its declaration
        $policy = \App\Modules\Workforce\Time\Policies\TimePolicyResolver::at($employee, $date);
        $tracking = $policy['tracking'] ?? match ($policy['mode']) { 'B' => 'days', 'C' => 'substitute', default => 'clock' };
        $declarative = in_array($tracking, ['hours', 'days'], true);
        $decl = \App\Core\Workforce\DayDeclaration::withoutGlobalScopes()->where('company_id', $companyId)->where('employee_id', $employeeId)
            ->whereDate('date', $date)->where('status', '!=', 'rejected')->first();
        $declaredBreak = 0;
        if ($tracking === 'hours' && $entries->isEmpty() && $decl && $decl->kind === 'worked' && ($decl->start_time ?? null) && ($decl->end_time ?? null)) {
            $a = ShiftTime::instant($date.' '.substr((string) $decl->start_time, 0, 5).':00', $zone);
            $b = ShiftTime::instant($date.' '.substr((string) $decl->end_time, 0, 5).':00', $zone);
            $b = $b->lte($a) ? $b->addDay() : $b;
            $entryIv = [[$a, $b]];
            $workedIv = $entryIv; // the break is declared as a duration (not placed) : deducted from the totals
            $declaredBreak = (int) ($decl->break_minutes ?? 0);
        }

        // ── approved absences as REAL instants (ADR-910 R3, GA-07) : an absence across midnight stays one event and meets
        // the night shift that contains it ; the part of a previous day's night shift spilling after midnight belongs to
        // that day (never reported twice)
        $leaves = LeaveRequest::withoutGlobalScopes()->where('company_id', $companyId)->where('employee_id', $employeeId)
            ->whereIn('status', [LeaveRequest::STATUS_APPROVED, LeaveRequest::STATUS_CONSUMED])
            ->whereDate('date_from', '<=', CarbonImmutable::parse($date)->addDay()->toDateString())->whereDate('date_to', '>=', CarbonImmutable::parse($date)->subDay()->toDateString())
            ->with('leaveType:id,code,name')->get();
        $spill = Shift::withoutGlobalScopes()->where('company_id', $companyId)->where('employee_id', $employeeId)
            ->whereDate('date', CarbonImmutable::parse($date)->subDay()->toDateString())->whereIn('status', [Shift::STATUS_PUBLISHED, Shift::STATUS_COMPLETED])->get()
            ->map(fn ($s) => [ShiftTime::startInstant($s), ShiftTime::endInstant($s)])->all();
        $relevant = Intervals::subtract(Intervals::normalise(array_merge($plannedIv, [[$dayStart, $dayEnd]])), $spill);
        $absences = [];
        foreach ($leaves as $l) {
            $iv = $l->absentInterval($zone);
            $mine = $iv ? Intervals::intersect([$iv], $relevant) : [];
            if ($mine !== []) {
                $absences[] = ['leave' => $l, 'iv' => $mine];
            }
        }
        $absenceIv = array_merge(...array_map(fn ($a) => $a['iv'], $absences ?: [['iv' => []]]));

        $incidents = PresenceIncident::withoutGlobalScopes()->where('company_id', $companyId)->where('employee_id', $employeeId)->whereDate('local_date', $date)->get();

        // ── partition of the planned time
        $segments = [];
        foreach ($planned as $p) {
            $P = [[$p['from'], $p['to']]];
            $w = Intervals::intersect($P, $workedIv);
            $b = Intervals::intersect(Intervals::subtract($P, $w), $breakIv);
            $rest = Intervals::subtract($P, array_merge($w, $b));
            foreach ($absences as $a) {
                foreach (Intervals::intersect($rest, $a['iv']) as $x) {
                    $segments[] = $this->seg('absence', $x, $zone, ['shift_id' => $p['shift']->id, 'leave_request_id' => $a['leave']->id,
                        'type' => $a['leave']->leaveType?->code, 'type_name' => $a['leave']->leaveType?->name, 'partial' => $a['leave']->start_time !== null]);
                }
                $rest = Intervals::subtract($rest, $a['iv']);
            }
            foreach ($w as $x) {
                $segments[] = $this->seg('worked', $x, $zone, ['shift_id' => $p['shift']->id]);
            }
            foreach ($b as $x) {
                $segments[] = $this->seg('break', $x, $zone, ['shift_id' => $p['shift']->id]);
            }
            foreach ($rest as $x) {
                if ($x[0] >= $now) {
                    $segments[] = $this->seg('upcoming', $x, $zone, ['shift_id' => $p['shift']->id]);

                    continue;
                }
                $x = [$x[0], min($x[1], $now)];
                if ($x[1]->getTimestamp() - $x[0]->getTimestamp() < 60) {
                    continue; // Lot 3 — seconds between a minute-precise absence and a punch are not time to qualify
                }
                if ($declarative) { // C2.3 — no punch is expected : never « missing »
                    $kind = $tracking === 'days' && $decl && $decl->days() > 0 ? 'declared_day' : ($decl ? 'declared_off' : 'to_declare');
                    $segments[] = $this->seg($kind, $x, $zone, ['shift_id' => $p['shift']->id]);

                    continue;
                }
                $cause = $w === [] ? 'not_arrived' : ($x[0] == $p['from'] ? 'late' : ($x[1] == $p['to'] ? 'early_departure' : 'interruption'));
                $incident = $incidents->first(fn ($i) => (int) $i->shift_id === (int) $p['shift']->id && in_array($i->type, self::MISSING_FACTS[$cause], true));
                $segments[] = $this->seg('missing', $x, $zone, ['shift_id' => $p['shift']->id, 'cause' => $cause, 'incident_id' => $incident?->id,
                    'incident_status' => $incident?->status, 'qualification' => $incident?->qualification, 'qualified' => $incident !== null && ! $incident->isOpen()]);
            }
        }
        foreach (Intervals::subtract($workedIv, $plannedIv) as $x) {
            $segments[] = $this->seg('unplanned', $x, $zone, []);
        }
        // I1 / I8 — worked time under an approved absence : counted once as worked, the overlap is a CONFLICT to resolve
        $conflicts = [];
        foreach ($absences as $a) {
            foreach (Intervals::intersect($workedIv, $a['iv']) as $x) {
                $incident = $incidents->first(fn ($i) => $i->type === 'leave_presence_conflict' && (int) $i->leave_request_id === (int) $a['leave']->id);
                $conflicts[] = $this->seg('conflict', $x, $zone, ['leave_request_id' => $a['leave']->id, 'type' => $a['leave']->leaveType?->code,
                    'type_name' => $a['leave']->leaveType?->name, 'incident_id' => $incident?->id, 'incident_status' => $incident?->status, 'qualification' => $incident?->qualification]);
            }
        }
        usort($segments, fn ($x, $y) => strcmp($x['from_at'], $y['from_at']));

        $sum = fn (string $kind, ?callable $f = null) => array_sum(array_map(fn ($s) => $s['minutes'], array_filter($segments, fn ($s) => $s['kind'] === $kind && (! $f || $f($s)))));
        $period = TimesheetPeriod::withoutGlobalScopes()->where('company_id', $companyId)->where('employee_id', $employeeId)
            ->whereDate('period_start', '<=', $date)->whereDate('period_end', '>=', $date)->orderByDesc('id')->first();
        $validated = $period && in_array($period->status, [TimesheetPeriod::STATUS_APPROVED, TimesheetPeriod::STATUS_LOCKED], true);
        $regularizations = TimeRegularization::withoutGlobalScopes()->where('company_id', $companyId)->where('employee_id', $employeeId)->whereDate('local_date', $date)->orderBy('id')->get();

        return [
            'employee' => ['id' => $employee->id, 'name' => trim($employee->first_name.' '.$employee->last_name)],
            'date' => $date, 'timezone' => $zone,
            'planned' => array_map(fn ($p) => $this->seg('planned', [$p['from'], $p['to']], $zone, ['shift_id' => $p['shift']->id, 'work_location_id' => $p['shift']->work_location_id, 'work_location_name' => $p['shift']->workLocation?->name, // ADR-962.16 : « where » of the day
                'replaced_by' => ($replacements[$p['shift']->id] ?? collect())->map(fn ($r) => ['shift_id' => $r->id, 'employee_id' => $r->employee_id,
                    'name' => trim(($r->employee?->first_name ?? '').' '.($r->employee?->last_name ?? '')), 'from' => ShiftTime::startInstant($r)->setTimezone($zone)->format('H:i'),
                    'to' => ShiftTime::endInstant($r)->setTimezone($zone)->format('H:i')])->values()->all(),
                'replaces_shift_id' => $p['shift']->replaces_shift_id]), $planned),
            'segments' => $segments,
            'conflicts' => $conflicts,
            'punches' => $entries->map(fn ($e) => ['id' => $e->id, 'clock_in' => $e->clock_in?->toIso8601String(), 'clock_out' => $e->clock_out?->toIso8601String(), 'status' => $e->status, 'running' => $e->clock_out === null])->values()->all(),
            'absences' => collect($absences)->map(fn ($a) => ['leave_request_id' => $a['leave']->id, 'type' => $a['leave']->leaveType?->code, 'type_name' => $a['leave']->leaveType?->name,
                'from' => $a['iv'][0][0]->setTimezone($zone)->format('H:i'), 'to' => $a['iv'][0][1]->setTimezone($zone)->format('H:i'), 'partial' => $a['leave']->start_time !== null, 'status' => $a['leave']->status,
                // Lot 3 — ONE vocabulary : leave request (asked), reported (signalée), confirmed (constatée), justified
                'state' => \App\Modules\Workforce\Absences\AbsenceState::of($a['leave']), 'justified' => ! empty($a['leave']->metadata['justification'] ?? null),
                'authorization' => $a['leave']->authorization_status ?? null, 'justification' => $a['leave']->justification_status ?? null, // Finalisation 2 : independent dimensions
                'date_from' => $a['leave']->date_from?->toDateString(), 'date_to' => $a['leave']->date_to?->toDateString()])->values()->all(),
            'incidents' => $incidents->map(fn ($i) => ['id' => $i->id, 'type' => $i->type, 'status' => $i->status, 'qualification' => $i->qualification, 'minutes' => $i->minutes,
                'shift_id' => $i->shift_id, 'open' => $i->isOpen(), 'fact_active' => (bool) $i->fact_active, 'lock_version' => $i->lock_version])->values()->all(),
            // C2.3 — how the day is tracked and what was declared
            'tracking' => ['mode' => $tracking, 'counting' => $policy['counting'] ?? 'hours', 'policy' => $policy['name'], 'origin' => $policy['origin']],
            'declaration' => $decl ? ['id' => $decl->id, 'kind' => $decl->kind, 'status' => $decl->status, 'days' => $decl->days(),
                'start_time' => ($decl->start_time ?? null) ? substr((string) $decl->start_time, 0, 5) : null, 'end_time' => ($decl->end_time ?? null) ? substr((string) $decl->end_time, 0, 5) : null,
                'break_minutes' => $decl->break_minutes ?? null, 'worked_minutes' => $decl->worked_minutes ?? null, 'declared_by' => $decl->declared_by ?? null] : null,
            'totals' => [
                'planned' => Intervals::minutes($plannedIv),
                'worked' => max(0, Intervals::minutes($workedIv) - $declaredBreak),
                'to_declare' => $sum('to_declare'),
                'declared_days' => $tracking === 'days' ? ($decl?->days() ?? 0.0) : null,
                'worked_in_planning' => $sum('worked'),
                'unplanned' => $sum('unplanned'),
                'breaks' => Intervals::minutes($breakIv) + $declaredBreak,
                'absences' => $sum('absence'),
                'missing_to_qualify' => $sum('missing', fn ($s) => ! $s['qualified']),
                'missing_qualified' => $sum('missing', fn ($s) => $s['qualified']),
                'conflicts' => array_sum(array_column($conflicts, 'minutes')),
                'regularized' => (int) $regularizations->sum('minutes'),
            ],
            'validation' => ['timesheet_period_id' => $period?->id, 'status' => $period?->status, 'validated' => $validated],
            'regularizations' => $regularizations->map(fn ($r) => ['id' => $r->id, 'kind' => $r->kind, 'minutes' => $r->minutes, 'reason' => $r->reason,
                'from' => $r->from_at?->setTimezone($zone)->format('H:i'), 'to' => $r->to_at?->setTimezone($zone)->format('H:i'), 'booked_on' => $r->booked_on?->toDateString(),
                'status' => $r->status ?? 'to_process', 'payroll_run_id' => $r->payroll_run_id ?? null])->values()->all(), // C3.1 : processing by payroll preparation
        ];
    }

    private function seg(string $kind, array $x, string $zone, array $extra): array
    {
        return ['kind' => $kind, 'from_at' => $x[0]->toIso8601String(), 'to_at' => $x[1]->toIso8601String(),
            'from' => $x[0]->setTimezone($zone)->format('H:i'), 'to' => $x[1]->setTimezone($zone)->format('H:i'),
            'minutes' => intdiv($x[1]->getTimestamp() - $x[0]->getTimestamp(), 60)] + $extra;
    }
}
