<?php

namespace App\Modules\Workforce\ReadModels;

use App\Core\Workforce\LeaveRequest;
use App\Core\Workforce\Shift;
use App\Core\Workforce\TimeEntry;
use App\Core\Workforce\TimesheetPeriod;
use Carbon\Carbon;

/**
 * W-G5 (ADR-646) — cockpit Pointage : synthèse opérationnelle + tableau collaborateur réconciliant
 * le PRÉVU (shifts) et le RÉALISÉ (pointages) sur une date bornée, scopé (manager) côté serveur.
 *
 * Doctrine : états issus des modèles existants, jamais déduits arbitrairement. Distingue
 * sans-pointage / absence approuvée / non-planifié / incomplet. Rattachement shift↔pointage marqué
 * « à vérifier » si ambigu — jamais d'association forcée. Aucun recalcul paie/heures sup.
 *
 * @param array<int>|null $visibleIds scope (null = vue globale RH/validateur)
 */
class TimeCockpitReadModel
{
    /** Indicateurs du jour, scopés. */
    public static function summary(int $companyId, Carbon $date, ?array $visibleIds = null): array
    {
        $d = $date->toDateString();

        $entries = TimeEntry::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->whereDate('date', $d)
            ->when($visibleIds !== null, fn ($q) => $q->whereIn('employee_id', $visibleIds))
            ->get(['id', 'employee_id', 'status', 'clock_in', 'clock_out', 'date']);

        // Incomplet = pointage ouvert (clock_in sans clock_out) sur un jour PASSÉ (oubli de pointer la fin).
        $incomplete = $entries->filter(fn ($e) => $e->clock_in && ! $e->clock_out && $e->date->toDateString() < now()->toDateString())->count();

        // Shifts prévus ce jour sans aucun pointage du collaborateur → « non pointé » (hors congé approuvé).
        $shiftEmp = Shift::withoutGlobalScopes()->where('company_id', $companyId)->whereDate('date', $d)->notCancelled()
            ->when($visibleIds !== null, fn ($q) => $q->whereIn('employee_id', $visibleIds))
            ->pluck('employee_id')->unique();
        $clockedEmp = $entries->pluck('employee_id')->unique()->flip();
        $onLeaveEmp = self::approvedLeaveEmployees($companyId, $d, $visibleIds);
        $notClocked = $shiftEmp->reject(fn ($id) => $clockedEmp->has($id) || $onLeaveEmp->has($id))->count();

        // P1-4 — « punches to correct » = PunchAnomalies (same number as the Vue RH and the inbox, every date : an open
        // punch of last month still has to be corrected) ; was : every open punch of the day, people at work included.
        $anomalies = \App\Modules\Workforce\Presence\PunchAnomalies::open($companyId, $visibleIds === null ? null : array_map('intval', $visibleIds))->count();
        // Duration checks of the day (more than 10 h, long shift without a break) : a different question, named apart.
        $durationAlerts = collect(TimeEntryReadModel::detectAnomalies($companyId, $d, $d))->filter(fn ($a) => ($a['type'] ?? null) !== 'missing_clock_out')->count();
        $presence = \App\Modules\Workforce\Presence\PresenceEvaluator::day($companyId, $d, $visibleIds === null ? null : array_map('intval', $visibleIds));

        $pendingTimesheets = TimesheetPeriod::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('status', TimesheetPeriod::STATUS_SUBMITTED)
            ->when($visibleIds !== null, fn ($q) => $q->whereIn('employee_id', $visibleIds))
            ->count();

        return [
            'date' => $d,
            'working' => $entries->where('status', TimeEntry::STATUS_WORKING)->count(),
            'on_break' => $entries->where('status', TimeEntry::STATUS_ON_BREAK)->count(),
            'completed' => $entries->where('status', TimeEntry::STATUS_COMPLETED)->count(),
            'not_clocked' => $notClocked,
            // P0 présence — the canonical counters (same numbers as Vue RH) ; documented in p0-presence/03-compteurs.md
            'presence' => $presence['counters'],
            'incomplete' => $incomplete,
            'anomalies' => $anomalies,
            'duration_alerts' => $durationAlerts,
            'pending_timesheets' => $pendingTimesheets,
        ];
    }

    /**
     * Tableau opérationnel du jour : une ligne par collaborateur concerné (shift prévu OU pointage OU
     * absence), avec prévu/réalisé réconciliés et le flag de rattachement.
     *
     * @param array<string,mixed> $filters department_id/employee_id/status
     */
    public static function board(int $companyId, Carbon $date, ?array $visibleIds = null, array $filters = []): array
    {
        $d = $date->toDateString();

        $shifts = Shift::withoutGlobalScopes()->where('company_id', $companyId)->whereDate('date', $d)->notCancelled()
            ->when($visibleIds !== null, fn ($q) => $q->whereIn('employee_id', $visibleIds))
            ->when(! empty($filters['employee_id']), fn ($q) => $q->where('employee_id', (int) $filters['employee_id']))
            ->when(! empty($filters['department_id']), fn ($q) => $q->whereHas('employee', fn ($e) => $e->where('department_id', (int) $filters['department_id'])))
            ->with('employee:id,first_name,last_name,department_id')
            ->get()->groupBy('employee_id');

        $entries = TimeEntry::withoutGlobalScopes()->where('company_id', $companyId)->whereDate('date', $d)
            ->when($visibleIds !== null, fn ($q) => $q->whereIn('employee_id', $visibleIds))
            ->when(! empty($filters['employee_id']), fn ($q) => $q->where('employee_id', (int) $filters['employee_id']))
            ->when(! empty($filters['status']), fn ($q) => $q->where('status', $filters['status']))
            ->when(! empty($filters['department_id']), fn ($q) => $q->whereHas('employee', fn ($e) => $e->where('department_id', (int) $filters['department_id'])))
            ->with('employee:id,first_name,last_name,department_id')
            ->get()->groupBy('employee_id');

        $onLeave = self::approvedLeaveEmployees($companyId, $d, $visibleIds);
        $empIds = $shifts->keys()->merge($entries->keys())->unique();
        // P0 présence — the canonical reading (same as Vue RH) : state per person, facts (lateness, early departure…)
        $presence = \App\Modules\Workforce\Presence\PresenceEvaluator::day($companyId, $d, $visibleIds === null ? null : array_map('intval', $visibleIds));
        $zone = $presence['timezone'];
        $incidents = \Illuminate\Support\Facades\Schema::hasTable('workforce_presence_incidents')
            ? \App\Modules\Workforce\Presence\PresenceIncident::withoutGlobalScopes()->where('company_id', $companyId)->whereDate('local_date', $d)
                ->whereIn('status', \App\Modules\Workforce\Presence\PresenceIncident::OPEN)->where('fact_active', true)->orderBy('id')->pluck('id', 'employee_id')
            : collect();

        $rows = $empIds->map(function ($empId) use ($shifts, $entries, $onLeave, $filters, $presence, $zone, $incidents) {
            $empShifts = $shifts->get($empId, collect());
            $empEntries = $entries->get($empId, collect());
            $emp = $empShifts->first()?->employee ?? $empEntries->first()?->employee;

            // Rattachement : 1 shift + 1 pointage = certain ; sinon ambigu / non rattaché.
            $reconciliation = 'no_shift';
            $shift = null;
            $entry = $empEntries->sortBy('clock_in')->first();
            if ($empShifts->count() === 1 && $empEntries->count() <= 1) {
                $shift = $empShifts->first();
                $reconciliation = $empEntries->isEmpty() ? 'not_clocked' : 'matched';
            } elseif ($empShifts->count() >= 1 && $empEntries->count() >= 1) {
                $reconciliation = 'ambiguous'; // plusieurs shifts/pointages → rattachement à vérifier
                $shift = $empShifts->sortBy('start_at')->first();
            } elseif ($empShifts->count() > 1) {
                $reconciliation = 'not_clocked';
                $shift = $empShifts->sortBy('start_at')->first();
            }

            $worked = (int) $empEntries->where('status', TimeEntry::STATUS_COMPLETED)->sum('total_worked_minutes');
            $plannedMin = (int) $empShifts->sum(fn ($s) => $s->plannedWorkMinutes());
            $status = $onLeave->has($empId) ? 'on_leave' : ($entry?->status ?? 'idle');

            return [
                'employee_id' => $empId,
                'employee_name' => $emp?->full_name,
                'department_id' => $emp?->department_id,
                'status' => $status,
                // P0 présence — a planned time is WALL CLOCK of the place of work : served without offset (it was serialized
                // « +00:00 » and converted again by the browser : +1 h in Paris, −5 h in New York). Punches stay instants,
                // shown in `timezone` (the shift's zone, else the market's) — never in the browser's zone.
                'planned_start' => $shift?->start_at?->format('Y-m-d\TH:i:s'),
                'planned_end' => $shift?->end_at?->format('Y-m-d\TH:i:s'),
                'timezone' => $shift?->timezone ?: $zone,
                'presence_state' => $presence['employees'][$empId]['state'] ?? null,
                'incident_id' => $incidents->get($empId), // ADR-904 : an open presence incident of the day
                'facts' => array_map(fn ($f) => ['type' => $f['type'], 'minutes' => $f['minutes'], 'shift_id' => $f['shift_id']], $presence['employees'][$empId]['facts'] ?? []),
                'actual_start' => $entry?->clock_in?->toIso8601String(),
                'actual_end' => $entry?->clock_out?->toIso8601String(),
                'worked_minutes' => $empEntries->isEmpty() ? null : $worked,
                'break_minutes' => $empEntries->isEmpty() ? null : (int) $empEntries->sum('total_break_minutes'),
                'planned_minutes' => $empShifts->isEmpty() ? null : $plannedMin,
                'gap_minutes' => ($empEntries->isNotEmpty() && $empShifts->isNotEmpty()) ? ($worked - $plannedMin) : null,
                'reconciliation' => $reconciliation,      // matched | ambiguous | not_clocked | no_shift
                'time_entry_id' => $entry?->id,
                'on_leave' => $onLeave->has($empId),
                'incomplete' => (bool) ($entry && $entry->clock_in && ! $entry->clock_out && $entry->date->toDateString() < now()->toDateString()),
            ];
        });

        if (! empty($filters['status'])) {
            $rows = $rows->where('status', $filters['status']);
        }

        return $rows->values()->all();
    }

    /** @return \Illuminate\Support\Collection<int,int> employee_id => key (flip) des congés approuvés ce jour */
    private static function approvedLeaveEmployees(int $companyId, string $date, ?array $visibleIds)
    {
        return LeaveRequest::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('status', LeaveRequest::STATUS_APPROVED)
            ->whereDate('date_from', '<=', $date)->whereDate('date_to', '>=', $date)
            ->when($visibleIds !== null, fn ($q) => $q->whereIn('employee_id', $visibleIds))
            ->pluck('employee_id')->unique()->flip();
    }
}
