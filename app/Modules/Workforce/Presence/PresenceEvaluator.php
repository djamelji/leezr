<?php

namespace App\Modules\Workforce\Presence;

use App\Core\Workforce\Employee;
use App\Core\Workforce\EmploymentContract;
use App\Core\Workforce\LeaveRequest;
use App\Core\Workforce\Shift;
use App\Core\Workforce\ShiftTime;
use App\Core\Workforce\TimeEntry;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * P0 présence — THE canonical reading of presence for a company day (pure computation, no write).
 *
 * It reconciles what is EXPECTED (published shifts not replaced, inside a contract, on the employee's effective time
 * policy, minus approved absences) with what is RECORDED (punches), and produces :
 *   - one STATE per shift (expected, awaiting_arrival, not_arrived, present, on_break, completed, presumed_absence,
 *     on_leave, no_obligation, outside_contract) — never « done » without a punch ;
 *   - the FACTS that may need a human (incident candidates), each with a stable deduplication key.
 *
 * Every screen (Vue RH, Temps & pointages, planning, requests, reporting) and the incident detector read this, so they
 * cannot disagree. Times : shift = wall clock of its zone (ShiftTime), punch = UTC instant ; all comparisons on instants.
 * A FACT is an observation, never a decision : « presumed_absence » is not an unjustified absence.
 */
final class PresenceEvaluator
{
    /** Window around a shift inside which a punch is attached to it (minutes). */
    public const ATTACH_MARGIN_MINUTES = ShiftDeviation::ATTACH_MARGIN_MINUTES;

    /** An open punch without shift is « forgotten » after this delay (same as the requests inbox, ADR-881). */
    public const OPEN_PUNCH_WITHOUT_SHIFT_HOURS = 12;

    public const BLOCKING_TYPES = ['presumed_absence', 'missing_clock_out', 'leave_presence_conflict'];

    /** @var \Illuminate\Support\Collection<int, int> ids of replaced shifts of the day being evaluated */
    private static $replaced;

    /**
     * @param  list<int>|null  $employeeIds  perimeter (null = whole company)
     * @return array{date: string, timezone: string, now: string, employees: array<int, array<string, mixed>>, counters: array<string, int>}
     */
    public static function day(int $companyId, string $date, ?array $employeeIds = null, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now('UTC');
        $zone = ShiftTime::companyZone($companyId);
        $prev = CarbonImmutable::parse($date)->subDay()->toDateString();
        $next = CarbonImmutable::parse($date)->addDay()->toDateString();
        $in = fn ($q, string $col = 'employee_id') => $employeeIds === null ? $q : $q->whereIn($col, $employeeIds);

        $replaced = Shift::withoutGlobalScopes()->where('company_id', $companyId)->whereNotNull('replaces_shift_id')
            ->where('status', '!=', Shift::STATUS_CANCELLED)->pluck('replaces_shift_id')->flip();
        $shifts = $in(Shift::withoutGlobalScopes()->where('company_id', $companyId)->whereDate('date', $date)
            ->whereIn('status', [Shift::STATUS_PUBLISHED, Shift::STATUS_COMPLETED]))
            ->orderBy('start_at')->get(['id', 'employee_id', 'date', 'start_at', 'end_at', 'timezone', 'status', 'work_location_id', 'replaces_shift_id'])
            ->groupBy('employee_id');
        // ADR-910 R4 (GA-39) — the previous day's shifts : a punch inside last night's shift belongs to that day (PunchDay)
        $prevShifts = $in(Shift::withoutGlobalScopes()->where('company_id', $companyId)->whereDate('date', $prev)
            ->whereIn('status', [Shift::STATUS_PUBLISHED, Shift::STATUS_COMPLETED]))->get(['id', 'employee_id', 'date', 'start_at', 'end_at', 'timezone', 'status'])->groupBy('employee_id');
        // A REPLACED shift stays expected from its holder : the replacement covers the post, it does not erase that the
        // holder did not come (his absence still needs a qualification). Flagged `replaced` for the screens.
        $entries = $in(TimeEntry::withoutGlobalScopes()->where('company_id', $companyId)->whereDate('date', '>=', $prev)->whereDate('date', '<=', $next))
            ->orderBy('clock_in')->get(['id', 'employee_id', 'date', 'clock_in', 'clock_out', 'status', 'source'])->groupBy('employee_id');
        $leaves = $in(LeaveRequest::withoutGlobalScopes()->where('company_id', $companyId)
            ->whereIn('status', [LeaveRequest::STATUS_APPROVED, LeaveRequest::STATUS_CONSUMED])
            ->whereDate('date_from', '<=', $next)->whereDate('date_to', '>=', $date))->with('leaveType:id,code,name')->get()->groupBy('employee_id'); // ADR-910 R3 : a night absence may start after midnight

        $ids = $shifts->keys()->merge($entries->filter(fn ($g) => $g->contains(fn ($e) => $e->date?->toDateString() === $date))->keys())->unique()->values();
        $employees = Employee::withoutGlobalScopes()->where('company_id', $companyId)->whereIn('id', $ids)
            ->get(['id', 'company_id', 'first_name', 'last_name', 'job_role_id', 'department_id', 'manager_id', 'user_id', 'status'])->keyBy('id');
        $contracts = EmploymentContract::withoutGlobalScopes()->where('company_id', $companyId)->whereIn('employee_id', $ids)
            ->whereIn('status', ['active', 'ended', 'terminated'])->get(['employee_id', 'start_date', 'end_date', 'status'])->groupBy('employee_id');

        self::$replaced = $replaced;
        $out = [];
        foreach ($ids as $empId) {
            $emp = $employees->get($empId);
            if (! $emp) {
                continue;
            }
            $out[$empId] = self::employee($emp, $date, $zone, $now, $shifts->get($empId, collect()), $entries->get($empId, collect()),
                $leaves->get($empId, collect()), $contracts->get($empId), $prevShifts->get($empId, collect()));
            // C3.1 (ADR-907) — the zone of THIS person's day (her shifts', else place → establishment → Market) ; the
            // response `timezone` stays the company's default for headers only
            $out[$empId]['timezone'] = ShiftTime::zone($shifts->get($empId)?->first()?->timezone ?: ShiftTime::employeeZone($companyId, (int) $empId));
        }

        return ['date' => $date, 'timezone' => $zone, 'now' => $now->toIso8601String(), 'employees' => $out, 'counters' => self::counters($out)];
    }

    /** @return array<string, mixed> */
    private static function employee(Employee $emp, string $date, string $zone, CarbonImmutable $now, Collection $shifts, Collection $entries, Collection $leaves, ?Collection $contracts, ?Collection $prevShifts = null): array
    {
        $rules = PresenceRules::for($emp, $date);
        $name = trim($emp->first_name.' '.$emp->last_name);
        $iso = fn ($i) => $i?->toIso8601String();
        $entryRows = $entries->map(fn ($e) => ['id' => $e->id, 'date' => $e->date?->toDateString(), 'clock_in' => $iso($e->clock_in), 'clock_out' => $iso($e->clock_out), 'status' => $e->status, 'source' => $e->source]);
        // Outside contract : the employee HAS contracts but none covers the day (ended, not started) → nothing is expected.
        $outside = $contracts !== null && $contracts->isNotEmpty() && ! $contracts->contains(fn ($c) => $c->start_date?->toDateString() <= $date
            && ($c->end_date === null || $c->end_date->toDateString() >= $date));
        $fullLeave = $leaves->first(fn ($l) => $l->start_time === null && $l->date_from->toDateString() <= $date && $l->date_to->toDateString() >= $date);
        $facts = [];
        $attached = [];
        $rows = [];

        $siblings = ShiftDeviation::windows($shifts); // a punch belongs to ONE slot of the day (ShiftDeviation::associated)
        foreach ($shifts as $s) {
            $S = ShiftTime::startInstant($s);
            $E = ShiftTime::endInstant($s);
            $row = ['shift_id' => $s->id, 'start' => $s->start_at->format('Y-m-d\TH:i:s'), 'end' => $s->end_at->format('Y-m-d\TH:i:s'),
                'timezone' => ShiftTime::zone($s->timezone), 'start_at' => $iso($S), 'end_at' => $iso($E), 'work_location_id' => $s->work_location_id,
                'first_in' => null, 'last_out' => null, 'minutes_late' => null, 'leave' => null, 'replaced' => self::$replaced?->has($s->id) ?? false];
            $assoc = ShiftDeviation::associated($entries, $S, $E, $now, $siblings); // ADR-962.77 — the one rule (timesheet alike)
            foreach ($assoc as $e) {
                $attached[$e->id] = true;
            }
            if ($outside) {
                $rows[] = $row + ['state' => 'outside_contract'];

                continue;
            }
            // Approved absence : full day, or hours covering the shift → nothing expected ; hours covering one end → the
            // expected start (or end) moves to the edge of the absence.
            $leave = $fullLeave ?? $leaves->first(function ($l) use ($S, $E, $s) {
                [$ls, $le] = self::leaveWindow($l, $s);

                return $ls && $ls->lte($S) && $le->gte($E);
            });
            if ($leave) {
                $row['leave'] = ['id' => $leave->id, 'type' => $leave->leaveType?->code, 'name' => $leave->leaveType?->name];
                if ($assoc->isNotEmpty()) {
                    $facts[] = self::fact('leave_presence_conflict', "leave_conflict:{$leave->id}:{$date}", $s->id, $assoc->first()->id, $leave->id, null, $S, $assoc->first()->clock_in);
                }
                $rows[] = $row + ['state' => 'on_leave'];

                continue;
            }
            [$S, $E] = ShiftDeviation::expectedWindow($s, $leaves->where('start_time', '!==', null), $date) ?? [$S, $E]; // never null here : a covering absence was handled above
            if ($rules['mode'] !== 'A') {
                $rows[] = $row + ['state' => 'no_obligation'];

                continue;
            }
            $T = $rules['arrival_tolerance_minutes'];
            if ($assoc->isEmpty()) {
                if ($now->lt($S)) {
                    $state = 'expected';
                } elseif ($now->lt($S->addMinutes($T))) {
                    $state = 'awaiting_arrival';
                } elseif ($now->lt($E)) {
                    $state = 'not_arrived';
                    $row['minutes_late'] = (int) $S->diffInMinutes($now);
                    $facts[] = self::fact('not_arrived', "arrival:{$s->id}", $s->id, null, null, $row['minutes_late'], $S, null);
                } else {
                    $state = 'presumed_absence';
                    $facts[] = self::fact('presumed_absence', "arrival:{$s->id}", $s->id, null, null, (int) $S->diffInMinutes($E), $S, null);
                }
                $rows[] = $row + ['state' => $state];

                continue;
            }
            $firstIn = $assoc->min('clock_in');
            $open = $assoc->first(fn ($e) => $e->clock_out === null);
            $row['first_in'] = $iso($firstIn);
            if (($late = ShiftDeviation::lateMinutes($S, $firstIn, (int) $T)) !== null) {
                $row['minutes_late'] = $late;
                $facts[] = self::fact('late_arrival', "arrival:{$s->id}", $s->id, $assoc->sortBy('clock_in')->first()->id, null, $row['minutes_late'], $S, $firstIn);
            }
            if ($open) {
                $state = $open->status === TimeEntry::STATUS_ON_BREAK ? 'on_break' : 'present';
                if ($now->gte($E->addMinutes($rules['missing_clock_out_after_minutes']))) {
                    $state = 'open_punch';
                    $facts[] = self::fact('missing_clock_out', "clock_out:{$open->id}", $s->id, $open->id, null, (int) $E->diffInMinutes($now), $E, $open->clock_in);
                }
            } else {
                $state = 'completed';
                $lastOut = $assoc->max('clock_out');
                $row['last_out'] = $iso($lastOut);
                if (($early = ShiftDeviation::earlyMinutes($E, $lastOut, (int) $rules['departure_tolerance_minutes'])) !== null) {
                    $facts[] = self::fact('early_departure', "departure:{$s->id}", $s->id, $assoc->sortByDesc('clock_out')->first()->id, null, $early, $E, $lastOut);
                }
            }
            $rows[] = $row + ['state' => $state];
        }

        // Punches of the day attached to no shift : forgotten clock-out, and (if the policy asks) work outside planning.
        if (! $outside && $rules['mode'] === 'A') {
            // ADR-910 R4 (GA-39) — a punch inside the previous day's (night) shift is that day's, never « unplanned » here
            $prevShifts ??= collect();
            foreach ($entries->filter(fn ($e) => $e->date?->toDateString() === $date && ! isset($attached[$e->id])
                && ! ($e->clock_in && \App\Core\Workforce\PunchDay::containing(CarbonImmutable::instance($e->clock_in)->utc(), $prevShifts))) as $e) {
                if ($fullLeave) {
                    $facts[] = self::fact('leave_presence_conflict', "leave_conflict:{$fullLeave->id}:{$date}", null, $e->id, $fullLeave->id, null, null, $e->clock_in);

                    continue;
                }
                if ($e->clock_out === null && $e->clock_in && $now->gte($e->clock_in->addHours(self::OPEN_PUNCH_WITHOUT_SHIFT_HOURS))) {
                    $facts[] = self::fact('missing_clock_out', "clock_out:{$e->id}", null, $e->id, null, (int) $e->clock_in->diffInMinutes($now), null, $e->clock_in);
                }
                if ($rules['flag_unplanned_work']) {
                    $facts[] = self::fact('unplanned_work', "unplanned:{$e->id}", null, $e->id, null, null, null, $e->clock_in);
                }
            }
        }
        $facts = array_values(collect($facts)->unique('key')->all());

        return ['employee_id' => (int) $emp->id, 'name' => $name, 'user_id' => $emp->user_id, 'manager_id' => $emp->manager_id,
            'department_id' => $emp->department_id, 'mode' => $rules['mode'], 'timezone' => $rows[0]['timezone'] ?? $zone,
            'rules' => $rules, 'shifts' => $rows, 'entries' => $entryRows->values()->all(), 'facts' => $facts,
            'on_leave' => $fullLeave ? ['id' => $fullLeave->id, 'type' => $fullLeave->leaveType?->code, 'name' => $fullLeave->leaveType?->name] : null,
            'state' => self::aggregate(array_column($rows, 'state'), $entries->contains(fn ($e) => $e->clock_out === null && $e->date?->toDateString() === $date))];
    }

    /** @return array{0: ?CarbonImmutable, 1: ?CarbonImmutable} absence window (instants) of an hours-only leave on the shift's day */
    private static function leaveWindow(LeaveRequest $l, Shift $s): array
    {
        return ShiftDeviation::leaveWindow($l, $s);
    }

    /** @return array<string, mixed> */
    private static function fact(string $type, string $key, ?int $shiftId, ?int $entryId, ?int $leaveId, ?int $minutes, ?CarbonImmutable $expectedAt, $observedAt): array
    {
        return ['type' => $type, 'key' => $key, 'shift_id' => $shiftId, 'time_entry_id' => $entryId, 'leave_request_id' => $leaveId, 'minutes' => $minutes,
            'expected_at' => $expectedAt?->toIso8601String(), 'observed_at' => $observedAt ? CarbonImmutable::instance($observedAt)->toIso8601String() : null,
            // PAY-FIX-B6 — the flag says what the approval really does : PARTIAL missing time (late arrival, early departure)
            // blocks until qualified (ADR-910 R0 GA-03, PresenceTimesheetGuard). Was : false, so the incident read
            // « non-blocking » while the approval refused the sheet.
            'blocks_timesheet' => in_array($type, self::BLOCKING_TYPES, true) || in_array($type, PresenceTimesheetGuard::PARTIAL_MISSING, true)];
    }

    /** One state for the employee's day, most actionable first. */
    private static function aggregate(array $states, bool $openPunch): string
    {
        foreach (['open_punch', 'present', 'on_break', 'not_arrived', 'presumed_absence', 'awaiting_arrival', 'expected', 'completed', 'on_leave', 'no_obligation', 'outside_contract'] as $s) {
            if (in_array($s, $states, true)) {
                return $s;
            }
        }

        return $openPunch ? 'present' : 'unplanned';
    }

    /** @param  array<int, array<string, mixed>>  $employees */
    private static function counters(array $employees): array
    {
        $c = ['expected' => 0, 'present' => 0, 'awaiting_arrival' => 0, 'not_arrived' => 0, 'presumed_absence' => 0, 'completed' => 0, 'on_leave' => 0,
            'no_obligation' => 0, 'late_arrival' => 0, 'early_departure' => 0, 'missing_clock_out' => 0, 'unplanned_work' => 0, 'leave_presence_conflict' => 0, 'facts' => 0];
        foreach ($employees as $e) {
            $st = $e['state'];
            if (! in_array($st, ['on_leave', 'no_obligation', 'outside_contract', 'unplanned'], true)) {
                $c['expected']++;
            }
            $key = match ($st) { 'on_break', 'open_punch' => 'present', default => $st };
            if (isset($c[$key]) && $key !== 'expected') {
                $c[$key]++;
            }
            foreach ($e['facts'] as $f) {
                $c['facts']++;
                if (isset($c[$f['type']]) && ! in_array($f['type'], ['not_arrived', 'presumed_absence'], true)) {
                    $c[$f['type']]++;
                }
            }
        }

        return $c;
    }
}
