<?php

namespace App\Modules\Workforce\Presence;

use App\Core\Models\Company;
use App\Core\Modules\ModuleGate;
use App\Core\Workforce\ShiftTime;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * ADR-903 — persists the FACTS of the canonical reading (PresenceEvaluator) as incidents, and keeps them up to date.
 *
 *  - Idempotent : one incident per (company, dedupe key) — unique index + insertOrIgnore ; a second run changes nothing.
 *  - Concurrency : one run per company at a time (cache lock) ; a concurrent run is skipped, the unique index protects
 *    anyway (two processes cannot create two incidents for the same fact).
 *  - Catch-up : each run re-evaluates from the last day done (minus one) to today, so interrupted workers lose nothing.
 *  - Never before `since` (the company's activation day) : history is not reinterpreted (simulation command instead).
 *  - Re-evaluation : a punch, a correction, an approved absence, a cancelled or changed shift make the fact evolve or
 *    vanish. An untouched incident then closes itself (regularised / dismissed, with the reason as an event) ; an incident
 *    a person already acted on keeps its status and only gets the event — a decision never disappears.
 *  - Notifications only from the scheduled run (`$notify`), each at most once (timestamps on the incident).
 */
final class PresenceIncidentDetector
{
    public function __construct(private readonly PresenceNotifier $notifier) {}

    /** Scheduled entry point : every company with Workforce, from its last day done to today. */
    public function runAll(?CarbonImmutable $now = null, bool $notify = true): array
    {
        $now ??= CarbonImmutable::now('UTC');
        $done = ['companies' => 0, 'created' => 0, 'updated' => 0, 'closed' => 0, 'notified' => 0, 'skipped_locked' => 0];
        foreach (Company::query()->where('status', 'active')->orWhereNull('status')->get() as $company) {
            if (! ModuleGate::isActive($company, 'workforce')) {
                continue;
            }
            $r = $this->runCompany($company, $now, $notify);
            if ($r === null) {
                $done['skipped_locked']++;

                continue;
            }
            $done['companies']++;
            foreach (['created', 'updated', 'closed', 'notified'] as $k) {
                $done[$k] += $r[$k];
            }
        }

        return $done;
    }

    /** @return array{created: int, updated: int, closed: int, notified: int, days: list<string>}|null null = another run holds the lock */
    public function runCompany(Company $company, ?CarbonImmutable $now = null, bool $notify = true, ?string $since = null): ?array
    {
        $now ??= CarbonImmutable::now('UTC');
        $lock = Cache::lock("presence-detect:{$company->id}", 300);
        if (! $lock->get()) {
            return null;
        }
        try {
            // C3.1 (ADR-907) — a company may span several zones : evaluate up to the most ADVANCED local day (a site
            // already in tomorrow), and settle « yesterday » from the zone still the furthest behind (was : Market only).
            $days = array_map(fn ($z) => $now->setTimezone($z)->toDateString(), ShiftTime::companyZones($company->id) ?: [ShiftTime::companyZone($company->id)]);
            $today = max($days);
            $earliestToday = min($days);
            $state = DB::table('workforce_presence_detection_states')->where('company_id', $company->id)->first();
            if (! $state) {
                DB::table('workforce_presence_detection_states')->insertOrIgnore(['company_id' => $company->id, 'since' => $since ?? $today, 'created_at' => now(), 'updated_at' => now()]);
                $state = DB::table('workforce_presence_detection_states')->where('company_id', $company->id)->first();
            }
            // from the day before the last one done (a presumed absence of yesterday settles today), never before `since`
            $yesterday = CarbonImmutable::parse($earliestToday)->subDay()->toDateString();
            $candidate = $state->last_day_done ? CarbonImmutable::parse($state->last_day_done)->subDay()->toDateString() : $yesterday;
            $first = max((string) $state->since, min($candidate, $yesterday));
            $totals = ['created' => 0, 'updated' => 0, 'closed' => 0, 'notified' => 0, 'days' => []];
            for ($d = CarbonImmutable::parse($first); $d->toDateString() <= $today; $d = $d->addDay()) {
                $r = $this->evaluateDay((int) $company->id, $d->toDateString(), null, $now, $notify);
                foreach (['created', 'updated', 'closed', 'notified'] as $k) {
                    $totals[$k] += $r[$k];
                }
                $totals['days'][] = $d->toDateString();
            }
            DB::table('workforce_presence_detection_states')->where('company_id', $company->id)->update(['last_run_at' => now(), 'last_day_done' => $today, 'updated_at' => now()]);

            return $totals;
        } finally {
            $lock->release();
        }
    }

    /**
     * Re-evaluation of ONE employee's day after a business event (punch, correction, absence, shift change). No-op for a
     * company whose detection is not activated, or a day before its activation. Never notifies (the schedule does).
     */
    public function reevaluate(int $companyId, int $employeeId, string $date): void
    {
        $since = DB::table('workforce_presence_detection_states')->where('company_id', $companyId)->value('since');
        if (! $since || $date < (string) $since) {
            return;
        }
        $this->evaluateDay($companyId, $date, [$employeeId], CarbonImmutable::now('UTC'), false);
    }

    /** @param  list<int>|null  $employeeIds */
    public function evaluateDay(int $companyId, string $date, ?array $employeeIds, CarbonImmutable $now, bool $notify): array
    {
        PresenceRules::flush();
        $day = PresenceEvaluator::day($companyId, $date, $employeeIds, $now);
        $counts = ['created' => 0, 'updated' => 0, 'closed' => 0, 'notified' => 0];
        $existing = PresenceIncident::withoutGlobalScopes()->where('company_id', $companyId)->whereDate('local_date', $date)
            ->when($employeeIds !== null, fn ($q) => $q->whereIn('employee_id', $employeeIds))->get()->keyBy('dedupe_key');
        $seen = [];

        foreach ($day['employees'] as $emp) {
            foreach ($emp['facts'] as $fact) {
                $seen[$fact['key']] = true;
                $shift = collect($emp['shifts'])->firstWhere('shift_id', $fact['shift_id']);
                $incident = $existing->get($fact['key']);
                if (! $incident) {
                    $incident = $this->create($companyId, $date, $emp, $fact, $shift, $now);
                    if ($incident->wasRecentlyCreated) {
                        $counts['created']++;
                    }
                } elseif ($this->refresh($incident, $fact, $shift, $now)) {
                    $counts['updated']++;
                }
                if ($notify && $incident->fact_active && $incident->isOpen()) {
                    $counts['notified'] += $this->notifier->thresholds($incident, $emp, $now);
                }
            }
        }

        // Facts that vanished : close the untouched incidents (with the reason), only record an event on the others.
        foreach ($existing as $key => $incident) {
            if (isset($seen[$key]) || ! $incident->fact_active) {
                continue;
            }
            $emp = $day['employees'][$incident->employee_id] ?? null;
            if ($employeeIds !== null && ! in_array((int) $incident->employee_id, $employeeIds, true)) {
                continue;
            }
            $counts['closed'] += $this->withdraw($incident, $emp, $now);
        }

        return $counts;
    }

    private function create(int $companyId, string $date, array $emp, array $fact, ?array $shift, CarbonImmutable $now): PresenceIncident
    {
        $row = [
            'company_id' => $companyId, 'employee_id' => $emp['employee_id'], 'shift_id' => $fact['shift_id'], 'time_entry_id' => $fact['time_entry_id'],
            'leave_request_id' => $fact['leave_request_id'], 'local_date' => $date, 'dedupe_key' => $fact['key'], 'type' => $fact['type'],
            'status' => PresenceIncident::STATUS_DETECTED, 'severity' => self::severity($fact['type']), 'minutes' => $fact['minutes'],
            'expected_start' => $shift ? str_replace('T', ' ', $shift['start']) : null, 'expected_end' => $shift ? str_replace('T', ' ', $shift['end']) : null,
            'timezone' => $shift['timezone'] ?? $emp['timezone'], 'expected_at' => self::utc($fact['expected_at']), 'observed_at' => self::utc($fact['observed_at']),
            'fact_active' => true, 'blocks_timesheet' => $fact['blocks_timesheet'], 'policy_snapshot' => json_encode(self::snapshot($emp['rules'])),
            'detected_at' => $now->toDateTimeString(), 'last_evaluated_at' => $now->toDateTimeString(), 'lock_version' => 0,
            'created_at' => $now->toDateTimeString(), 'updated_at' => $now->toDateTimeString(),
        ];
        $inserted = DB::table('workforce_presence_incidents')->insertOrIgnore($row);
        $incident = PresenceIncident::withoutGlobalScopes()->where('company_id', $companyId)->where('dedupe_key', $fact['key'])->firstOrFail();
        $incident->wasRecentlyCreated = $inserted > 0;
        if ($inserted > 0) {
            PresenceIncidentEvent::record($incident, 'detected', 'system', null, ['minutes' => $fact['minutes'], 'rules' => self::snapshot($emp['rules'])]);
        }

        return $incident;
    }

    /** The fact is still there : follow its evolution (nature, minutes, observed time, shift times). */
    private function refresh(PresenceIncident $i, array $fact, ?array $shift, CarbonImmutable $now): bool
    {
        $fromType = $i->type;
        $fromStatus = $i->status;
        $changes = ['minutes' => $fact['minutes'], 'observed_at' => self::utc($fact['observed_at']), 'expected_at' => self::utc($fact['expected_at']),
            'time_entry_id' => $fact['time_entry_id'] ?? $i->time_entry_id, 'blocks_timesheet' => $fact['blocks_timesheet'], 'last_evaluated_at' => $now->toDateTimeString()];
        if ($shift) {
            $changes['expected_start'] = str_replace('T', ' ', $shift['start']);
            $changes['expected_end'] = str_replace('T', ' ', $shift['end']);
        }
        $events = [];
        if ($fact['type'] !== $i->type) {
            $changes['type'] = $fact['type'];
            $changes['severity'] = self::severity($fact['type']);
            $events[] = 'nature_changed';
        }
        if (! $i->fact_active) {
            $changes['fact_active'] = true;
            $events[] = 'fact_reappeared';
            if (in_array($i->status, [PresenceIncident::STATUS_REGULARISED, PresenceIncident::STATUS_DISMISSED], true) && $i->decided_at === null) {
                $changes['status'] = PresenceIncident::STATUS_DETECTED; // closed by the system only : the fact is back
                $changes['qualification'] = null;
                $changes['resolved_at'] = null;
                $events[] = 'reopened';
            }
        }
        $timesChanged = $shift && ($i->expected_start?->format('Y-m-d H:i:s') !== $changes['expected_start'] || $i->expected_end?->format('Y-m-d H:i:s') !== $changes['expected_end']);
        if ($timesChanged && $i->expected_start) {
            $events[] = 'shift_changed';
        }
        $i->forceFill($changes);
        $dirty = $i->isDirty(['type', 'minutes', 'fact_active', 'status', 'expected_start', 'expected_end']);
        $i->save();
        foreach ($events as $e) {
            PresenceIncidentEvent::record($i, $e, 'system', null, ['minutes' => $fact['minutes']], $fromStatus, $fromType);
        }

        return $dirty;
    }

    /** The fact vanished : why, and what it means for the treatment. */
    private function withdraw(PresenceIncident $i, ?array $emp, CarbonImmutable $now): int
    {
        $shift = $emp ? collect($emp['shifts'])->firstWhere('shift_id', $i->shift_id) : null;
        $reason = match (true) {
            $shift !== null && ($shift['state'] ?? null) === 'on_leave' => 'absence_approved',
            $i->shift_id !== null && $shift === null => 'shift_cancelled_or_changed',
            ($shift['state'] ?? null) === 'no_obligation' => 'policy_without_punch',
            default => 'punch_recorded',
        };
        $fromStatus = $i->status;
        $i->fact_active = false;
        $i->last_evaluated_at = $now;
        $closed = 0;
        if ($i->isOpen() && $i->decided_at === null) {
            $i->status = $reason === 'shift_cancelled_or_changed' || $reason === 'policy_without_punch' ? PresenceIncident::STATUS_DISMISSED : PresenceIncident::STATUS_REGULARISED;
            $i->qualification = match ($reason) {
                'absence_approved' => 'justified_absence',
                'punch_recorded' => 'regularised_by_punch',
                default => 'no_follow_up',
            };
            if ($reason === 'absence_approved' && $shift) {
                $i->leave_request_id = $shift['leave']['id'] ?? $i->leave_request_id;
            }
            $i->resolved_at = $now;
            $closed = 1;
        }
        $i->save();
        PresenceIncidentEvent::record($i, $closed ? 'closed_by_system' : 'fact_withdrawn', 'system', null, ['reason' => $reason], $fromStatus);
        app(\App\Modules\Workforce\Discipline\DisciplineFactRegistry::class)->fromPresenceIncident($i); // ADR-962.79 — a vanished fact : invalidated

        return $closed;
    }

    public static function severity(string $type): string
    {
        return match ($type) {
            'presumed_absence', 'leave_presence_conflict' => 'high',
            'not_arrived', 'missing_clock_out' => 'medium',
            default => 'low',
        };
    }

    private static function snapshot(array $rules): array
    {
        return array_intersect_key($rules, PresenceRules::KEYS + ['mode' => 1, 'policy_id' => 1, 'origin' => 1]);
    }

    private static function utc(?string $iso): ?string
    {
        return $iso ? CarbonImmutable::parse($iso)->utc()->toDateTimeString() : null;
    }
}
